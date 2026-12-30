# Test Results

**Execution date:** 2026-12-30  
**Environment:** macOS local PHP CLI and PHP built-in server; each automated test uses an isolated throwaway SQLite database and temporary JSON path; headless Chrome uses an isolated temporary profile. No production data or workspace runtime database was modified.

## 1. Automated test suites

| Suite | Command | Result |
|---|---|---|
| Enterprise functional | `php tests/test_enterprise.php` | **221 passed, 0 failed** |
| Enterprise VAPT/security | `php tests/test_enterprise_vapt.php` | **95 passed, 0 failed** |
| Core regression | `php tests/run_tests.php` | **281 passed, 0 failed** |
| Migration/RBAC compatibility | `php tests/test_migration_rbac.php` | **26 passed, 0 failed** |
| Security policy | `php tests/test_security_policy.php` | **16 passed, 0 failed** |
| Hardening regressions | `php tests/test_hardening_regressions.php` | **128 passed, 0 failed** |
| Fitness platform | `php tests/test_fitness_platform.php` | **29 passed, 0 failed** |
| Deployment engine | `php tests/test_deployment_engine.php` | **225 passed, 0 failed** |
| Deployment API | `php tests/test_deployment_api.php` | **37 passed, 0 failed** |

All suites exited with code `0`. **Total: 1058 assertions/checks passed, 0 failed.**

## 2. Coverage added by enterprise suites

### `tests/test_enterprise.php` (221)
- Custom role create/update/duplicate/status, assignment/history, base-role ceiling clamping, legacy compatibility.
- Geolocation consent, radius boundary, replay, stale timestamp, poor accuracy, invalid/missing payload, overrides scope/expiry, non-sales unaffected, validation logging.
- CRM ownership bootstrap, handover modes/permanent/temporary/pending approval, auto-return/unavailable owner, actual closer preservation, follow-up realignment, circular guard, automation idempotency/disabled rules, WhatsApp gating, attachments, reports.
- PT scheduling/confirm/dispute/start/outcome/completion confirmation, trainer gate, deadlines/reminders/escalation, reschedule, manager verification, invalid transitions.
- PT finance totals, partial payment, overpayment rejection, refunds/adjustments, line immutability, settlement generation/net/label/numbering/approval/payment ref/immutability/reopen restrictions, branch summary, PDF.
- Payroll profile validation, attendance-linked calculation/missing-attendance blocking, adjustments, approval/lock, payslip generation/idempotency/number/PDF, self-only listing, manager access.
- Customer invoice numbering/legal entity uniqueness, payment/partial/overpayment, credit notes, cancellation guards, PDF/SMTP-unconfigured behavior.
- Audit redaction/log injection/status inference; branded PDF sanity.

### `tests/test_enterprise_vapt.php` (95)
- RBAC boundaries/hard denials for Member/Staff/Front Desk/Branch Manager/Global Manager/Admin.
- Custom-role escalation/ceiling/deactivation/self-change/cross-tenant/ROOT protections.
- Geo tenant scope, revoked consent, 2 km cap, override scope, malformed/negative accuracy/null-island/future payloads, validation metadata.
- CRM cross-tenant isolation, owner target validation, branch scope, approval guard, circular automation block, report isolation.
- PT member/trainer isolation, manager override denial, refund/adjustment bounds, cancelled invoice guards, line immutability, settlement rate override/approval guard.
- Payroll negative salary/invalid PAN, tenant lookup, Member denial, self-only payslips.
- Customer invoice tenant isolation, overpayment, partial payment, immutability, paid cancellation guard, numbering isolation, PDF escaping, Staff payment denial.
- Audit status/metadata/timestamp/request ID/injection/redaction/export ledger assertions.

## 3. Static verification

- `php -l` passed for all modified/new PHP files.
- `node --check assets/enterprise.js` and `node --check app.js` passed.

## 4. Runtime/HTTP/browser smoke

- `GET /` returned HTTP 200 SPA shell with enterprise CSS/JS references.
- `GET /api/public/system-info` returned 200 JSON with `serverTimestampUtc`, server timezone/offset, version `2.1.0` and graceful public-IP unavailable fallback.
- Unauthenticated `GET /api/health` and `GET /api/enterprise/crm/leads` returned 401 without data.
- Headless Chrome login page rendered the centered brand header, public IP below the card (`#login-public-ip`) and live local clock (`#login-live-clock`) with no runtime errors; server-time/system-info panel removed.
- Setup recovery and always-auto-upgrade suites cover verified existing-database recovery, deployment safety gates, version-history sync and automatic cron/post-upload upgrade paths.
- Headless Chrome authenticated Administrator login succeeded (`role=admin`, dashboard), `#nav-enterprise-link` opened Enterprise Workspace, `/api/enterprise/dashboard` returned 200, Role Dashboard rendered 23 authorized section buttons from live DB data with **0 console/runtime errors**.

Full manual/runtime evidence: `audit/enterprise/16-manual-testing-results.md`.

## 5. Not covered automatically

- Live MySQL/MariaDB execution (staging rehearsal required).
- Real SMTP/WhatsApp/payment-provider delivery (no credentials supplied).
- Physical iOS/Android/desktop browser UAT for responsive UI and geolocation permission prompts.
- Load/performance benchmarking on production-size tenant datasets.

## 6. Known test-environment notes

- PHP CLI tests invoke services directly and use temporary SQLite files; helper patterns may avoid response-terminating helpers (`jsonError`/`assertBranchAccess`) by testing lower-level scope/error helpers.
- Deployment test fixtures copy a fixed subset and exclude `enterprise_schema.php`; migration integration is guarded by `file_exists` so those suites remain compatible.
