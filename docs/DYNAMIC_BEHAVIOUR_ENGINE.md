# Dynamic Behaviour Engine

How OxyFit decides, on the server, which features a tenant, branch and user can use, and how a business category is switched safely.

Code: `includes/services/feature_registry.php` (registry and resolution), `api/routes/platform_features.php` (route gate and API), `includes/business_categories.php` (categories and terminology). Tests: `tests/test_category_engine.php`.

## 1. Business categories

| ID | Name |
|---|---|
| `gym_fitness` | Gym & Fitness Centre |
| `yoga_meditation` | Yoga & Meditation Centre |
| `zumba_dance` | Zumba & Dance Academy |
| `martial_arts` | Karate & Martial Arts Academy |
| `cricket_sports` | Cricket Academy & Sports Club |
| `football_basketball` | Football, Basketball & Sports Academy |
| `personal_training` | Personal Training & Fitness Studio |
| `swimming` | Swimming & Training Centre |

`normalizeBusinessCategoryId()` accepts legacy IDs and short aliases (for example `cricket_academy`, `swim`, `karate`) and returns the canonical ID. `oxyfitIsKnownBusinessCategory()` is used wherever input must be validated; unknown categories are rejected with 422 rather than silently mapped.

Stored legacy IDs were renamed by `oxyfitCanonicaliseCategoryIds()` during migration. Each rename writes a `tenant_category_history` row with reason `identifier_rename` and actor `system`. The migration is idempotent.

## 2. Feature registry

Each feature in `oxyfitFeatureRegistry()` declares:

| Field | Meaning |
|---|---|
| `id`, `name`, `description`, `module` | Identity. |
| `categories` | `'*'` for every category, or a list of category IDs. |
| `entitlement` | Lowest plan that includes it: `starter`, `pro` or `enterprise`. |
| `permission` | `[module, action]` the user must hold (role layer). |
| `dependencies` | Other features that must be available first. |
| `gateModule` | Existing tenant module switch that also controls it (for example `exams`). |
| `status` | Lifecycle status (below). |
| `api`, `tables`, `records`, `view`, `tests` | Where it is implemented and tested. `test_category_engine` checks that every listed route, table and test exists. |

### Status lifecycle

`planned` → `specified` → `in_development` → `implemented` → `functionally_verified` → `security_verified` → `production_verified`, plus `externally_blocked`.

Only the live statuses (`implemented` and later, and `externally_blocked`) can resolve as available. An `externally_blocked` feature is available to configure, but its own handler reports missing provider credentials; it never reports a fake success. `production_verified` is not used by any feature, because no production-equivalent evidence exists yet.

## 3. Resolution order

`oxyfitFeatureEvaluate($ctx, $featureId, $user)` checks seven layers in order and stops at the first refusal:

| Layer | Refuses when |
|---|---|
| platform | The feature is unknown, not live, or switched off by ROOT for all tenants (`platformDisabledFeatures`). |
| category | The feature does not apply to the tenant's business category. |
| subscription | The organisation is missing, suspended, closed or inactive, or its plan ranks below the feature's entitlement. |
| tenant | The organisation switched the feature off, or the feature's `gateModule` is not enabled. |
| branch | The active branch switched the feature off. |
| dependency | A dependency is unavailable (evaluated recursively; cycles are refused). |
| role | The user lacks the feature's permission. Checked only when a user is supplied. |

The result is `{featureId, enabled, layer, reason, trace}`, where `trace` shows pass, fail or not checked for each layer. ROOT passes only the role layer, so ROOT sees exactly what the tenant sees for the other six.

The context (`oxyfitFeatureContext`) is built from the database for the tenant in the session and the authorised active branch. Nothing in it comes from browser input.

## 4. Enforcement

- **Route gate.** `platform_features.php` runs before every other route file. It maps route prefixes (longest match) to features, for example `/inventory` to `inventory.stock`, `/enterprise/payroll` to `payroll.payslips`, `/belt-exams` to `martial.belt_exams`. When a signed-in user calls a mapped route, `oxyfitRequireFeature()` refuses unavailable features with `403 {code: "feature_unavailable", feature, layer}`. The gate skips the role layer; existing handlers keep their own permission checks and messages.
- **Direct checks.** Handlers can call `oxyfitRequireFeature($db, $user, $featureId)` including the role layer; role refusals are written to the audit log.
- **Existing module gates** (`oxyfitRequireModuleEnabled`) continue to work and feed the tenant layer through `gateModule`.
- **Browser.** `/api/db` returns `config.features` (organisation-level availability) and `config.saasPlan`. The sidebar hides tabs whose feature is unavailable, and `/api/enterprise/access` marks enterprise sections for unavailable features as hidden. This is presentation only; the server refuses the calls regardless.

## 5. Category switching

1. `GET /api/admin/business-category/preview?category=ID` returns the features gained and lost, counts of records that will be hidden, terminology changes, whether confirmation is required, and the data policy.
2. `POST /api/admin/business-category` with a category that loses features returns `409 category_switch_confirmation_required` and the preview, unless the body includes `"confirm": true`.
3. On success the switch is applied, a `tenant_category_history` row is written, and the audit log records "Business category changed from X to Y." with the features lost and gained.
4. No data is deleted. Records of lost features (for example belt exams) are kept and become available again if the category is switched back.

The settings page shows the preview in a confirmation dialog before saving.

## 6. Feature switches

| Endpoint | Who | Effect |
|---|---|---|
| `PUT /api/platform/features/disabled` | ROOT | Switch features off for every tenant. |
| `PUT /api/admin/features` | ROOT, tenant admin, or `settings:configure` | Switch features off for the signed-in organisation. Only ROOT may name another organisation. |
| `PUT /api/admin/branches/{id}/features` | Same | Switch features off for one branch of the signed-in organisation; other organisations' branches return 404. |
| `GET /api/platform/features` | Any signed-in user | Resolved map for the user, with category, plan and limits. |
| `GET /api/platform/feature-registry` | ROOT | Full registry. |
| `GET /api/admin/business-category/history` | Settings users | Switch history for the organisation. |

Every switch is audited (`platform_features_updated`, `tenant_features_updated`, `branch_features_updated`).
