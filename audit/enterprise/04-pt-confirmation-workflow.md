# Deliverable 4 — PT Session Confirmation Workflow

## State model

`pt_sessions.confirmationStatus` is the primary state machine; legacy `status` is kept in sync for backward compatibility. State constants in `includes/services/pt_finance.php`:

- Active: `scheduled`, `awaiting_client_confirmation`, `confirmed`, `in_progress`, `awaiting_completion_confirmation`, `client_disputed`, `escalated`
- Terminal: `completed`, `cancelled`, `client_absent`, `trainer_absent`, `rescheduled`
- Pending confirmation gate set: `awaiting_client_confirmation`, `awaiting_completion_confirmation`, `client_disputed`, `escalated`

Every transition writes a `pt_session_events` row (from/to state, actor, role, note, metadata), audit log and, where relevant, client notification.

## Transitions

| Action | Allowed from | Result | Actor |
|---|---|---|---|
| `schedule` | assignment active | `awaiting_client_confirmation` + deadline + client notified | assigned trainer/manager |
| `client_confirm` | `awaiting_client_confirmation`, `scheduled` | `confirmed` | linked client or manager |
| `client_dispute` | scheduled/confirmed/in-progress/awaiting confirmation | `client_disputed` + dispute record | linked client or manager |
| `trainer_start` | `confirmed` | `in_progress` | assigned trainer/manager |
| `trainer_record_outcome` | `in_progress`, `confirmed` | `awaiting_completion_confirmation`, `client_absent`, `trainer_absent`, or `client_disputed` | assigned trainer/manager |
| `client_confirm_completion` | `awaiting_completion_confirmation` | `completed` | linked client or manager |
| `cancel` | any active state | `cancelled` (reason required) | authorised trainer/manager |
| `reschedule` | any active state | old `rescheduled`, new session `awaiting_client_confirmation` with new deadline | trainer/manager |
| `escalate` | awaiting/confirmation/disputed/scheduled | `escalated` | authorised user |
| `manager_complete` / `manual_complete` / `manager_verify` / `verify_no_show` | any non-terminal state | manager-verified outcome (`completed`/`client_absent`/`trainer_absent`/`cancelled`) with mandatory note | manager only |

Clients act only on sessions matching their linked member identifiers; trainers only on sessions assigned to them; manager actions require manager authority and branch access.

## Notifications, reminders and deadlines

- Scheduling sets `confirmationDeadline` from `pt_workflow_settings.confirmationDeadlineHours` (default 24) and notifies the client (via notification service / `notifications` table).
- `oxyfitPtProcessDeadlines` (route `POST /api/enterprise/pt/workflow/process-deadlines`) sends reminders when past deadline up to `maxReminders` at `reminderIntervalHours`, and auto-escalates after `autoEscalateAfterHours` or once reminders are exhausted.
- Completion-confirmation timeouts also auto-escalate.
- Disputes are stored in `pt_session_disputes` with open/resolved lifecycle and resolution notes; managers can review and verify outcomes from `/api/enterprise/pt/disputes`.
- All threshold values are tenant-configurable via `/api/enterprise/pt/workflow/settings`.

## Trainer assignment gate and availability release

- A trainer with a pending required confirmation cannot receive a new active client/assignment; the gate is exposed at `/api/enterprise/pt/trainer-gate` and enforced when assigning clients/scheduling new sessions.
- Sessions remain `releaseStatus = 'held'` while active, and release availability only in terminal or manager-verified states according to the configured `trainerReleaseMode`:
  - `terminal_or_manager` (default) — pending confirmation/dispute/escalated states stay held unless manager-verified.
  - `terminal_only` — stricter; manager verification does not override held until terminal.
  - `manager_only` — active sessions remain held until manager verification.
- Manual manager completion/verification requires a note and records `managerVerifiedBy`/`managerVerifiedAt`.

## Permissions and audit

- Member endpoints are self-scoped; trainer endpoints are assignment-scoped; manager/global/admin rights follow RBAC (`pt:view/create/edit/assign/approve` and manager roles).
- Every state change, dispute, reminder, escalation and manager override is audit logged with actor and tenant/branch context.

## Verification

`tests/test_enterprise.php` covers scheduling, duplicate-slot prevention, client confirmation/dispute, trainer start/outcome, completion confirmation, trainer gate, deadlines/reminders/escalation, reschedule, manager verification and state-machine rejections. `tests/test_enterprise_vapt.php` verifies members cannot act on another member’s session, unassigned trainers cannot start sessions, and members/trainers cannot force manager completion/verification.
