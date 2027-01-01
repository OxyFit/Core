# SaaS Subscriptions and Entitlements

## 1. Plans

Plans are defined in `oxyfitSaasPlans()` (`includes/services/feature_registry.php`). Each tenant's plan is stored in `institutions.plan`.

| Plan | Rank | Branches | Users | Members |
|---|---|---|---|---|
| Starter | 1 | 1 | 10 | 500 |
| Pro | 2 | 5 | 50 | 5,000 |
| Enterprise | 3 | no plan limit | no plan limit | no plan limit |

The effective limit is the lower of the plan limit and the organisation's own `maxBranches` and `maxStudents` columns (`oxyfitPlanLimits`).

An empty or unrecognised stored plan resolves to Enterprise. Existing tenants were created with the default `enterprise` and keep every feature. Tenants explicitly set to Starter or Pro now lose features above their plan; this is a deliberate behaviour change.

## 2. Entitlements

Each registry feature names the lowest plan that includes it. Counts at the end of Phase 1: 21 Starter, 18 Pro, 3 Enterprise. The full list is in `CATEGORY_FEATURE_IMPLEMENTATION_MATRIX.md`.

Examples: member management, attendance, fees and CRM leads are Starter. GST invoices, refunds, inventory, equipment, the export centre, CRM automation, WhatsApp and PT programmes are Pro. Payroll, custom roles and geo sign-in restrictions are Enterprise.

A feature can sit on a lower plan for the category whose core workflow it is (`entitlementByCategory`, resolved by `oxyfitFeatureEntitlement`). PT sessions and PT packages are Pro for most categories but Starter for `personal_training`, so a personal training studio on Starter keeps its core workflow. Trainer settlements and programmes stay Pro.

## 3. Enforcement

| Control | Status |
|---|---|
| Feature entitlement on gated API routes | Enforced: `403 feature_unavailable`, layer `subscription`. |
| Suspended, closed or inactive organisations | Enforced at the subscription layer for every gated feature. |
| Branch limit | Enforced on branch creation: `403 plan_limit_reached`. |
| User and member limits | Defined and reported by `GET /api/platform/features`; **not yet enforced** on creation. Planned for Phase 3. |
| Plan assignment | Only ROOT can save an organisation. Unknown plans are rejected with 422. |

## 4. Not yet built

- SaaS billing: there is no subscription invoicing, renewal, trial, grace period or payment collection for tenants. Member billing is separate and does exist.
- Plan change history beyond the audit log entry for the organisation save.
- Self-service upgrade. Plan changes are made by ROOT.

These are scheduled in `OXYFIT_IMPLEMENTATION_ROADMAP.md` (Phase 3).
