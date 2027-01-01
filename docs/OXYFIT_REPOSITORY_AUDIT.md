# OxyFit Repository Audit (SaaS transformation, Phase 0)

Audit date: 2026-12-31. Scope: the Core repository in this workspace (`Oxyfit_SaaS`, mirrored to `OxyFit/Core`), with the WWW, Docs, Legal and Branding mirrors checked only for synchronisation.

This audit is the starting point for turning OxyFit into a category-driven, multi-tenant SaaS. It records what exists, what works, and what is missing, so later phases reuse existing code instead of rebuilding it. Detailed architecture lives in `EXISTING_ARCHITECTURE.md`; this document adds the SaaS-specific findings.

## 1. Inventory

| Area | Finding |
|---|---|
| Language and runtime | Native PHP 8.0+ (tested locally on PHP 8.6), PDO, no framework. |
| Databases | SQLite (default), MySQL 8 and MariaDB 10.6. Schema is additive and dual-driver. |
| Entry points | `index.php` (app shell), `api/index.php` and `api/router.php` (JSON API), public pages under `public/`. |
| API routes | 22 route files in `api/routes/`, about 435 path matchers. |
| Services | 37 service files in `includes/services/` (35 before this work). |
| Schema | About 150 tables across `includes/migrations.php` and `includes/enterprise_schema.php`. |
| Frontend | `app.js` plus `assets/*.js` (about 27,600 lines), Tailwind build under `tools/frontend/`. |
| Tests | 21 suites under `tests/`, run by `tests/run_all.sh` on all three databases; browser smoke tests. |

## 2. Baseline verification

The baseline was recorded before any SaaS change (logs in `/tmp/oxy_p0/sqlite`, not committed):

- PHP lint: clean across 131 PHP files.
- Test suites on SQLite: all passed except two `test_core_platform` assertions that failed only on 1 January. Both were product defects, not test defects, and are fixed (see `OXYFIT_KNOWN_DEFECTS.md`, items D1 and D2).
- Browser smoke: 44 of 44.

## 3. Existing multi-tenancy

Multi-tenancy already exists and is sound. Reuse it:

- Every tenant-owned table carries `institutionId`; most also carry `branchId`.
- `requireAuth()` derives `institutionId` and `activeBranchId` from the session. Non-root users cannot switch tenants with `X-Institution-Id`, and `X-Branch-Id` is validated against the user's assigned branches.
- `buildScopeWhere()` and the enterprise equivalents scope queries by tenant and branch.
- Only ROOT can create or edit organisations (`/institutions` uses `requireRoot`).

## 4. Existing category concept

A business-category concept existed before this work (`includes/business_categories.php`):

- Eight categories with terminology (member, staff, branch, level labels) and default module lists.
- `oxyfitCategorySupportsModule()` restricted admissions and exams to martial arts.
- Module gates (`oxyfitRequireModuleEnabled`, 403 `module_disabled`) enforced those two modules on the server.

What was missing: a central feature registry, a defined precedence between platform, category, plan, tenant, branch and role, server enforcement beyond admissions and exams, a switch preview and confirmation, and a switch history. Three stored category IDs also differed from the IDs in the SaaS specification (`cricket_academy`, `sports_academy`, `swimming_training`).

## 5. Existing plan and subscription concept

- `institutions.plan` exists (default `enterprise`; the UI offers starter, pro and enterprise), with `maxBranches` (default 50) and `maxStudents` (default 10,000).
- Before this work, none of these were enforced. Any plan had every feature, and branch limits were not checked.
- There is no SaaS billing (invoicing tenants for their subscription). Member billing, GST invoices, refunds and payment gateways do exist.

## 6. Category depth found

| Category | Depth before this work |
|---|---|
| Martial arts | Full: belt ranks, belt exams, admissions, mat hours. |
| Gym and fitness | Equipment register, BMI, membership freeze are full. Fitness assessments, workout plans and class capacity are partial. No booking or waitlist, family or corporate memberships, exercise library or progress photos. |
| Personal training | Full: sessions, packages, settlements, trainer rates, diet and workout plans, trainer availability. |
| Yoga, dance, cricket, football and basketball, swimming | Terminology and level labels only. No category-specific workflows. |
| Batches | `training_batches` table exists but no code uses it. |

## 7. Reuse decisions

- Extend `business_categories.php` rather than create a second category system.
- Build the feature registry on top of the existing module gates; the gates keep working.
- Reuse `institutions.plan`, `maxBranches` and `maxStudents` for entitlements rather than add a subscriptions table now.
- Reuse `logAudit()` for every category, feature and plan change.
- Keep the existing frontend navigation; add feature checks to it instead of rebuilding it.

## 8. Related documents

- `OXYFIT_ARCHITECTURE_BASELINE.md` — the architecture this transformation builds on.
- `OXYFIT_EXISTING_FEATURE_MATRIX.md` — feature-by-feature status before the transformation.
- `OXYFIT_KNOWN_DEFECTS.md` — defects found during the audit and their status.
- `OXYFIT_IMPLEMENTATION_ROADMAP.md` — phases 0 to 9.
