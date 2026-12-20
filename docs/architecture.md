# Architecture

Sanctum Calendar is a small, dependency-free **PHP 8.3 + SQLite** application: no framework, no Node, no build step. It is agent-first: every UI action is also an API call that an AI agent can make under a human-controlled policy.

Operator walkthrough: [user-guide.md](user-guide.md). Code is [AGPL-3.0-or-later](../LICENSE); docs and screenshots are [CC BY-SA 4.0](../LICENSE-DOCS).

```
 Browser (Bootstrap 5 + vanilla ES modules)     Agents / scripts            Guests
            │ session + CSRF                   │ X-API-Key                   │ public
            ▼                                  ▼                             ▼
   public/admin/*.php  ───────────►  public/api/*.php  ◄────────  public/book.php, api/public-*.php
            │                                  │                      public/feed.php?token=
            └──────────────►  public/includes/*.php (domain logic)  ◄── tools/*.php (cron CLI)
                                              │
                                              ▼
                           SQLite (WAL)  db/calendar.db
```

## Layout

| Path | Purpose |
|---|---|
| `public/api/*.php` | One file per endpoint (thin: auth, method check, call into `includes/`). See [api.md](api.md). |
| `public/includes/` | Domain code: `database`, `config`, `auth`, `api_auth`, `csrf`, `calendars`, `events`, `rrule`, `ics`, `availability`, `agent_policies`, `proposals`, `outbox`, `external_feeds`, `booking`, `rate_limit`, `amy_bridge`, `skin`, `layout`, `audit`, `security_headers`. |
| `public/admin/` | Server-rendered admin shell (Calendar, Proposals, Booking Types, Agents, Settings, Feeds, Ask Amy companion). |
| `public/book.php` | Standalone public booking page (neutral brand, `--book-accent`). |
| `public/feed.php` | Token-gated private ICS subscription feed. |
| `public/amy-bridge/` | Ask Amy pull-bridge endpoints. |
| `tools/` | `bootstrap-admin.php`, cron CLIs `poll-feeds.php`, `expire-holds.php`, `dispatch-outbox.php`, and `migrations/001_initial.sql`. |
| `calendar_sdk/`, `smcp_plugin/calendar/` | Python SDK and SMCP plugin. |
| `tests/php`, `tests/python` | PHPUnit (unit / integration) and pytest (SDK, SMCP, live `php -S`). |

## SQLite (WAL)

`calGetDb()` opens `db/calendar.db` (override with `CALENDAR_DB_PATH`) with `PRAGMA journal_mode = WAL`, `busy_timeout = 5000` and `foreign_keys = ON`, then applies `tools/migrations/001_initial.sql` idempotently (`CREATE TABLE IF NOT EXISTS`). Writers that must serialise (proposal decisions, public booking) use `BEGIN IMMEDIATE`. Everything is stored in UTC ISO-8601 strings.

### The 16 core tables (`001_initial.sql`)

| Table | Role |
|---|---|
| `users` | Humans and agents (`account_type`), `role`, `timezone`, `skin_slug` |
| `api_keys` | SHA-256-hashed `cal_…` keys; `key_kind` `standard` or hidden `amy_bridge` (encrypted, server-side only) |
| `calendars` | Owner, slug, colour, timezone, default flag, free/busy inclusion, private feed token (hash + ciphertext), `export_mode` |
| `events` | Single and recurring events, `version` for optimistic locking, `source_type`/`source_ref` provenance, override children |
| `event_attendees` | Attendees with RSVP |
| `availability_schedules` | Working-hours rules + date overrides per user |
| `agent_policies` | The 5-level policy rows and guardrails ([agent-policies.md](agent-policies.md)) |
| `proposals` | Create / reschedule / cancel proposals linked to tentative hold events |
| `booking_types` | Public booking page definitions |
| `external_feeds` | Subscribed ICS feeds (encrypted URL, masked display) |
| `external_busy_blocks` | Opaque busy intervals parsed from feeds |
| `outbox_events` | Durable domain-event log (poll + webhook delivery) |
| `webhooks` | Signed webhook subscriptions |
| `audit_logs` | Who did what |
| `app_settings` | Key/value settings (default skin, booking accent, bridge secret, generated crypto key) |
| `rate_limits` | Fixed-window buckets (public booking, Ask Amy) |

Additional objects are created lazily and additively (the migration is frozen): `booking_types.questions_json` / `location_type`, event-schema helpers, and the Ask Amy tables `amy_bridge_threads` and `amy_bridge_messages`.

## Subsystems

**RRULE engine** (`rrule.php`). Validates and expands RFC 5545 `RRULE`s (FREQ `DAILY|WEEKLY|MONTHLY|YEARLY`, INTERVAL, COUNT, UNTIL, BYDAY with ordinals such as `1MO` / `-1FR`, BYMONTHDAY, BYMONTH, WKST; anything else is rejected) in the event's timezone (DST-safe), honours `exdates`, and merges *override* child events (`recurrence_parent_id` + `recurrence_original_start_utc`). `list-events` expands series per request (`expand_recurrence`).

**Availability and free/busy** (`availability.php`). Merges events (confirmed and tentative holds, not cancelled or expired holds), external busy blocks and optional buffers into disjoint intervals; `find-slots` intersects the working-hours schedule with free time. Free/busy output never contains titles.

**Agent policy engine** (`agent_policies.php`). Deny-by-default, 5 levels, guardrails, dry-run checks. Called from every endpoint through `calAgentGuard` / `calAssertAgentCan`. Details in [agent-policies.md](agent-policies.md).

**Proposals and holds** (`proposals.php`). Agents propose; humans approve/reject one-by-one (no bulk approve in v1). Holds expire with the imminent-slot guard; `tools/expire-holds.php` is the sweeper.

**ICS** (`ics.php`). Import (RFC 5545 parser with size cap 5 MB, UID de-duplication) and export (full or busy-only), plus the per-calendar token feed with `ETag`/`304`.

**SSRF-guarded external feeds** (`external_feeds.php`). Only `http(s)` URLs without credentials; the host is resolved and every address must be public (private, loopback, link-local, reserved and numeric-ambiguous hosts are rejected) at create/update **and** on every fetch, including redirects. URLs are stored AES-256-GCM encrypted (`calEncryptSecret`, key from `CALENDAR_CRYPTO_KEY` or generated into `app_settings`); only a masked form is returned. `tools/poll-feeds.php` refreshes feeds that are due; `sync-external-feed.php` forces one.

**Outbox and webhooks** (`outbox.php`). State changes append typed events (`event.created`, `proposal.created`, `proposal.approved`, `event.booked`, …) to `outbox_events`. Consumers either poll (`poll-outbox.php`, resume marker `after_id`) or subscribe a webhook; `tools/dispatch-outbox.php` delivers with an HMAC-SHA256 `sha256=` signature over `"<timestamp>.<body>"`, exponential back-off and at most 8 attempts. Webhook URLs use the same SSRF guard; signing secrets are shown once.

**Public booking** (`booking.php`, `book.php`). Slug-addressed booking types, slot discovery through `find-slots`, atomic booking inside `BEGIN IMMEDIATE`, honeypot + per-IP rate limits, `nearest_slots` on conflict, optional approval (creates a pending proposal with a tentative event). The page uses a neutral brand with configurable `--book-accent`, never the admin skin.

**Skins** (`skin.php`, `layout.php`). Four Sanctum skins shared with the other suite apps: `hey` (HEY Bold, default), `ledger` (Ledger & Ink), `brutalist` (Brutalist Signal), `obsidian` (Obsidian Focus, dark). Resolution: admin `?preview_skin=` → `users.skin_slug` → `app_settings.default_skin_slug` → `hey`. See `docs/VISUAL-SPEC.md`.

**Security.** Passwords hashed with `password_hash`; API keys stored only as SHA-256; session CSRF on writes; security headers on every response; keys accepted only in headers; audit log on mutations; fixed-window rate limiting on public booking reads/writes and Ask Amy sends.

## Ask Amy pull bridge

Ask Amy is the embedded scheduling companion (floating drawer plus fullscreen `admin/companion.php`). It is a **pull** design modelled on Ask Q: the Calendar server never calls out.

1. The signed-in human types a message. `amy-bridge/send.php` (session + CSRF, 30/min) stores it in `amy_bridge_messages` (`direction = in`, `status = pending`) together with the **Layer B page context** — a whitelisted snapshot of what the user is looking at (`page`, `view`, `range_start`, `range_end`, `tz`, `selected_event_id`, `focused_proposal_id`). Context is never returned to the browser.
2. Sanctum's Broca worker polls `amy-bridge/poll.php` with the shared poll secret (`CALENDAR_AMY_BRIDGE_POLL_SECRET` / `amy_bridge_poll_secret`). Messages are claimed atomically, and each carries that user's **hidden `amy_bridge` API key** (created on demand, `key_kind = 'amy_bridge'`, stored encrypted, excluded from key listings and from `revoke-api-key`).
3. Amy runs with the `amy_calendar` SMCP profile, calling the Calendar API **as that human** with the injected key, so she can never exceed what the user could do — and the profile omits user, key, webhook, feed and policy administration.
4. The worker posts the answer to `amy-bridge/reply.php` (or reports an error); the browser polls `amy-bridge/messages.php` for its own thread.

The bridge data lives in the same SQLite database as the rest of the application (`amy_bridge_threads`, `amy_bridge_messages`); there is no separate database file.

## Python SDK and SMCP plugin

`calendar_sdk.CalendarClient` mirrors the API one-to-one and maps error responses onto typed exceptions (`PolicyDeniedError`, `ConflictError` with `current_event` / `conflicts` / `nearest_slots`, `RateLimitError.retry_after`, …). `smcp_plugin/calendar/cli.py` exposes the same operations as JSON-in/JSON-out commands for the Sanctum MCP bridge, with exposure profiles in `tool_profiles.py`. Both are covered by `tests/python` including live end-to-end runs against an ephemeral `php -S` server.
