# Deliverable 9 — Custom Role Management System

## Purpose

Custom roles allow tenants to model operational roles without adding new hardcoded role keys. They are stored in the existing `custom_roles` table with additive enterprise columns and use the `custom_*` key pattern (`OXYFIT_CUSTOM_ROLE_PATTERN`).

## Capabilities

- **Create / edit / duplicate / deactivate / activate** via `POST`/`PUT` `/api/custom-roles` (route in `api/routes/core.php`) and enterprise UI section `custom-roles`.
- **Description & base role**: each role declares a base role from the six canonical roles (`admin`, `global_manager`, `branch_manager`, `staff`, `front_desk`, `member`). Unknown base roles are rejected.
- **Module permissions**: per-module action lists clamped to the base role ceiling — a custom role can never exceed what its base role could do. Attempts to grant payroll/audit to a Staff-based role are silently removed and audited, not elevated.
- **Scope controls**: branch scope JSON, tenant scope, data visibility (`assigned` etc.), version, created/updated metadata, status (`active`/`inactive`).
- **Assign/remove users**: `oxyfitCustomRoleAssignUser` validates role is active, user belongs to same tenant, actor is allowed to manage roles, and **blocks changing one’s own role** and modifying the platform ROOT identity. Assignment writes `user_role_history` and audit log.
- **History & audit**: every create/update/status/duplicate/assign writes `custom_role_history` (before/after JSON, actor, note) and `logAudit('rbac', ...)`.
- **Review UI**: role list shows description, base role, permissions, scope, status, version; history view route `/api/custom-roles/history`.

## Safety and compatibility

- Only authorized managers (`oxyfitCustomRoleCanManage` or `custom_roles:assign`) can manage; Global Manager has read-only `custom_roles:view` by default.
- Tenant isolation: roles are scoped by `institutionId`; cross-tenant assignment denied.
- Legacy unconfigured `custom_*` rows (empty/null `permissionsJson`) are retired during migration and users folded to base role for backward compatibility; configured active custom roles with non-empty `permissionsJson` are preserved and remain assignable. This keeps `tests/test_migration_rbac.php` green while enabling new custom roles.
- Server-side permission resolution (`hasPermission`, `oxyfitCanUseCrmRole`, module `entCan`) recognises active custom roles and applies their configured permission map; inactive/deleted custom roles grant nothing.
- No silent elevation or lockout: save validates, clamps, audits and preserves role history; deactivation leaves existing assignments visible for review and does not delete users.

## Data fields

Additive columns on `custom_roles`: `description`, `permissionsJson`, `branchScopeJson`, `tenantScope`, `dataVisibility`, `version`, `createdByName`, `updatedBy`, `activatedAt`, `deactivatedAt`, `deletedAt`. New history tables: `custom_role_history`, `user_role_history` with indexes.

## Verification

`tests/test_enterprise.php` covers create/duplicate/update/status/assign/history and clamping. `tests/test_enterprise_vapt.php` verifies Branch Manager cannot create an Administrator-based role, unknown base role rejected, Staff-based permission ceiling clamping retains allowed grants, deactivated role cannot be assigned, self-role change blocked, cross-tenant assignment denied, ROOT role protected.
