# OxyFit internal audit reports

This directory is blocked from HTTP by `.htaccess`, the root `.htaccess` rewrite rules and `router.php`.
It contains internal engineering/security reports only; do not copy these files to the public website or docs repositories.

- `vapt-report.md` — static and dynamic VAPT review, fixes and residual risks.
- `payment-audit.md` — payment gateway configuration, checkout, webhook, idempotency and operational readiness audit.
- `schema-review.md` — database/schema/migration/index/backup review.
- `delivery-2.0.0.md` — release delivery checklist, test evidence, external configuration and rollback procedure.
