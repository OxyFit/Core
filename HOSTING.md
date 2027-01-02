# OxyFit — Hosting, Domains & Deployment

This guide covers cPanel/Hostinger, Apache/LiteSpeed and Nginx deployments, the four release archives, deployment configuration, multi-domain/tenant routing, the documentation portal, the standalone legal policy site, demo-data cron jobs, HTTPS/canonical URLs and known limitations.

## What you are installing

This project folder is the complete OxyFit application. Create release archives from it (excluding local config secrets, `config/installed.lock`, runtime uploads/backups, `*.sqlite*` and test/temp files) so a deployment ships **without** a database and without an install lock, ready for first-run configuration.

### Release archives (same version for every package)

Run `./scripts/package-release.sh` from the project folder to build four archives using the version in `version.txt`. The Core ZIP can be uploaded and applied to existing installations through the platform-administrator-only **Deployment** panel (staged validation, verified backup, versioned migrations, health checks and automatic code rollback); see `DEPLOYMENT.md` §6 for the full production deployment, backup, restore and recovery workflow:

- `oxyfit-core-<version>.zip` — core application for the app host (no `public/`, `legal/`, local database, secrets, install lock, tests or runtime uploads/backups content).
- `oxyfit-public-<version>.zip` — contents of `public/` for the public website host `https://www.oxyfit.org/` (includes `_domains.php`, assets, data and the docs renderer; canonical docs links always point to `https://docs.oxyfit.org/` and legal links to `https://legal.oxyfit.org/`).
- `oxyfit-docs-<version>.zip` — contents of `public/docs/` plus `_domains.php` for standalone documentation hosting at `https://docs.oxyfit.org/` (extract at that host's root; legacy `docs.oxyfit.app` redirects there).
- `oxyfit-legal-<version>.zip` — contents of `legal/` plus `_domains.php` for standalone legal policy hosting at `https://legal.oxyfit.org/` (extract at that host's root).

All four archives share the exact `version.txt` number. Keep hidden `.htaccess` files when uploading. The legal content is an OxyFit-specific draft requiring legal review before publication.

## Requirements

- PHP 8.0+ required, PHP 8.1+ recommended, with `pdo_sqlite` and/or `pdo_mysql`, `curl`, `mbstring`, `openssl`, `json` (GD recommended for images).
- `config/`, `uploads/` and `backups/` must be **writable** by the web server. A platform-operator session is required for privileged maintenance actions; otherwise `chmod 755` as appropriate for your host.
- Apache + `mod_rewrite` (or LiteSpeed equivalent) is recommended so the bundled `.htaccess` rules provide clean URLs, `/docs` routing, security headers and private-file blocking. cPanel/Hostinger enable this by default.
- HTTPS in production. Set `OXYFIT_ENV=production`, `OXYFIT_SITE_URL`/`APP_URL` and, behind a CDN/proxy, `OXYFIT_TRUSTED_PROXIES`. Do not set `OXYFIT_LOCAL_DEV_PASSWORD` in production.
- A cron facility (cPanel cron, system crontab or an external URL cron) for scheduled jobs and optional hourly demo-data restoration.

## First-run configuration

On a fresh deployment, opening `/` redirects to the clean `/setup` URL (never exposed as `.php`).

The first-run setup is a single page with these sections (all visible; scroll and complete before **Install & Finish**):
1. **Environment Check** — welcome, safety notes, PHP version/extensions and writable directories, with a permission fixer.
2. **Database Configuration** — choose MySQL/MariaDB or SQLite, enter credentials and run **Test Database Connection**. First-time installation is allowed only against an empty database; if existing OxyFit tables/data are detected, fresh installation is blocked. Verify an existing ROOT/administrator account to run **Safe Repair existing database** (non-destructive: verified `pre_repair` backup, adds only missing tables/columns/indexes, preserves all data and writes missing config/lock only when absent) or **Recover & Link** when the schema is complete and only config/lock files are missing.
3. **Application Configuration** — application title/subtitle, timezone, the Application Base URL (auto-detected from the current request origin and editable) and optional branding uploads/URLs. A normal install requires an explicit production FQDN or a concrete public tenant subdomain under `https://<subdomain>.oxyfit.app` (one label, HTTPS only, e.g. `https://studio.oxyfit.app`). Blank values, localhost/IPs, non-production suffixes, `www.oxyfit.org`, `docs.oxyfit.org`, `legal.oxyfit.org`, the `oxyfit.app` apex, nested hosts, other `*.oxyfit.org` subdomains, reserved labels (`www`, `docs`, `legal`, `app`, `api`, `admin`, `static`, `cdn`, `mail`) and other reserved OxyFit platform hosts are rejected. A literal `*` is not a valid FQDN and is never accepted. When the detected or entered address is not a valid production FQDN, setup shows an explicit **Is this a demo?** checkbox: ticking it locks the URL to exactly `https://demo.oxyfit.app`; leaving it unticked still requires a production FQDN.
4. **Optional Demo Data Import** — opt in to a clearly marked demo dataset (five records per applicable category with valid relationships). Skip for a clean production install.
5. **Review & Install** — review the summary, click **Install & Finish**, then download the one-time credentials/DB backup (`.txt`/`.json`) from the completion screen and launch the portal.

The Application Base URL is auto-detected from the request origin and validated server-side by `oxyfitValidateSetupHost()`; concrete public tenant subdomains (`https://<subdomain>.oxyfit.app`, HTTPS only) are accepted and persisted to the default organisation so exact-host resolution works immediately. `demo.oxyfit.app` is accepted only when the administrator explicitly ticks **Is this a demo?** and the URL is exactly `https://demo.oxyfit.app`. The validated URL is saved as `appBaseUrl`, used for post-install/cron links, and binds the default organisation to that hostname — never to the request `HTTP_HOST`. Setup values are validated on submit and database changes are safe to retry. After successful configuration, `config/installed.lock` and `config/database.php` are written and both built-in accounts (`root`/full name `ROOT` and `admin`/full name `Administrator`) are auto-provisioned with permanent identities, one-time temporary passwords (random unless supplied via `OXYFIT_ROOT_PASSWORD`/`OXYFIT_ADMIN_PASSWORD`) that must be changed at first sign-in, and verified sign-in. There is no account-setup step; usernames are case-insensitive (`ROOT`/`ADMIN` aliases work). Privileged maintenance requires an authenticated platform administrator.

## cPanel / Hostinger steps

1. Upload the release archive (or application files) in File Manager and extract into `public_html/` or the site's document root. Keep the app at a single document root; avoid leaving a nested wrapper folder in the URL path.
2. For a separate public website, docs or legal host, upload `oxyfit-public-<version>.zip`, `oxyfit-docs-<version>.zip` or `oxyfit-legal-<version>.zip` to that host's document root instead.
3. Keep hidden files such as `.htaccess` (enable "show hidden files" in the file manager/FTP client).
4. Open the domain in a browser and complete the first-run configuration.
5. Choose **MySQL/MariaDB** (create a DB + user in cPanel first) or **SQLite** (single local file, simplest for testing). Run the connection test.
6. Complete the single-page setup sections and click **Install & Finish**. Both built-in accounts are auto-created with permanent identities and one-time temporary passwords (random unless supplied via `OXYFIT_ROOT_PASSWORD`/`OXYFIT_ADMIN_PASSWORD`) that must be changed at first sign-in; sign in at the end as the platform administrator (`root`, full name `ROOT`) or administrator (`admin`, full name `Administrator`) (usernames are case-insensitive). The installer binds the default organisation to the validated Application Base URL you entered (never `HTTP_HOST` or a reserved platform host); `demo.oxyfit.app` is bound only after an explicit **Is this a demo?** confirmation, so the freshly configured app opens immediately on its own domain without extra allowlist changes. If the database already contains OxyFit data, use **Safe Repair existing database** (verified existing admin credentials, additive repair with verified backup, preserves all data) instead of reinstalling.
7. Set up cron (below) and confirm HTTPS is active for every hostname you use.

## Domains, DNS and HTTPS

OxyFit resolves the active organisation from the validated request hostname, never from a query parameter or arbitrary header. All domains and URL builders live in the single-source central configuration `public/_domains.php` (`oxyfitDomainConfig`, `oxyfitDomainClassifyHost`, `oxyfitPublicUrl`, `oxyfitDocsUrl`, `oxyfitTenantUrl`, `oxyfitDomainDefineConstants`). The central resolver in `includes/functions.php` (`oxyfitNormalizeRequestHost`, `oxyfitPlatformDomainList`, `oxyfitResolveHostContext`, `oxyfitIsHostAllowed`, `oxyfitEnforceHostPolicy`, `resolveInstitutionIdByHost`) is enforced by the API router, app shell, public website, docs renderer, admission form, belt exam form and verification page.

| Host pattern | Purpose | Behaviour |
| --- | --- | --- |
| `www.oxyfit.org` | Public website | Home, Product overview, Features, Services, Pricing (with branch calculator), About, FAQ, Contact, Demo booking and public Bug Tracker; Product/Services mega menus and a Company dropdown (About, FAQ, Contact, Bug Tracker) with Contact Us header CTA |
| `oxyfit.org` | Bare public domain | `301` redirect to `https://www.oxyfit.org/` |
| `docs.oxyfit.org` | Documentation | Docs only; app/API/public paths return `421` |
| `legal.oxyfit.org` | Legal policies | Standalone OxyFit legal site only; app/API/public paths return `421` |
| `www.oxyfit.app` | Legacy public host | `301` redirect to `https://www.oxyfit.org/` |
| `docs.oxyfit.app` | Legacy docs host | `301` redirect to `https://docs.oxyfit.org/` (strips `/docs`) |
| `oxyfit.app` | SaaS base / API | App shell, APIs and mobile config; optional public redirect when `OXYFIT_APEX_REDIRECT_TO_PUBLIC=1` |
| `demo.oxyfit.app` | Live demo workspace only | Resolves to the provisioned `demo` tenant (`scripts/setup_demo_tenant.php`), or to the default organisation only for an explicitly confirmed demo setup; never falls back unconditionally and returns `400` otherwise |
| `cust1.oxyfit.app`, … | Customer tenant subdomains | Resolved against tenant code/ID/domain mapping and never redirected to the public site |
| `app.oxyfit.app` | Reserved app host | Treated as platform app host |
| Custom hostname | Customer-owned domain | Resolved through a validated host mapping |
| `localhost`, `127.0.0.1`, `::1` | Local development only | App/public/docs preview for the default tenant |

- **Unknown or malformed hosts** are rejected with HTTP 400 before authentication or routing, preventing host-header injection, cross-tenant leakage and cache poisoning.
- **Tenant isolation** — on tenant-bound hosts, login and existing sessions for users belonging to another organisation are rejected (`oxyfitUserAllowedOnHostTenant`); platform administrators can still access tenants. Session cookies remain tenant-scoped to the host that issued them. Tenant subdomains and `demo.oxyfit.app` are never redirected to `oxyfit.org`.
- **Demo exclusivity** — `demo.oxyfit.app` is reserved for the live demo workspace with sample data. A normal fresh installation rejects it as the application FQDN; the only exception is an explicit **Is this a demo?** confirmation in setup, which accepts only exactly `https://demo.oxyfit.app` and binds `inst_default` to the demo host. The idempotent `scripts/setup_demo_tenant.php` provisioning command owns the demo host for the `demo` organisation and releases any default-tenant claim; `oxyfitResolveHostContext()` never maps the demo host to any other customer organisation.
- **Branding fallback** — custom tenant branding applies only when configured and valid; missing logos, icons or backgrounds fall back to the central OxyFit defaults.
- **Mobile configuration** — `GET https://oxyfit.app/api/public/mobile-config` returns the central API base, tenant pattern, demo/login URLs and contact details for mobile clients. Mobile apps must call `oxyfit.app` (never `oxyfit.org`) and resolve a tenant by validated host/subdomain, never a hardcoded customer tenant.

### DNS and TLS checklist

- Point `www.oxyfit.org` and the bare `oxyfit.org` (which redirects to `www`) to the public website server; `docs.oxyfit.org` to the documentation server; `legal.oxyfit.org` to the legal policy server; and `oxyfit.app`, `app.oxyfit.app`, `demo.oxyfit.app`, `cust1.oxyfit.app` and any used tenant labels to the SaaS/core server with A/AAAA or CNAME records. Optionally keep `www.oxyfit.app` and `docs.oxyfit.app` pointing at their servers so legacy URLs redirect to the canonical `.org` hosts.
- For subdomain tenants (`demo.oxyfit.app`, `cust1.oxyfit.app`, …), add a wildcard DNS record such as `*.oxyfit.app` and a TLS certificate covering `*.oxyfit.app` (or individual certificates per host). Without wildcard DNS/TLS, each tenant subdomain must be added separately.
- Custom domains need their own DNS record and TLS certificate. The custom hostname must also be configured on the tenant (`institutions.domain`) and permitted by the host allowlist/environment. Do not rely on request parameters for tenant selection.
- Redirect all HTTP traffic to HTTPS at the web server or CDN. Canonical public traffic (including `http://oxyfit.org`/`http://www.oxyfit.org`, `www.oxyfit.app` and legacy hosts) must `301` to `https://www.oxyfit.org/`. Bare `oxyfit.org` redirects to `https://www.oxyfit.org/`. On cPanel/LiteSpeed/Apache the bundled `.htaccess` rules enforce HTTPS and canonical host redirects; if you use custom env overrides, update the server rules to match.
- cPanel/SSL checklist: create each subdomain/document root, run AutoSSL (or upload a wildcard certificate) for `oxyfit.org`, `www.oxyfit.org`, `docs.oxyfit.org`, `legal.oxyfit.org`, `oxyfit.app`, `*.oxyfit.app`, enable Force HTTPS Redirect, confirm LiteSpeed/Apache `mod_rewrite` is active, and keep hidden `.htaccess` files on upload. The public, docs and legal sites can be deployed as standalone packages; the core app must not serve the public website.
- Set environment values in `.env` or hosting environment variables:

```ini
OXYFIT_ENV=production
OXYFIT_PUBLIC_SITE_URL=https://www.oxyfit.org
OXYFIT_DOCS_URL=https://docs.oxyfit.org
OXYFIT_LEGAL_URL=https://legal.oxyfit.org
OXYFIT_SAAS_URL=https://oxyfit.app
OXYFIT_LOGIN_URL=https://oxyfit.app/
OXYFIT_API_URL=https://oxyfit.app/api
OXYFIT_DEMO_URL=https://demo.oxyfit.app
OXYFIT_MOBILE_CONFIG_URL=https://oxyfit.app/api/public/mobile-config
OXYFIT_PLATFORM_BASE_DOMAIN=oxyfit.app
OXYFIT_PLATFORM_DOMAINS=oxyfit.app,oxyfit.org
OXYFIT_ALLOWED_HOSTS=demo.oxyfit.app,cust1.oxyfit.app
# OXYFIT_APEX_REDIRECT_TO_PUBLIC=0
# OXYFIT_NOTIFY_EMAIL=notify@oxyfit.org
# OXYFIT_ENQUIRY_EMAIL=enquiry@oxyfit.org
# OXYFIT_SUPPORT_EMAIL=support@oxyfit.org
# OXYFIT_NOREPLY_EMAIL=noreply@oxyfit.org
# OXYFIT_PUBLIC_EMAIL=enquiry@oxyfit.org
# OXYFIT_PUBLIC_PHONE=+91 80070 60308
# OXYFIT_ANDROID_APP_URL=
# OXYFIT_IOS_APP_URL=
# Never enable in production:
# OXYFIT_ALLOW_UNKNOWN_HOSTS=1
```

The central defaults already use these values; only set overrides when your deployment differs.

### Nginx equivalents

The bundled `.htaccess` files provide routing for Apache/LiteSpeed. On Nginx, forward the original `Host` header and replicate the rules. Example SaaS host (`oxyfit.app`, `app.oxyfit.app` and tenant subdomains, core at `/var/www/oxyfit-core`):

```nginx
server {
    listen 443 ssl http2;
    server_name oxyfit.app app.oxyfit.app demo.oxyfit.app cust1.oxyfit.app;
    root /var/www/oxyfit-core;
    index index.php;

    location ~ ^/(config|includes|scripts|tests|backups)/ { deny all; }
    location ~* \.(sqlite|sqlite-wal|sqlite-shm|sql|lock|log|bak|env|zip|tar|gz)$ { deny all; }

    location /api/ { rewrite ^/api/(.*)$ /api/router.php last; }
    location ~ ^/(admission|belt-exam|verify|setup)/?$ {
        rewrite ^/(admission|belt-exam|verify|setup)/?$ /$1.php last;
    }
    location / { try_files $uri $uri/ /index.php?$query_string; }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Public website host (root `/var/www/oxyfit-public`; redirect legacy `www.oxyfit.app` and HTTP to `https://www.oxyfit.org` at the server/proxy as well):

```nginx
server {
    listen 443 ssl http2;
    server_name www.oxyfit.org;
    # Add a separate server block for www.oxyfit.app / bare oxyfit.org returning 301 to https://www.oxyfit.org.
    root /var/www/oxyfit-public;
    index index.php;

    location ~ ^/(_domains\.php|_layout\.php)$ { return 404; }
    location ~ ^/docs/(content|manifest\.php) { return 404; }
    location ~ ^/docs/.*\.(md|json)$ { return 404; }
    location /docs/ { try_files $uri $uri/ /docs/index.php?$query_string; }
    location = /docs { try_files /docs/index.php =404; }
    location / { try_files $uri $uri/ /404.php; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Standalone docs host (`root /var/www/oxyfit-docs`; `docs.oxyfit.app` should 301 to `https://docs.oxyfit.org`):

```nginx
server {
    listen 443 ssl http2;
    server_name docs.oxyfit.org;
    root /var/www/oxyfit-docs;
    index index.php;

    location ~ ^/(_domains\.php|content|manifest\.php) { rewrite ^ /index.php last; }
    location ~ \.(md|json)$ { rewrite ^ /index.php last; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Set `OXYFIT_DOCS_BASE_PATH` and `OXYFIT_DOCS_CANONICAL_BASE` when the standalone docs folder is deployed under a subfolder.

Standalone legal host (`root /var/www/oxyfit-legal`; HTTP redirects to `https://legal.oxyfit.org` at the server/proxy as well):

```nginx
server {
    listen 443 ssl http2;
    server_name legal.oxyfit.org;
    root /var/www/oxyfit-legal;
    index index.php;

    location ~ ^/(_domains\.php|content|manifest\.php) { rewrite ^ /index.php last; }
    location ~ \.(md|json)$ { rewrite ^ /index.php last; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param HTTP_HOST $http_host;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
}
```

Legal policy pages are drafts pending qualified legal review; keep the review banner and draft status until approval.

## Cron, scheduled jobs and demo restoration

Scheduled jobs and the queue worker run through `api/cron.php`. The hourly demo restoration is idempotent and uses a short-lived database lock to prevent overlapping runs.

- **CLI (recommended)** — schedule every 5 minutes (or hourly if you only need demo restoration):

```cron
*/5 * * * * /usr/bin/php /home/USER/public_html/api/cron.php >> /home/USER/oxyfit-cron.log 2>&1
```

Never paste the `*/5 * * * *` schedule into a cPanel **Command** field; cPanel has separate schedule fields.

- **URL cron** — call `https://oxyfit.app/api/cron.php` with header `X-Cron-Secret: <secret>` (stored encrypted in config). Secrets are accepted only via the header, never the query string. Do not use `/api/cron/update` — that is the git self-updater, not the queue worker.
- **Demo restoration only** — `https://oxyfit.app/api/cron/demo-restore` accepts `GET`/`POST` with the same `X-Cron-Secret` header, CLI access, or an authenticated platform-operator session (the UI **Run Restoration Now** button uses the platform-operator API). Use `force=1` only when an immediate recreation is intended.
- Restoration creates the demo batch only for organisations with an active demo batch and automatic restoration enabled. If no demo batch exists, or the next run is not yet due, the scheduler skips without creating data. Results, errors, timestamps and the next due time appear in **System → Demo Data Management** and the audit log.

### Hosted demo workspace (`demo.oxyfit.app`)

`demo.oxyfit.app` is an isolated tenant organisation on the SaaS deployment (institution id/code `demo`, domain `demo.oxyfit.app`), not a separate website. Provision it after install with:

```bash
OXYFIT_DEMO_ADMIN_PASSWORD='...' OXYFIT_DEMO_MANAGER_PASSWORD='...' \
OXYFIT_DEMO_BRANCH_MANAGER_PASSWORD='...' OXYFIT_DEMO_TRAINER_PASSWORD='...' \
OXYFIT_DEMO_FRONTDESK_PASSWORD='...' OXYFIT_DEMO_MEMBER_PASSWORD='...' \
php scripts/setup_demo_tenant.php --show
```

The idempotent script creates/updates the `demo` organisation with default OxyFit branding, two demo branches, demo accounts for all six canonical roles (`demo.admin`, `demo.manager`, `demo.branchmanager`, `demo.trainer`, `demo.frontdesk`, `demo.member`) plus five job-role demo accounts (`demo.salesmanager`, `demo.salesexec`, `demo.pttrainer`, `demo.coach`, `demo.accounts`), and imports the controlled demo dataset (five records per category). It links `demo.member` to a demo member record and enables automatic hourly restoration. Passwords come from env vars. An explicitly supplied `OXYFIT_DEMO_*_PASSWORD` creates or updates that account on every run (even without `--force`) and clears any lockout; generated passwords are always printed when an account is created or reset and only hashes are stored. Running without env passwords or `--force` preserves existing passwords. `--force` resets every demo account password from env values or freshly generates and prints them, clears lockouts, and replaces the dataset; `--show` also prints the full account status table; `--no-data` skips data import. If hosted demo sign-in reports `Invalid username or password credentials.`, re-run the script with the intended env passwords (or `--show` to inspect generated/current credentials); for `root`/`admin` recovery use `OXYFIT_ROOT_PASSWORD=... OXYFIT_ADMIN_PASSWORD=... php scripts/provision_accounts.php --force`.

Point `demo.oxyfit.app` (and any concrete public tenant subdomains such as `studio.oxyfit.app`) DNS/TLS at the SaaS server alongside the wildcard `*.oxyfit.app` record. On the demo host, only accounts belonging to the organisation resolved for that host — the provisioned `demo` organisation, or the default organisation for an explicitly confirmed demo setup — (or platform operators) can sign in; other tenants' accounts are rejected by host-tenant binding, and the public website/API entry separation returns `421` for public paths on the demo host. The login card shows the exact note `Demo workspace with sample data only. Sign in with the demo account shared by the OxyFit team, or request access at oxyfit.org/demo.` by default (`OXYFIT_DEMO_LOGIN_HINT` or the `demoLoginHint` config key can override it, but the default note is built in). `demo.oxyfit.app` resolves to the provisioned demo tenant or (only after an explicit **Is this a demo?** setup confirmation) the default organisation, and returns `400` otherwise. Reset or restore content with **System → Demo Data Management**, `php scripts/setup_demo_tenant.php --force`, or the cron `api/cron/demo-restore` job. Never seed real customer data into the demo organisation. See the Demo data management docs page for details.

## Documentation (`https://docs.oxyfit.org/`)

The documentation portal is self-contained in `public/docs/` and has 31 sections across eight categories (including Deployment & tenancy), with search, breadcrumbs, previous/next links, an on-page table of contents, callouts, version badge and responsive layout.

- **Canonical domain**: only `https://docs.oxyfit.org/` is canonical. `docs.oxyfit.app` 301s to `docs.oxyfit.org` (stripping `/docs`), and `/docs` requests on `www.oxyfit.org` or other hosts redirect to the docs host instead of being indexed there. Local development previews `/docs` and `/public/docs` on localhost.
- **Standalone docs sub-site**: upload `oxyfit-docs-<version>.zip` to the `docs.oxyfit.org` document root. The folder has its own `.htaccess`, front controller and central `_domains.php` copy; no app config or database is required. Override `OXYFIT_DOCS_BASE_PATH` / `OXYFIT_DOCS_CANONICAL_BASE` only when deliberately hosting under a subfolder.
- **Inside the app / public package**: keep `public/docs/` in place for local previews and the public package; production docs links always point to `docs.oxyfit.org`. Markdown sources (`content/*.md`), `manifest.php`, JSON data and dotfiles are blocked from direct HTTP access; unknown docs paths return the documentation's own 404 page. No `.php`/`.html` addresses are exposed.
- Docs hosts serving app/API/public paths return 421; unknown hosts return 400; legacy docs hosts redirect. The docs renderer merges safe public branding from the app database when available and falls back to the central OxyFit defaults.

## Public website and contact details

- Public pages live in `public/` and resolve without extensions: `/public/` locally and `/` on `www.oxyfit.org`. Canonical addresses are `https://www.oxyfit.org/` plus `/product`, `/features`, `/services`, `/pricing`, `/about`, `/faq`, `/contact`, `/demo`, `/bugs`, `/branding` and `/login`; legacy `/solutions` permanently redirects to `/services`. Duplicate legal pages (`/privacy`, `/terms`, `/cookie`) and unused `/company`, `/support` routes are not served; legal links point to `https://legal.oxyfit.org/terms|/privacy|/cookies`. Documentation links point to `https://docs.oxyfit.org/`, and customer login points to `https://oxyfit.app/` (both from central config).
- Public pricing lives at `/pricing` and is driven by platform-controlled pricing configuration. One branch is included in the base subscription; additional branches are mandatory paid add-ons. The quote endpoint recomputes totals server-side, and checkout remains disabled until the platform owner configures rates and enables checkout. Unconfigured pricing shows a contact-for-quote state instead of invented rates. Tenant membership fees and receipt tax settings are separate.
- **Book a Demo** and the contact form collect contact details, business name, contact person, email, phone, business category, approximate users, preferred demo date/time/details and message. `/api/public/contact` validates these server-side, uses invisible signed form tokens + honeypot + rate limiting, stores leads in the tenant CRM (`enquiries`) accessible to authorised platform/CRM users, and notifies `OXYFIT_PRODUCT_EMAIL`.
- **Public Bug Tracker** lives at `https://www.oxyfit.org/bugs` and posts to `/api/public/bug-report`. Reports are stored in the private `public_bug_reports` table (never exposing internal bug reports or customer data) and can be listed/updated only through the platform-operator-only `/api/public-bug-reports` API. Internal Bug Tracker pages and `/api/bug-reports` stay private inside the SaaS app.
- Keep `public/.htaccess` next to the public files. It redirects old `.php`/`.html` addresses to clean URLs, redirects `www.oxyfit.app`/bare `oxyfit.org`/HTTP to `https://www.oxyfit.org/`, serves clean pages, maps `/docs/*` to the docs renderer/redirect, blocks internal files (`_layout.php`, `_domains.php`) and returns OxyFit's own 404 page. Old `/public/...` links on a standalone public host redirect to the same page at the root.
- The public **Login** and **Live demo** buttons open the hosted demo sign-in page (`https://demo.oxyfit.app` by default; override `OXYFIT_DEMO_URL` / `OXYFIT_LOGIN_URL`).
- Purpose email identities are `notify@oxyfit.org` (automated notifications), `enquiry@oxyfit.org` (public enquiries, demos and subscriptions), `support@oxyfit.org` (technical support/helpdesk) and `noreply@oxyfit.org` (outbound transactional do-not-reply). Phone: `+91 80070 60308`. Override per deployment with `OXYFIT_NOTIFY_EMAIL`, `OXYFIT_ENQUIRY_EMAIL`, `OXYFIT_SUPPORT_EMAIL`, `OXYFIT_NOREPLY_EMAIL`, `OXYFIT_PUBLIC_EMAIL` and `OXYFIT_PUBLIC_PHONE`, or set tenant-specific details in Branding & Application Configuration.

## Branding and white-label

Default core product branding is centralised across the app, public website, docs, emails/notifications, documents and error screens, and legacy stored product defaults (`oxyfit@oxyfit.app`, old footer/support/privacy/terms links) are normalised to the central `oxyfit.org` URLs at render time. Branding uses only the 19 source files from the official OxyFit Brandkit, bundled byte-identically in Core, Public, Docs and Legal: light/dark logos (SVG/PNG), transparent icon SVG, app icon PNG, favicon ICO, default member avatar (`user.jpg`), the five official backgrounds (Ground, Strength Story, Strength, Studio, Yoga), reference logo preview, Excel invoice/payslip templates, PowerPoint presentation template and Word proposal/letterhead templates; non-source background and social artwork is not bundled. The public website serves a downloadable **Brand kit** at `/branding` (linked from the footer Resources column), the Docs branding topic links the same downloads, and the default login background uses the official Studio background (`assets/brandkit/backgrounds/Oxyfit-Studio.png`). Brand tokens: Plus Jakarta Sans, Material Symbols, brand red `#DA092D`, ink `#0F172B`, maximum 10px UI radius. Custom branding is configured in **System & Admin → Branding & Application Configuration** (tenant-scoped when a custom domain/subdomain resolves a tenant). Tenant overrides apply only when configured and valid; missing custom logo/icon/background assets fall back to the central defaults. The **Website** tab supports a main banner and an Instagram gallery (up to 24 post links, no Instagram credentials or scraping).

## Post-install security and updates

- Setup locks itself after completion and redirects away from `/setup`. Use `/setup?force=1` only from an authenticated platform-administrator session for installed maintenance; for an unlinked existing database, use the setup page's verified **Safe Repair existing database** or **Recover & Link** options rather than deleting data or protected files.
- Keep `.htaccess` intact — it blocks direct web access to `config/`, `includes/`, `scripts/`, `tests/`, backups, archives, `.sqlite`, `db.json`, `version.txt`, `public/_*.php` and dotfiles, redirects legacy hosts, and sets CSP/security headers. `public/.htaccess` and `public/docs/.htaccess` protect the website/docs deployments and block `_domains.php`/`_layout.php`.
- Built-in database exports (platform operator only) redact password/token/secret columns and `config` secret keys. For complete disaster recovery use `mysqldump` or a filesystem snapshot of the SQLite file.
- First boot after an update runs additive, non-destructive migrations automatically (including demo-data marker columns/tables and session/auth columns). No existing business table is dropped or recreated.
- Normal sign-out clears the auth notice. Inactivity/expired/invalid/forced-sign-out reasons are classified by the backend and shown only when genuine.

## Re-running maintenance configuration on a live deployment

- Sign in as an authenticated platform operator to re-verify the schema and reset the platform operator (`root`) / Administrator (`admin`) passwords. Log in with the new values after finishing.
- For a **true fresh install** (for example after uploading a new release over an old deployment), first delete stale runtime files from the domain root, or the old database/lock is reused:
  - `db.json` (legacy import source)
  - `oxyfit_manager.sqlite`, `oxyfit_manager.sqlite-wal`, `oxyfit_manager.sqlite-shm`
  - `config/installed.lock` and `config/database.php`
  - `config/.bootstrap_credentials.json`
  Then configure a fresh database when prompted.

## Troubleshooting

### HTTP 400 "Unrecognized host" on a new domain or tenant subdomain
A fresh installation auto-detects the current request origin into Application Base URL, requires an explicit production FQDN or a concrete public tenant subdomain `https://<subdomain>.oxyfit.app` (single label, HTTPS only; apex, nested and reserved labels are rejected), and binds the default organisation (`inst_default`) to that host (persisted as `appBaseUrl` and used dynamically for links/cron) — never to the request `HTTP_HOST` or a reserved platform host. If the detected or entered address is not a valid production FQDN, the first-run setup page offers an explicit **Is this a demo?** checkbox; confirming accepts only exactly `https://demo.oxyfit.app` and binds the default organisation to the demo host for that explicitly confirmed demo installation. Otherwise `demo.oxyfit.app` resolves to the live demo workspace's provisioned `demo` tenant managed by `scripts/setup_demo_tenant.php` (which releases any default-tenant claim), never falls back unconditionally to the default tenant, and returns `400` until one of those exists. If an existing database has a blank default-host mapping (`inst_default.domain` empty) while `appBaseUrl` or canonical `OXYFIT_SITE_URL` / `APP_URL` is configured, the application resolves and safely binds that explicitly configured host on demand; **Safe Repair existing database** also binds it during repair. This never reads the request `HTTP_HOST`, never overwrites a non-empty default mapping and never displaces another active tenant mapping. If the configured host is not the bound host, update the tenant's `domain` mapping. For any other host, add the DNS record, set the tenant's `domain` (or code/subdomain label) in the database, and include it in `OXYFIT_ALLOWED_HOSTS` if it is not under the configured platform domains. Never enable `OXYFIT_ALLOW_UNKNOWN_HOSTS` in production. Confirm the proxy/web server passes the original `Host` header.

### HTTP 421 on `docs.oxyfit.org`
The docs host is serving an app/API/public entry point. Docs hosts only serve documentation; app/API requests belong on `oxyfit.app` or the tenant host (`demo.oxyfit.app`, `cust1.oxyfit.app`, …).

### `/docs` or `docs.oxyfit.org` fails, redirects or loops
Ensure the Apache `.htaccess` is present (hidden file) or the Nginx rules above are applied, and that `public/docs/` (plus `_domains.php` for standalone) is deployed. In production `https://www.oxyfit.org/docs` 301s to `https://docs.oxyfit.org/`; legacy `docs.oxyfit.app` also 301s there. Localhost previews `/docs` directly. `.php`/`.html` docs addresses are not exposed; unknown docs paths return the docs 404 page, not the host's page.

### "404 Not Found" on `/admission`, `/belt-exam`, `/verify` or links inside the portal
Rewrite support (`mod_rewrite` or Nginx equivalent) is required for clean URLs. The app can run at the document root or in a subfolder as long as URLs include the matching prefix. Check that `.htaccess` is present and that the host did not strip it.

### Login redirects back with an expiry message
Check HTTPS/proxy configuration (`OXYFIT_TRUSTED_PROXIES`, `X-Forwarded-Proto`) and server clock. Normal logout should not show "Your session expired due to inactivity"; that message is only for genuine inactivity expiry. Tenant-host logins for another organisation's account are intentionally rejected with a domain-authorization message.

### First-run credentials are rejected after setup
Both accounts are verified before setup finishes. As a platform administrator, reset the desired passwords and confirm their verified status; a reserved account left disabled/retired is reactivated.

### Demo data cron does not restore
Automatic restoration requires an active demo batch, **Save Demo Settings → automatic restoration enabled**, and a working cron hitting `api/cron.php` or `/api/cron/demo-restore` with the secret header (or manual **Run Restoration Now**). Check the recent-runs table and audit log for lock/skip/failure reasons. A not-yet-due run is skipped by design.

### Website or docs old `.php`/`.html` links
The bundled rules redirect GET/HEAD requests to clean URLs, return docs/website 404 pages for unknown routes, and block markdown/manifest/internal source files. If your proxy does not pass `THE_REQUEST` or rewrites rules, apply equivalent redirect/server rules.

## Known limitations

- The bundled `.htaccess` routing, canonical redirects and security headers target Apache/LiteSpeed. Nginx and other servers require equivalent configuration (examples above); host-specific rewrite behaviour must be verified on the target host.
- Multi-domain routing depends on DNS and TLS being provisioned for each hostname. Wildcard certificates/records are recommended for arbitrary tenant subdomains; custom domains require per-domain configuration and certificates.
- Tenant selection is hostname-based and requires configured mappings; arbitrary hostnames are rejected by design. Platform operators can cross tenant boundaries; tenant Administrators cannot.
- Automatic demo restoration relies on an external cron trigger; OxyFit does not run a background daemon. Manual runs are available from the UI/API/CLI.
- Mail, WhatsApp, payment gateway and OIDC integrations are optional and require their own credentials/network access; unavailable providers do not block core operations.
- Demo data is clearly marked and intended for demonstrations/training. Verify what is enabled before sharing a public demo environment.
