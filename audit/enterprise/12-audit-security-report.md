# Deliverable 12 — Audit Logging & Security Report

## Audit logging

### Enriched schema (additive)

`audit_logs` gained: `actorName`, `status`, `timezone`, `sessionHash`, `browser`, `os`, `deviceClass`, `authMethod`, `ipLocation`, `gpsVerified`, `geoValidationId`, `requestId`, `entityRef`. New tables: `audit_exports`, `audit_retention_policy`. Legacy `audit_logs` columns/data are preserved.

### Auth/session metadata

`logAudit` (`includes/functions.php`) captures:

- Actor snapshot (id, username, name, role, institution, branch)
- UTC ISO server timestamp (`date('c')`) and display timezone; server timestamps remain authoritative
- IP address, user agent, browser/OS/device class, session hash, auth method, request correlation ID
- Approximate IP location/verified GPS/geo validation id where authorised; failure status inferred for denial/lock/failed actions when caller omits status
- Redaction of secrets/passwords/tokens/payment credentials via `oxyfitRedactAuditValue`
- Log-injection protection: strips control characters/newlines from summaries and bounds length

`login`/MFA/logout/session lifecycle records, user credential changes, role/custom-role changes, geo validations, CRM/PT/payroll/invoice/financial mutations, exports/downloads/overrides and permission denials are logged.

### Explorer, filters, export and retention

Routes in `api/routes/comms_admin.php` (plus `/enterprise/audit/*` aliases):

- `GET /api/audit-logs` — searchable/filterable by user, role, tenant/branch scope, module, action, status, IP, date range, text; pagination.
- `GET /api/audit-logs/export` (and `/enterprise/audit/export`) — CSV/JSON/XLSX export with filters; writes `audit_exports` ledger (user, format, filters, row count, timestamp). Requires `enterprise_audit:export`.
- `GET/PUT /api/audit-logs/retention` (and `/enterprise/audit/retention`) — retention policy (default 365 days, immutable=1). Configure requires `enterprise_audit:configure` (Administrator/root).
- Legacy `/system-logs` purge is restricted to root danger wipe or configure permission with `immutable=0`/explicit prune; ordinary users cannot modify/delete audit rows. Purges are audited.
- Ordinary users lack `enterprise_audit`/`audit_logs` manage access; Member/Staff denied.

### Application event coverage

Existing `logAudit` calls plus new service calls cover CRM create/update/handover/approval/follow-up/automation/closure, PT schedule/confirm/dispute/escalation/manager override, invoice generate/payment/refund/adjustment/cancel, payroll process/approval/payslip, financial approvals, role create/permission change/assignment, user management, exports, sensitive downloads and overrides. Sensitive access attempts/denials are logged.

## Login system information

`GET /api/public/system-info` (public route in `api/routes/public.php`):

- Returns `publicIp` only when client IP is public and safely resolvable; never exposes internal/server/private details. If lookup unavailable, returns null/unavailable gracefully without blocking login.
- Returns authoritative UTC server timestamp (`serverTimestampUtc`, unix time), server timezone/offset, and version.
- Login UI (`index.php` + `assets/enterprise.js`) displays public IP/server time and a non-blocking live bottom-right local clock with browser timezone abbreviation/offset, updating on timezone change; audit timestamps stay server-authoritative.

## Security posture (summary)

- RBAC enforced server-side at routes, services, queries, exports, dashboards and webhooks; branch/tenant isolation; hard-denied Member/Staff boundaries.
- CSRF/form protection retained for login and mutations; session cookies HttpOnly/SameSite/Secure on HTTPS; rate limiting and lockout retained.
- Geo anti-spoofing/replay/stale/accuracy validation and scoped expiring overrides (deliverable 10).
- Financial concurrency via transactions and MySQL `FOR UPDATE`; immutable issued invoice lines; audited admin overrides; approved trainer rates authoritative.
- File uploads/attachments validated; PDF text escaped; CSV exports sanitised against formula injection.
- Secrets/passwords/tokens redacted from audit and backup manifests; no secrets added to source.

## Verification

- `tests/test_enterprise.php`: audit redaction/injection/status, geo validation logs, service audits.
- `tests/test_enterprise_vapt.php`: audit status inference, role/IP capture, ISO server timestamp, request ID, newline stripping, secret redaction while non-secret retained, export ledger table.
- All prior security/hardening suites remain green (`test_security_policy.php` 16/0, `test_hardening_regressions.php` 128/0).

## Residual

- Audit rows are protected by application permissions and retention controls, not cryptographic WORM storage; for stronger tamper evidence, ship audit exports to append-only off-site storage or database audit plugins in production.
- Retention pruning is root/configure-gated and intentionally not automatic by default.
