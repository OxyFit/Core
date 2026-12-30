# Personal Training Confirmation Workflow

## 1. Purpose and separation

PT sessions require a mandatory client confirmation/outcome workflow before a trainer can be treated as available for further assignments. PT finance is a separate module with its own tables, routes and permissions; trainer payouts are settlement statements, never tax invoices.

## 2. State model

Primary state: `pt_sessions.confirmationStatus`; legacy `status` is kept synchronized for backward compatibility. Constants in `includes/services/pt_finance.php`:

- **Active:** `scheduled`, `awaiting_client_confirmation`, `confirmed`, `in_progress`, `awaiting_completion_confirmation`, `client_disputed`, `escalated`
- **Pending confirmation gate:** `awaiting_client_confirmation`, `awaiting_completion_confirmation`, `client_disputed`, `escalated`
- **Terminal:** `completed`, `cancelled`, `client_absent`, `trainer_absent`, `rescheduled`

Each transition appends `pt_session_events` (from/to state, actor ID/name/role, note, metadata), writes audit logs and sends client notification where applicable.

## 3. Workflow transitions

| Action | From | Result | Authorized actor |
|---|---|---|---|
| `schedule` | active trainer/client assignment | `awaiting_client_confirmation` with deadline + notification | assigned trainer/manager |
| `client_confirm` | `awaiting_client_confirmation`, `scheduled` | `confirmed` | linked client or manager |
| `client_dispute` | scheduled/confirmed/in-progress/awaiting confirmation | `client_disputed` + dispute row | linked client or manager |
| `trainer_start` | `confirmed` | `in_progress` | assigned trainer/manager |
| `trainer_record_outcome` | `in_progress`, `confirmed` | `awaiting_completion_confirmation`, `client_absent`, `trainer_absent`, or `client_disputed` | assigned trainer/manager |
| `client_confirm_completion` | `awaiting_completion_confirmation` | `completed` | linked client or manager |
| `cancel` | active state | `cancelled` (reason required) | authorized trainer/manager |
| `reschedule` | active state | old `rescheduled`; new session `awaiting_client_confirmation` with new deadline | trainer/manager |
| `escalate` | scheduled/awaiting/disputed | `escalated` | authorized user |
| `manager_complete` / `manual_complete` / `manager_verify` / `verify_no_show` | non-terminal state | manager-verified outcome with mandatory note | manager only |

Member endpoints are self-scoped to sessions matching their linked member identifiers; trainers are restricted to sessions assigned to them; manager actions require manager authority and branch access.

Primary routes (`api/routes/enterprise_pt.php`):
- `POST /enterprise/pt/sessions/schedule`
- `GET /enterprise/pt/sessions`, `GET /enterprise/pt/sessions/{id}`
- `POST /enterprise/pt/sessions/{id}/action`
- `GET /enterprise/pt/disputes`, `POST /enterprise/pt/disputes/{id}/resolve`
- `GET/PUT/POST /enterprise/pt/workflow/settings`
- `POST /enterprise/pt/workflow/process-deadlines`
- `GET /enterprise/pt/trainer-gate`

## 4. Confirmation reminders, deadlines and escalation

Tenant-configurable `pt_workflow_settings`:
- `confirmationDeadlineHours` (default 24)
- `reminderIntervalHours` (default 6)
- `maxReminders` (default 2)
- `autoEscalateAfterHours` (default 48)
- `trainerReleaseMode` (default `terminal_or_manager`)

`oxyfitPtProcessDeadlines()` sends reminders up to `maxReminders` at the interval and auto-escalates past the configured threshold or when reminders are exhausted. Completion-confirmation timeouts also auto-escalate. Clients cannot permanently block trainer availability without escalation/manager resolution.

Disputes are stored in `pt_session_disputes` with open/resolved lifecycle, reason, resolution note, resolver/timestamps.

## 5. Trainer availability gate and release

- `oxyfitPtTrainerPendingGate()` reports pending required confirmations for a trainer; assignment/scheduling paths enforce the gate so trainers do not receive new active clients/sessions while required confirmations remain pending.
- Sessions carry `releaseStatus` (default `held`). Release only in allowed terminal or manager-verified states based on `trainerReleaseMode`:
  - `terminal_or_manager` (default): terminal state or manager verification releases.
  - `terminal_only`: stricter; manager verification does not release until terminal.
  - `manager_only`: active sessions stay held until manager verification.
- Manager verification requires a note and records `managerVerifiedBy`/`managerVerifiedAt`.

## 6. Audit and privacy

Every schedule, confirm, dispute, start, outcome, completion confirmation, cancel, reschedule, reminder, escalation, manager override and resolution is audit-logged with actor and tenant/branch context. Client notifications use existing notification service/table; delivery provider availability is operational.

## 7. Verification

`tests/test_enterprise.php` covers scheduling, duplicate-slot prevention, confirmation/dispute/start/outcome/completion confirmation, trainer gate, deadlines/reminders/escalation, reschedule, manager verification and invalid transitions. `tests/test_enterprise_vapt.php` verifies member isolation, unassigned trainer denial, and denial of manager-only completion/verification to members/trainers.
