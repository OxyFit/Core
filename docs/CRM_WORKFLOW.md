# CRM Implementation and Workflow

## 1. Lead lifecycle

Leads are stored in the existing `enquiries` table and enriched with additive columns: stage, score, qualificationStatus, category, campaign, customFieldsJson, lastActivityAt, ownershipStartedAt, archivedAt, estimatedValue and owner fields. Lifecycle outcomes include open/working, won, lost, unqualified and archived; conversion/qualification updates go through `oxyfitCrmPatchLead` and audit logging.

Capabilities:
- Create/edit/patch, branch assignment, sources/campaigns, categories/tags, custom fields, estimated value.
- Lead scoring (`oxyfitCrmLeadScore`) and priority.
- Duplicate detection by phone/email within tenant and branch-scope filtering.
- Notes, communication history, activities, attachments and timeline.
- Bulk operations and CSV import/export with permission checks.
- Saved views per user/shared filters.
- Search/filter/pagination on the lead list endpoint.
- Conversion/outcomes and archived state.

Primary API routes (`api/routes/enterprise_crm.php`):
`GET/POST /enterprise/crm/leads`, `PATCH /enterprise/crm/leads/{id}`, `GET /enterprise/crm/leads/{id}/detail`, `GET /enterprise/crm/leads/export`, `GET /enterprise/crm/duplicates`, `POST /enterprise/crm/bulk`, `POST /enterprise/crm/import`.

## 2. Sales teams and representatives

`crm_teams` and `crm_team_members` support multiple teams, team managers and representative membership. Routes:
`GET/POST /enterprise/crm/teams`, `PUT/PATCH/DELETE /enterprise/crm/teams/{id}`, `POST /enterprise/crm/teams/members`, `DELETE /enterprise/crm/teams/{id}/members/{userId}`.

Each team can also carry a pipeline key, a lead distribution rule (`manual`, `round_robin`, `least_loaded`) and targets (leads, won leads and won value per month, quarter or year). The distribution rule is used by `oxyfitCrmPickTeamAssignee()` when a lead is handed over to a team without a named owner: round robin rotates through active, CRM-assignable members from `lastAssignedUserId`; least loaded picks the member holding the fewest open leads. New leads are not distributed automatically at creation. Team target progress is reported in CRM reports.

## 3. Ownership and handover model

### Ownership snapshot (`crm_lead_ownership`)
Keeps current ownership context separately from append-only history:
- original owner ID/name/timestamp;
- current responsible owner;
- temporary assignee;
- actual follower (activity performer context);
- actual closer (preserved for performance/commission even after later handover);
- team;
- start/end/auto-return dates;
- return-to owner;
- reason, approval status/approver/time;
- active flag and audit metadata.

`oxyfitCrmEnsureOwnership()` bootstraps ownership idempotently for existing/new leads. Historical handover records in `crm_handovers` are never overwritten; ending a handover records status/endedAt/endedReason and creates new history/ownership state.

### Handover modes (`oxyfitCrmHandover`)
Supported modes: `manual`, `permanent`, `leave`, `absence`, `manager_approved`, `team`, `workload_auto`, `auto_return`.

Temporary modes support `startDate`, `endDate`, `autoReturnAt`/`returnAt` or `autoReturnHours` (bounded 1–720). Approved handovers update ownership and follow-up alignment.

### Approval
Non-managers requesting `manager_approved`, `leave`, `absence` or permanent transfers requiring approval create a pending handover; ownership stays unchanged until approval. `oxyfitCrmApproveHandover()` requires root/Administrator/Global Manager/Branch Manager authority and branch access to the lead, and supports approve/reject with validation. Rejection leaves current ownership intact.

### Auto-return and unavailable owners
`oxyfitCrmProcessDueReturns()` returns due temporary handovers to `returnToOwnerId` (default previous owner). If that owner is inactive/unavailable/ineligible, responsibility is **not** returned to them; the engine keeps/moves it safely with the current responsible/fallback and records the reason. Future follow-ups are realigned; completed history remains untouched.

### Safety guards
- Target owner must be active, same-tenant, CRM-authorised and not a Member.
- Cross-tenant leads/targets denied; cross-tenant lead IDs resolve as not found.
- Circular reassignment guard blocks non-managers and automation/system actors from immediately assigning back to the transferring owner within a short window; managers can use the audited flow.
- Handover processing runs transactionally and is audit-logged.
- Won leads are never moved by automation or auto-return, and only managers can hand them over manually; the closing record is not changed by a later handover.

### Conversions and commission (`crm_conversions`, `crm_commission_policies`)
When a lead becomes won (board stage, lead status or conversion to admission), `oxyfitCrmApplyOutcomeTransition()` records one active conversion containing:
- the original owner (never overwritten);
- the closing salesperson: an explicit `closerId` supplied by the user (validated before any change is saved; ROOT, members and other tenants' users are rejected), otherwise the acting user if they hold or originally owned the lead, otherwise the current holder;
- contributors: everyone who owned the lead plus anyone who logged a call, meeting, email, WhatsApp, SMS, note, follow-up, task or stage change, with ROOT and system actors excluded;
- the lead value and the commission split under the active policy, plus `convertedBy` (the user who performed the action).

Commission policies are set per tenant or per team (team overrides tenant) at `GET/PUT /enterprise/crm/commission-policy` by ROOT, the Administrator, Global Managers or holders of `crm_commissions:configure`. Modes: `closer` (all to the closing salesperson), `original_owner`, or `split` (owner, closer and contributor shares totalling 100%). Rounding remainders go to the closer. Policy changes supersede the old row and are audited. Commission is calculated for attribution and reporting only; nothing is paid out or posted to payroll.

Reopening a won lead marks the conversion `reversed` (kept for history) and clears the current closer; winning it again records a new conversion. `GET /enterprise/crm/conversions` lists conversions within the caller's scope.

## 4. Follow-ups, calendar and activities

`crm_followups` stores lead, owner/assigned user, due time, status, priority, channel, notes and completion metadata. `oxyfitCrmRealignFollowups()` moves pending/future follow-ups to a new responsible user on handover without deleting completed activity history.

Routes:
- `GET/POST /enterprise/crm/followups`
- `POST/PUT /enterprise/crm/followups/{id}/complete`
- `GET /enterprise/crm/calendar` (personal/team date-range views, derived overdue status)
- `POST /enterprise/crm/activities`
- `POST /enterprise/crm/attachments`, `GET /enterprise/crm/attachments/{id}/download`, `DELETE /enterprise/crm/attachments/{id}`

Every activity preserves performer ID/name, timestamp and ownership snapshot JSON. Activity types cover calls, meetings, emails, WhatsApp (only when integration is configured/approved), reminders, tasks, internal comments, notes and completion. Attachments validate type/size/content and are tenant/branch scoped.

## 5. Automation

Tables: `crm_automation_rules`, `crm_automation_runs`.

- Rules have a trigger event, JSON conditions, JSON actions, active/disabled flag, execution count and last-run timestamp.
- `oxyfitCrmRunAutomations()` evaluates active tenant/branch-applicable rules; `oxyfitCrmAutomationMatches()` evaluates conditions; `oxyfitCrmAutomationApply()` executes supported actions (assignment/reassignment, follow-up, notification, stage/outcome-related actions, etc.).
- `crm_automation_runs` has a unique `actionKey` index for idempotency (no duplicate action execution).
- Automation reassignment is subject to circular-reassignment protection; owner-assignment actions skip won leads.

Triggers: `lead_created`, `stage_changed`, `lead_won`, `lead_lost`, `first_response`, `no_contact`, `followup_overdue`, `lead_inactive`, `owner_leave`, `handover`, `membership_purchased`, `membership_renewed` and related lead events. Event triggers fire inline. Time-based triggers (no contact, overdue follow-up, inactive lead; `conditionsJson.afterHours` sets the delay) and membership triggers run from `oxyfitCrmRunScheduledTriggers()`, which `api/cron.php` calls and administrators can run with `POST /enterprise/crm/automation/scan`. Each scan is bounded (300 leads by default) and fires a rule only once per event. Membership triggers find fee records through the student admission linked to the converted enquiry.

Routes: `GET/POST /enterprise/crm/automation`, `PUT/PATCH/DELETE /enterprise/crm/automation/{id}`, `POST /enterprise/crm/automation/run`, `GET /enterprise/crm/automation/runs`.

## 6. Reporting

`oxyfitCrmBuildReports()` builds scoped reports from live records:
- leads by salesperson/team;
- original owner vs current owner;
- follow-ups per salesperson, completion rate and overdue;
- transfers and temporary handovers;
- won/lost outcomes, conversion rate and pipeline value;
- actual closer performance;
- salesperson workload;
- source performance;
- leads, won and value by branch;
- lost reasons;
- forecast: open value and value weighted by stage probability, per stage;
- commission per salesperson from active conversions;
- team target progress for the current period.

Routes: `GET /enterprise/crm/reports`, `GET /enterprise/crm/reports/export`. Tenant/branch scope is applied in queries; reports/exports are permission-filtered.

## 7. Permissions and audit

CRM access is restricted to CRM-capable roles (`admin`, `global_manager`, `branch_manager`, `front_desk` with allowed actions, CRM-capable custom roles). Staff and Member are hard-denied. Handover approval, automation management and report export have distinct permissions (`crm_handover`, `crm_automation`, `crm_reports`). Mutations audit-log with actor, tenant/branch and context.

## 8. Verification

`tests/test_enterprise.php` (270 assertions) covers ownership/handovers/modes/approval/auto-return/unavailable owner/follow-up realignment/actual closer, conversion records, commission policies and splits, reversal on reopening, won-lead protection, team distribution rules, scheduled and membership triggers, automation/WhatsApp/attachment/reports. `tests/run_tests.php` covers the commission-policy, conversions, team-settings and automation-scan routes over HTTP. `tests/test_enterprise_vapt.php` (107 assertions) covers cross-tenant isolation, target-owner validation, branch-scoped lists, approval authorization, circular reassignment blocking and report isolation.
