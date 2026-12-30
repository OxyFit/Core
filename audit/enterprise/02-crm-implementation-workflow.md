# Deliverable 2 — CRM Implementation & Workflow Report

## Overview

The CRM is implemented as an additive enterprise module on the existing `enquiries` / `enquiry_activities` tables and the native PHP/PDO API. It supports multi-team sales operations, lead ownership/handover, follow-ups, activity history, automation, saved views, custom fields, campaigns, imports/exports and reporting, all tenant/branch scoped.

## Data model additions

- Teams: `crm_teams`, `crm_team_members`
- Ownership/handover: `crm_lead_ownership`, `crm_handovers`
- Follow-ups/activities/attachments: `crm_followups`, `crm_attachments` plus added columns on `enquiry_activities`
- Automation: `crm_automation_rules`, `crm_automation_runs`
- Views/custom fields/campaigns: `crm_saved_views`, `crm_custom_fields`, `crm_campaigns`
- Lead enrichment columns on `enquiries`: `stage`, `score`, `qualificationStatus`, `category`, `campaign`, `customFieldsJson`, `lastActivityAt`, `ownershipStartedAt`, `archivedAt`, `estimatedValue`, owner fields.

All DDL is additive and idempotent in `includes/enterprise_schema.php`.

## Lead lifecycle & data capture

- Sources/campaigns, categories/tags, custom fields, stage/pipeline, priority and score (`oxyfitCrmLeadScore`) are stored and returned in lead DTOs.
- Qualification status, estimated value, lost/won/unqualified/archived states and conversion are supported through `oxyfitCrmPatchLead` and lifecycle fields.
- Duplicate detection (`/api/enterprise/crm/duplicates`) matches phone/email within tenant and filters results to the caller’s branch scope.
- Notes, communication history, attachments and timeline entries are recorded with performer, timestamp and ownership snapshot context. Attachments validate type/size/content and are stored as controlled records, not arbitrary public files.
- Bulk operations (`/api/enterprise/crm/bulk`), lead import (`/crm/import`), lead export (`/crm/leads/export`), report export (`/crm/reports/export`) and saved views are permission-gated. CSV exports neutralise formula-injection prefixes.
- WhatsApp activity is only accepted when a WhatsApp integration is configured/approved; otherwise it is rejected rather than faked.

## Ownership, teams and follow-ups

- Every lead has an ownership snapshot (`crm_lead_ownership`): original owner, current responsible, temporary assignee, actual follower, actual closer, team, dates, reason, approval and active flag.
- Multiple sales teams and representatives are supported via `crm_teams`/`crm_team_members` and `/api/enterprise/crm/teams`.
- Follow-ups (`crm_followups`) follow the lead/owner; on handover, future tasks are realigned to the new responsible user without deleting completed history (`oxyfitCrmRealignFollowups`).
- Calendar views (`/api/enterprise/crm/calendar`) and follow-up lists support personal/team schedule views, status filters and date ranges. Overdue is derived from `dueAt` and pending status.
- Activity actions support calls, meetings, emails, WhatsApp (gated), reminders, tasks, internal comments, attachments and completion; performer and ownership context are retained on each record.

## Automation engine

- Configurable rules (`crm_automation_rules`) with trigger event, JSON conditions and actions, enable/disable, execution count and last-run timestamp.
- Execution history is stored in `crm_automation_runs`; a unique `actionKey` index prevents duplicate execution of the same rule/entity/action.
- Circular reassignment prevention blocks straight bounce-backs (including automation/system actors), and disabled rules are skipped.
- Rule management is restricted to Administrator/Global Manager permissions (`crm_automation`).

## Search, filters, exports and permissions

- Lead list supports status, stage, priority, source, qualification, owner, team, branch, date and text search plus pagination.
- Saved views store per-user or shared filters.
- Tenant and branch scope is applied through shared scope helpers (`oxyfitEntScopedWhere`, `getScopedBranchIds`, `getBranchAccessError`); cross-tenant lead IDs resolve as not found.
- CRM is restricted to CRM-capable roles (`admin`, `global_manager`, `branch_manager`, `front_desk` and CRM-capable custom roles), with Staff/Member hard-denied even if stale permissions exist.
- All CRM mutations are audited (`logAudit` module `crm`/`enquiries`).

## Reporting

`GET /api/enterprise/crm/reports` (`oxyfitCrmBuildReports`) returns, from live records and scoped filters:

- Leads by salesperson and team
- Original owner vs current owner distribution
- Follow-ups per salesperson, completed vs pending, completion rate and overdue
- Transfers and temporary handovers
- Won/lost counts, conversion rate, pipeline value
- Actual closer performance (preserved across handovers)
- Salesperson workload and source performance

Reports and CSV exports are permission-filtered (`crm_reports:view/export`) and tenant/branch isolated.

## UI

The Enterprise Workspace exposes CRM Leads, Handovers, Follow-ups/Calendar, Teams, Automation, Reports and Setup (custom fields/campaigns/saved views). Forms use consistent validation/error notifications and permission-denied fallbacks.

## Tests

`tests/test_enterprise.php` covers ownership bootstrap, handover modes, pending approvals, unavailable-owner auto-return, service-ownership preservation of actual closer, follow-up realignment, automation idempotency/disabled rules, WhatsApp gating and attachment safety. `tests/test_enterprise_vapt.php` covers cross-tenant lead/handover/follow-up denial, branch-scoped follow-up lists, manager-only approval, circular reassignment and report tenant isolation.
