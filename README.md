# Sanctum Calendar

Agent-first, self-hosted PHP 8.3 + SQLite calendar, scheduling policy engine, public booking links, and `Ask Amy` scheduling surface for Sanctum OS.

- **Board:** DSC Tasks Project #89 (`Sanctum Productivity Suite`)
- **Architecture & Build Plan:** Tasks Doc #1996
- **Related Persona:** Project #71 (`Amy`, Doc #1469)

Docs: [HTTP API](docs/api.md) · [Agent policies](docs/agent-policies.md) · [Architecture](docs/architecture.md) · [Visual spec](docs/VISUAL-SPEC.md) · [SMCP plugin](smcp_plugin/calendar/README.md)

## Quick start (local)

Requirements: PHP 8.3 with `pdo_sqlite`, `openssl`, `mbstring`; Composer (tests only); Python ≥ 3.10 (SDK / SMCP plugin).

```bash
composer install                      # dev dependencies (PHPUnit)

# 1. bootstrap the first admin (idempotent; also creates a default calendar + working hours)
php tools/bootstrap-admin.php --username=admin --email=admin@example.com --password='change-me-please'
#   or: CALENDAR_ADMIN_USERNAME / CALENDAR_ADMIN_EMAIL / CALENDAR_ADMIN_PASSWORD, or --pass-file=/path

# 2. run the dev server (SQLite DB is created at db/calendar.db on first request)
php -S 127.0.0.1:8080 -t public
#   open http://127.0.0.1:8080/admin/index.php
```

Useful environment variables: `CALENDAR_DB_PATH` (default `db/calendar.db`), `CALENDAR_CRYPTO_KEY` (secret used to encrypt feed URLs / webhook secrets; generated into the DB if unset — set it explicitly in production), `CALENDAR_AMY_BRIDGE_POLL_SECRET` (enables Ask Amy).

Create an API key in the admin UI (or `POST /api/create-api-key.php` while signed in); keys look like `cal_<48 hex>` and are shown once.

## Tests

```bash
# PHP (PHPUnit 11)
composer test:php                      # everything
composer test:php:unit | test:php:integration | test:php:e2e
composer test:php:coverage             # needs pcov: php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text

# Python SDK + SMCP plugin (spins up an ephemeral `php -S` against a temp DB)
pip install -e '.[dev]'
pytest tests/python --cov=calendar_sdk --cov=smcp_plugin/calendar --cov-report=term-missing
```

## Python SDK

```python
from calendar_sdk import CalendarClient, ConflictError, PolicyDeniedError

cal = CalendarClient(api_key="cal_...", base_url="https://calendar.example.com")
calendar_id = cal.list_calendars()["calendars"][0]["id"]

ev = cal.create_event(calendar_id, "Planning", "2030-01-07T15:00:00Z", "2030-01-07T16:00:00Z")["event"]
try:
    cal.update_event(ev["id"], expected_version=ev["version"], title="Planning v2")   # optimistic lock
except ConflictError as e:
    print(e.current_event)                                                           # stored version

print(cal.freebusy("2030-01-07T00:00:00Z", "2030-01-08T00:00:00Z")["busy"])
print(cal.find_slots("2030-01-07T00:00:00Z", "2030-01-08T00:00:00Z", duration_minutes=30)["slots"])

# public booking needs no key
guest = CalendarClient(base_url="https://calendar.example.com")
slots = guest.public_booking_slots("intro-30", "2030-01-07T00:00:00Z", "2030-01-10T00:00:00Z")["slots"]
guest.public_book("intro-30", slots[0]["start_utc"], "Grace Hopper", "grace@example.com")
```

Errors: `AuthenticationError` (401/403), `PolicyDeniedError` (403 `policy.*`, subclass of `AuthenticationError`), `NotFoundError`, `ValidationError`, `ConflictError` (`.current_event`, `.conflicts`, `.nearest_slots`), `RateLimitError` (`.retry_after`); all derive from `CalendarError` (`status_code`, `code`, `details`).

## SMCP plugin

```bash
export CALENDAR_API_BASE_URL=https://calendar.example.com CALENDAR_SMCP_API_KEY=cal_...
python smcp_plugin/calendar/cli.py --describe --describe-profile calendar_scheduler
python smcp_plugin/calendar/cli.py freebusy --start-utc 2030-01-07T00:00:00Z --end-utc 2030-01-08T00:00:00Z
python smcp_plugin/calendar/cli.py tool-help "book a meeting" --profile amy_calendar
```

Profiles: `calendar_freebusy`, `calendar_scheduler`, `calendar_assistant`, `calendar_admin`, `amy_calendar`, `full`. See [smcp_plugin/calendar/README.md](smcp_plugin/calendar/README.md).

## Cron jobs

All three are CLI-only, idempotent and print a one-line JSON summary:

```cron
* * * * *    php /var/www/calendar/tools/expire-holds.php      # expire stale tentative holds / proposals
*/5 * * * *  php /var/www/calendar/tools/poll-feeds.php         # refresh due external ICS feeds ([--force] [--feed-id=N])
* * * * *    php /var/www/calendar/tools/dispatch-outbox.php    # deliver signed webhooks ([--limit=50])
```

## Deployment (multihost LEMP)

* Document root = `public/`. Keep `db/`, `tools/`, `tests/`, `vendor/` outside the web root (or deny them) and make `db/` writable by the PHP-FPM user only (`CALENDAR_DB_PATH` can point elsewhere).
* Nginx + PHP-FPM 8.3, HTTPS only (session cookies and API keys rely on it). Pass `X-API-Key` / `Authorization` through to PHP (`fastcgi_param HTTP_AUTHORIZATION $http_authorization;`).
* One SQLite file per host. Run the cron jobs above as the same user as PHP-FPM so WAL files (`-wal`, `-shm`) stay owned consistently. For several virtual hosts give each its own `CALENDAR_DB_PATH` and `CALENDAR_CRYPTO_KEY` (via `fastcgi_param` or pool `env[...]`).
* Run `tools/bootstrap-admin.php` once per host; back up `db/calendar.db` with `sqlite3 .backup` (not a plain file copy while writing).
* Set `CALENDAR_AMY_BRIDGE_POLL_SECRET` on the host and give the same secret to the Broca worker to enable Ask Amy.
