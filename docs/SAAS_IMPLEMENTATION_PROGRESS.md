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

## Phase 2 — Shared booking foundation (done)

Delivered:

- Additive schema in `includes/enterprise_schema.php` (SQLite, MySQL and MariaDB): `bookable_sessions`, `session_bookings` with a unique active booking per session and member, ordered `booking_waitlist`, `class_packs`, `member_class_packs` and `class_pack_ledger`, `booking_resources` and `resource_bookings`, plus additive columns on `training_batches` and `batch_members`. Existing rows are untouched.
- Booking service `includes/services/booking.php` and routes under `/booking` (`api/routes/booking.php`):
  - Sessions: list, create, read, update, soft cancel, with capacity guarded inside the write and no deletion.
  - Bookings: staff booking, member self-booking for the linked member only, cancellation, pack credit consumption and refund.
  - Waitlist: join only when full, ordered positions, duplicate refusal, cancellation, automatic promotion of the next waiting member on cancellation with a notification (`booking_waitlist_promoted`).
  - Class packs: create, sell, expiry, credit consumption with ledger, cancellation credit return, partial or full refund with proportionate amount and ledger entry.
  - Resources: court, turf, lane, net and room inventory with hourly quote, overlap refusal (`409 resource_conflict`) under a row lock, cancellation and soft retirement.
  - Coaching batches: create, read, update, soft deactivate and member assignment over `training_batches` / `batch_members` with capacity enforcement, soft member removal with reason, and restore reactivating the same member row.
  - Every workflow writes an audit entry. Requests are scoped to the caller's organisation and permitted branches.
- Five new registry features, all gated in `api/routes/platform_features.php` before the handler runs:
  - `booking.sessions` — all categories, Starter.
  - `booking.waitlist` — all categories, Starter, depends on `booking.sessions`.
  - `booking.packs` — all categories, Pro, depends on `booking.sessions`.
  - `booking.resources` — all categories, Pro.
  - `batches.management` — cricket, football/basketball and swimming, Starter, gate module `batches` (so other categories, including martial arts and personal training, refuse direct API calls at the category layer).
- Category catalogue: booking, pack, resource and batch entries now link to their registry features. The stale "schema only" batch notes are replaced with the implemented foundation. `CATEGORY_FEATURE_CATALOGUE.md` and `CATEGORY_FEATURE_IMPLEMENTATION_MATRIX.md` were regenerated and the freshness check passes. The registry now holds 47 live features.
- Concurrency hardening proved on MySQL 8 and MariaDB as well as SQLite: over-capacity booking, duplicate booking, pack credit consumption, resource overlap, waitlist promotion and batch capacity all refuse excess parallel requests without 500 errors or over-allocation. Three engine-specific snapshot races found during this work (D9–D11 in `OXYFIT_KNOWN_DEFECTS.md`) were fixed in the service layer.

Behaviour notes:

- The booking foundation is API-only in this phase. No booking management screen was added, so no visible action depends on an unbuilt screen.
- Members can read and book only their own linked member profile (`users.linkedStudentId`); attempts on another member return `403 member_ownership`.
- `batches.management` is category-restricted even though the `training_batches` table predates this phase; only cricket, football/basketball and swimming tenants can call `/booking/batches`.

Evidence: `tests/test_booking.php` (53 assertions), `tests/test_concurrency.php` (14 assertions, including 6 new parallel booking scenarios), `tests/test_category_engine.php` (58 assertions). Full suite: SQLite 2,115 passed; MySQL 8 1,785 passed; MariaDB 1,785 passed; 0 failed. Details in `TEST_RESULTS.md` §0.

Open: D8 in `OXYFIT_KNOWN_DEFECTS.md` did not reproduce in the Phase 2 matrix runs and remains open.

## Phase 3 onward

Not started. Next: SaaS subscriptions (Phase 3): subscription records, trials, renewals, grace periods, user and member limit enforcement, plan change history and ROOT tenant lifecycle.
