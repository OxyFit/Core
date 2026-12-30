# Deliverable 15 — Automated Test Results

**Execution date:** 2026-12-30  
**Environment:** macOS local PHP CLI, isolated throwaway SQLite databases created/migrated per suite; no production data or external services used.

## Results summary

| Suite | Command | Result |
|---|---|---|
| Enterprise functional suite | `php tests/test_enterprise.php` | **221 passed, 0 failed** |
| Enterprise VAPT / security regressions | `php tests/test_enterprise_vapt.php` | **95 passed, 0 failed** |
| Core regression suite | `php tests/run_tests.php` | **281 passed, 0 failed** |
| Migration / RBAC compatibility | `php tests/test_migration_rbac.php` | **26 passed, 0 failed** |
| Security policy | `php tests/test_security_policy.php` | **16 passed, 0 failed** |
| Hardening regressions | `php tests/test_hardening_regressions.php` | **128 passed, 0 failed** |
| Fitness platform | `php tests/test_fitness_platform.php` | **29 passed, 0 failed** |
| Deployment engine | `php tests/test_deployment_engine.php` | **225 passed, 0 failed** |
| Deployment API | `php tests/test_deployment_api.php` | **37 passed, 0 failed** |

All suites exited with code `0`. Combined: **1058 assertions/checks passed, 0 failed**.

## Coverage of new enterprise suites

### `tests/test_enterprise.php` (221)
- **Custom roles**: create/update/duplicate/status, assignment/history, base-role ceiling clamping, legacy compatibility.
- **Geolocation**: consent, in/out of 2 km radius, replay, stale timestamp, poor accuracy, invalid coordinates, missing payload, management override scope/expiry, non-sales unaffected, validation logging.
- **CRM**: ownership bootstrap, handovers including temporary/permanent/pending approval, auto-return and unavailable-owner handling, actual closer preservation, follow-up realignment, circular reassignment guard, automation idempotency/disabled rules, WhatsApp gating, attachment safety, reports.
- **PT workflow**: schedule/confirm/dispute/start/outcome/completion confirm, trainer pending gate, deadlines/reminders/escalation, reschedule, manager verification, invalid transitions.
- **PT finance**: client invoice totals, partial payment, overpayment rejection, refunds/adjustments, line immutability, settlement generation/net/label/numbering/approval/payment reference/immutability/reopen restrictions, branch summary, PDF.
- **Payroll**: profile validation, attendance-linked calculation and missing-attendance blocking validation, adjustments, period approval/lock, payslip generation/idempotency/number format/PDF, self-only listing, manager access.
- **Customer invoices**: sequential numbering, legal-entity uniqueness, payment/partial/overpayment, credit note/adjustment approval, cancellation guards, PDF generation/SMTP unconfigured handling.
- **Audit/PDF**: redaction, log injection stripping, status inference, branded PDF renderer output sanity.

### `tests/test_enterprise_vapt.php` (95)
- RBAC boundaries/hard denials for Member/Staff/Front Desk/Branch Manager/Global Manager/Admin.
- Custom-role privilege escalation/unknown base/ceiling clamp/deactivated role/self-change/cross-tenant/ROOT protection.
- Geo tenant scoping, revoked consent denial, hard 2 km cap with 5 km config, login-only override not bypassing sales ops, malformed/negative accuracy/null island/far-future payloads, validation log method/confidence/server timestamp.
- CRM cross-tenant lead/handover/follow-up denial, cross-tenant/member/non-CRM/inactive target owner rejection, branch-scoped follow-up lists, non-manager handover approval denial, invalid decision, rejection keeps owner, automation circular reassignment blocked, tenant-isolated reports.
- PT member/trainer ownership isolation, manager override denial for member/trainer, refund/adjustment bounds, cancelled invoice payment/adjustment denial, issued line immutability, settlement rate override rejection/audited admin override, settlement approval permission guard.
- Payroll negative salary/invalid PAN rejection, tenant-scoped profile lookup, member denial, self-only payslip access.
- Customer invoice tenant isolation/list, overpayment rejection, partial payment, line immutability, paid cancellation guard, per-tenant numbering isolation, hostile PDF input escaping, staff payment denial.
- Audit failure status inference, actor role/IP, ISO timestamp, request ID, newline stripping, secret redaction/non-secret retention, export ledger availability.

## Static checks run

- `php -l` passed for every modified/new PHP file.
- `node --check assets/enterprise.js` and `node --check app.js` passed.

## Not covered automatically

- Live MySQL/MariaDB integration execution (SQL compatibility was reviewed/adapted; SQLite tests cover logic).
- Real SMTP/WhatsApp/payment-provider delivery (no credentials supplied).
- Production browser/UAT across physical devices (smoke evidence in deliverable 16).
