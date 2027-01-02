# Performance Report (localhost)

**Date:** 2027-01-02
**Release:** Core 2.4.0
**Scope:** why OxyFit felt slow on a local machine, what was changed, and before/after measurements taken on the same data and the same machine.
**Environment:** macOS, PHP 8.6 built-in server (`php -S … router.php`), SQLite 3.54, headless Chrome. The data is a copy of the workspace database (176 tables, 8,413 audit rows) with test passwords set on the copy. The workspace database itself was not opened for writing.

Status values: **FIXED AND VERIFIED**, **FIXED — VERIFICATION PENDING**, **IDENTIFIED — NOT FIXED**, **BLOCKED**, **NOT APPLICABLE**.

## 1. How it was measured

`tools/perf/page_load_bench.mjs` signs in through the real login form in headless Chrome and records:
- time until the login form is usable;
- time from pressing Sign in until the role home shows KPI cards;
- time until the network has been quiet for 600 ms;
- the number of requests, and the bytes transferred by type.

Each run starts with cookies, local storage and session storage cleared. There are two kinds of run:
- **First visit:** the browser cache is emptied before the run.
- **Returning visit:** the browser cache is kept from earlier runs.

Each figure is the median of 5 to 8 runs. The password comes from a file and is never printed.

```
OXYFIT_BENCH_PASSWORD_FILE=/path/to/file OXYFIT_BENCH_RUNS=5 node tools/perf/page_load_bench.mjs http://127.0.0.1:8080 admin
```

For the "before" figures, the committed 2.3.0 code was checked out into a separate Git worktree. It was served against the same database copy, with one worker and with four workers (`PHP_CLI_SERVER_WORKERS=4`).

Server-side timings came from a separate probe that ran the real API requests against the same copy.

## 2. Results

| Scenario (admin sign-in) | Before (2.3.0) | After (2.4.0) |
|---|---|---|
| First visit: data transferred | 12,267 KB (JS 6,197 KB, images 3,879 KB, CSS 376 KB) | 5,675 KB (JS 1,732 KB, images 1,977 KB, CSS 190 KB) |
| First visit: requests | 64 | 58 |
| Returning visit: data transferred | 11,058 KB (JS 6,197 KB, images 3,879 KB) | 610 KB (JS 0, CSS 0, images 2 KB) |
| Returning visit: login form usable | 70 ms | 80 ms |
| Sign in to role home, returning visit, 1 worker | 300 ms | 275 ms |
| Sign in to role home, returning visit, 4 workers | 304 ms | 278 ms |
| Sign in to role home, first visit | 311–317 ms | 284–292 ms |
| Parallel sign-ins, 20 at a time, 4 workers | 80 of 80 failed (HTTP 500) | 200 of 200 succeeded |

With the browser cache switched off completely, transfer fell from 13,375 KB to 10,646 KB. This is the worst case, where every asset downloads twice.

The numbers on a developer machine are small because the server is on the same computer. The gain matters most on a slower or remote connection, where a returning visitor now downloads about 0.6 MB instead of 11 MB.

## 3. Issues

### PERF-01 — Static files were re-downloaded on every page load
- **Status:** FIXED AND VERIFIED
- **Problem:** every sign-in downloaded the same 11 MB of JavaScript, CSS and images again, even though nothing had changed.
- **Root cause:** under the local `php -S` server, `router.php` returned `false` for static files. The built-in server then sent them with no `Cache-Control`, `ETag` or `Last-Modified` headers, so the browser could not reuse them. On LiteSpeed/Apache, `.htaccess` already sets caching, so this affected local development and any host that runs `router.php`.
- **Affected files:** `router.php`
- **Fix:** `router.php` now serves static files (CSS, JS, images, icons and fonts) itself for GET and HEAD requests:
  - it sends `ETag`, `Last-Modified`, the correct `Content-Type` and `X-Content-Type-Options: nosniff`;
  - it answers `304 Not Modified` when the ETag matches;
  - files requested with the build's `?v=` parameter get `Cache-Control: public, max-age=31536000, immutable`, because a new build changes the parameter;
  - all other static files get `Cache-Control: no-cache`, so the browser still revalidates them.
- **DB impact:** none.
- **Test:** benchmark returning visit (section 2).
- **Actual result:** a returning visit transfers 610 KB instead of 11,058 KB, and 0 KB of JavaScript and CSS.
- **Remaining limitation:** none known.

### PERF-02 — 1.5 MB of rarely used libraries loaded on every page
- **Status:** FIXED AND VERIFIED
- **Problem:** the QR scanner (`jsQR`), the screenshot library (`html2canvas`) and the PDF library (`html2pdf`) were loaded on every page load, although they are used only for scanning a QR code, downloading an ID card as an image, and saving a receipt or payslip as PDF.
- **Root cause:** they were plain `<script>` tags in `index.php`.
- **Affected files:** `index.php`, `app.js`
- **Fix:**
  - The three tags moved into `<template id="oxy-vendor-scripts">` with the same source URLs and Subresource Integrity hashes.
  - `loadVendorScript(name)` in `app.js` loads a library the first time an action needs it. The live QR scanner, ID card PNG download, receipt PDF and payslip PDF actions wait for it.
  - `qrcode.min.js` is still loaded up front because the pages that draw QR codes render immediately.
- **DB impact:** none.
- **Test:** benchmark first visit; `tests/browser_smoke.mjs`; `tests/ui_audit.mjs`.
- **Actual result:**
  - First-visit JavaScript fell from 6,197 KB to 1,732 KB. Part of that drop comes from PERF-01, because the login page and the app now share cached files.
  - The integrity attributes are unchanged, so the Content Security Policy needed no change.
- **Remaining limitation:** the first use of a QR scan, ID card image or PDF download waits for the library to download (about 0.3–0.9 MB).

### PERF-03 — Parallel sign-ins failed with "database is locked" (SQLite)
- **Status:** FIXED AND VERIFIED
- **Problem:** when two people signed in at the same moment, one of them could get "A server error occurred". In a stress test with 8 parallel clients, every sign-in failed with HTTP 500. The benchmark also hit it by chance.
- **Root cause:**
  - The sign-in code reads the user with `SELECT … LIMIT 1`, fetches one row and keeps the statement in a variable.
  - In SQLite WAL mode, an unfinished statement keeps that connection's read snapshot open. Here it stayed open through the roughly 140 ms Argon2id password check.
  - If another sign-in committed in that window, this connection's first write (`UPDATE users SET lastLoginAt …`) failed instantly with "database is locked". SQLite does not apply `busy_timeout` when the snapshot is stale.
  - The same pattern exists throughout the code base, and it also caused migration seed steps to fail (PERF-04).
- **Affected files:** `includes/db.php`, `includes/migrations.php`
- **Fix:**
  - SQLite connections now use a statement class, `OxyfitSqliteStatement`. It closes the cursor as soon as the single row has been read, for any query that can return at most one row: queries ending in `LIMIT 1`, and bare aggregates (`COUNT`, `SUM`, `MIN`, `MAX`, `AVG`, `TOTAL`) without `GROUP BY`, `UNION` or a window function.
  - Iterating a multi-row result is not affected.
  - Four single-row lookups in the migration code gained `LIMIT 1`. Each was already a lookup by unique key, so the result is the same.
  - MySQL and MariaDB are not affected. Their buffered queries do not hold read snapshots in this way.
- **DB impact:** none (no schema or data change).
- **Test:**
  - `tests/test_sqlite_concurrency.php` (11 checks). It includes a control showing that the same pattern still fails without the statement class.
  - Parallel sign-in stress test: `/tmp` script, 20 parallel clients against 4 PHP workers.
- **Actual result:**
  - Before the fix: 80 of 80 parallel sign-ins failed.
  - After the fix: 200 of 200 succeeded over two runs, with no new "database is locked" entries in the server log.
- **Remaining limitation:** a single-row read that ends neither in `LIMIT 1` nor with a bare aggregate still pins the snapshot until its statement variable goes out of scope. The probe in the test suite found no such case on the migration path or the sign-in path. Other request paths were not exhaustively probed.

### PERF-04 — Every worker ran the schema migration at the same time after an update
- **Status:** FIXED AND VERIFIED
- **Problem:** after any code update, the first request on every PHP worker ran the full migration at the same time. They competed for write locks and logged "database is locked" in the RBAC seed, the alerting seed, the category identifier step and the lead-code backfill. The migration then recorded itself as complete, so those seeds stayed unapplied until the hourly re-run.
- **Root cause:**
  - No cross-process guard existed around the request-time migration.
  - Inside the single migrating worker, the single-row-cursor pattern from PERF-03 made seed writes fail whenever a normal request committed during the run.
- **Affected files:** `includes/db.php`, `.gitignore`
- **Fix:**
  - `oxyfitAcquireMigrationLock()` uses a non-blocking lock: `GET_LOCK` on MySQL/MariaDB, or `flock` on `<database>.migrate.lock` next to the SQLite file. Both work on shared cPanel hosting.
  - The worker that gets the lock checks again whether the migration is still due, runs it, records it and releases the lock. Other workers serve their request without migrating.
  - Together with the PERF-03 fix, the migration no longer writes on a stale snapshot.
- **DB impact:** none. The `.migrate.lock` file is empty, is git-ignored, and is excluded from release packages by the existing `*.sqlite*` rule when the default name is used; `*.migrate.lock` was added for custom names.
- **Test:**
  - `tests/test_sqlite_concurrency.php`: the lock is exclusive and is released. A full migration run under a constantly committing second connection has 0 stale-snapshot writes, down from 24 failures that aborted the run.
  - Stress test: three rounds of changing the migration fingerprint, then sending 32 parallel sign-ins and 32 parallel page requests to 4 workers.
- **Actual result:** all 192 requests returned 200, with 0 new "database is locked" log entries (previously 8 per round).
- **Remaining limitation:** none known.

### PERF-05 — Sign-in refused with "Your session expired" when submitted quickly
- **Status:** FIXED AND VERIFIED
- **Problem:** submitting the login form very soon after the page opened, for example with password-manager autofill and Enter, sometimes showed "Your session expired. Please try signing in again." The user had to sign in a second time. The benchmark hit this twice in 16 runs.
- **Root cause:** the signed login form token is fetched after the page loads. `performLogin` treated a missing token as an expired session, fetched a new one, and stopped without signing in.
- **Affected files:** `app.js`, `tests/browser_smoke.mjs`
- **Fix:** when the token has not arrived yet, `performLogin` fetches it and continues. It shows an error only when no token can be obtained. The server still requires and verifies the token, so protection is unchanged.
- **DB impact:** none.
- **Test:** `tests/browser_smoke.mjs` now empties the token field before submitting the login form.
- **Actual result:** 46 of 46 smoke checks passed, including this sign-in. 32 further benchmark runs on the new code had no sign-in failures.
- **Remaining limitation:** none known.

### PERF-06 — Request-time migration cost
- **Status:** FIXED AND VERIFIED (measured; no change needed)
- **Problem:** the migration check runs on requests, so it was a suspected cause of slowness.
- **Root cause:** not a cause. The migration runs only when the build fingerprint changes, or once an hour as a self-healing re-run.
- **Measured on the database copy:**
  - the due check: under 1 ms;
  - a full up-to-date run: 5–8 ms;
  - the first 2.2.0 → 2.3.0 run: 19 ms.
- **Affected files:** none.
- **DB impact:** none.
- **Test:** timing script on the database copy.
- **Actual result:** API requests took 6–23 ms each. Sign-in took about 140 ms, almost all of it the intended Argon2id password hashing cost.
- **Remaining limitation:**
  - The hourly re-run is kept. Before PERF-04 it was the only thing that repaired skipped seeds.
  - On MySQL, a full run is estimated at about 300 ms, once per hour per process, according to the existing code comment. It was not re-measured here.

### PERF-07 — Large login background image
- **Status:** IDENTIFIED — NOT FIXED
- **Problem:** the default login background `assets/brandkit/backgrounds/Oxyfit-Studio.png` is 1.9 MB, and it makes up most of the 1,977 KB of images on a first visit.
- **Root cause:** it is a full-resolution PNG brand asset.
- **Affected files:** `styles.css` (`--login-bg-image`), `includes/functions.php` (default `loginBackgroundUrl`).
- **Fix:** not applied. Completed branding assets must not be modified or replaced without the owner's approval. The recommended option is an owner-approved WebP or AVIF export of the same image (typically 150–300 KB), selectable in branding settings. The background is already configurable per tenant.
- **DB impact:** none.
- **Test:** benchmark image bytes.
- **Actual result:** the image is now cached after the first visit (PERF-01), so only first visits pay for it.
- **Remaining limitation:** first-visit size stays about 1.9 MB larger than necessary until the owner approves an optimised export.

### PERF-08 — Time to network idle is about one second after sign-in
- **Status:** NOT APPLICABLE
- **Problem:** the network stays busy for about 1 s after sign-in, before and after these changes.
- **Root cause:** the role home renders in under 300 ms. Deferred background loads then follow by design: notifications, branch data, analytics warm-up and the version check.
- **Affected files:** none.
- **DB impact:** none.
- **Test:** benchmark "sign-in to network idle": 983–1,001 ms after the changes, 1,014–1,034 ms before.
- **Actual result:** the page is usable well before the network goes idle.
- **Remaining limitation:** none.
