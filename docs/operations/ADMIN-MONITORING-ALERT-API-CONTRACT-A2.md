# Administration Monitoring & Alert Operations — API Contract and Persistence Design

**Status:** A2 contract/design frozen for implementation planning  
**Base:** `arna-api/main` at `5feb1cea267bc10e6c1a4004a19b566fcc70803e`  
**Branch:** `feat/admin-monitoring-alert-operations-2026-12-12`  
**Scope:** Tenant-scoped monitoring configuration, check history, stale evaluation, alert lifecycle/history, and notification delivery reliability. This document does not authorize production deployment or production migrations.

## 1. Existing contract reconciliation

The current API already provides:

- Public `GET /api/health`: basic application liveness/status only. It is not a tenant monitoring engine and must not be presented as a complete health history.
- Authenticated tenant notification inbox routes under `/api/notifications`.
- `NotificationService::publish()`: explicit-recipient validation against active tenant membership and inbox deduplication through `platform_notifications(tenant_id,user_id,dedupe_key)`.
- Existing tenant context and membership middleware, permission middleware, Laravel scheduler, and queue infrastructure.

The current notification inbox is not a delivery engine. No durable channel-delivery queue, retry history, cooldown policy, or delivery-attempt audit contract was identified. No monitoring configuration, check history, alert lifecycle, or alert-history API contract was identified.

## 2. API contract

All routes below are authenticated with Sanctum, password-change enforcement, active tenant membership, and their route-specific monitoring permissions. The Admin application gate is intentionally not a parent API requirement: a caller granted a specific monitoring module permission may use that module without receiving `app.admin.access`. Tenant identity is taken exclusively from the established tenant context; clients cannot supply a tenant ID to widen scope. Every query and mutation must constrain `tenant_id` to that context.

### 2.1 Read monitoring overview

`GET /api/admin/monitoring`  
Permission: `monitoring.view`

Returns:
- `data.tenant_id`
- `data.generated_at` (ISO-8601 UTC)
- `data.overall_status`: `healthy | degraded | unhealthy | unknown`
- `data.monitors[]`: `monitor_key`, localized `name`, `enabled`, `status`, `last_checked_at`, `next_check_at`, `stale_after_seconds`, `is_stale`, `last_duration_ms`, `last_summary_code`
- `data.counts`: current healthy/degraded/unhealthy/unknown/stale monitor counts and open/acknowledged alert counts.

A monitor with no completed check is `unknown`, never healthy. Staleness is derived from the configured stale threshold and last successful/attempted check timestamp; it is not a stored boolean that can drift independently.

### 2.2 Configuration

`GET /api/admin/monitoring/configurations`  
Permission: `monitoring.view`

`PUT /api/admin/monitoring/configurations/{monitorKey}`  
Permission: `monitoring.manage`

PUT accepts only:
- `enabled`: boolean
- `interval_seconds`: integer, 60–86400
- `timeout_seconds`: integer, 1–30 and less than interval
- `stale_after_seconds`: integer, at least interval and no more than 7 days
- `thresholds`: monitor-specific validated object; unknown keys rejected.

The server owns the monitor registry and allowed threshold schema. Clients cannot register arbitrary monitor keys, URLs, commands, SQL, callback paths, or probe code. Updates increment `config_version`, record `updated_by`, and recalculate `next_check_at`. A disabled monitor has no next scheduled check. Configuration changes are audited.

### 2.3 Check history

`GET /api/admin/monitoring/checks?monitor_key=&status=&from=&to=&per_page=&page=`  
Permission: `monitoring.view`

Returns a tenant-scoped paginated collection, newest first. Each item contains:
- `id`, `monitor_key`, `status`, `checked_at`, `duration_ms`
- `summary_code` (stable machine-readable code)
- `details` (strictly allowlisted, redacted diagnostic fields)
- `config_version`, `correlation_id`.

No credentials, tokens, connection strings, raw exception traces, SQL bindings, or secret-bearing response bodies may be returned.

Check execution is internal/scheduled, not an unauthenticated public API action. A manual “run check now” route is out of this first increment unless separately approved; no public endpoint may trigger arbitrary probes.

### 2.4 Alerts and state history

`GET /api/admin/monitoring/alerts?status=&severity=&monitor_key=&from=&to=&per_page=&page=`  
Permission: `monitoring-alert.view`

`GET /api/admin/monitoring/alerts/{alertId}`  
Permission: `monitoring-alert.view`

`GET /api/admin/monitoring/alerts/{alertId}/events`  
Permission: `monitoring-alert.view`

`POST /api/admin/monitoring/alerts/{alertId}/acknowledge`  
Permission: `monitoring-alert.manage`

`POST /api/admin/monitoring/alerts/{alertId}/resolve`  
Permission: `monitoring-alert.manage`

Alert statuses: `open | acknowledged | resolved`; severities: `info | warning | critical`. Acknowledge and resolve are idempotent for the same target state. A resolved fingerprint may reopen on a subsequent qualifying incident, but must append a new immutable event and preserve the earlier event history. Every transition records actor, prior state, new state, timestamp, and optional bounded reason. No hard deletion.

### 2.5 Notification delivery history

`GET /api/admin/monitoring/notification-deliveries?status=&channel=&from=&to=&per_page=&page=`  
Permission: `notification.delivery.view`

Returns delivery status, channel, recipient user reference, notification reference, attempt count, next retry time, sent time, sanitized last error code, and attempt summaries. It never returns raw destination addresses or provider credentials. Delivery history is tenant-scoped and read-only in this increment.

### 2.6 Response and error conventions

Success uses the repository's canonical API envelope with `data`, request ID, and timestamp. Paginated endpoints retain Laravel pagination metadata in the established response shape. Validation returns 422 with field errors; missing tenant context returns the existing tenant-context error; unauthenticated returns 401; authenticated but unauthorized returns 403; cross-tenant or unknown resource lookup returns 404 to avoid resource disclosure; transient storage/provider failures are represented as unavailable/503 rather than empty or healthy data.

All timestamps are ISO-8601 UTC. UI may localize presentation to Africa/Addis_Ababa; persistence remains UTC.

## 3. Permission catalogue

Add tenant-scoped permission slugs (stable API authorization identifiers):

| Permission | Purpose |
|---|---|
| `monitoring.view` | Read overview, configuration, check history |
| `monitoring.manage` | Update allowed monitoring configuration |
| `monitoring-alert.view` | Read alerts and immutable state history |
| `monitoring-alert.manage` | Acknowledge and resolve alerts |
| `notification.delivery.view` | Read tenant delivery and attempt history |

Each route requires its dedicated monitoring permission; no route relies on `app.admin.access` as a blanket prerequisite. No platform-global permission bypasses tenant context. Tests must prove denial without each permission, 401/403 distinctions, and tenant A cannot read, update, acknowledge, resolve, or enumerate tenant B records by guessed IDs or query filters.

## 4. Persistence design

Use additive Laravel migrations with foreign keys and explicit indexes. Tenant-owned rows use `foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete()`; actor/user references follow established user FK conventions. Never alter or repurpose `platform_notifications` as a monitoring table.

### 4.1 `tenant_monitoring_configurations`

- `id` bigint primary key
- `tenant_id` FK
- `monitor_key` varchar(100)
- `enabled` boolean default true
- `interval_seconds` unsigned integer
- `timeout_seconds` unsigned small integer
- `stale_after_seconds` unsigned integer
- `thresholds` JSON nullable
- `config_version` unsigned integer default 1
- `last_scheduled_at`, `next_check_at` nullable timestamps
- `updated_by` nullable user FK
- timestamps
- unique `(tenant_id, monitor_key)`; index `(enabled,next_check_at)`.

The monitor registry is code-owned and versioned. Tenant configuration can enable/disable and tune only supported settings. Do not store arbitrary URLs, shell commands, SQL, secrets, or provider credentials in thresholds.

### 4.2 `monitoring_checks` (append-only)

- UUID primary key
- `tenant_id` FK, `monitor_key` varchar(100)
- `status` varchar(16): healthy/degraded/unhealthy/unknown
- `checked_at` timestamp, `duration_ms` unsigned integer nullable
- `summary_code` varchar(120), `details` JSON nullable (allowlisted/redacted)
- `config_version` unsigned integer, `correlation_id` UUID nullable
- `created_at` timestamp
- indexes `(tenant_id,monitor_key,checked_at)`, `(tenant_id,status,checked_at)`.

No updated_at. Check rows are immutable evidence. Retention/partitioning is a later operational policy; do not silently prune evidence in the first increment.

### 4.3 `monitoring_alerts` (current projection)

- UUID primary key
- `tenant_id` FK, `monitor_key` varchar(100)
- `fingerprint` char(64), `severity` varchar(16), `status` varchar(16)
- localized `title` JSON, `summary` JSON nullable
- `first_seen_at`, `last_seen_at` timestamps, `occurrence_count` unsigned integer
- `last_check_id` nullable UUID reference to monitoring_checks
- `acknowledged_by`, `acknowledged_at`, `resolved_by`, `resolved_at` nullable
- timestamps
- unique `(tenant_id,fingerprint)`; indexes `(tenant_id,status,severity,last_seen_at)` and `(tenant_id,monitor_key,status)`.

Fingerprint is a deterministic hash of monitor key + stable condition code + normalized resource identity (never secrets or volatile values). Repeated occurrences update the current projection under row lock and increment occurrence_count; each lifecycle transition is appended separately.

### 4.4 `monitoring_alert_events` (append-only state history)

- UUID primary key, `tenant_id` FK, `alert_id` UUID FK
- `event_type` varchar(32): opened/occurred/acknowledged/reopened/resolved
- `from_status`, `to_status` nullable varchar(16)
- nullable `actor_id` user FK (null for system transitions)
- `reason_code` varchar(120) nullable, `metadata` JSON nullable (redacted)
- `occurred_at` timestamp
- indexes `(tenant_id,alert_id,occurred_at)`, `(tenant_id,event_type,occurred_at)`.

This table is the authoritative audit history; current alert fields are a query projection only.

### 4.5 `notification_delivery_policies`

- bigint primary key, `tenant_id` FK
- `category` varchar(64), `channel` varchar(32) (initial adapters: database and email)
- `enabled` boolean, `cooldown_seconds` unsigned integer default 0
- `max_attempts` unsigned small integer (bounded 1–10)
- `retry_base_seconds` unsigned integer (bounded)
- timestamps
- unique `(tenant_id,category,channel)`.

No webhook/SMS/push provider is activated by this increment. Email delivery is enabled only when an existing configured mail transport is available; otherwise the delivery is marked unavailable/failed with a safe code, never silently “sent”.

### 4.6 `notification_deliveries` (durable outbox/current state)

- UUID primary key, `tenant_id` FK
- `platform_notification_id` UUID FK to `platform_notifications`
- `user_id` FK, `event_key` varchar(120), `channel` varchar(32)
- `status` varchar(16): pending/processing/retry/sent/failed/suppressed
- `dedupe_key` varchar(160) nullable
- `attempt_count` unsigned small integer, `max_attempts` unsigned small integer
- `next_attempt_at` nullable timestamp, `cooldown_until` nullable timestamp
- `locked_at` nullable timestamp, `lease_token` UUID nullable
- `sent_at` nullable timestamp, `provider_reference` varchar(160) nullable
- `destination_ciphertext` text nullable (encrypted at application layer; never returned by API)
- `last_error_code` varchar(120) nullable (sanitized; no raw provider exception)
- timestamps
- unique `(platform_notification_id,channel)`; indexes `(status,next_attempt_at)`, `(tenant_id,user_id,created_at)`, `(tenant_id,status,created_at)`.

One notification creates at most one delivery per channel. A unique key and transactional insert make enqueue idempotent. Delivery rows are not deleted when retries fail.

### 4.7 `notification_delivery_attempts` (append-only)

- UUID primary key, `tenant_id` FK, `delivery_id` UUID FK
- `attempt_number` unsigned small integer, `outcome` varchar(16): sent/retryable_failure/permanent_failure/suppressed
- `started_at`, `finished_at` timestamps, `duration_ms` unsigned integer nullable
- `error_code` varchar(120) nullable, `provider_reference` varchar(160) nullable
- `created_at` timestamp
- unique `(delivery_id,attempt_number)`; index `(tenant_id,delivery_id,created_at)`.

Attempt rows contain sanitized codes only. Never store provider secrets, raw payloads, full destination addresses, or raw exception messages.

## 5. Execution, stale evaluation, deduplication and retry semantics

### Monitoring scheduler
- A scheduler scans enabled configurations due at or before now, in bounded batches.
- Claim each due configuration atomically using row locking/conditional update and a lease; do not hold a DB transaction open during a probe.
- Execute only registered monitor implementations with fixed safe dependencies and configured timeout.
- Persist one immutable check row per completed attempt; update last/next scheduling timestamps using the configuration version observed by the claim.
- A configuration update racing with a running check must not overwrite the newer version or schedule.
- A monitor with no check is unknown; a check older than stale_after_seconds is stale. Scheduler failure is not a healthy check.
- Use Laravel scheduler overlap protection plus DB-level claim protection; application-level scheduler locks alone are insufficient for multiple workers.

### Alert lifecycle
- A deterministic fingerprint identifies one condition per tenant and monitor.
- On first qualifying condition: create alert + opened event in one transaction.
- On repeat while open/acknowledged: update last_seen_at and occurrence_count; append occurrence event only when meaningful transition/event policy requires it (not for every polling tick).
- On recovery: resolve alert and append resolved event.
- On renewed condition after resolution: reopen same fingerprint row and append reopened event; preserve all prior events.
- All state changes use transaction + row lock and enforce tenant scope.

### Notification delivery
- Notification inbox creation remains through the existing NotificationService and existing dedupe uniqueness.
- Enqueue channel deliveries transactionally with notification creation (or via after-commit dispatch with a durable outbox row written before commit).
- Deduplicate by notification ID + channel. Cooldown is evaluated per tenant/user/category/channel under a DB lock against recent successful delivery; suppressed deliveries are recorded and not retried.
- Worker claims pending/retry rows with a lease token and bounded batch; it does not hold a transaction during provider I/O.
- Retryable failures use exponential backoff with bounded jitter and max_attempts; permanent failures stop immediately. Exhaustion moves to failed.
- A worker lease timeout permits safe recovery of abandoned processing rows.
- Delivery is **at-least-once**, not exactly-once: provider adapters receive a stable idempotency key where supported. Do not promise exactly-once delivery for providers without idempotency support.
- Every attempt appends one attempt row; delivery status and next_attempt_at are updated transactionally.
- Cooldown, dedupe, retries and status changes must be concurrency-tested with MySQL.

## 6. Required implementation and acceptance tests

### API authorization and isolation
- Each permission independently gates its corresponding route.
- Missing permission returns 403; unauthenticated returns 401.
- Tenant A cannot list, inspect, mutate, acknowledge, resolve or infer Tenant B records using direct IDs, filters, pagination, or manipulated tenant headers.
- Inactive tenant membership cannot access any endpoint.
- Resource IDs are validated as UUIDs; cross-tenant resources return 404.
- No client-controlled tenant_id is accepted in write payloads.

### Monitoring correctness
- New/no-check monitor is unknown, not healthy.
- Fresh healthy/degraded/unhealthy state mapping.
- Stale threshold boundary and stale transition.
- Disabled monitor does not schedule; config bounds and unknown keys rejected.
- Configuration version race cannot clobber new config.
- Duplicate scheduler workers cannot claim the same due check.
- Alert open/occurrence/acknowledge/resolve/reopen event history is preserved and tenant-isolated.
- Redaction tests prove secrets, tokens, SQL and raw exceptions never leave API responses.

### Notification delivery correctness
- Existing inbox dedupe remains intact.
- Duplicate enqueue cannot create duplicate channel deliveries.
- Concurrent enqueue and cooldown checks are serialized correctly.
- Retryable vs permanent failure, bounded attempts, exponential backoff, exhaustion, lease expiry and recovery are covered.
- Attempt history is immutable and sanitized.
- Database inbox delivery remains available independently of external email provider health.
- Mail transport missing/unavailable is not represented as successful delivery.

### Quality gates before App integration
1. PHPUnit focused monitoring/alert/notification tests.
2. Full PHPUnit regression.
3. Clean-install MySQL migration test and all new unique/FK/index behavior.
4. Exact-SHA API verification, route contract and permission catalogue checks.
5. Scheduler/queue worker tests with deterministic clocks and simulated provider adapters.
6. API response contract snapshots and cross-tenant negative tests.

Only after these gates pass on the same exact API feature SHA may the App team begin Admin UI integration. No frontend route or API client should be implemented against this design alone.

## 7. Explicit exclusions and deployment boundary

- No public monitoring endpoints beyond the existing basic liveness endpoint.
- No arbitrary URL, shell, SQL, DNS, TLS, hosting, Plesk or external-provider probes.
- No production migration, seeding, scheduler activation, queue-worker activation, email dispatch, or provider configuration in this increment.
- No production deployment. The user retains Plesk manual deployment and production migration/seeding responsibility.
- No frontend implementation until API endpoints, response contracts, permissions, tenant isolation and MySQL tests pass on an exact SHA.
