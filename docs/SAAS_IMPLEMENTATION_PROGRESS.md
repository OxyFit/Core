# SaaS Implementation Progress

Updated at the end of each phase. Plan: `OXYFIT_IMPLEMENTATION_ROADMAP.md`.

## Phase 0 — Discovery and baseline (done)

- Baseline: PHP lint clean (131 files); all suites green on SQLite except two date-dependent defects, now fixed (D1, D2 in `OXYFIT_KNOWN_DEFECTS.md`); browser smoke 44 of 44.
- Documents: `OXYFIT_REPOSITORY_AUDIT.md`, `OXYFIT_ARCHITECTURE_BASELINE.md`, `OXYFIT_EXISTING_FEATURE_MATRIX.md`, `OXYFIT_KNOWN_DEFECTS.md`, `OXYFIT_IMPLEMENTATION_ROADMAP.md`.

## Phase 1 — Category and feature engine (done)

Delivered:

- The 8 canonical category IDs, with legacy IDs renamed in stored data (history recorded) and still accepted as aliases.
- Feature registry: 42 live features, each with categories, plan, permission, dependencies, status, API routes, tables and tests. 38 apply to every category; 4 are martial arts only.
- Seven-layer server-side resolution (platform, category, subscription, tenant, branch, dependency, role) with a trace of each layer.
- Route gate in front of every existing route file: unavailable features return `403 feature_unavailable` on direct API calls.
- Plan entitlements (Starter, Pro, Enterprise), with per-category overrides for a category's core workflow, and the branch limit enforced.
- Controlled category switching: preview, confirmation when features would be lost, history, audit, no data deleted.
- Platform, organisation and branch feature switches, all audited.
- Browser: sidebar tabs and enterprise sections follow server availability; the category settings page shows the switch preview and asks for confirmation.
- Category catalogue: 50 to 53 entries per category with honest status; live status only through registry features. Docs are generated and checked by a test.

Category coverage after Phase 1 (from `CATEGORY_FEATURE_CATALOGUE.md`): every category has 35 to 39 working features and 3 externally blocked ones (email, WhatsApp and online payments need provider credentials). The remaining 9 to 15 catalogue entries per category are planned. **No category has 50 working features yet.**

Behaviour changes to be aware of:

- Tenants explicitly set to Starter or Pro lose features above their plan. Tenants on the default Enterprise plan are unaffected.
- `POST /api/admin/business-category` returns 422 for an unknown category, and 409 when the switch would lose features and `confirm` is not set.

Evidence: `tests/test_category_engine.php` (58 assertions) and the full regression on SQLite, MySQL 8 and MariaDB; results in `TEST_RESULTS.md`.

Open: D8 in `OXYFIT_KNOWN_DEFECTS.md` (one intermittent `run_tests` assertion seen once under parallel load).

## Phase 2 onward

Not started. Next: the shared booking foundation (Phase 2).
