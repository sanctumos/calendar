# Sanctum Calendar HTTP API

Reference for every endpoint under `public/api/` plus the Ask Amy bridge (`public/amy-bridge/`) and the private ICS feed (`public/feed.php`). Verified against the PHP sources (`public/api/*.php`, `public/includes/*.php`).

The Python SDK (`calendar_sdk.CalendarClient`) has one method per endpoint; see the `Python` hints below.

## Conventions

### Authentication

| Method | How | Notes |
|---|---|---|
| API key | `X-API-Key: cal_<48 hex>` **or** `Authorization: Bearer cal_<48 hex>` | Keys in the query string (`?api_key=`) are rejected with `400 auth.query_key_rejected`. |
| Browser session | PHP session cookie from `session-login.php` | Writes (`POST/PUT/PATCH/DELETE`) also need the CSRF token (below). |
| None | Public endpoints only: `health.php`, `public-booking-*.php`, `public-book.php`, `feed.php?token=` | |

`Invalid, expired, or revoked` keys answer `401 auth.invalid_api_key`; no credentials answer `401 auth.required`.

Account model: `account_type` is `human` or `agent`; `role` is `admin` or `user`. "Admin" below always means a **human** admin. Agent accounts are subject to the [agent policy engine](agent-policies.md) when acting on another user's calendars.

### CSRF (session auth only)

`session-login.php` and `session-me.php` return `csrf_token`. Send it as `X-CSRF-Token: <token>` (or a `csrf_token` form field) on every session-authenticated write; otherwise `403 auth.csrf_invalid`. API-key requests never need CSRF.

### Request bodies

`POST/PUT/PATCH/DELETE` bodies are JSON objects (`Content-Type: application/json`); form-encoded fields are accepted as a fallback. A malformed body answers `400 request.invalid_json`. `GET` parameters go in the query string; lists are comma-separated (`calendar_ids=1,2`); booleans accept `true/false/1/0`. Wrong HTTP method: `405 request.method_not_allowed`.

All times are ISO-8601. Responses are always UTC (`2030-01-02T15:00:00Z`). Inputs without an offset are read as UTC (or the event/calendar timezone for all-day events).

### Response envelope

Success:

```json
{ "success": true, "<payload keys>": "...", "data": { "<payload keys>": "..." }, "meta": { "count": 3 } }
```

Payload keys are duplicated at the top level and under `data`; `meta` is present only for lists / notes.

Error:

```json
{
  "success": false,
  "error": "Event not found.",
  "error_object": { "code": "event.not_found", "message": "Event not found.", "details": {} }
}
```

Some errors add **extra top-level keys** (also mirrored in `error_object.details`): `current_event`, `conflicts`, `nearest_slots`, `violations`, ...

### Error codes and SDK exceptions

| HTTP | Typical `error_object.code` | SDK exception |
|---|---|---|
| 400 | `validation.invalid`, `validation.*`, `request.invalid_json`, `auth.query_key_rejected`, `booking.*` input errors | `ValidationError` |
| 401 | `auth.required`, `auth.invalid_api_key`, `auth.invalid_credentials` | `AuthenticationError` |
| 403 | `auth.forbidden`, `auth.human_required`, `auth.csrf_invalid` | `AuthenticationError` |
| 403 | `policy.no_policy`, `policy.not_owner`, `policy.insufficient_permission`, `policy.approval_required`, `policy.guardrail_exceeded` | `PolicyDeniedError` (subclass of `AuthenticationError`) |
| 404 | `*.not_found` (`event`, `calendar`, `proposal`, `feed`, `policy`, `availability`, `webhook`, `user`, `api_key`, `booking.not_found`, `booking.type_not_found`) | `NotFoundError` |
| 409 | `event.version_conflict`, `proposal.conflict_detected`, `proposal.not_pending`, `proposal.expired`, `booking.slot_taken`, `booking.slug_taken`, `user.exists`, `calendar.archived`, `calendar.default_required`, `availability.default_required`, `api_key.already_revoked` | `ConflictError` |
| 413 / 422 | `validation.invalid` (ICS > 5 MB), `feed.url_blocked`, `proposal.past_slot` | `ValidationError` |
| 429 | `rate_limit.exceeded` (`Retry-After` header, `details.retry_after`, `details.reset_at`) | `RateLimitError` (`.retry_after`) |
| 500 | `server.error` | `APIError` |
| 503 | `amy_bridge.unconfigured`; `health.php` when the DB is unavailable | `APIError` |

### Optimistic locking (events)

Every event has an integer `version` (starts at 1, +1 on every change). Pass `expected_version` (alias `version`) to `update-event.php`. If it differs from the stored version nothing is written and the server answers:

```json
HTTP/1.1 409 Conflict
{
  "success": false,
  "error": "Event was modified by someone else. Reload and retry with the current version.",
  "error_object": { "code": "event.version_conflict", "message": "...", "details": { "current_version": 4 } },
  "current_event": { "id": 12, "version": 4, "title": "...", "...": "..." }
}
```

Python: `ConflictError.code == "event.version_conflict"`, `.current_event` is the stored event. Omit `expected_version` for last-write-wins.

---

## Health

### `GET /api/health.php` (no auth)
Returns `{ "success": true, "data": {"status":"ok","db":"ok","version","time_utc"}, "status":"ok", "db":"ok", "version":"1.0.0" }`. `503` with `status: "error"` when the database is unreachable. Python: `health()`.

## Sessions (browser UI)

| Endpoint | Body | Result |
|---|---|---|
| `POST /api/session-login.php` | `username` (or `email`), `password` | `{user, csrf_token}`; `401 auth.invalid_credentials` (agents cannot log in). |
| `POST /api/session-logout.php` | — (needs session + CSRF) | `{logged_out: true}` |
| `GET /api/session-me.php` | — | `{user, csrf_token}` or `401 auth.required` |

## Users, API keys, audit

| Endpoint | Who | Parameters | Response |
|---|---|---|---|
| `GET list-users.php` | admin | `account_type` (`human`\|`agent`), `include_inactive` | `users[]`, `meta.count` |
| `POST create-user.php` | admin | `username` (2-64 `[A-Za-z0-9_.-]`), `email`, `password` (≥ 8; agents get a random one if omitted), `role` (`admin`\|`user`, default `user`), `account_type` (default `human`), `timezone` (default `America/Chicago`), `skin_slug` | `201 {user}`; `409 user.exists` |
| `POST update-user.php` | admin / self | `user_id` (default: self), admin: `email`, `password`, `role`, `timezone`, `skin_slug`, `is_active`, `must_change_password`; non-admin: only `timezone`, `skin_slug` | `{user}`; `400 validation.self_lockout`, `400 validation.no_changes` |
| `GET list-api-keys.php` | self; `user_id`/`all` need admin | `user_id`, `all` | `api_keys[]` (prefix only, never the secret) |
| `POST create-api-key.php` | self (human) or admin | `name` (≤ 100), `user_id`, `scopes[]`, `expires_at` (future) | `201 {api_key: {id, key_prefix, api_key: "cal_...", ...}}` — the plaintext key is shown **once** |
| `POST revoke-api-key.php` | owner / admin | `key_id` (alias `id`) | `{revoked: true, key_id}`; `409 api_key.already_revoked` |
| `GET list-audit-logs.php` | admin | `actor_user_id`, `action`, `entity_type`, `limit` | `audit_logs[]` |

Python: `list_users`, `create_user`, `update_user`, `list_api_keys(user_id, all_users)`, `create_api_key`, `revoke_api_key`, `list_audit_logs`.

## Calendars

| Endpoint | Parameters | Response |
|---|---|---|
| `GET list-calendars.php` | `owner_user_id`, `include_archived` | `calendars[]` (agents see only policy-scoped calendars) |
| `POST create-calendar.php` | `name` (required), `color` (token, default `ev-1`), `timezone`, `is_default`, `include_in_freebusy`, `export_mode` (`full`\|`busy_only`), `owner_user_id` (admin) | `201 {calendar}` |
| `POST/PUT/PATCH update-calendar.php` | `id` (body or query) + any of `name`, `color`, `timezone`, `is_default`, `include_in_freebusy`, `export_mode`, `rotate_feed_token` | `{calendar}`; `409 calendar.default_required` |
| `POST/DELETE delete-calendar.php` | `id` | `{calendar}` (archived, `archived_at` set); `409 calendar.default_required` for the only default |

The first calendar becomes the default automatically. Python: `list_calendars`, `create_calendar`, `update_calendar(calendar_id, ...)`, `delete_calendar`.

## Events

Event object: `id, uid, calendar_id, title, description, location, meeting_url, start_utc, end_utc, all_day, timezone, rrule, exdates[], status (confirmed|tentative|cancelled), transparency (opaque|transparent), source_type, source_ref_json, source_url, recurrence_parent_id, recurrence_original_start_utc, created_by_user_id, updated_by_user_id, version, created_at, updated_at, attendees[] ({id,name,email,role,response_status,crm_contact_ref})`.

| Endpoint | Parameters | Response |
|---|---|---|
| `GET list-events.php` | `start_utc`, `end_utc` (required), `calendar_ids` (csv), `owner_user_id`, `status`, `include_cancelled`, `expand_recurrence` (default true), `all` (admin: all owners) | `events[]` (recurring series expanded into instances), `meta.count` |
| `GET get-event.php` | `id` | `{event}` |
| `GET search-events.php` | `q`, `limit` (default 50), `owner_user_id` | `events[]` |
| `POST create-event.php` | `calendar_id`, `title` (≤ 300), `start_utc`, `end_utc`, optional `description`, `location`, `meeting_url`, `all_day`, `timezone`, `rrule`, `exdates[]`, `status`, `transparency`, `attendees[]`, `source_type`, `source_ref_json`, `source_url`, `recurrence_parent_id` + `recurrence_original_start_utc` (override instance) | `201 {event}` |
| `POST/PUT/PATCH update-event.php` | `id` + any editable field, `calendar_id` (move), `attendees` (replaces list), `expected_version` | `{event}`; `409 event.version_conflict` |
| `POST/DELETE delete-event.php` | `id`, `hard_delete` | soft cancel: `{deleted:false, event}`; hard: `{deleted:true, event:null}` |

Agent callers acting on someone else's calendar are checked against their policy (`read_events`, `create_event`, `update_event`, `delete_event`); `create-event` stamps `source_type: "agent"` by default.

Python: `list_events`, `get_event`, `search_events`, `create_event`, `update_event(event_id, expected_version=...)`, `delete_event`.

## ICS import / export

| Endpoint | Parameters | Response |
|---|---|---|
| `POST import-ics.php` | `calendar_id`, `ics` (text) or multipart `file` (≤ 5 MB) | import summary (created / updated / skipped counts) |
| `GET export-ics.php` | `calendar_id`, `include_cancelled`, `start_utc`, `end_utc`, `event_id`, `format=json` | `text/calendar` body (attachment); with `format=json`: `{ics}` |

Python: `import_ics(calendar_id, ics)`, `export_ics(...) -> str` (raw ICS text).

### `GET /feed.php?token=<hex>` — private subscription feed
Per-calendar secret URL (token 32-128 hex chars; rotate with `update-calendar` `rotate_feed_token`). Optional `include_cancelled`, `confirmed_only`. Returns `text/calendar` with `ETag` + `Cache-Control: private, max-age=300`; honours `If-None-Match` (`304`). Unknown/rotated/archived tokens and malformed tokens are `404`; other methods than GET/HEAD are `405`. The calendar's `export_mode` (`full` / `busy_only`) controls how much detail is exported.

## External feeds (subscribed ICS)

URLs are SSRF-guarded (http/https only, no credentials, no private/loopback/link-local/reserved IPs, DNS resolved and checked) and stored encrypted; responses expose only `url_masked`.

| Endpoint | Parameters | Response |
|---|---|---|
| `GET list-external-feeds.php` | `owner_user_id` (admin) | `feeds[]` |
| `POST create-external-feed.php` | `name` (≤ 120), `url`, `poll_interval_minutes` (5-1440, default 15), `include_in_freebusy`, `is_enabled`, `owner_user_id` (admin) | `201 {feed}`; `422 feed.url_blocked` |
| `POST/PATCH update-external-feed.php` | `id` + `name`, `url`, `poll_interval_minutes`, `include_in_freebusy`, `is_enabled` | `{feed}` |
| `POST/DELETE delete-external-feed.php` | `id` | `{deleted:true, id}` |
| `POST sync-external-feed.php` | `id` | `{sync, feed}` — fetches now |
| `GET list-external-busy.php` | `start_utc`, `end_utc` (required), `only_freebusy` | `blocks[]` (opaque intervals only, no titles) |

## Availability and free/busy

| Endpoint | Parameters | Response |
|---|---|---|
| `GET list-availability.php` | `user_id` | `{schedules[], default_schedule}` |
| `POST save-availability.php` | `id` (omit to create), `name` (≤ 100), `timezone`, `rules` / `rules_json`, `overrides` / `overrides_json`, `is_default`, `user_id` | `201` on create / `200` on update `{schedule}`; agents get `403 policy.insufficient_permission` |
| `POST/DELETE delete-availability.php` | `id` | `{deleted:true, id}` (deleting the default promotes the oldest remaining schedule); `409 availability.default_required` is returned by *save* when unsetting the only default |
| `GET\|POST freebusy.php` | `start_utc`, `end_utc` (required), `user_id`, `calendar_ids`, `buffer_before_min`, `buffer_after_min`, `include_sources`, `include_details` | `{user_id, start_utc, end_utc, busy: [{start_utc, end_utc}], sources?}` |
| `GET\|POST find-slots.php` | `start_utc`, `end_utc`, `duration_minutes` (5-480, 30), `step_minutes` (5-480, 15), `schedule_id`, `min_notice_minutes`, `buffer_before_minutes`, `buffer_after_minutes`, `calendar_ids`, `max_slots` (1-1000, 200), `user_id` | `slots[]` of `{start_utc, end_utc, local_start, local_end, timezone}` |

`rules` is either a list `[{"day":"mon","start":"09:00","end":"17:00"}]` or a map `{"mon":[{"start":"09:00","end":"17:00"}],"sat":[]}`; `overrides` maps `YYYY-MM-DD` to a window list (`[]` = day off). `freebusy` **never returns titles** unless a *human* asks for their *own* calendar with `include_details=true`; `now_utc` cannot be supplied by clients. Open (non-`freebusy`) holds and external busy blocks are merged in.

Python: `list_availability`, `save_availability(schedule_id=..., ...)`, `delete_availability`, `freebusy`, `find_slots`.

## Agent policies

See [agent-policies.md](agent-policies.md) for semantics.

| Endpoint | Who | Parameters | Response |
|---|---|---|---|
| `GET list-agent-policies.php` | human owner/admin; agents see their own active grants | `owner_user_id` (admin), `agent_user_id` | `policies[]` |
| `POST upsert-agent-policy.php` | **humans only** (`403 auth.human_required` for agents) | `id` (update), `agent_user_id`, `calendar_id` (null = all calendars), `permission_level`, `max_duration_minutes` (1-1440), `min_notice_minutes`, `max_advance_days` (alias `max_horizon_days`), `allowed_schedule_id`, `hold_ttl_minutes` (15-10080), `allow_double_book` (alias `allow_override_conflicts`), `auto_confirm_max_attendees` (0-500), `allowed_source_types[]` (`crm`,`tasks`,`email`,`agent`), `is_active`, `owner_user_id` (admin) | `201` create / `200` update `{policy}` |
| `POST/DELETE delete-agent-policy.php` | human owner/admin | `id` | `{deleted:true, id}` |
| `POST check-agent-policy.php` | any (dry run) | `action` (`freebusy`\|`read_events`\|`propose_hold`\|`create_event`\|`update_event`\|`delete_event`), `agent_user_id` (humans) / `owner_user_id` (agents), context: `calendar_id`, `start_utc`, `end_utc`, `all_day`, `timezone`, `attendees`, `source_type`, `rrule` | always `200 {decision: {allowed, mode, policy, violations[], code, status, message, fallback_action}}` |

Python: `list_agent_policies`, `upsert_agent_policy(policy_id=..., ...)`, `delete_agent_policy`, `check_agent_policy(action, ...)`.

## Proposals and holds

Proposal fields: `id, calendar_id, owner_user_id, proposed_by_user_id, proposed_by, action (create|reschedule|cancel), action_type (create_event|reschedule_event|cancel_event), target_event_id, hold_event_id (= event_id), title, start_utc, end_utc, rationale, source_type, source_ref, source_url, status (pending|approved|rejected|expired|withdrawn), expires_at, is_imminent (= urgent), decided_by_user_id, decided_at, decision_note, created_at, updated_at, event, target_event, conflicts[]`.

| Endpoint | Who | Parameters | Response |
|---|---|---|---|
| `POST propose-event.php` | humans, agents with ≥ `propose_hold` | `action_type` (default `create_event`), `calendar_id`, `title`, `start_utc`, `end_utc`, `location`, `description`, `attendees`, `rationale`, `source_type`, `source_ref_json`, `source_url`, `create_hold` (default true), `target_event_id` (reschedule/cancel) | `201 {proposal}` with live `conflicts`; `422 proposal.past_slot` |
| `GET list-proposals.php` | owner; agents (own proposals, no titles, need `owner_user_id`) | `status`, `calendar_id`, `limit`, `include_conflicts`, `owner_user_id` | `proposals[]` |
| `GET get-proposal.php` | owner / proposing agent | `id` (alias `proposal_id`) | `{proposal}`; `404` if not visible |
| `GET proposals-count.php` | humans | `owner_user_id` | `{count, pending, urgent}` |
| `POST approve-proposal.php` | **humans** (owner/admin) | `id`/`proposal_id`, `edits` (`title,start_utc,end_utc,location,description,attendees,calendar_id,meeting_url,timezone`), `force_conflicts`, `decision_note` | `{proposal}`; `409 proposal.conflict_detected` (`conflicts[]`), `409 proposal.not_pending`, `409 proposal.expired` |
| `POST reject-proposal.php` | humans | `id`/`proposal_id`, `reason` (or `decision_note`) | `{proposal}`; frees the hold |

A `create_event` proposal places an opaque **tentative hold** event (blocks free/busy). Expiry follows the [imminent-slot guard](agent-policies.md#hold-ttl-and-the-imminent-slot-guard): when the slot starts in ≤ 2 h `expires_at` is `null` and `is_imminent`/`urgent` is true.

Python: `propose_event`, `list_proposals`, `get_proposal`, `proposals_count`, `approve_proposal(proposal_id, edits=, force_conflicts=, decision_note=)`, `reject_proposal`.

## Outbox and webhooks

Domain events (`event.booked`, `event.created`, `event.updated`, `event.cancelled`, `proposal.created`, `proposal.approved`, `proposal.rejected`, `proposal.expired`, ...) are written to `outbox_events`. Event types must match `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`.

| Endpoint | Who | Parameters | Response |
|---|---|---|---|
| `GET poll-outbox.php` | humans; agents with ≥ `read_details` (need `owner_user_id`) | `after_id` (resume marker), `limit` (default 50), `event_type`, `owner_user_id` | `{events[], next_after_id}` |
| `GET list-webhooks.php` | humans | `owner_user_id` (admin) | `webhooks[]` (no secrets) |
| `POST create-webhook.php` | humans | `url` (SSRF-guarded), `name`, `event_types` (`"*"` or list/csv), `is_active`, `owner_user_id` | `201 {webhook}` including `signing_secret` (`whsec_...`) **once** |
| `POST/PUT/PATCH update-webhook.php` | humans | `id`, `name`, `url`, `event_types`, `is_active`, `rotate_secret` | `{webhook}` (+ new `signing_secret` when rotated) |
| `POST/DELETE delete-webhook.php` | humans | `id` | `{deleted:true}` |

Deliveries are performed by `tools/dispatch-outbox.php` with an HMAC signature `sha256=<hex>` over `"<timestamp>.<body>"` and exponential retry.

Python: `poll_outbox`, `list_webhooks`, `create_webhook`, `update_webhook`, `delete_webhook`.

## Booking types (authenticated, humans only)

| Endpoint | Parameters | Response |
|---|---|---|
| `GET list-booking-types.php` | `owner_user_id` (admin), `include_inactive` (default **true**) | `booking_types[]` |
| `POST create-booking-type.php` | `slug` (`[a-z0-9][a-z0-9-]{1,63}`, globally unique), `title` (≤ 120), `calendar_id` (owner's active calendar), `duration_minutes` (5-480, 30), `description`, `availability_schedule_id`, `buffer_before_minutes`/`buffer_after_minutes` (0-240), `min_notice_minutes` (60), `max_advance_days` (1-365, 30), `location_type` (`video`\|`in_person`\|`phone`\|`custom`), `location_value`, `requires_approval`, `questions` / `questions_json` (`[{id,label,type: text\|textarea\|select,required,options}]`), `is_active`, `owner_user_id` (admin) | `201 {booking_type}`; `409 booking.slug_taken` |
| `POST/PUT/PATCH update-booking-type.php` | `id` + any create field | `{booking_type}` |
| `POST/DELETE delete-booking-type.php` | `id` | `{deleted:true, id}` |

## Public booking (no authentication)

Security headers are strict (same-origin, `default-src 'none'`). Reads are limited to 120 requests / 5 min per IP; booking to 10 / 15 min per IP (`429 rate_limit.exceeded` + `Retry-After`).

| Endpoint | Parameters | Response |
|---|---|---|
| `GET public-booking-info.php` | `slug` | `{booking: {slug, title, description, duration_minutes, location_type, requires_approval, max_advance_days, questions, host: {display_name, username, timezone}, host_timezone, book_accent}}`; `404 booking.not_found` |
| `GET public-booking-slots.php` | `slug`, `start_utc`, `end_utc` (≤ 31-day window, clipped to `max_advance_days`), `timezone` (visitor IANA tz) | `{slug, duration_minutes, host_timezone, visitor_timezone, range, slots: [{start_utc, end_utc, host_start, host_end, guest_start, guest_end}]}` |
| `POST public-book.php` | `slug`, `start_utc` (5-minute boundary), `guest_name` (≤ 120), `guest_email`, `guest_timezone`, `notes` (≤ 2000), `answers` (`{question_id: text}`), honeypot fields `website`/`hp_token` must stay empty | `201 {booking, event, proposal, ics, ics_filename}`; `proposal` is non-null (status `pending`) when the type `requires_approval` |

A taken slot answers `409 booking.slot_taken` with top-level `nearest_slots: [{start_utc, end_utc, host_start}]` (up to 5). Python: `ConflictError.nearest_slots`.

Python: `public_booking_info(slug)`, `public_booking_slots(slug, start_utc, end_utc, timezone=)`, `public_book(slug, start_utc, guest_name, guest_email, ...)` — construct `CalendarClient()` without an API key.

## Ask Amy bridge (`/amy-bridge/`)

Pull bridge between the browser and Sanctum's Amy persona; Calendar never makes outbound calls. Browser endpoints need a **human session** (API keys are rejected); worker endpoints need the poll secret (`Authorization: Bearer <secret>` or `X-Amy-Bridge-Secret`, configured with `CALENDAR_AMY_BRIDGE_POLL_SECRET` or the `amy_bridge_poll_secret` setting). Without a secret: `503 amy_bridge.unconfigured`; wrong secret: `401 amy_bridge.unauthorized`.

| Endpoint | Caller | Parameters | Response |
|---|---|---|---|
| `POST send.php` | browser (session + CSRF; 30 / min) | `body` (≤ 4000), `context` (Layer B page context), `thread_id` | `201 {thread_id, message}` |
| `GET messages.php` | browser (session) | `thread_id`, `after_id`, `limit` (100) | `{messages[], enabled, ...}` — never page context or keys |
| `POST clear.php` | browser (session + CSRF) | `thread_id` | `{cleared: true}`; `404 amy_bridge.thread_not_found` |
| `GET\|POST poll.php` | worker | `limit` (1-100, default 20) | `{messages: [{message_id, thread_id, user_id, username, timezone, body, page_context, created_at, api_key}]}` — atomically claims messages; `api_key` is that user's hidden `amy_bridge` key |
| `POST reply.php` | worker | `thread_id`, `body`, `in_reply_to_id`, `meta`; or `message_id` + `error` to report failure | `201 {message}` / `{recorded: true}` |

The page context whitelist is `page` (`calendar|proposals|booking-types|agents|settings|feeds`), `view` (`day|week|month|agenda`), `range_start`, `range_end`, `tz`, `selected_event_id`, `focused_proposal_id`.
