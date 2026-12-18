# Calendar SMCP plugin

JSON CLI for the Sanctum Calendar API (API-key routes), built on `calendar_sdk`. Follows the same contract as the Tasks SMCP plugin.

## Setup

```bash
pip install -r smcp_plugin/calendar/requirements.txt
export CALENDAR_API_BASE_URL=https://calendar.example.com   # or CALENDAR_BASE_URL
export CALENDAR_SMCP_API_KEY=cal_...                         # or CALENDAR_API_KEY, or --api-key
```

## Usage

```bash
python smcp_plugin/calendar/cli.py --describe
python smcp_plugin/calendar/cli.py --describe --describe-profile amy_calendar
python smcp_plugin/calendar/cli.py tool-help "propose a hold" --profile calendar_scheduler   # no API key needed
python smcp_plugin/calendar/cli.py list-calendars
python smcp_plugin/calendar/cli.py freebusy --start-utc 2030-01-07T00:00:00Z --end-utc 2030-01-08T00:00:00Z
python smcp_plugin/calendar/cli.py update-event --id 12 --expected-version 3 --title "Renamed"
python smcp_plugin/calendar/cli.py propose-event --calendar-id 1 --title "Intro" \
    --start-utc 2030-01-07T15:00:00Z --end-utc 2030-01-07T15:30:00Z --rationale "Customer asked"
```

* Options accept `--kebab-case`, `--snake_case` and `--camelCase`.
* Booleans are explicit values: `--include-cancelled true|false|1|0`.
* JSON options (`--attendees`, `--rules`, `--edits`, `--questions`, ...) take inline JSON; list options (`--calendar-ids`, `--scopes`, `--event-types`) take comma-separated values.
* Output is one JSON object. Success: `{"status": "success", ...API payload}` (an upstream `status` key becomes `response_status`). Failure: `{"status": "error", "error": "...", "error_type": "...", ...}` with exit code 1 (`error_type`: `validation_error`, `authentication_error`, `policy_denied`, `not_found`, `conflict`, `rate_limited`, `api_error`, `argument_error`, `unknown_error`; conflicts include `current_event` / `conflicts` / `nearest_slots`, rate limits include `retry_after`).
* `export-ics` returns the calendar text in the `ics` field; `import-ics` takes `--ics` or `--ics-file`.

## Tool profiles

`tool_profiles.py` filters what is exposed (`--describe --describe-profile <p>`); the server still enforces key permissions and [agent policies](../../docs/agent-policies.md).

| Profile | Commands |
|---|---|
| `calendar_freebusy` | `freebusy`, `find-slots`, `list-calendars`, `tool-help` — no event titles/details |
| `calendar_scheduler` | freebusy + `propose-event`, `list-proposals`, `get-proposal`, `proposals-count`, `list-availability` |
| `calendar_assistant` | scheduler + event read/create/update/delete, `search-events`, `list-booking-types`, `list-external-busy`, `export-ics`, `poll-outbox` |
| `calendar_admin` | assistant + approvals, calendars, availability, policies, booking types, feeds, `import-ics`, webhooks, users, API keys, audit logs |
| `amy_calendar` | Ask Amy chat companion (acts with the user's injected `amy_bridge` key): calendars, events, free/busy, slots, proposals incl. approve/reject, availability, booking types (read), external busy — no user/key/webhook/feed/policy mutations |
| `full` | everything except `health` |

## Tests

```bash
pytest tests/python --cov=calendar_sdk --cov=smcp_plugin/calendar --cov-report=term-missing
```
