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
- Automation reassignment is subject to circular-reassignment protection.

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
- source performance.

Routes: `GET /enterprise/crm/reports`, `GET /enterprise/crm/reports/export`. Tenant/branch scope is applied in queries; reports/exports are permission-filtered.

## 7. Permissions and audit

CRM access is restricted to CRM-capable roles (`admin`, `global_manager`, `branch_manager`, `front_desk` with allowed actions, CRM-capable custom roles). Staff and Member are hard-denied. Handover approval, automation management and report export have distinct permissions (`crm_handover`, `crm_automation`, `crm_reports`). Mutations audit-log with actor, tenant/branch and context.

## 8. Verification

`tests/test_enterprise.php` (221 assertions) covers ownership/handovers/modes/approval/auto-return/unavailable owner/follow-up realignment/actual closer/automation/WhatsApp/attachment/reports. `tests/test_enterprise_vapt.php` (95 assertions) covers cross-tenant isolation, target-owner validation, branch-scoped lists, approval authorization, circular reassignment blocking and report isolation.
