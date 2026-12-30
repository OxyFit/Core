# OxyFit internal audit reports

This directory is blocked from HTTP by `.htaccess`, the root `.htaccess` rewrite rules and `router.php`.
It contains internal engineering/security reports only; do not copy these files to the public website or docs repositories.

- `vapt-report.md` — static and dynamic VAPT review, fixes and residual risks.
- `payment-audit.md` — payment gateway configuration, checkout, webhook, idempotency and operational readiness audit.
- `schema-review.md` — database/schema/migration/index/backup review.
- `delivery-2.0.0.md` — previous v2.0.0 release delivery checklist, test evidence, external configuration and rollback procedure.
- `delivery-2.1.0.md` — v2.1.0 / ecosystem 2026.12.27 delivery report: pricing restore, calculator, restored Public mega navigation and marketing pages (Company dropdown About/FAQ/Contact/Bug Tracker and Contact Us CTA), Public/Docs/Legal unified design and all-four software version alignment at 2.1.0 with displayed Legal policy set aligned at 2.1.0 and drafts preserved, compatibility matrix, root archives, tests, deployment and blockers.
- `enterprise/` — 2026-12-30 Enterprise Enhancement deliverables (18 reports): UI repair, CRM/handover/automation, PT confirmation & finance, payroll/payslips, customer invoices, RBAC/custom roles, geolocation, role dashboards, audit/security, migrations, backup/rollback, test evidence, VAPT remediation and limitations.
