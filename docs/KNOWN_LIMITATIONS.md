# Known Limitations and External Dependencies

## 1. Environment and test coverage

1. **No live production database copy available.** Automated/HTTP tests ran on isolated throwaway SQLite databases. A sanitized staging copy and MySQL/MariaDB upgrade rehearsal are required before production sign-off.
2. **MySQL/MariaDB runtime verification pending.** Driver-specific DDL, `SHOW INDEX`, transactions/`FOR UPDATE` are implemented, but automated execution used SQLite only. Verify on target MySQL/MariaDB version in staging, including index creation and row-lock behavior.
3. **No production DNS/TLS/hostnames configured by this work.** Host policy must include production hostnames and HTTPS before go-live (required for browser geolocation).
4. **External provider credentials not supplied.** SMTP, payment gateway, WhatsApp bridge, SMS/push and OIDC credentials are not configured. Without SMTP, invoice email returns a clear configuration error; WhatsApp CRM activity is rejected unless an approved integration is configured.
5. **Browser geolocation UAT pending on physical devices.** Automated tests cover validation logic and login DOM; real desktop/iOS/Android permission prompts and location behavior should be verified on target devices over HTTPS. Browser GPS can be spoofed on compromised devices; server validation/override controls mitigate but cannot guarantee client integrity.
6. **PDF font capabilities.** Pure-PHP PDF generator uses built-in Helvetica/WinAnsi fonts (no external service/Node dependency). PDF syntax escaping is implemented, but complex non-Latin scripts (e.g., Devanagari/Indic) may not render correctly; an embedded Unicode font upgrade would be needed if required.
7. **Audit tamper evidence is application-level.** RBAC/retention/export ledger protect rows; cryptographic WORM/off-site append-only log shipping requires infrastructure setup.
8. **Full visual/responsive UAT pending.** Headless Chrome verified login system info, admin login, sidebar navigation and role dashboard with 0 errors; complete visual click-through across every role/section and physical mobile/tablet devices remains recommended.
9. **No production-scale load/performance benchmark.** Key lookups have indexes, but production-size tenant query performance should be monitored/benchmarked on staging.

## 2. Policy/business configuration dependencies

10. **Legal and privacy review.** Geolocation notice/consent wording, privacy policy, retention terms and trainer settlement statement wording (`Trainer Settlement Statement`, explicitly not a tax invoice) require qualified Indian legal/accounting review before compliance claims. Existing legal policy drafts remain pending review.
11. **Tenant configuration required for useful operation:**
    - Employees/salespersons and geo locations/assignments/consents (only designated salespersons restricted; non-sales unaffected).
    - CRM teams, stages/sources/campaigns/custom fields/saved views/automation rules.
    - PT workflow thresholds and approved trainer rates before settlements.
    - Payroll profiles/structures/attendance linkage before payroll.
    - Invoice legal-entity/series/GST/branding details for compliant invoices.
    - Custom roles/permissions/branch scope within base-role ceilings.
12. **Live dashboards depend on real data/module configuration.** No demo figures are fabricated by dashboards/payslips; empty tenants show zero/empty states.
13. **Scheduled processing needs host cron/scheduler.** Hosting-compatible endpoints exist for PT deadlines (`/api/enterprise/pt/workflow/process-deadlines`), CRM auto-returns (`/api/enterprise/crm/returns/process`) and audit retention; configure cron/scheduler on target host. No mandatory Docker/Redis/continuous Node.
14. **Email deliverability is operational.** SMTP/SPF/DKIM and bounce monitoring are host/provider responsibilities.
15. **Database foreign keys not retrofitted.** Existing schema uses application-level tenant/branch integrity plus indexes/unique constraints/transactions; retrofitting DB-level FKs onto legacy tables would be non-additive on SQLite and risky for legacy data. Any future FK migration should be staged with orphan cleanup and full staging verification.

## 3. Earlier platform residuals

Previously documented residual items remain applicable and are recorded in `audit/vapt-report.md`, `audit/payment-audit.md`, `audit/schema-review.md` and `audit/delivery-2.1.0.md`, including payment-gateway live verification/refund automation, push/email infrastructure, legacy inline handler interpolation considerations and production deployment hardening.

## 4. Pre-production checklist

- Verified backup (database + config/secrets + uploads) with restore test.
- Staging upgrade rehearsal preserving existing users/passwords/sessions/data/invoices/payroll/audit.
- Production host/TLS/DNS and cron configured.
- External providers configured and tested.
- Legal/privacy review completed.
- Branch/role/geo configuration verified with representative users.
- Final release ZIP rebuilt excluding secrets/runtime artifacts and pushed only to exact OxyFit mirrors.
