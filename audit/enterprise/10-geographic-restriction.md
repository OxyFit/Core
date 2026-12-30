# Deliverable 10 — Geographic Restriction (Salesperson Access)

## Scope and policy

Geofencing applies **only** to designated salespersons with active `user_geo_assignments`. Non-sales roles and unassigned users are never locked out. Default and hard-capped maximum radius is **2 km** around the authorised location; legacy/settings values above 2 km are clamped at evaluation time.

## Configuration

Management endpoints (permission `geolocation:*`):

- `GET/POST/PUT/DELETE /api/enterprise/geo/locations` — authorised locations (branch, lat/lon, radius, status).
- `GET/POST/PUT/DELETE /api/enterprise/geo/assignments` — per-user assignment to a location, `maxRadiusMeters`, `enforceLogin`, `enforceSalesOps`, status.
- `GET/POST /api/enterprise/geo/overrides` — time-limited management override exceptions with reason, scope (`login`, `sales_operation`, `login_and_sales`), expiry and revocation.
- `GET /api/enterprise/geo/validation-log` — audited validation history with method/confidence/distance/result.
- `GET /api/enterprise/geo/consents` — consent records.
- `GET /api/enterprise/geo/me` — employee’s own assignments/consent state.

## Evaluation algorithm (`includes/services/geo.php`)

1. Resolve active assignment(s) for tenant+user.
2. Check active non-expired override matching the purpose (`login` vs `sales_operation`; a login-only override does not unlock sales operations).
3. Check consent ledger: an active non-revoked `geo_consents` row (versioned notice/purpose) is required. Once the ledger has records, a revoked consent is never bypassed by legacy `user_geo_assignments.consentGivenAt`. Consent is granted via explicit client acceptance (`geoConsentAccepted` after password verification on login, or `POST /api/enterprise/geo/consent` when authenticated).
4. Validate payload: numeric coordinates, valid lat/lon range, reject `(0,0)`/null-island, finite accuracy ≥0 (excessively poor accuracy rejected), freshness timestamp window, and single-use nonce replay protection with unique `payloadHash` index.
5. Compute haversine distance (`oxyfitGeoHaversineMeters`) to the authorised location; effective radius = `min(2000, settings/assignment radius)`.
6. Allow/deny with clear machine code and message (`geo_location_required`, `geo_consent_required`, `geo_invalid`, `geo_stale_or_untrusted`, `geo_out_of_range`, etc.).
7. Every attempt is written to `geo_validation_log` with method, confidence, distance, client/server timestamps, IP, device hash, payload hash and result.

IP address alone is never accepted as proof of location; coordinates are required for login/sales operations unless a valid scoped management override exists. Client payloads claiming IP-only or missing coordinates are rejected.

## Login flow

- First login without geo coordinates for an assigned salesperson returns `403` JSON with `geoRequired: true`, `geoRestricted: true`, code and validationId.
- Frontend (`performLogin` in `app.js`) catches geoRequired, requests browser geolocation with explicit permission, retries with a fresh payload (fresh nonce/timestamp, max 2 geo attempts).
- `geo_consent_required` shows the notice; once user accepts, `oxyfitAcceptLoginGeoConsent` retries with `geoConsentAccepted: true`; consent is recorded only after password verification.
- MFA completion also enforces the same geo check.

## Authenticated sales operations

Salesperson-sensitive routes call `oxyfitGeoRequireSales()` / enterprise dispatcher guards. Client sends geo payload in body `geo` or `X-OxyFit-GEO` header. Failures throw `GeoRestrictionException`, caught by the enterprise dispatcher → `403` JSON with `error`, `geoRequired`, `restricted`, `code`, `validationId`. Consent can be recorded via `POST /api/enterprise/geo/consent` with `{version, purpose}`.

## Privacy & notice

- Only location data needed for validation is collected (coordinates, accuracy, timestamp, nonce, device hash); no continuous background tracking.
- Employee notice/consent version and purpose stored; Indian privacy compliance positioning relies on explicit consent, purpose limitation, data minimisation, access controls and audit logging. Legal policy drafts require qualified legal review before production claims.
- Browser/device geolocation requires HTTPS in production and explicit browser permission; denial shows actionable messaging.

## Management override & temporary exceptions

- Overrides require reason, expiry and are scoped; active/revoked/expired states retained in DB and audit log. Expired/revoked overrides are ignored by evaluation.
- Only authorised managers with `geolocation` override permission can create/revoke; actions audit logged.

## Verification

`tests/test_enterprise.php` covers consent flow, 2 km boundary, replay, stale timestamp, accuracy, invalid/missing coordinates, override scope/expiry and non-sales users unaffected. `tests/test_enterprise_vapt.php` additionally verifies tenant-scoped assignments, revoked-consent denial, hard 2 km cap even with 5 km settings, login-only override not unlocking sales operations, non-numeric/negative-accuracy/null-island/far-future rejection, and validation-log method/confidence/server timestamp capture.
