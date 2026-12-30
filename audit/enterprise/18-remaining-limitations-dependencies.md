# Deliverable 18 — Remaining Limitations & Dependencies

## Environment / testing limitations

1. **No live production database copy** — all automated and HTTP tests ran on isolated throwaway SQLite databases. A sanitized staging copy and MySQL/MariaDB rehearsal are still required before production upgrade.
2. **MySQL/MariaDB runtime** — code is written for both drivers (driver-specific DDL, no unsupported SQL functions, `FOR UPDATE` only on MySQL, index creation via `SHOW INDEX` on MySQL). Automated suites executed on SQLite only; verify on target MySQL/MariaDB version in staging, especially `ALTER TABLE`/index creation timing and row locks.
3. **No production DNS/TLS/host mapping changes** — host policy/domain config must include the production hostnames before go-live.
4. **External credentials not supplied** — SMTP, payment gateway, WhatsApp bridge, SMS/push providers and OIDC/SSO credentials are not configured. Invoice/payslip email returns a clear “SMTP not configured” error until configured; WhatsApp activity is rejected unless approved integration is configured.
5. **Browser geolocation** — requires HTTPS in production and explicit browser permission. Automated runs exercised validation logic and login DOM; real iOS/Android/desktop browser permission UAT is recommended. Browsers/device GPS can be spoofed by advanced users; controls mitigate but cannot guarantee against compromised client devices.
6. **PDF limits** — the pure-PHP PDF generator uses built-in Helvetica/WinAnsi fonts (no external service/Node dependency). It escapes PDF control/syntax characters safely, but complex non-Latin scripts (e.g. Devanagari/Indic) may not render correctly in embedded PDFs. Production documents with non-Latin names should use an appropriate Unicode font/rendering upgrade if required.
7. **Audit tamper evidence** — application-level RBAC/retention and export ledger exist; cryptographic WORM/off-site append-only log shipping requires infrastructure configuration.
8. **Browser visual UAT** — headless Chrome verified login system info, admin login, sidebar link and dashboard render with 0 errors; full visual/responsive click-through across every role/section and physical mobile devices remains recommended before sign-off.

## Product / policy dependencies

9. **Legal & privacy review** — geolocation notice/consent wording, privacy policy, retention terms and trainer settlement statement wording (`Trainer Settlement Statement`, explicitly not a tax invoice) require qualified Indian legal/accounting review before production claims. Existing legal policy drafts remain pending review.
10. **Business configuration** — tenants must configure:
   - Employees/salespersons and geo locations/assignments/consents (only designated salespersons are restricted; non-sales never locked out)
   - CRM teams, stages/sources/campaigns/custom fields/saved views/automation rules as needed
   - PT workflow thresholds and trainer compensation rates (`pt_trainer_rates`) before generating settlements
   - Payroll profiles/structures/attendance linkage before running payroll
   - Invoice legal-entity/series/branding and GST details for compliant customer invoices
   - Custom roles/permissions and branch scope as required, respecting base-role ceilings
11. **Data completeness** — dashboards/reports show live DB values; KPI usefulness depends on real tenant data and module configuration. No demo/sample figures are fabricated by dashboards or payslips.
12. **Automation/queues** — hosting-compatible design (no mandatory Docker/Redis/continuous Node). Scheduled deadline processing (`/api/enterprise/pt/workflow/process-deadlines`), CRM auto-return processing and audit retention/pruning must be triggered by the host cron/scheduler (or manually by authorised users); configure cron on the target host.
13. **Email delivery** — customer invoice PDF email depends on configured SMTP and deliverability (SPF/DKIM); delivery monitoring/bounce handling is operational.
14. **Previously noted residuals** — payment gateway live verification and refund automation, push/email infrastructure, DB-level foreign keys (application-level integrity + indexes used), inline handler interpolation in legacy UI, and deployment hardening remain as documented in `audit/vapt-report.md`, `audit/payment-audit.md`, and `audit/delivery-2.1.0.md`.

## Deployment checklist dependencies

- Verified pre-deployment backup (database + config/secrets + uploads) with restore test.
- Stage upgrade rehearsal on copy; verify existing accounts/passwords/sessions/invoices/payroll/audit preserved.
- Rebuild combined archive `/Users/sumit.kumawat/Downloads/Oxyfit_SaaS.zip` and four project archives; exclude runtime secrets/db artifacts/uploads content/node_modules/.git/.agents/.DS_Store/zip files.
- Do not push to legacy `sumit-kumawat/oxyfit`; push only to exact OxyFit mirrors (`Core`, `WWW`, `Docs`, `Legal`, `Branding`).
- Keep OxyFit version `2.1.0` and release metadata `2026.12.27` unless separately bumped; preserve CONZEX copyright/CIN and source-only Brandkit assets.
- Production sign-off after: backup verified, migration applied, login roles verified, CRUD smoke, PDF downloads, audit logs visible/restricted, cron workers configured and external providers tested.
