# WP REST CRM Sync Bridge

[![CRM Sync Bridge checks](https://github.com/aa71200/wp-rest-crm-sync-bridge/actions/workflows/checks.yml/badge.svg)](https://github.com/aa71200/wp-rest-crm-sync-bridge/actions/workflows/checks.yml)

Two-way REST & webhook integration between WordPress users and an external CRM, paired with a React delivery log under **Tools > CRM Sync Bridge** so admins can inspect failures and retry outbound syncs without touching the database.

## How it works

```mermaid
flowchart LR
  CRM["External CRM"] -- "POST /crm-sync/v1/webhook/contact (HMAC + Timestamp)" --> V["Raw-body HMAC & 300s replay check"]
  V --> L["InnoDB event ledger (unique claim)"]
  L --> U["Update WP user meta & status"]
  WP["WP user register / update / manual retry"] --> Q["WP-Cron or REST + Idempotency-Key"]
  Q --> S["SSRF-checked HTTPS cURL (pinned public IPv4)"]
  S --> CRM
```

- **Inbound webhooks:** Signed with `X-WPRB-Timestamp` and hex `X-WPRB-Signature` (`HMAC-SHA256` over `timestamp.raw_body`). Signatures are checked on raw bytes before JSON parsing, and an InnoDB unique key prevents duplicate replays from re-applying changes.
- **SSRF-safe outbound sync:** Rejects non-HTTPS, non-443, and private/reserved DNS targets, disables redirects, and pins cURL to the validated public IPv4 address. Each outbound sync carries a per-event UUID `Idempotency-Key` so retries are safe.
- **React admin log:** Filterable event history (`direction`, `status`, pagination), one-click retry for failed outbound deliveries, and settings management.

## Example webhook payload

```bash
# Signature = HMAC-SHA256("<timestamp>.<raw_json_body>", WPRB_WEBHOOK_SECRET)
curl -X POST "https://example.com/wp-json/crm-sync/v1/webhook/contact" \
  -H "Content-Type: application/json" \
  -H "X-WPRB-Timestamp: 1764900000" \
  -H "X-WPRB-Signature: <hex_hmac_sha256>" \
  -d '{
    "event_id": "evt_crm_9012",
    "email": "buyer@example.com",
    "status": "qualified",
    "tags": ["Trial", "Enterprise"]
  }'
```

- Valid statuses: `lead`, `qualified`, `customer`, `inactive`.
- Unmatched emails return HTTP `202` without creating orphan users.

## REST endpoints

| Method & Route | Purpose | Auth |
| --- | --- | --- |
| `POST /crm-sync/v1/webhook/contact` | Receive signed CRM contact event | HMAC signature |
| `POST /crm-sync/v1/sync/user/{id}` | Push a WordPress user to the CRM | `manage_options` |
| `GET /crm-sync/v1/events` | Filter log (`direction`, `status`, `page`, `per_page`) | `manage_options` |
| `POST /crm-sync/v1/events/{id}/retry` | Retry a failed outbound delivery | `manage_options` |
| `GET /crm-sync/v1/users?search=…` | Search existing WordPress users | `manage_options` |
| `GET` / `POST /crm-sync/v1/settings` | Read or update connection settings | `manage_options` |

## Configuration & setup

1. Upload the release ZIP and activate on single-site WordPress `6.4+` with PHP `8.0+`.
2. Configure endpoint, allowlisted hostnames, and secrets under **Tools > CRM Sync Bridge**, or lock them via `wp-config.php` constants:
   - `WPRB_CRM_ENDPOINT`
   - `WPRB_CRM_API_KEY`
   - `WPRB_WEBHOOK_SECRET`
3. Optional: enable **Auto-sync on user profile update** to queue `wprb_async_user_sync` via WP-Cron on `user_register` and `profile_update`.
4. Daily cron marks stale attempts failed and prunes terminal rows past retention (30 days by default). Note: outbound transport expects direct public IPv4 cURL egress (not proxy-only or IPv6-only setups).

## Build & test

```bash
# Frontend assets & JS tests (Node 22.19+)
npm ci
npm run build
npm test -- --runInBand

# PHP lint, static analysis & integration tests
composer install
composer lint
composer analyse
```

For `composer test`, point `WPRB_TEST_CORE`, `WPRB_TEST_SUITE`, and `WPRB_TEST_DB` (plus `WPRB_TEST_DB_HOST`, `WPRB_TEST_DB_USER`, `WPRB_TEST_DB_PASSWORD`) at a disposable WordPress test environment.
