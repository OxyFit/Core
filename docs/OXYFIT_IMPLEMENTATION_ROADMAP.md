# OxyFit SaaS Implementation Roadmap

Phased plan for the SaaS transformation. Status is updated at the end of each phase in `SAAS_IMPLEMENTATION_PROGRESS.md`. The earlier enterprise programme roadmap remains in `IMPLEMENTATION_ROADMAP.md`.

| Phase | Scope | Exit criteria | Status |
|---|---|---|---|
| 0 | Discovery and baseline: inventory, baseline tests, audit, feature matrix, defects, architecture, roadmap. | Baseline recorded; audit documents written. | Done |
| 1 | Category and feature engine: 8 canonical categories, feature registry with status lifecycle, seven-layer resolution, route gate, plan entitlements and branch limit, controlled category switching, feature switches, browser integration, category catalogue. | `test_category_engine` passes on SQLite, MySQL 8 and MariaDB; full regression green. | Done (see open item D8 in `OXYFIT_KNOWN_DEFECTS.md`) |
| 2 | Booking foundation shared by all categories: bookable sessions with capacity, waitlist and promotion, class packs and credits, batches (reusing `training_batches`), resource booking (nets, courts, lanes). | Server refuses over-capacity bookings; concurrency test for the last seat; category catalogue items move from planned to implemented. | Done (see `SAAS_IMPLEMENTATION_PROGRESS.md`; API-only, no booking screen yet) |
| 3 | SaaS subscriptions: subscription records, trials, renewals, grace periods, user and member limit enforcement, plan change history, ROOT tenant lifecycle (suspend, reactivate). | Limits enforced on creation; lifecycle audited; no fake payment success. | Planned |
| 4 | Category depth, wave 1: gym (exercise library, workout logging, body measurements, family and corporate memberships), personal training (self-booking, client progress), swimming (levels, ratios, safety checks). | Each item registered in the feature registry with tests; catalogue regenerated. | Planned |
| 5 | Category depth, wave 2: cricket, football and basketball (squads, fixtures, statistics, assessments), yoga and dance (styles, levels, workshops, recitals), martial arts (syllabus, tournaments). | As phase 4. | Planned |
| 6 | Guardian portal and member portal extensions for minors. | Guardian sees only linked children; isolation tests. | Planned |
| 7 | Reporting per category, API catalogue, RBAC matrix update for new features. | `API_CATALOGUE.md` and `RBAC_PERMISSION_MATRIX.md` regenerated or updated. | Planned |
| 8 | Security and performance review of the new surface: tenant isolation tests for every new table, load tests for booking. | `SECURITY_REVIEW.md`, `PERFORMANCE_REVIEW.md`. | Planned |
| 9 | Release readiness: deployment and recovery, upgrade rehearsal, release report. | `DEPLOYMENT_AND_RECOVERY.md`, `RELEASE_READINESS_REPORT.md`. | Planned |

## Ordering rationale

Booking comes first because it is the largest shared gap: it is the core workflow for yoga, dance, group gym classes, nets, courts and lanes. Subscriptions follow so new features ship with correct entitlements. Category depth then builds on both.

## Rules for every phase

- Register each new feature in the registry with its categories, plan, permission, API, tables and tests. The catalogue and matrix docs are regenerated with `php scripts/generate_category_catalogue.php`.
- Gate each new route in `platform_features.php`.
- Add tenant isolation and direct-API rejection tests for each new feature.
- Run the full suite on SQLite, MySQL 8 and MariaDB before committing.
