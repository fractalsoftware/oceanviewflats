# Admin Notification Routing, RBAC-Scoped Dispatch, and Digest Architecture

## Status

Accepted (Complements [ADR 0005](0005-admin-interface-architecture-and-subdomain-isolation.md), [ADR 0008](0008-automated-condominium-clearance-sync.md), [ADR 0011](0011-reservation-lifecycle-engine.md), [ADR 0012](0012-personal-data-protection-and-ley-1581-compliance.md), and [ADR 0013](0013-fontur-parafiscal-contribution-and-expense-sync.md))

## Context

Previously, OceanViewFlats routed all administrative host emails to a single `RECIPIENT_EMAIL` environment mailbox while leaving critical operational and financial signals passive on the **Admin Console** **Dashboard Hub** or completely silent in server logs (**Condominium Clearance Sync** failures, **Channel Sync** `degraded`/`error` transitions, **Resurrection Defense** hits, webhook anomalies, automated refunds/cancellations, email fulfillment failures, and **Admin User** lockouts). Meanwhile, the **Admin Console** enforces strict role-based access control across `superadmin`, `admin`, `manager`, and `viewer` accounts—restricting **Financial Reports**, **Parafiscal Settlements**, and **Audit Logs** exclusively to privileged (`admin`, `superadmin`) operators—and [ADR 0012](0012-personal-data-protection-and-ley-1581-compliance.md) mandates PII masking across all secondary email sinks.

Routing proactive digests, real-time incident alerts, and unified transactional host notices directly to **Admin Users** across three separate execution surfaces (public API endpoints, the isolated **Admin Console**, and cPanel CLI cron jobs) requires permanent architectural invariants around RBAC boundaries, anti-fatigue deduplication, fallback safety, and privacy compliance.

## Decision

### 1. Per-Admin User RBAC-Scoped Dispatch & Five Notification Categories
- **Individual Delivery**: Every **Admin Notification** is dispatched individually per eligible active **Admin User** (`is_active = 1`) rather than via shared `To:`/`CC:` headers.
- **Send-Time Role Ceilings**: Eligibility is re-evaluated at send-time against each user's current role and active status (preventing stale preference rows from leaking data after role demotion or deactivation). Missing **Notification Preferences** default to **ON** for all categories permitted by the user's role ceiling and **OFF** for `viewer`:
  1. **Operational Digest** (`superadmin`, `admin`, `manager`)
  2. **Immediate Operational Alerts** (`superadmin`, `admin`, `manager`)
  3. **Transactional Host Notices** (`superadmin`, `admin`, `manager`)
  4. **Financial & Parafiscal Reports** (`superadmin`, `admin` only)
  5. **Payment & Security Anomalies** (`superadmin`, `admin` only)
- **Per-Recipient Digest Filtering**: When assembling the daily **Operational Digest**, privileged **Operational Alerts** (`PENDING_PARAFISCAL_SETTLEMENT`) are included only for `admin`/`superadmin` recipients with Category #4 enabled. If a recipient's filtered digest has zero trigger-worthy items, delivery is suppressed for that recipient.

### 2. Unification of Transactional Host Notices & `RECIPIENT_EMAIL` Emergency Fallback
- All transactional host communications—Contact **Inquiries** (`contact-processor.php`), **Pending Reservation** holds, **Reservation Confirmations**, **Registry Reports**, and **Cancellation Notices**—resolve recipients from active, subscribed `superadmin`, `admin`, and `manager` **Admin Users**.
- `RECIPIENT_EMAIL` is demoted strictly to an **emergency fallback** for non-privileged categories (`operational_digest`, `immediate_operational_alerts`, `transactional_host_notices`) invoked only when zero eligible **Admin Users** resolve or when database lookup is unavailable (never double-sending alongside resolved **Admin Users**). Privileged-only categories (`financial_parafiscal_reports`, `payment_security_anomalies`) fail closed with zero recipients rather than leaking to `RECIPIENT_EMAIL`.
- Manual registry entry in the **Admin Console** (`completeRegistryManually`) remains silent for host **Registry Reports**.

### 3. Scheduled Digests, Quiet-Day Policy & Anti-Fatigue Rules
- **Single Scheduled CLI Entrypoint**: Scheduled digests run via one cPanel Pattern A CLI script (`scripts/send-admin-notifications.php`) evaluating all business windows in `America/Bogota` (COT):
  - **Operational Digest** (`07:00` COT daily): Triggers only when a **Check-in Date**, **Check-out Date**, **Turnover Indicator**, or starting **Maintenance Block** falls in Today + Tomorrow (48h), OR an active trigger-worthy **Operational Alert** / unhealthy **Channel Sync** exists. Includes a compact Days `+2..+6` outlook when sent. `WARNING`/`CRITICAL` alerts repeat daily until resolved or globally dismissed (`operational_alert_dismissals`); `INFO` alerts trigger on first detection only until escalating or riding along.
  - **Monthly Financial Digest** (`1st of month, 08:00` COT): Dispatches a self-contained HTML executive summary of `last_month`'s **Financial Report** (portfolio + per-**Property** KPIs, MoM deltas, **Expense Category** and **Booking Source** splits, unpriced **External Reservations**, and **Parafiscal Settlement** status/countdown/variance) with authenticated deep links and no CSV attachments.
- **Immediate Alert Anti-Storm Controls**:
  - **Channel Sync** (evaluated inline during the 15-minute `sync-channels.php` run): alerts immediately on `error`; alerts on `degraded` only after 2 consecutive failures (~30 min); enforces a 6-hour cooldown while continuously failing; sends a recovery notice upon returning to `healthy`.
  - **Webhook Security Anomalies**: throttled to at most 1 alert per anomaly type per hour with incident count.
  - **Admin User Login Lockouts**: throttled per locked user per lockout window.
  - **Reservation-Scoped Incidents** (**Condominium Clearance Sync** failure, **Resurrection Defense** hit, automated/external refunds, email fulfillment failure): deduplicated once per distinct incident/event ID.
  - Automatic expiration of unpaid **Pending Reservations** (30m hold / 72h **Cash Voucher**) remains silent.

### 4. Privacy & ADR 0012 Boundary
- All **Admin Notifications** are English-only in v1, mask guest email, phone, and document numbers via `PiiMasker`, and link to authenticated `admin.oceanviewflats.com` routes.
- **Plaintext Smart-Lock PIN Exception**: The temporal **Access Credential** PIN is permitted **exclusively** inside the real-time **Registry Report** email to support physical lock programming; it is strictly prohibited in **Operational Digests** and all other **Admin Notifications**.
- **Stateless Inquiry Exception**: Contact **Inquiry** emails retain the **Site Visitor**'s reply contact details because **Inquiries** are not persisted in MySQL.

### 5. Idempotency, Failure Isolation & PII-Free Delivery Ledger
- Every attempted **Admin Notification** is recorded in a PII-free `admin_notification_deliveries` table keyed by `(dedupe_key, recipient_scope)` (using non-NULL scopes such as `user:<id>`, `fallback`, or `system` for MySQL NULL-safe uniqueness) to guarantee idempotency across cron retries, webhook replays, and cooldown windows.
- Delivery failures are isolated per recipient (one bad address never aborts remaining recipients) and never trigger recursive email-failure alerts.
- **Notification Preference** edits and manual test dispatches via `/notifications` are recorded in the immutable **Audit Log** (`admin_audit_logs`).

## Considered Options

- **Keep Single `RECIPIENT_EMAIL` Shared Mailbox**: Rejected because adding operational managers or separating privileged financial/security visibility from day-to-day stay coordination is impossible with one mailbox, and forces operators to manually forward operational alerts.
- **Send One Multi-Recipient `To:`/`CC:` Email per Event**: Rejected because it prevents per-recipient RBAC filtering of **Operational Digests** (leaking **Parafiscal Settlement** alerts to `manager` users), exposes operator email addresses to peers, and breaks per-recipient idempotency tracking.
- **Redact Smart-Lock PIN from Registry Report Emails**: Rejected because immediate physical lock programming upon guest registration is a time-sensitive operational step and `manager` roles already hold read visibility to `door_code` in the **Admin Console**.
- **Attach Raw Financial CSV Exports to Monthly Financial Digests**: Rejected because unencrypted financial ledger attachments over plain SMTP/PHP `mail()` widen data-exfiltration risk and complicate MIME deliverability when authenticated one-click exports already exist in the **Admin Console**.

## Consequences

- **Database Dependency in `contact-processor.php`**: The public Inquiry endpoint must connect to MySQL to resolve subscribed **Admin Users**, with a strict try/catch fallback to `RECIPIENT_EMAIL` so database outages never drop prospective guest inquiries.
- **Consecutive Failure State for Channel Sync**: `ChannelSyncStatus` (or `channel_sync_status.json`) must track consecutive degraded attempts and last transition state so `sync-channels.php` can filter single transient blips and emit recovery notices deterministically.
- **Zero-PII Delivery History**: Storing masked recipient emails and generic subjects in `admin_notification_deliveries` gives `admin`/`superadmin` operators delivery visibility on `/notifications` without creating a new unencrypted guest-PII store under Law 1581.
