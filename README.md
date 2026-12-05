# WP REST CRM Sync Bridge

[![CRM Sync Bridge checks](https://github.com/aa71200/wp-rest-crm-sync-bridge/actions/workflows/checks.yml/badge.svg)](https://github.com/aa71200/wp-rest-crm-sync-bridge/actions/workflows/checks.yml)

Map signed CRM contact events to existing WordPress users and send WordPress contacts back to the CRM. Administrators can inspect delivery history, retry a failed outbound event, and change connection settings under **Tools → CRM Sync Bridge**.

## Install or upgrade

Upload the installation ZIP and activate it on single-site WordPress 6.4+ with PHP 8.0+. Activation and version upgrades prepare an InnoDB table with the site's prefix. Open the Tools screen to configure the endpoint, approved hostnames and credentials.

The upgrade imports the exact hostname of an existing eligible HTTPS endpoint into the allowlist. Existing `WPRB_CRM_ENDPOINT`, `WPRB_CRM_API_KEY` and `WPRB_WEBHOOK_SECRET` constants take precedence over WordPress options. Legacy option values remain readable. Edits in the Tools screen write credentials to a non-autoloaded option and expose only whether a value is configured and whether it is managed by a constant. Backups and database access must be protected because option credentials are stored as WordPress option values. A new webhook secret takes effect immediately.

## REST endpoints

| Method and route | Use |
| --- | --- |
| `POST /crm-sync/v1/webhook/contact` | Signed JSON contact event |
| `POST /crm-sync/v1/sync/user/{id}` | Send a WordPress user to the CRM |
| `GET /crm-sync/v1/events` | List events using `direction`, `status`, `page` and `per_page` |
| `POST /crm-sync/v1/events/{id}/retry` | Retry a failed outbound event by its log row ID |
| `GET /crm-sync/v1/users?search=…` | Search existing WordPress users |
| `GET /crm-sync/v1/settings` and `POST /crm-sync/v1/settings` | Read public configuration fields and save changes |

Routes are relative to the WordPress REST root. Administrator routes require `manage_options` and normal WordPress REST authentication. The webhook uses `X-WPRB-Timestamp` and a hexadecimal `X-WPRB-Signature` computed with HMAC-SHA256 over `timestamp.raw_body`. The signed JSON object contains `event_id`, `email` and `status`, with optional `tags`. Valid statuses are `lead`, `qualified`, `customer` and `inactive`. Opaque event IDs are preserved, and readable CRM tags keep case and single spaces after HTML stripping. WordPress accepts the event with HTTP `202` when the email does not match an existing user.

## Security and delivery behavior

The webhook checks its signature over the original bytes before WordPress validates JSON. The replay window defaults to 300 seconds. An InnoDB unique key claims each event before contact data is updated. Duplicate webhook deliveries acknowledge the same ID without applying it again. For the first day after an upgrade, existing deduplication markers are respected while new claims are written to the ledger.

Each outbound contact sync generates a per-event UUID `Idempotency-Key` stored on the event row so manual retries resend the same key while later state transitions or bounce-backs issue fresh keys. Stored `webhook_secret` and `api_token` values can be rotated or explicitly cleared when not locked via constants, and defining `WPRB_CRM_ENDPOINT` locks only the endpoint field without blocking other setting updates. An opt-in **Auto-sync on user profile update** setting schedules asynchronous WP-Cron outbound pushes (`wprb_async_user_sync`) on `user_register` and `profile_update`. The HTTP client requires an exact allowed HTTPS hostname on port 443, rejects private or reserved DNS results, and pins a direct TLS-verified cURL connection to a validated public IPv4 address. Redirects are disabled. The `wprb_allow_crm_endpoint` filter can veto destinations. Proxy-only, IPv6-only and non-cURL egress configurations are outside the supported transport.

The log records event IDs, user IDs, destination hostnames, attempt counters, HTTP status and redacted outcomes. Failed outbound retries rebuild the payload and compare its fingerprint with the first attempt. Edits to the contact or destination require a new sync. Retry resends the original key and depends on the CRM honoring it when delivery is uncertain. A process interrupted between contact writes and completion can leave a partial update. The ledger prevents the same inbound event from being applied again.

Daily WordPress cron marks stale attempts failed and prunes terminal rows older than the configured retention period (30 days by default). Deduplication of freshly signed repeated IDs lasts while their rows are retained. Deactivation clears the schedule. Uninstall removes plugin options and the schedule, and drops the owned table when opted in. Existing CRM user meta is retained.

## Build and test

Use Node.js 22.19+ and Composer. Run `npm ci`, `npm run build` and `npm test -- --runInBand`. The installation ZIP includes the compiled admin entry point, stylesheet and generated `.asset.php` file. The source uses WordPress's own React packages at runtime.

Run `composer install`, `composer lint` and `composer analyse`. For `composer test`, set `WPRB_TEST_CORE` to a WordPress release and `WPRB_TEST_SUITE` to its matching wordpress-develop `tests/phpunit` directory. Set `WPRB_TEST_DB` to an isolated database containing `tests` as a name segment. Configure the connection with `WPRB_TEST_DB_HOST`, `WPRB_TEST_DB_USER` and `WPRB_TEST_DB_PASSWORD`. The suite recreates the test tables and starts PHP subprocesses for the concurrent-delivery test.
