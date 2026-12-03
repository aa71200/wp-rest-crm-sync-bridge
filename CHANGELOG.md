# Changelog

## 1.2.0 — 2026-12-03
- Consolidated all REST endpoints under the single `crm-sync/v1` namespace (`POST /crm-sync/v1/webhook/contact`, `POST /crm-sync/v1/sync/user/{id}`, and admin routes).
- Fixed outbound `Idempotency-Key` generation in `Contact_Sync::send()` to use a per-event UUID stored on the ledger row so retries preserve the key while state bounce-backs issue fresh keys.
- Preserved readable CRM tags via `sanitize_text_field()` and whitespace normalization instead of mangling tags with `sanitize_key()`.
- Fixed `Settings::save()` deadlocking unrelated settings saves when `WPRB_CRM_ENDPOINT` is locked via constant, and added explicit clearing (`clear_webhook_secret`, `clear_api_token`) in the REST API and React settings screen.
- Refactored `Event_Store::page()` queries to build conditional `WHERE` clauses directly so InnoDB composite indexes are used cleanly.
- Added an opt-in **Auto-sync on user profile update** setting backed by asynchronous WP-Cron scheduling (`wprb_async_user_sync`) on `user_register` and `profile_update`.

## 1.1.0 — 2026-12-02
- Added InnoDB event ledger, outbound contact sync, retry handling, and React admin console under Tools → CRM Sync Bridge.
