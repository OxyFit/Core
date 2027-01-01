# OxyFit Architecture Baseline (SaaS transformation)

This document fixes the architecture the SaaS transformation builds on, and records the decisions taken so far. The pre-existing architecture is described in `EXISTING_ARCHITECTURE.md`; it is not repeated here.

## 1. Principles

- One application. The SaaS capabilities are added to the existing OxyFit codebase; no parallel application, framework migration or new infrastructure dependency.
- Server-side truth. Feature availability, plan limits and category rules are decided on the server. The browser only reflects the server's answer; hiding a menu item is never the control.
- Additive schema. New tables and columns only; existing data is never deleted or rewritten destructively. Renames of stored identifiers are recorded in history.
- Tenant from the session. The tenant is always taken from the authenticated session, never from browser input. Branch headers are accepted only after authorisation.

## 2. Request flow

```
api/router.php
  └─ platform_features.php   (new, runs first)
       ├─ route gate: if the path maps to a feature and a user is signed in,
       │   oxyfitRequireFeature() refuses it with 403 feature_unavailable
       └─ /platform/*, /admin/features, /admin/business-category/{preview,history}
  └─ core.php, students_attendance.php, … (existing route files, unchanged order)
```

The gate runs before the existing route handlers, so every existing endpoint mapped to a feature is protected without changing that endpoint. Routes that are not mapped are unaffected.

## 3. Components

| Component | File | Responsibility |
|---|---|---|
| Category registry | `includes/business_categories.php` | The 8 category IDs, aliases for legacy IDs, terminology, default modules. |
| Feature registry | `includes/services/feature_registry.php` | Every runtime feature with categories, plan, permission, dependencies, status, API, tables and tests. |
| Resolution engine | `includes/services/feature_registry.php` | Builds the context for a tenant and branch, evaluates the seven layers, enforces features and plan limits, previews category switches. |
| Category catalogue | `includes/services/category_catalogue.php` | Roadmap of category-specific features with honest status. Cannot claim a live status without a registry feature. |
| Feature API and gate | `api/routes/platform_features.php` | Route-to-feature gate, feature map, registry, switches, switch preview and history. |
| Schema | `includes/enterprise_schema.php` | `tenant_category_history`, `institutions.disabledFeaturesJson`, `branches.disabledFeaturesJson`, legacy category ID migration. |

## 4. Configuration hierarchy

Availability is resolved in this fixed order; the first layer that refuses wins:

1. Platform — ROOT can switch a feature off for every tenant (config `platformDisabledFeatures`).
2. Category — the feature must apply to the tenant's business category.
3. Subscription — the tenant's plan must include the feature, and the tenant must be active.
4. Tenant — the organisation can switch off features it does not use.
5. Branch — a branch can switch off features for that branch only.
6. Dependency — every feature it depends on must itself be available.
7. Role — the user must hold the feature's permission. ROOT passes this layer only; ROOT does not bypass layers 1 to 6.

Details and examples: `DYNAMIC_BEHAVIOUR_ENGINE.md`.

## 5. Decisions

| # | Decision | Reason |
|---|---|---|
| A1 | Keep `institutions.plan` as the entitlement source instead of adding a subscriptions table now. | The column and UI already exist. A subscriptions table is needed only when SaaS billing is built (Phase 3). |
| A2 | Unknown or empty plan values resolve to `enterprise`. | Existing tenants have no explicit plan choice; restricting them silently would break working installations. |
| A3 | ROOT passes only the role layer. | ROOT must see the same availability a tenant sees, so support and testing reflect reality. |
| A4 | Category switches never delete data; records of lost features are hidden and return when the category is switched back. | Rule: never silently discard historical data. |
| A5 | Legacy category IDs are renamed in place by an idempotent migration, with a history row per tenant, and old IDs remain accepted as aliases. | Stored data must match the specification IDs without breaking API clients that still send the old IDs. |
| A6 | The route gate ignores the role layer; existing handlers keep their own permission checks. | Existing permission messages and audit entries stay unchanged; the gate adds plan, category and switch enforcement only. |
| A7 | The category catalogue is a PHP data file and its docs are generated, with a test that the docs are current. | Status claims cannot drift from the code. |
