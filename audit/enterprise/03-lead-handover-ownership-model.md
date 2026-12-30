# Deliverable 3 — Lead Handover & Ownership Model

## Ownership record

`crm_lead_ownership` stores the current ownership snapshot for each lead while `crm_handovers` stores the append-only handover history. History rows are never overwritten; ending a handover marks it ended with timestamp/reason and creates a new active snapshot/history entry.

Fields captured:

| Concept | Fields |
|---|---|
| Original owner | `originalOwnerId`, `originalOwnerName`, `originalOwnerAt` |
| Current responsible | `currentOwnerId`, `currentOwnerName`, `currentResponsibleId` |
| Temporary assignee | `temporaryAssigneeId` |
| Actual follower | `actualFollowerId` |
| Actual closer | `actualCloserId` (preserved for commission/performance even after later handovers) |
| Team | `teamId` |
| Dates/reason/approval | `startDate`, `endDate`, `autoReturnAt`, `returnToOwnerId`, `reason`, `approvalStatus`, `approvedBy`, `approvedAt`, `isActive` |
| Audit metadata | `createdBy`, `createdAt`, `updatedAt` |

On initial lead creation `oxyfitCrmEnsureOwnership` creates the original/current owner snapshot; it is idempotent for existing leads.

## Handover types / modes

`oxyfitCrmHandover` supports the configured handover types:

- `manual` — direct permanent reassignment
- `permanent` — ownership transfer (updates original owner to the new owner)
- `leave`, `absence` — temporary coverage
- `manager_approved` — requires manager approval
- `team` — team-based assignment
- `workload_auto` — workload/availability automatic allocation
- `auto_return` — temporary handover with automatic return window

Temporary handovers can specify `startDate`, `endDate`, `autoReturnAt` / `returnAt` or `autoReturnHours` (clamped 1–720). `returnToOwnerId` defaults to the previous owner.

## Approval workflow

- Non-managers requesting `manager_approved`, `leave`, `absence` or `permanent` with `requiresApproval` create a **pending** handover; current ownership does not change until approved.
- `oxyfitCrmApproveHandover` enforces manager authority (`root`, tenant `admin`, `global_manager`, `branch_manager`) and branch access to the lead before approving/rejecting.
- Approval applies the pending ownership change and records approval metadata; rejection leaves current ownership intact and marks the handover rejected.

## Auto-return and unavailable owners

- `oxyfitCrmProcessDueReturns` finds due temporary handovers (`autoReturnAt <= now`) and returns ownership to the designated owner.
- If the original/return owner is not available (inactive/disabled/not active), the lead is **not** returned to an unavailable user; the engine moves/keeps it with the current responsible or fallback queue and records the reason. This avoids leads becoming orphaned or hidden.
- Returns realign future follow-ups and append history/events; completed follow-ups and previous ownership history remain intact.

## Follow-up alignment

`oxyfitCrmRealignFollowups` updates pending/future follow-ups for the lead to the new responsible user and records the realignment reason, while completed history stays with the original performer for audit and performance reporting.

## Actual closer / performance preservation

- The first user to close/won the lead is recorded as `actualCloserId` and is preserved across subsequent handovers.
- Reports separate original owner, current owner, actual closer and actual follower so commission/performance attribution is not silently changed by reassignment.

## Safety guards

- Target owner must be an active user in the same tenant and must be CRM-authorised; Member accounts cannot own leads; inactive users and non-CRM roles are rejected.
- Cross-tenant lead IDs resolve as not found; target users from another tenant are rejected.
- Circular reassignment guard: non-managers and automation/system actors cannot immediately hand a lead back to the owner who transferred it within a 300-second window; managers can override through the normal audited flow.
- All handovers, approvals and returns are audit logged with actor, tenant/branch and reason.
- Concurrency: handover processing runs in a transaction; active ownership snapshots are updated atomically.

## Verification

Covered by `tests/test_enterprise.php` (ownership, handover modes, pending approval, auto-return/unavailable owner, follow-up realignment, actual closer preservation, circular guard) and `tests/test_enterprise_vapt.php` (cross-tenant denial, invalid/inactive/member/non-CRM target owner, non-manager approval denial, invalid decision, rejection leaves current owner unchanged, automation circular guard blocked, branch-scoped history/snapshots).
