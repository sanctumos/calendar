#!/usr/bin/env python3
"""
Calendar SMCP Plugin - CLI surface that mirrors calendar_sdk.CalendarClient (API-key routes only).

Contract (same as the other Sanctum SMCP plugins):
  * ``--describe`` prints the plugin/command schema; ``--describe-profile P`` filters it to a tool profile.
  * Every command prints one JSON object: ``{"status": "success", ...}`` or
    ``{"status": "error", "error": "...", "error_type": "..."}`` (non-zero exit on error).
  * ``tool-help`` needs no API key.
  * ``--camelCase`` / ``--snake_case`` options are normalised to ``--kebab-case``.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import traceback
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional

_PLUGIN_DIR = Path(__file__).resolve().parent
sys.path.insert(0, str(_PLUGIN_DIR))
sys.path.insert(0, str(_PLUGIN_DIR.parent.parent))

from calendar_sdk import (  # noqa: E402
    APIError,
    AuthenticationError,
    CalendarClient,
    CalendarError,
    ConflictError,
    NotFoundError,
    PolicyDeniedError,
    RateLimitError,
    ValidationError,
)
import tool_profiles  # noqa: E402

try:
    from smcp_plugin.calendar import __version__ as PLUGIN_VERSION
except ImportError:  # pragma: no cover - plugin dir run directly without the package on the path
    PLUGIN_VERSION = "0.1.0"

DEFAULT_BASE_URL = "https://calendar.example.com"
API_KEY_ENV_VARS = ("CALENDAR_SMCP_API_KEY", "CALENDAR_API_KEY")
BASE_URL_ENV_VARS = ("CALENDAR_API_BASE_URL", "CALENDAR_BASE_URL")
DEBUG_TRACEBACKS = False

Handler = Callable[[Dict[str, Any], str], Dict[str, Any]]


# --------------------------------------------------------------------------- envelopes / helpers


def _error_response(error: str, error_type: str, include_traceback: bool = True) -> Dict[str, Any]:
    payload: Dict[str, Any] = {"status": "error", "error": error, "error_type": error_type}
    if include_traceback and DEBUG_TRACEBACKS:
        payload["traceback"] = traceback.format_exc()
    return payload


def _ok_from_api(body: Dict[str, Any]) -> Dict[str, Any]:
    """Merge API JSON into a success envelope; an upstream ``status`` key becomes ``response_status``."""
    out: Dict[str, Any] = {"status": "success"}
    for key, value in body.items():
        out["response_status" if key == "status" else key] = value
    return out


def _cli_bool(value: str) -> bool:
    """Explicit booleans for MCP value-style flags (``--flag true``)."""
    s = str(value).strip().lower()
    if s in ("1", "true", "yes", "on"):
        return True
    if s in ("0", "false", "no", "off"):
        return False
    raise argparse.ArgumentTypeError(f"expected boolean, got {value!r}")


def _json_arg(raw: Optional[str], name: str) -> Any:
    if raw is None:
        return None
    try:
        return json.loads(raw)
    except ValueError as exc:
        raise ValueError(f"--{name} must be valid JSON: {exc}") from exc


def _csv(raw: Optional[str]) -> Optional[List[str]]:
    if raw is None:
        return None
    return [p.strip() for p in raw.split(",") if p.strip()]


def resolve_api_key(explicit: Optional[str]) -> str:
    """``--api-key`` first, then CALENDAR_SMCP_API_KEY / CALENDAR_API_KEY."""
    if explicit and str(explicit).strip():
        return str(explicit).strip()
    for var in API_KEY_ENV_VARS:
        val = os.environ.get(var, "").strip()
        if val:
            return val
    return ""


def resolve_base_url() -> str:
    for var in BASE_URL_ENV_VARS:
        val = os.environ.get(var, "").strip()
        if val:
            return val.rstrip("/")
    return DEFAULT_BASE_URL


def get_client(api_key: str) -> CalendarClient:
    if not api_key:
        raise ValueError("API key is required")
    return CalendarClient(api_key=api_key, base_url=resolve_base_url())


def _api_error_response(exc: APIError, error_type: str) -> Dict[str, Any]:
    out = _error_response(str(exc), error_type, include_traceback=False)
    if exc.code:
        out["error_code"] = exc.code
    if exc.status_code:
        out["http_status"] = exc.status_code
    if exc.details:
        out["details"] = exc.details
    return out


def _wrap(fn: Callable[[], Dict[str, Any]]) -> Dict[str, Any]:
    try:
        return fn()
    except PolicyDeniedError as e:
        return _api_error_response(e, "policy_denied")
    except AuthenticationError as e:
        return _api_error_response(e, "authentication_error")
    except NotFoundError as e:
        return _api_error_response(e, "not_found")
    except ValidationError as e:
        return _api_error_response(e, "validation_error")
    except ConflictError as e:
        out = _api_error_response(e, "conflict")
        if e.current_event is not None:
            out["current_event"] = e.current_event
        if e.conflicts:
            out["conflicts"] = e.conflicts
        if e.nearest_slots:
            out["nearest_slots"] = e.nearest_slots
        return out
    except RateLimitError as e:
        out = _api_error_response(e, "rate_limited")
        if e.retry_after is not None:
            out["retry_after"] = e.retry_after
        return out
    except APIError as e:
        return _api_error_response(e, "api_error")
    except CalendarError as e:
        return _error_response(str(e), "calendar_error")
    except ValueError as e:
        return _error_response(str(e), "validation_error", include_traceback=False)
    except Exception as e:  # noqa: BLE001 - surface anything as JSON
        return _error_response(str(e), "unknown_error")


# --------------------------------------------------------------------------- command table


class Opt:
    """One CLI option; ``flags[0]`` determines the argparse dest (underscored)."""

    def __init__(self, *flags: str, type: Any = str, required: bool = False, help: str = "",
                 choices: Optional[tuple] = None, default: Any = None) -> None:
        self.flags = flags
        self.type = type
        self.required = required
        self.help = help
        self.choices = choices
        self.default = default

    @property
    def dest(self) -> str:
        return self.flags[0].lstrip("-").replace("-", "_")


def _i(*flags: str, **kw: Any) -> Opt:
    return Opt(*flags, type=int, **kw)


def _b(*flags: str, **kw: Any) -> Opt:
    return Opt(*flags, type=_cli_bool, **kw)


class Command:
    def __init__(self, name: str, help: str, opts: List[Opt], call: Callable[[CalendarClient, Dict[str, Any]], Any]) -> None:
        self.name = name
        self.help = help
        self.opts = opts
        self.call = call


def _ids(a: Dict[str, Any]) -> Optional[str]:
    return a.get("calendar_ids")


_EVENT_FIELD_OPTS = [
    Opt("--title", help="Event title (max 300 chars)"),
    Opt("--description", help="Event description"),
    Opt("--location", help="Location text"),
    Opt("--meeting-url", help="Meeting URL"),
    _b("--all-day", help="All-day event (true/false)"),
    Opt("--timezone", help="IANA timezone, e.g. America/Chicago"),
    Opt("--rrule", help="RFC 5545 RRULE, e.g. FREQ=WEEKLY;COUNT=4"),
    Opt("--status", choices=("confirmed", "tentative", "cancelled"), help="Event status"),
    Opt("--transparency", choices=("opaque", "transparent"), help="Busy (opaque) or free (transparent)"),
    Opt("--attendees", help='JSON list, e.g. [{"name":"Ann","email":"ann@example.com"}]'),
    Opt("--source-type", help="Origin tag (manual, crm, tasks, email, agent, ...)"),
    Opt("--source-url", help="Link back to the originating object"),
]

_BOOKING_FIELD_OPTS = [
    _i("--duration-minutes", help="Meeting length (5-480)"),
    Opt("--description", help="Public description"),
    _i("--availability-schedule-id", help="Availability schedule id (default: owner's default)"),
    _i("--buffer-before-minutes", help="Buffer before (0-240)"),
    _i("--buffer-after-minutes", help="Buffer after (0-240)"),
    _i("--min-notice-minutes", help="Minimum notice"),
    _i("--max-advance-days", help="How far ahead guests may book (1-365)"),
    Opt("--location-type", choices=("video", "in_person", "phone", "custom"), help="Location type"),
    Opt("--location-value", help="URL, address or phone"),
    _b("--requires-approval", help="Bookings become pending proposals (true/false)"),
    Opt("--questions", help='JSON list of {"id","label","type","required"} questions'),
    _b("--is-active", help="Booking page active (true/false)"),
    _i("--owner-user-id", help="Owner (admin only)"),
]

_POLICY_FIELD_OPTS = [
    Opt("--permission-level", choices=("freebusy_only", "read_details", "propose_hold", "book_within_rules", "full_manage"),
        help="Permission level"),
    _i("--calendar-id", help="Pin the policy to one calendar (omit for all)"),
    _i("--max-duration-minutes", help="Guardrail: longest bookable event"),
    _i("--min-notice-minutes", help="Guardrail: minimum lead time"),
    _i("--max-advance-days", help="Guardrail: furthest-out start"),
    _i("--allowed-schedule-id", help="Guardrail: working-hours schedule id"),
    _i("--hold-ttl-minutes", help="Hold lifetime (15-10080)"),
    _b("--allow-double-book", help="Guardrail: allow overlapping busy blocks (true/false)"),
    _i("--auto-confirm-max-attendees", help="Guardrail: max attendees for auto-confirm"),
    Opt("--allowed-source-types", help="Comma list from crm,tasks,email,agent"),
    _b("--is-active", help="Policy active (true/false)"),
    _i("--owner-user-id", help="Owner (admin only)"),
]

_FEED_FIELD_OPTS = [
    _i("--poll-interval-minutes", help="5-1440"),
    _b("--include-in-freebusy", help="Count feed busy time in free/busy (true/false)"),
    _b("--is-enabled", help="Feed enabled (true/false)"),
]


def _pick(a: Dict[str, Any], *names: str) -> Dict[str, Any]:
    return {n: a[n] for n in names if a.get(n) is not None}


def _event_fields(a: Dict[str, Any]) -> Dict[str, Any]:
    f = _pick(a, "title", "description", "location", "meeting_url", "all_day", "timezone", "rrule", "status",
              "transparency", "source_type", "source_url")
    if a.get("attendees") is not None:
        f["attendees"] = _json_arg(a["attendees"], "attendees")
    return f


def _policy_fields(a: Dict[str, Any]) -> Dict[str, Any]:
    f = _pick(a, "permission_level", "calendar_id", "max_duration_minutes", "min_notice_minutes", "max_advance_days",
              "allowed_schedule_id", "hold_ttl_minutes", "allow_double_book", "auto_confirm_max_attendees",
              "is_active", "owner_user_id")
    if a.get("allowed_source_types") is not None:
        f["allowed_source_types"] = _csv(a["allowed_source_types"])
    return f


def _booking_fields(a: Dict[str, Any]) -> Dict[str, Any]:
    f = _pick(a, "duration_minutes", "description", "availability_schedule_id", "buffer_before_minutes",
              "buffer_after_minutes", "min_notice_minutes", "max_advance_days", "location_type", "location_value",
              "requires_approval", "is_active", "owner_user_id")
    if a.get("questions") is not None:
        f["questions"] = _json_arg(a["questions"], "questions")
    return f


def _read_ics(a: Dict[str, Any]) -> str:
    if a.get("ics") is not None:
        return a["ics"]
    if a.get("ics_file"):
        return Path(a["ics_file"]).read_text(encoding="utf-8")
    raise ValueError("Provide --ics (ICS text) or --ics-file (path)")


def _export_ics(c: CalendarClient, a: Dict[str, Any]) -> Dict[str, Any]:
    return {"calendar_id": a["calendar_id"], "ics": c.export_ics(**_pick(
        a, "calendar_id", "include_cancelled", "start_utc", "end_utc", "event_id"))}


def _build_commands() -> List[Command]:
    S, T = "start-utc", "end-utc"
    owner = _i("--owner-user-id", help="Owner user id (admin / policy-granted agents)")
    cmds = [
        Command("health", "GET /api/health.php", [], lambda c, a: c.health()),
        # ---- users / keys / audit
        Command("list-users", "GET /api/list-users.php (admin)", [
            Opt("--account-type", choices=("human", "agent"), help="Filter by account type"),
            _b("--include-inactive", help="Include deactivated users (true/false)"),
        ], lambda c, a: c.list_users(**_pick(a, "account_type", "include_inactive"))),
        Command("create-user", "POST /api/create-user.php (admin)", [
            Opt("--username", required=True), Opt("--email", required=True), Opt("--password"),
            Opt("--role", choices=("admin", "user")), Opt("--account-type", choices=("human", "agent")),
            Opt("--timezone"), Opt("--skin-slug", help="hey, ledger, brutalist or obsidian"),
        ], lambda c, a: c.create_user(**_pick(a, "username", "email", "password", "role", "account_type", "timezone", "skin_slug"))),
        Command("update-user", "POST /api/update-user.php", [
            _i("--user-id", help="Target user (default: yourself)"), Opt("--email"), Opt("--password"),
            Opt("--role", choices=("admin", "user")), Opt("--timezone"), Opt("--skin-slug"),
            _b("--is-active"), _b("--must-change-password"),
        ], lambda c, a: c.update_user(**_pick(a, "user_id", "email", "password", "role", "timezone", "skin_slug", "is_active", "must_change_password"))),
        Command("list-api-keys", "GET /api/list-api-keys.php", [
            _i("--user-id", help="Another user's keys (admin)"), _b("--all-users", help="All users' keys (admin)"),
        ], lambda c, a: c.list_api_keys(user_id=a.get("user_id"), all_users=bool(a.get("all_users")))),
        Command("create-api-key", "POST /api/create-api-key.php", [
            Opt("--name", required=True), _i("--user-id", help="Key owner (admin)"),
            Opt("--scopes", help="Comma-separated scopes"), Opt("--expires-at", help="Future ISO-8601 time"),
        ], lambda c, a: c.create_api_key(a["name"], user_id=a.get("user_id"), scopes=_csv(a.get("scopes")), expires_at=a.get("expires_at"))),
        Command("revoke-api-key", "POST /api/revoke-api-key.php", [
            _i("--key-id", "--id", required=True, help="API key id"),
        ], lambda c, a: c.revoke_api_key(a["key_id"])),
        Command("list-audit-logs", "GET /api/list-audit-logs.php (admin)", [
            _i("--actor-user-id"), Opt("--action"), Opt("--entity-type"), _i("--limit"),
        ], lambda c, a: c.list_audit_logs(**_pick(a, "actor_user_id", "action", "entity_type", "limit"))),
        # ---- calendars
        Command("list-calendars", "GET /api/list-calendars.php", [
            owner, _b("--include-archived"),
        ], lambda c, a: c.list_calendars(**_pick(a, "owner_user_id", "include_archived"))),
        Command("create-calendar", "POST /api/create-calendar.php", [
            Opt("--name", required=True), Opt("--color", help="Color token, e.g. ev-1"), Opt("--timezone"),
            _b("--is-default"), _b("--include-in-freebusy"), Opt("--export-mode", choices=("full", "busy_only")),
            _i("--owner-user-id", help="Owner (admin)"),
        ], lambda c, a: c.create_calendar(a["name"], **_pick(a, "color", "timezone", "is_default", "include_in_freebusy", "export_mode", "owner_user_id"))),
        Command("update-calendar", "POST /api/update-calendar.php", [
            _i("--id", "--calendar-id", required=True, help="Calendar id"), Opt("--name"), Opt("--color"), Opt("--timezone"),
            _b("--is-default"), _b("--include-in-freebusy"), Opt("--export-mode", choices=("full", "busy_only")),
            _b("--rotate-feed-token", help="Issue a new private ICS feed token"),
        ], lambda c, a: c.update_calendar(a["id"], **_pick(a, "name", "color", "timezone", "is_default", "include_in_freebusy", "export_mode", "rotate_feed_token"))),
        Command("delete-calendar", "POST /api/delete-calendar.php (archives)", [
            _i("--id", "--calendar-id", required=True, help="Calendar id"),
        ], lambda c, a: c.delete_calendar(a["id"])),
        # ---- events
        Command("list-events", "GET /api/list-events.php", [
            Opt("--start-utc", required=True, help="Range start (ISO-8601)"), Opt("--end-utc", required=True, help="Range end"),
            Opt("--calendar-ids", help="Comma-separated calendar ids"), owner,
            Opt("--status", choices=("confirmed", "tentative", "cancelled")), _b("--include-cancelled"),
            _b("--expand-recurrence", help="Expand recurring series (default true)"),
        ], lambda c, a: c.list_events(a["start_utc"], a["end_utc"], **_pick(a, "calendar_ids", "owner_user_id", "status", "include_cancelled", "expand_recurrence"))),
        Command("get-event", "GET /api/get-event.php", [
            _i("--id", "--event-id", required=True, help="Event id"),
        ], lambda c, a: c.get_event(a["id"])),
        Command("search-events", "GET /api/search-events.php", [
            Opt("--q", required=True, help="Search text"), _i("--limit", help="Max results (default 50)"), owner,
        ], lambda c, a: c.search_events(a["q"], **_pick(a, "limit", "owner_user_id"))),
        Command("create-event", "POST /api/create-event.php", [
            _i("--calendar-id", required=True), Opt("--title", required=True),
            Opt("--start-utc", required=True), Opt("--end-utc", required=True),
        ] + [o for o in _EVENT_FIELD_OPTS if o.dest != "title"],
            lambda c, a: c.create_event(a["calendar_id"], a["title"], a["start_utc"], a["end_utc"], **_event_fields({k: v for k, v in a.items() if k != "title"}))),
        Command("update-event", "POST /api/update-event.php (supports optimistic locking)", [
            _i("--id", "--event-id", required=True, help="Event id"),
            _i("--expected-version", help="Reject with a 409 conflict if the stored version differs"),
            Opt("--start-utc"), Opt("--end-utc"), _i("--calendar-id", help="Move to another calendar"),
        ] + _EVENT_FIELD_OPTS,
            lambda c, a: c.update_event(a["id"], expected_version=a.get("expected_version"),
                                        **_pick(a, "start_utc", "end_utc", "calendar_id"), **_event_fields(a))),
        Command("delete-event", "POST /api/delete-event.php (soft-cancels by default)", [
            _i("--id", "--event-id", required=True, help="Event id"), _b("--hard-delete", help="Remove the row entirely"),
        ], lambda c, a: c.delete_event(a["id"], hard_delete=a.get("hard_delete"))),
        # ---- free/busy
        Command("freebusy", "GET /api/freebusy.php", [
            Opt("--start-utc", required=True), Opt("--end-utc", required=True), _i("--user-id", help="Whose calendars (default: you)"),
            Opt("--calendar-ids", help="Comma-separated calendar ids"), _i("--buffer-before-min"), _i("--buffer-after-min"),
            _b("--include-sources", help="Title-free source tags per busy block"),
        ], lambda c, a: c.freebusy(a["start_utc"], a["end_utc"], **_pick(a, "user_id", "calendar_ids", "buffer_before_min", "buffer_after_min", "include_sources"))),
        Command("find-slots", "GET /api/find-slots.php", [
            Opt("--start-utc", required=True), Opt("--end-utc", required=True),
            _i("--duration-minutes", help="5-480, default 30"), _i("--step-minutes", help="5-480, default 15"),
            _i("--schedule-id"), _i("--min-notice-minutes"), _i("--buffer-before-minutes"), _i("--buffer-after-minutes"),
            Opt("--calendar-ids"), _i("--max-slots", help="1-1000, default 200"), _i("--user-id"),
        ], lambda c, a: c.find_slots(a["start_utc"], a["end_utc"], **_pick(a, "duration_minutes", "step_minutes", "schedule_id", "min_notice_minutes", "buffer_before_minutes", "buffer_after_minutes", "calendar_ids", "max_slots", "user_id"))),
        # ---- proposals
        Command("propose-event", "POST /api/propose-event.php", [
            Opt("--action-type", choices=("create_event", "reschedule_event", "cancel_event"), help="Default create_event"),
            _i("--calendar-id"), Opt("--title"), Opt("--start-utc"), Opt("--end-utc"),
            _i("--target-event-id", help="Needed for reschedule_event / cancel_event"), Opt("--rationale"),
            Opt("--description"), Opt("--location"), Opt("--attendees", help="JSON list"), Opt("--source-type"),
            Opt("--source-url"), _b("--create-hold", help="Place a tentative hold (default true)"),
        ], lambda c, a: c.propose_event(**_pick(a, "action_type", "calendar_id", "title", "start_utc", "end_utc", "target_event_id", "rationale", "description", "location", "source_type", "source_url", "create_hold"),
                                       **({"attendees": _json_arg(a["attendees"], "attendees")} if a.get("attendees") is not None else {}))),
        Command("list-proposals", "GET /api/list-proposals.php", [
            Opt("--status", choices=("pending", "approved", "rejected", "expired", "withdrawn")), _i("--calendar-id"),
            _i("--limit"), _b("--include-conflicts"), owner,
        ], lambda c, a: c.list_proposals(**_pick(a, "status", "calendar_id", "limit", "include_conflicts", "owner_user_id"))),
        Command("get-proposal", "GET /api/get-proposal.php", [
            _i("--id", "--proposal-id", required=True, help="Proposal id"),
        ], lambda c, a: c.get_proposal(a["id"])),
        Command("proposals-count", "GET /api/proposals-count.php (humans)", [owner],
                lambda c, a: c.proposals_count(**_pick(a, "owner_user_id"))),
        Command("approve-proposal", "POST /api/approve-proposal.php (humans)", [
            _i("--id", "--proposal-id", required=True, help="Proposal id"),
            Opt("--edits", help="JSON object of field edits (title,start_utc,end_utc,...)"),
            _b("--force-conflicts", help="Approve despite live conflicts"), Opt("--decision-note"),
        ], lambda c, a: c.approve_proposal(a["id"], edits=_json_arg(a.get("edits"), "edits"), force_conflicts=a.get("force_conflicts"), decision_note=a.get("decision_note"))),
        Command("reject-proposal", "POST /api/reject-proposal.php (humans)", [
            _i("--id", "--proposal-id", required=True, help="Proposal id"), Opt("--reason"),
        ], lambda c, a: c.reject_proposal(a["id"], reason=a.get("reason"))),
        # ---- availability
        Command("list-availability", "GET /api/list-availability.php", [_i("--user-id")],
                lambda c, a: c.list_availability(**_pick(a, "user_id"))),
        Command("save-availability", "POST /api/save-availability.php", [
            _i("--id", "--schedule-id", help="Update this schedule (omit to create)"), Opt("--name"),
            Opt("--rules", help='JSON: {"mon":[{"start":"09:00","end":"17:00"}],...}'),
            Opt("--overrides", help='JSON: {"2026-12-25":[]}'), Opt("--timezone"), _b("--is-default"), _i("--user-id"),
        ], lambda c, a: c.save_availability(schedule_id=a.get("id"), rules=_json_arg(a.get("rules"), "rules"), overrides=_json_arg(a.get("overrides"), "overrides"), **_pick(a, "name", "timezone", "is_default", "user_id"))),
        Command("delete-availability", "POST /api/delete-availability.php", [
            _i("--id", "--schedule-id", required=True),
        ], lambda c, a: c.delete_availability(a["id"])),
        # ---- agent policies
        Command("list-agent-policies", "GET /api/list-agent-policies.php", [
            owner, _i("--agent-user-id"),
        ], lambda c, a: c.list_agent_policies(**_pick(a, "owner_user_id", "agent_user_id"))),
        Command("upsert-agent-policy", "POST /api/upsert-agent-policy.php (humans)", [
            _i("--id", "--policy-id", help="Update this policy"), _i("--agent-user-id"),
        ] + _POLICY_FIELD_OPTS,
            lambda c, a: c.upsert_agent_policy(policy_id=a.get("id"), agent_user_id=a.get("agent_user_id"), **_policy_fields(a))),
        Command("delete-agent-policy", "POST /api/delete-agent-policy.php (humans)", [
            _i("--id", "--policy-id", required=True),
        ], lambda c, a: c.delete_agent_policy(a["id"])),
        Command("check-agent-policy", "POST /api/check-agent-policy.php (dry run)", [
            Opt("--action", required=True, choices=("freebusy", "read_events", "propose_hold", "create_event", "update_event", "delete_event")),
            _i("--agent-user-id"), _i("--owner-user-id"), _i("--calendar-id"), Opt("--start-utc"), Opt("--end-utc"),
            _b("--all-day"), Opt("--timezone"), Opt("--source-type"), Opt("--rrule"),
        ], lambda c, a: c.check_agent_policy(a["action"], **_pick(a, "agent_user_id", "owner_user_id", "calendar_id", "start_utc", "end_utc", "all_day", "timezone", "source_type", "rrule"))),
        # ---- booking types
        Command("list-booking-types", "GET /api/list-booking-types.php (humans)", [
            owner, _b("--include-inactive"),
        ], lambda c, a: c.list_booking_types(**_pick(a, "owner_user_id", "include_inactive"))),
        Command("create-booking-type", "POST /api/create-booking-type.php (humans)", [
            Opt("--slug", required=True), Opt("--title", required=True), _i("--calendar-id", required=True),
        ] + [o for o in _BOOKING_FIELD_OPTS],
            lambda c, a: c.create_booking_type(a["slug"], a["title"], a["calendar_id"], **_booking_fields(a))),
        Command("update-booking-type", "POST /api/update-booking-type.php (humans)", [
            _i("--id", "--booking-type-id", required=True), Opt("--slug"), Opt("--title"), _i("--calendar-id"),
        ] + [o for o in _BOOKING_FIELD_OPTS],
            lambda c, a: c.update_booking_type(a["id"], **_pick(a, "slug", "title", "calendar_id"), **_booking_fields(a))),
        Command("delete-booking-type", "POST /api/delete-booking-type.php (humans)", [
            _i("--id", "--booking-type-id", required=True),
        ], lambda c, a: c.delete_booking_type(a["id"])),
        # ---- external feeds
        Command("list-external-feeds", "GET /api/list-external-feeds.php", [owner],
                lambda c, a: c.list_external_feeds(**_pick(a, "owner_user_id"))),
        Command("create-external-feed", "POST /api/create-external-feed.php", [
            Opt("--name", required=True), Opt("--url", required=True, help="https ICS URL (SSRF-guarded)"),
            _i("--owner-user-id"),
        ] + _FEED_FIELD_OPTS,
            lambda c, a: c.create_external_feed(a["name"], a["url"], **_pick(a, "poll_interval_minutes", "include_in_freebusy", "is_enabled", "owner_user_id"))),
        Command("update-external-feed", "POST /api/update-external-feed.php", [
            _i("--id", "--feed-id", required=True), Opt("--name"), Opt("--url"),
        ] + _FEED_FIELD_OPTS,
            lambda c, a: c.update_external_feed(a["id"], **_pick(a, "name", "url", "poll_interval_minutes", "include_in_freebusy", "is_enabled"))),
        Command("delete-external-feed", "POST /api/delete-external-feed.php", [
            _i("--id", "--feed-id", required=True),
        ], lambda c, a: c.delete_external_feed(a["id"])),
        Command("sync-external-feed", "POST /api/sync-external-feed.php", [
            _i("--id", "--feed-id", required=True),
        ], lambda c, a: c.sync_external_feed(a["id"])),
        Command("list-external-busy", "GET /api/list-external-busy.php", [
            Opt("--start-utc", required=True), Opt("--end-utc", required=True), _b("--only-freebusy"),
        ], lambda c, a: c.list_external_busy(a["start_utc"], a["end_utc"], only_freebusy=a.get("only_freebusy"))),
        # ---- ICS
        Command("import-ics", "POST /api/import-ics.php", [
            _i("--calendar-id", required=True), Opt("--ics", help="ICS text"), Opt("--ics-file", help="Path to an .ics file"),
        ], lambda c, a: c.import_ics(a["calendar_id"], _read_ics(a))),
        Command("export-ics", "GET /api/export-ics.php (returns ICS text in `ics`)", [
            _i("--calendar-id", required=True), _b("--include-cancelled"), Opt("--start-utc"), Opt("--end-utc"), _i("--event-id"),
        ], _export_ics),
        # ---- outbox / webhooks
        Command("poll-outbox", "GET /api/poll-outbox.php", [
            _i("--after-id", help="Resume marker: only events after this id"), _i("--limit"), Opt("--event-type"), owner,
        ], lambda c, a: c.poll_outbox(**_pick(a, "after_id", "limit", "event_type", "owner_user_id"))),
        Command("list-webhooks", "GET /api/list-webhooks.php (humans)", [owner],
                lambda c, a: c.list_webhooks(**_pick(a, "owner_user_id"))),
        Command("create-webhook", "POST /api/create-webhook.php (humans)", [
            Opt("--url", required=True), Opt("--name"), Opt("--event-types", help="'*' or comma list, e.g. proposal.created,event.booked"),
            _b("--is-active"), _i("--owner-user-id"),
        ], lambda c, a: c.create_webhook(a["url"], name=a.get("name"), event_types=_csv(a.get("event_types")), is_active=a.get("is_active"), owner_user_id=a.get("owner_user_id"))),
        Command("update-webhook", "POST /api/update-webhook.php (humans)", [
            _i("--id", "--webhook-id", required=True), Opt("--name"), Opt("--url"), Opt("--event-types"), _b("--is-active"),
            _b("--rotate-secret", help="Issue a new signing secret (returned once)"),
        ], lambda c, a: c.update_webhook(a["id"], event_types=_csv(a.get("event_types")), **_pick(a, "name", "url", "is_active", "rotate_secret"))),
        Command("delete-webhook", "POST /api/delete-webhook.php (humans)", [
            _i("--id", "--webhook-id", required=True),
        ], lambda c, a: c.delete_webhook(a["id"])),
    ]
    return cmds


COMMANDS: List[Command] = _build_commands()
COMMAND_MAP: Dict[str, Command] = {c.name: c for c in COMMANDS}


def _make_handler(cmd: Command) -> Handler:
    def handler(args: Dict[str, Any], api_key: str) -> Dict[str, Any]:
        def run() -> Dict[str, Any]:
            result = cmd.call(get_client(api_key), args)
            return _ok_from_api(result)

        return _wrap(run)

    handler.__name__ = cmd.name.replace("-", "_")
    return handler


def run_tool_help(args: Dict[str, Any], api_key: str) -> Dict[str, Any]:
    return tool_profiles.tool_help(args.get("query") or "", args.get("profile") or "full")


def command_handlers() -> Dict[str, Handler]:
    """Resolved at call time so tests can monkeypatch."""
    handlers: Dict[str, Handler] = {c.name: _make_handler(c) for c in COMMANDS}
    handlers["tool-help"] = run_tool_help
    return handlers


# --------------------------------------------------------------------------- describe


def _arg_type_name(action: argparse.Action) -> str:
    if isinstance(action, (argparse._StoreTrueAction, argparse._StoreFalseAction)):
        return "boolean"
    if action.type is _cli_bool:
        return "boolean"
    if action.type is int:
        return "integer"
    if action.type is float:
        return "number"
    return "string"


def _canonical_option_name(action: argparse.Action) -> str:
    for option in action.option_strings:
        if option.startswith("--"):
            return option[2:]
    return action.dest.replace("_", "-")


def _describe_action(action: argparse.Action) -> Optional[Dict[str, Any]]:
    if action.dest == "help" or action.help == argparse.SUPPRESS:
        return None
    description = action.help or ""
    if action.choices:
        description = f"{description} Choices: {', '.join(str(c) for c in action.choices)}".strip()
    required = bool(getattr(action, "required", False))
    if action.dest == "api_key" and resolve_api_key(None):
        required = False
        description = (description + " Optional when CALENDAR_SMCP_API_KEY (or CALENDAR_API_KEY) is set.").strip()
    described: Dict[str, Any] = {
        "name": _canonical_option_name(action),
        "type": _arg_type_name(action),
        "description": description,
        "required": required,
        "default": None if action.default is argparse.SUPPRESS else action.default,
    }
    if isinstance(action, argparse._StoreTrueAction):
        described["action"] = "store_true"
    elif isinstance(action, argparse._StoreFalseAction):
        described["action"] = "store_false"
    return described


def get_plugin_description(parser: argparse.ArgumentParser) -> Dict[str, Any]:
    commands: List[Dict[str, Any]] = []
    for action in parser._actions:
        if isinstance(action, argparse._SubParsersAction):
            helps = {a.dest: a.help for a in action._get_subactions()}
            for name, sub in sorted(action.choices.items()):
                params = [d for d in (_describe_action(x) for x in sub._actions) if d is not None]
                commands.append({"name": name, "description": helps.get(name, ""), "parameters": params})
    return {
        "contract_version": "1.0",
        "plugin": {
            "name": "calendar",
            "version": PLUGIN_VERSION,
            "description": "Sanctum Calendar API - SMCP CLI mirrors calendar_sdk (API-key routes)",
        },
        "commands": commands,
    }


# --------------------------------------------------------------------------- parser / main


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(
        description="Sanctum Calendar API - SMCP plugin (parity with the Python SDK / API-key HTTP API)",
        formatter_class=argparse.RawDescriptionHelpFormatter,
    )
    parser.add_argument("--describe", action="store_true", help="JSON plugin + command schema for MCP")
    parser.add_argument(
        "--describe-profile", metavar="PROFILE", choices=tuple(tool_profiles.PROFILES),
        help="With --describe: filter commands to a named exposure profile",
    )
    parser.add_argument("--debug", action="store_true", help="Include tracebacks in error JSON")
    sub = parser.add_subparsers(dest="command", help="Command")

    for cmd in COMMANDS:
        p = sub.add_parser(cmd.name, help=cmd.help)
        p.add_argument("--api-key", dest="api_key", help="API key (or CALENDAR_SMCP_API_KEY / CALENDAR_API_KEY)")
        for opt in cmd.opts:
            kwargs: Dict[str, Any] = {"dest": opt.dest, "type": opt.type, "help": opt.help, "default": opt.default}
            if opt.required:
                kwargs["required"] = True
            if opt.choices:
                kwargs["choices"] = opt.choices
            p.add_argument(*opt.flags, **kwargs)

    p = sub.add_parser("tool-help", help="Intent -> recommended calendar commands for a profile (no API call)")
    p.add_argument("query", nargs="?", default="", help="Intent keywords (freebusy, propose, booking, ...)")
    p.add_argument("--profile", choices=tuple(tool_profiles.PROFILES), default="full", help="Exposure profile")
    return parser


def _camel_to_kebab_option(opt: str) -> str:
    """--eventId / --event_id -> --event-id (value after ``=`` untouched)."""
    if not opt.startswith("--") or opt.startswith("---"):
        return opt
    body, eq, rest = opt[2:].partition("=")
    body = body.replace("_", "-")
    body = re.sub(r"([a-z0-9])([A-Z])", r"\1-\2", body).lower()
    while "--" in body:
        body = body.replace("--", "-")
    return "--" + body + eq + rest


def _normalize_argv(argv: List[str]) -> List[str]:
    return [_camel_to_kebab_option(a) if a.startswith("--") else a for a in argv]


def _emit(payload: Dict[str, Any], also_stderr: bool = False) -> None:
    text = json.dumps(payload, indent=2)
    if also_stderr:
        print(text, file=sys.stderr)
    print(text)


def main(argv: Optional[List[str]] = None) -> None:
    global DEBUG_TRACEBACKS
    parser = build_parser()
    raw = sys.argv[1:] if argv is None else argv
    try:
        args = parser.parse_args(_normalize_argv(list(raw)))
    except SystemExit as e:
        if e.code == 0:
            raise
        _emit(_error_response("Invalid arguments. Check command syntax.", "argument_error", include_traceback=False), True)
        sys.exit(e.code if isinstance(e.code, int) else 2)

    DEBUG_TRACEBACKS = bool(getattr(args, "debug", False))

    if args.describe:
        desc = get_plugin_description(parser)
        if args.describe_profile:
            desc = tool_profiles.filter_plugin_description(desc, args.describe_profile)
        print(json.dumps(desc, indent=2))
        sys.exit(0)

    if not args.command:
        parser.print_help()
        sys.exit(1)

    if args.command == "tool-help":
        result = run_tool_help({"query": args.query, "profile": args.profile}, "")
        print(json.dumps(result, indent=2))
        sys.exit(0 if result.get("status") == "success" else 1)

    api_key = resolve_api_key(getattr(args, "api_key", None))
    if not api_key:
        _emit(_error_response(
            "API key is required (--api-key or CALENDAR_SMCP_API_KEY / CALENDAR_API_KEY env).",
            "validation_error", include_traceback=False), True)
        sys.exit(1)

    skip = {"command", "describe", "describe_profile", "api_key", "debug"}
    args_dict = {k: v for k, v in vars(args).items() if k not in skip and v is not None}

    handler = command_handlers().get(args.command)
    if handler is None:  # pragma: no cover - argparse already rejects unknown commands
        _emit(_error_response(f"Unknown command: {args.command}", "argument_error", include_traceback=False))
        sys.exit(1)

    try:
        result = handler(args_dict, api_key)
    except Exception as e:  # noqa: BLE001
        _emit(_error_response(str(e), "unknown_error"), True)
        sys.exit(1)
    print(json.dumps(result, indent=2))
    sys.exit(0 if result.get("status") == "success" else 1)


if __name__ == "__main__":
    main()
