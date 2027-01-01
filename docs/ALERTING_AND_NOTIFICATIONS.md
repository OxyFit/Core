# Alerting, Incidents and Notifications

OxyFit Core records incidents from every OxyFit product (Core, WWW, Docs, Legal), decides who should hear about them, and delivers email through one centrally configured SMTP server. Everything is managed by ROOT in **System Operations → Notifications & Alerts**.

This guide covers architecture, SMTP setup, recipients, detection, severity routing, the queue, cross-product reporting, form response emails, templates, preferences, the database, APIs, cron, security, testing and troubleshooting. It contains no credentials.

---

## 1. Architecture

| Piece | File | Role |
|---|---|---|
| Schema | `includes/alerting_schema.php` | 16 additive tables, created by the normal migration run |
| Engine | `includes/services/alerting.php` | SMTP config, recipients, incidents, severity policy, queue worker, heartbeats, scheduler |
| Detection | `includes/services/alert_detection.php` | Fatal errors, unhandled exceptions, 5xx responses, database failures, audit-based security signals, job and payment failures; disk spool when the database is down |
| Templates | `includes/services/alert_templates.php` | 28 branded templates (HTML and plain text) |
| Admin services | `includes/services/alert_admin.php` | Dashboard data, template admin, signed ingestion |
| Form emails | `includes/services/form_notifications.php` | Schema-driven response emails, per-form recipients, signed attachment links |
| API | `api/routes/alerts.php` | ROOT endpoints plus the public signed `POST /api/alerts/ingest` |
| UI | `assets/notifications-centre.js` | The ROOT screen (9 tabs) and the per-form notification dialog |
| Product reporter | `_alert_client.php`, `heartbeat.php` in `public/`, `public/docs/`, `legal/` | Signed error reports and heartbeats from WWW, Docs and Legal (identical copies) |

Flow: a signal (exception, audit event, heartbeat gap, product report) becomes an **incident** identified by a fingerprint. The severity policy decides whether it produces an email; if so a message is **queued** with a dedupe key. The **queue worker** delivers it through SMTP with bounded retries. Every step is written to the incident history, the delivery log and the alerting audit log.

---

## 2. Installation behaviour

- Installation never asks for SMTP and never blocks installation or sign-in on it.
- Migrations seed the SMTP defaults (below) with status **pending_configuration** and no password, and seed the two default recipients once.
- While SMTP is missing, incidents are still recorded and messages are still queued. Operational messages expire after 72 hours, business messages after 7 days. A low-severity "SMTP configuration missing" incident appears on the dashboard while messages are waiting.
- Seeding never overwrites anything ROOT has changed.

### Seeded defaults

| Setting | Default |
|---|---|
| Sender | OxyFit Alerts `<noreply@oxyfit.org>` |
| Reply-To | `noreply@oxyfit.org` |
| SMTP host / port | `mail.oxyfit.org` / 465 |
| Encryption | SSL/TLS (implicit) |
| Authentication | On, username `enquiry@oxyfit.org` |
| Password | Not set. Enter it in the ROOT screen; it is stored encrypted |
| Recipients | TO `sumit.kumawat@oxyfit.org`, CC `kumawatsumit45@gmail.com` (both editable) |

---

## 3. SMTP configuration (ROOT → Notifications & Alerts → SMTP)

1. Enter the password in the SMTP tab and save. Changing the host, username or password asks for the ROOT password again (step-up).
2. **Test connection** opens the connection, negotiates TLS and authenticates.
3. **Validate sender** asks the server to accept `MAIL FROM:<noreply@oxyfit.org>` for the authenticated mailbox, then resets without sending.
4. **Send test email** sends a real message to the chosen address and records the server's answer.

**Statuses:** `pending_configuration`, `configured_untested`, `healthy`, `failing`, `disabled`. The **Disable sending** switch keeps the configuration and pauses delivery; messages stay queued.

### Password handling

- Stored only encrypted with the application key (`oxyfitEncryptSecret`). If encryption is unavailable the save is refused; it never falls back to plaintext.
- Never returned by any API (responses carry `hasPassword` only), never written to logs, audit entries, incident text or emails. Error text passing through the alerting subsystem is redacted.
- **Rotation required:** the SMTP password for `enquiry@oxyfit.org` was shared in a chat conversation during development. Treat it as exposed. Change it on the mail server, then enter the new one in the SMTP tab, before production use.

### Sender authorisation

The authenticated mailbox is `enquiry@oxyfit.org` but the From address is `noreply@oxyfit.org`. Most servers only accept this if `noreply@` is an alias of, or authorised for, `enquiry@`. OxyFit never rewrites the sender silently. If the server refuses the sender, **Validate sender** and **Send test email** fail with `sender_rejected` and explain the two fixes: authorise the alias on the mail server, or change the From address to one the mailbox owns. Envelope acceptance is necessary but not sufficient, because some servers reject only after DATA; the test email is the definitive check.

### Delivery semantics

"Accepted" means the SMTP server accepted the message (250 after DATA). OxyFit never reports "delivered": inbox delivery can only be confirmed by someone checking the mailbox.

### Error classification

| Kind | Typical cause | Retried |
|---|---|---|
| `connection` | Nothing listening, wrong port, refused | Yes, and the batch stops |
| `dns` | Host does not resolve | Yes |
| `tls` | STARTTLS refused, handshake failed, certificate | Yes |
| `timeout` | Slow or blocked network | Yes |
| `authentication` | Wrong username or password (530/534/535) | Yes, and SMTP is marked failing |
| `configuration` | Password missing or cannot be decrypted | No |
| `sender_rejected` | From address not authorised | 4xx yes, 5xx no |
| `recipient_invalid` | Mailbox unknown (550) | 5xx no, 4xx yes |
| `rate_limited` / `temporary` | 421/450/451/452 | Yes |
| `rejected` | Other 5xx | No |

Connection-level failures mark SMTP as `failing`; message-level failures (a single bad recipient) do not.

### SMTP self-monitoring (no loops)

SMTP and queue problems are incidents in the `notification` category. They are **never emailed while SMTP is unhealthy**: they stay on the dashboard with notification status `local_only`. When a message is next accepted, SMTP returns to `healthy` and the SMTP incident resolves automatically.

---

## 4. Recipients

Each recipient has a type (**TO**, **CC**, **BCC**) and a scope:

| Scope | Applies when |
|---|---|
| `global` | Always |
| `severity` | Incident severity matches |
| `product` | Product matches (core, www, docs, legal) |
| `environment` | Environment matches: use this to keep production-only recipients off staging |
| `category` | Category matches |
| `escalation` | Only for escalation messages |
| `group` | Named group, used by callers that pass groups |

Duplicates are removed (TO wins over CC, CC over BCC). If no TO remains, the first CC is promoted. **Verify** sends a test and sets `verifiedAt` only when the server accepts it. BCC addresses are never written into message headers.

---

## 5. Health dashboard

Cards: **Core, WWW, Docs, Legal** (per environment), **SMTP, queue, database, cron, storage**. No card is healthy by default:

- Products are `unknown` until a signed heartbeat arrives; `warning` at 1.5× the expected interval, `offline` at 3×; `critical` or `degraded` with open critical or high incidents or a self-reported failure.
- SMTP is `unknown` until a test or delivery succeeds.
- Cron is `unknown` until `api/cron.php` has run once; `offline` after the stale threshold (default 15 minutes).
- Database shows the measured round trip; storage shows real disk usage and whether uploads are writable ("unknown" when the host does not report disk space).

---

## 6. Incidents

**Fields:** ID (`INC-…`), fingerprint, product, environment, module, component, severity, category, title, description, first/last seen, occurrence count, detection source, error reference, status, assignee, escalation level, notification status, related incident.

**Lifecycle:** `new` → `acknowledged` → `investigating` / `in_progress` → `resolved` → `closed`. Also `suppressed` (for N hours) and `reopen`. Resolving requires a resolution note. Assign, escalate and note are available on any open incident. Invalid transitions are refused with 422. Every action is in the incident history and the audit log.

The incident list supports filtering (status, severity, environment, category, product, date range), text search, sorting (last seen, first seen, occurrences, severity) and pagination. Emails link to `#admin-settings/alerts/incident/INC-…`, which opens the incident directly.

### Deduplication and recurrence

The fingerprint is a hash of product, environment, category, module, component and either an explicit fingerprint key or the normalised title and error reference (numbers and IDs stripped). Repeats of an open incident increase its count and window count. A repeat after resolution opens a **new** incident linked to the old one ("recurred").

---

## 7. Detection

| Source | What is detected |
|---|---|
| Router shutdown handler | Fatal PHP errors (critical), 5xx responses (rule `http.5xx`), database unavailable |
| Router exception handler | Unhandled exceptions, classified: deadlock and lock wait (`db.deadlock`), database unavailable, authentication and storage failures (critical), schema mismatch (high), generic query failure (high), other exceptions (high) |
| Audit hook (`logAudit`) | Failed sign-ins and MFA by address (`auth.failed_login`), ROOT-area denials (`auth.root_denied`), permission denials (`auth.permission_denied`), reset abuse (`auth.reset_abuse`); security, RBAC, SSO and payment configuration changes are recorded as events |
| `jsonError` | Blocked cross-tenant access (`security.cross_tenant`) |
| Job queue | Permanently failed jobs (`jobs.failed`) |
| Payment webhooks | Invalid signatures (`payments.webhook_signature`), recording failures |
| Scheduler | Missed heartbeats, storage thresholds, slow database, queue delay, SMTP missing, failing jobs, TLS expiry (when `OXYFIT_HEALTH_TLS_HOST` is set; checked hourly) |
| Watchdog (dashboard and ingestion) | Cron stopped |
| Products | Signed reports from WWW, Docs and Legal |

When the database itself is down, signals go to a size-capped spool file (`backups/alerts/spool.jsonl`, or `OXYFIT_ALERT_SPOOL_DIR`) and are imported by the next scheduler run. `api/cron.php` also spools a critical "Database unavailable" signal when it cannot connect on an installed system.

### Rules and thresholds

Rules are edited in **Preferences**: enable or disable, severity, threshold count (1–10,000) and window (30 seconds to 7 days).

| Rule | Default |
|---|---|
| `auth.failed_login` | medium, 10 in 10 min |
| `auth.root_denied` | high, 5 in 10 min |
| `auth.permission_denied` | low, 20 in 10 min |
| `auth.reset_abuse` | medium, 10 in 15 min |
| `security.cross_tenant` | high, 3 in 10 min |
| `payments.webhook_signature` | medium, 5 in 15 min |
| `security.config_change` | info, 1 |
| `http.5xx` | medium, 3 in 10 min |
| `db.deadlock` | medium, 3 in 10 min |
| `jobs.failed` | medium, 3 in 60 min |

Infrastructure thresholds (disk warning and critical percentages, queue backlog, notification delay, TLS warning days, cron staleness, slow database) are in **Preferences → Thresholds**. No metric is invented: anything the host cannot measure is shown as unknown.

---

## 8. Severity routing

| Severity | Default delivery | Cooldown | Escalates after |
|---|---|---|---|
| Critical | Immediate, always (cannot be changed) | 15 min | 15 min |
| High | Immediate | 30 min | 60 min |
| Medium | After 3 occurrences | 60 min | 4 h |
| Low | Daily digest | — | — |
| Info | Dashboard only | — | — |

- **Escalation:** an incident still `new` after the escalation time is raised one level (maximum 3 by default) and emailed again, including escalation-scope recipients. Acknowledging stops escalation.
- **Recovery:** resolving a critical or high incident that was emailed sends a recovery notice.
- **Quiet hours:** defer non-critical emails until the window ends. Critical is never deferred.
- **Maintenance windows:** hold non-critical emails for the listed products.
- **Suppression rules:** match by product, category or title text, optionally until a date; matching incidents stay on the dashboard without email.
- **Digests:** daily summary (default 09:00) and weekly summary (default Monday 09:00).

---

## 9. Environment isolation

Core's environment comes from `OXYFIT_ALERT_ENVIRONMENT` (else `OXYFIT_ENV`; `test` maps to `qa`). By default **only production emails**. Staging, QA, demo and development incidents are recorded with notification status `environment_muted`. ROOT can enable staging or QA in Preferences; use environment-scoped recipients so production contacts do not receive them. Product signing secrets are issued per product **and** environment, so a demo secret cannot submit production events.

---

## 10. Notification queue

- **Idempotent:** every message has a dedupe key (for example `inc:INC-…:new`, `inc:INC-…:esc1`, `form:sub_…:admin`); enqueuing twice returns the existing message.
- **Locking:** one worker at a time (`notify_worker` lock, 5 minutes); each row is claimed atomically.
- **Retries:** exponential backoff from the configured base (default 60 s), ±20% jitter, capped at 6 hours, up to the configured maximum attempts (default 5). Permanent failures are not retried.
- **Outage handling:** the first connection-level failure stops the batch so a dead server is not hammered.
- **Interrupted workers:** rows left in `sending` for 10 minutes are returned to `pending` (at-least-once delivery).
- **Expiry:** messages are never sent after their expiry.
- **Immediate send:** critical and high alerts and form emails are sent right after the HTTP response under PHP-FPM; otherwise the next cron run sends them.
- **ROOT actions:** process now, retry failed, expired or cancelled messages, cancel pending ones.

---

## 11. Cross-product reporting (WWW, Docs, Legal)

### Protocol

`POST /api/alerts/ingest` with JSON body and headers:

| Header | Value |
|---|---|
| `X-OxyFit-Product` | `www`, `docs`, `legal` (or another registered key) |
| `X-OxyFit-Environment` | `production`, `staging`, `qa`, `demo`, `development` |
| `X-OxyFit-Timestamp` | Unix seconds; must be within ±300 s |
| `X-OxyFit-Nonce` | 16–64 characters `[A-Za-z0-9_-]`, single use |
| `X-OxyFit-Signature` | hex `HMAC-SHA256(secret, timestamp \n nonce \n product \n environment \n sha256(body))` |

**Payload types:**

- `heartbeat`: `status` is ok, degraded or down; optional `responseMs` and `checks`.
- `event` and `security`: `title`, `severity`, `category`, `description`, `module`, `component`, `errorRef`, `fingerprintKey`.
- `recovery`: the original `title` or `fingerprintKey`.
- `deployment`: `status` succeeded or failed, plus `version`.

**Checks, in order:** per-IP rate limit (600/min) → size (64 KB, 413) → headers (400) → timestamp (401) → registered product with a secret (401) → signature (401) → per-product rate limit (240/min) → nonce replay (409) → JSON → payload product and environment must match the signed headers (400). Rejections are logged as `ingest_rejected` events without the body.

### Setting up a product

1. In **Products**, choose the product and environment and click **Issue secret** (needs the ROOT password). The secret is shown once; only an encrypted copy is stored. Issuing again revokes the old secret.
2. On the product host, set these environment variables, or put them in an untracked `alert_config.php` next to `_alert_client.php` that returns an array with the same keys. `alert_config.php` is gitignored.

   ```
   OXYFIT_ALERT_ENDPOINT=https://<core-host>/api/alerts/ingest
   OXYFIT_ALERT_PRODUCT=www
   OXYFIT_ALERT_ENVIRONMENT=production
   OXYFIT_ALERT_SECRET=<issued secret>
   ```

3. Schedule the heartbeat every 5 minutes (expected intervals: WWW, Docs and Legal 10 minutes, Core 5 minutes):

   ```
   */5 * * * * php /path/to/site/heartbeat.php www >> /var/log/oxyfit-heartbeat.log 2>&1
   ```

   The exit code is 0 when reported, 1 when reporting failed, and 2 when not configured. The script refuses to run over the web. It checks that `index.php`, `content/` and `assets/` are readable, checks disk usage, and optionally times `OXYFIT_ALERT_SELF_URL`.

The front controllers (`public/_layout.php`, `public/docs/index.php`, `legal/index.php`) install the reporter, which sends uncaught exceptions, fatal errors and 5xx responses (except planned 503s). When not configured it does nothing. It never throws, uses short timeouts, sends after the response where PHP-FPM allows, and caps reports at 30 per minute per host.

---

## 12. Form response emails

When a dynamic form is submitted, the administrator email is built from that form's own schema:

- Page headings, section headings and field labels in schema order. Fields that were hidden by conditions or left empty are omitted.
- Option labels, not raw values. Yes/no, dates, ratings and repeatable fields are formatted. Typed signatures show the signed name; drawn signatures say they are viewable in OxyFit.
- **Attachments are never embedded.** Each file is a signed link to `/api/forms/attachment?t=…` that expires after 7 days. The link itself never serves the file: a visitor without a session is sent to OxyFit to sign in, and a signed-in user is redirected to the normal download, which rechecks permission and tenant.
- Submission details (form, version, submission ID, time, respondent, branch, organisation) and a **View submission** button that opens `#forms/submission/<formId>/<submissionId>`.
- Every value is HTML-escaped and long values are truncated. There is always a plain-text part. The footer reads "OxyFit Management Portal ERP • Automated Notification".

**Per-form settings** (Forms → a form → **Notifications**): enable or disable, TO, CC and BCC (up to 20 each, validated), attachment links on or off, and respondent confirmation on or off. Only ROOT may also route responses to the platform alert recipients. Defaults: enabled, sent to the form's notify email.

Every outcome is logged on the submission: `notification_queued`, `notification_sent`, `notification_failed`, `notification_disabled` or `notification_skipped`. The respondent's own confirmation still goes through the existing messaging path, which enforces contact consent. ROOT can switch all form response emails off platform-wide in Preferences. Form emails use the organisation's own active SMTP profile when it has one; otherwise they use the platform SMTP.

---

## 13. Templates

28 templates: the 27 required ones plus `smtp_test`. They cover critical, high and medium incidents; the low digest; application unavailable and recovered; database unavailable and recovered; SMTP failure; queue failure; job failure; cron failure; security incident; suspicious authentication; payment integration and webhook failures; file upload failure; storage warning; TLS expiry; heartbeat missed; product recovered; deployment failed and completed; form response; form processing failure; and daily and weekly summaries.

- **Branding:** primary `#DA092D`, secondary `#0F172B`, corner radius at most 10 px, and a table layout that works in mail clients and on phones.
- **Severity badge** and key facts table; the button appears only for http(s) links.
- **Subjects** are single-line and at most 200 characters. They carry the title and incident ID, never descriptions or personal data.
- **ROOT can customise** the subject and introduction of each template with `{{variables}}`. Variables whose names contain password, secret, token or API key are refused. Save is enabled only after a preview of the exact draft, which renders in a sandboxed frame. **Reset** restores the default.

---

## 14. Preferences

- **Global and per-scope switches:** global on/off; per environment, category and product; recovery, deployment and form-response notifications.
- **Timing:** per-severity mode, confirmation count, cooldown and escalation time; escalation on/off and maximum level; daily and weekly digests; quiet hours.
- **Exceptions:** maintenance windows and suppression rules.
- **Thresholds and rules:** infrastructure thresholds and the detection rules.

Only ROOT can change these. Organisation administrators cannot see or change platform alerting; they manage only their own forms' notification settings.

---

## 15. Database

| Table | Purpose |
|---|---|
| `system_smtp_config` | The single platform SMTP configuration (encrypted password) |
| `system_notification_recipients` | Recipients, type and scope |
| `system_notification_queue` | Messages, status, attempts, retry time, dedupe key, expiry |
| `system_notification_deliveries` | Every SMTP attempt and the server's answer |
| `system_notification_templates` | ROOT template overrides |
| `system_notification_preferences` | Policy (JSON) |
| `system_notification_settings` | Internal state (seeded flags, scheduler runs) |
| `system_notification_audit_logs` | Alerting audit trail |
| `system_alert_incidents` | Incidents |
| `system_alert_events` | Incident history and ingestion rejections |
| `system_alert_products` | Products per environment, encrypted signing secret, last heartbeat |
| `system_alert_heartbeats` | Heartbeat history |
| `system_alert_ingest_nonces` | Replay protection |
| `system_alert_rules` | Rule overrides |
| `system_alert_locks` | Worker and scheduler locks |
| `form_notification_settings` | Per-form recipients and switches |

Migrations are additive (`CREATE TABLE IF NOT EXISTS`, indexed on status, time, fingerprint, dedupe key and product), run on SQLite, MySQL 8 and MariaDB 10.6, and delete nothing.

**Retention:**

- Finished queue rows: kept for the configured number of days (default 14).
- Delivery log: 90 days.
- Heartbeats: 14 days.
- Nonces: until expiry.
- Incidents, events and audit entries: not deleted automatically.

---

## 16. API

All endpoints except ingestion require a ROOT session. They are CSRF-protected like the rest of the API and audited. An optional `OXYFIT_ALERT_ROOT_USERS` (comma-separated usernames) restricts them further.

| Method and path | Purpose |
|---|---|
| `GET /api/alerts/overview` | Cards, open counts, queue, SMTP, scheduler |
| `GET`/`PUT /api/alerts/smtp` | Configuration; password field `smtpPassword`; step-up for credential changes |
| `POST /api/alerts/smtp/sending` | Enable or disable sending |
| `POST /api/alerts/smtp/test-connection`, `/validate-sender`, `/test-email` | Tests; 10 per 5 minutes |
| `GET`/`POST /api/alerts/recipients`, `PUT`/`DELETE /api/alerts/recipients/{id}`, `POST …/{id}/verify` | Recipients |
| `GET`/`POST /api/alerts/products`, `PUT …/{id}`, `POST …/{id}/rotate-secret` | Products and secrets (step-up) |
| `GET /api/alerts/incidents`, `GET …/{INC-id}`, `POST …/{INC-id}/{action}` | Incidents and lifecycle |
| `GET /api/alerts/queue`, `POST …/process`, `POST …/{id}/retry`, `POST …/{id}/cancel`, `GET /api/alerts/deliveries` | Queue |
| `GET /api/alerts/templates`, `POST …/{key}/preview`, `PUT`/`DELETE …/{key}` | Templates |
| `GET`/`PUT /api/alerts/preferences`, `PUT /api/alerts/rules/{key}` | Preferences and rules |
| `GET /api/alerts/audit`, `POST /api/alerts/run-checks` | Audit trail, manual scheduler run |
| `POST /api/alerts/ingest` | Public, HMAC-signed product reports |
| `GET`/`PUT /api/forms/notification-settings?formId=` | Per-form settings (forms view/edit permission, own organisation and branch) |
| `GET /api/forms/attachment?t=` | Signed attachment link (redirects only) |

Errors: 404 for unknown items, 422 for validation, 500 with a generic message for server faults (details only in the server log).

---

## 17. Cron

`api/cron.php`, scheduled every minute, runs the alert scheduler after its other tasks, including in maintenance mode. The scheduler is lock-protected and idempotent. Steps:

1. Import the spool.
2. Detect missed heartbeats.
3. Run internal checks.
4. Escalate.
5. Send digests.
6. Process the queue (up to 50 messages).
7. Apply retention.

Cron complements immediate reporting; it does not replace it. Fatal errors, exceptions and critical alerts are recorded when they happen.

```
* * * * * php /path/to/oxyfit/api/cron.php >> /var/log/oxyfit-cron.log 2>&1
```

---

## 18. Security summary

- **Secrets:** nothing is hardcoded or committed. The SMTP password and product secrets are stored encrypted, are never returned by APIs and are never logged. Error text is redacted before it reaches incidents or emails.
- **Access:** ROOT-only management with step-up for credentials and secrets. Organisation administrators are refused (403) and repeated attempts become a security incident. Per-form settings check organisation and branch.
- **Ingestion:** HMAC-SHA256 signatures, ±5-minute timestamps, single-use nonces, size and rate limits, per-environment secrets.
- **Email content:** escaped values, header-injection-proof subjects, no embedded attachments, no personal data in subjects, and BCC never appears in headers.
- **Sender:** never spoofed; a refused sender is reported, not worked around.

---

## 19. Testing

`tests/test_alerting.php` (93 assertions) runs a real Core server and `tests/lib/smtp_sandbox.php`, a loopback-only SMTP server. The sandbox supports AUTH LOGIN and AUTH PLAIN, can refuse senders (553), reject recipients (550), return temporary failures (451) and refuse STARTTLS, and saves each accepted message to disk. Loopback SMTP is allowed only when `OXYFIT_SMTP_ALLOW_LOOPBACK=1`, which only the tests set.

Covered:

- **Installation:** first-run defaults; login without SMTP.
- **Access and secrets:** access control; encrypted storage and step-up; no secret leaks across APIs, database tables, logs and emails.
- **SMTP:** connection, authentication, DNS, port and TLS failure classification; sender authorisation; recipient rejection; test email headers and parts.
- **Engine:** critical, high, medium, low and info routing; deduplication; recurrence; demo and QA isolation; environment-scoped recipients; quiet hours; maintenance windows; suppression; escalation and acknowledgement; recovery notices; incident lifecycle, filtering and pagination.
- **Queue:** backoff bounds, idempotency, temporary and permanent failures, exhaustion, interrupted workers, locking, expiry, SMTP outage and recovery without loops, retry and cancel.
- **Ingestion:** signature, replay, timestamp, unknown product, cross-environment, mismatch, tampering, oversize, invalid JSON, events, recovery, security, deployment, missed and resumed heartbeats; the WWW client and heartbeat script against Core; identical copies across sites.
- **Detection:** spool import, exception classification, failed sign-in threshold, webhook signatures, job failures, cron scheduler and lock.
- **Templates:** all templates, escaping, preview, save, reset, credential-variable refusal.
- **Forms:** schema-driven content, escaping, hidden fields, pages, signatures, signed and expiring attachment links, TO/CC/BCC delivery, disabled notifications, cross-tenant refusal.

### Verification levels

| Level | Status |
|---|---|
| Unit-tested | Yes (classification, backoff, fingerprints, templates, tokens) |
| Integration-tested | Yes (HTTP API against a real server and database on SQLite, MySQL 8 and MariaDB 10.6) |
| Sandbox-tested | Yes (real SMTP dialogue with the local sandbox) |
| Real-mailbox verified | **No.** No message was sent to `mail.oxyfit.org` or any real mailbox |
| Production verified | **No** |

To reach real-mailbox verification:

1. Rotate the password.
2. Enter it in the SMTP tab.
3. Run **Test connection**, then **Validate sender**.
4. Run **Send test email** to `sumit.kumawat@oxyfit.org`.
5. Confirm the message arrived, including in spam folders.

---

## 20. Troubleshooting

| Symptom | Check |
|---|---|
| SMTP card unknown | No test or delivery yet: run **Test connection** |
| `authentication` | Username and password; re-enter the password after rotation |
| `sender_rejected` | Authorise `noreply@oxyfit.org` for `enquiry@oxyfit.org`, or change the From address |
| `tls` on port 465 | Encryption must be SSL/TLS (implicit). Use STARTTLS only on 587 |
| `dns` / `connection` | Hostname, firewall egress to port 465, provider blocks |
| Messages stay pending | SMTP not ready or disabled; cron not running (cron card) |
| No emails from staging or demo | By design; enable the environment in Preferences |
| Product card unknown | Secret not issued, reporter not configured, or heartbeat cron missing |
| Ingestion 401 | Wrong secret or environment, clock skew over 5 minutes, or product not registered for that environment |
| Ingestion 409 | Nonce reused (retries must use a new nonce) |
| Form email missing | Form notifications disabled, no recipients, platform switch off (see submission events) |
| Attachment link says expired | Links last 7 days; open the submission in OxyFit |
