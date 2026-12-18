"""Calendar SMCP tool exposure profiles.

Profiles decide which CLI commands an agent is *shown*. They are a convenience/safety layer only:
the Calendar server still enforces API-key scopes and the 5-level agent policy model
(see docs/agent-policies.md) on every request.
"""

from __future__ import annotations

from typing import Any, Dict, FrozenSet, List

PROFILE_FREEBUSY: FrozenSet[str] = frozenset(
    {
        "freebusy",
        "find-slots",
        "list-calendars",
        "tool-help",
    }
)

PROFILE_SCHEDULER_EXTRA: FrozenSet[str] = frozenset(
    {
        "propose-event",
        "list-proposals",
        "get-proposal",
        "proposals-count",
        "list-availability",
    }
)

PROFILE_ASSISTANT_EXTRA: FrozenSet[str] = frozenset(
    {
        "list-events",
        "get-event",
        "search-events",
        "create-event",
        "update-event",
        "delete-event",
        "list-booking-types",
        "list-external-busy",
        "export-ics",
        "poll-outbox",
    }
)

PROFILE_ADMIN_EXTRA: FrozenSet[str] = frozenset(
    {
        "approve-proposal",
        "reject-proposal",
        "create-calendar",
        "update-calendar",
        "delete-calendar",
        "save-availability",
        "delete-availability",
        "list-agent-policies",
        "upsert-agent-policy",
        "delete-agent-policy",
        "check-agent-policy",
        "create-booking-type",
        "update-booking-type",
        "delete-booking-type",
        "list-external-feeds",
        "create-external-feed",
        "update-external-feed",
        "delete-external-feed",
        "sync-external-feed",
        "import-ics",
        "list-webhooks",
        "create-webhook",
        "update-webhook",
        "delete-webhook",
        "list-users",
        "create-user",
        "update-user",
        "list-api-keys",
        "create-api-key",
        "revoke-api-key",
        "list-audit-logs",
    }
)

# Amy (embedded chat companion) acts with the logged-in human's injected `amy_bridge` API key.
# No user / API-key / webhook / external-feed / policy mutations, no calendar structure changes.
PROFILE_AMY_CALENDAR: FrozenSet[str] = frozenset(
    {
        "list-calendars",
        "list-events",
        "get-event",
        "search-events",
        "create-event",
        "update-event",
        "delete-event",
        "freebusy",
        "find-slots",
        "propose-event",
        "list-proposals",
        "get-proposal",
        "proposals-count",
        "approve-proposal",
        "reject-proposal",
        "list-availability",
        "list-booking-types",
        "list-external-busy",
        "tool-help",
    }
)

PROFILE_NOISE: FrozenSet[str] = frozenset({"health"})

_SCHEDULER = PROFILE_FREEBUSY | PROFILE_SCHEDULER_EXTRA
_ASSISTANT = _SCHEDULER | PROFILE_ASSISTANT_EXTRA
_ADMIN = _ASSISTANT | PROFILE_ADMIN_EXTRA

PROFILES: Dict[str, FrozenSet[str]] = {
    "calendar_freebusy": PROFILE_FREEBUSY,
    "calendar_scheduler": _SCHEDULER,
    "calendar_assistant": _ASSISTANT,
    "calendar_admin": _ADMIN,
    "amy_calendar": PROFILE_AMY_CALENDAR,
    "full": frozenset(),  # empty = all commands (minus PROFILE_NOISE)
}

TOOL_HELP_ROUTES: List[Dict[str, Any]] = [
    {
        "intent": "is the owner free or busy; check availability without seeing event details",
        "tools": ["freebusy", "find-slots"],
        "required": ["start-utc", "end-utc"],
        "anti": "list-events (exposes titles)",
    },
    {
        "intent": "find open meeting time slots",
        "tools": ["find-slots", "list-availability"],
        "required": ["start-utc", "end-utc", "duration-minutes"],
        "anti": "guessing times without checking freebusy",
    },
    {
        "intent": "propose or hold a time slot for owner approval",
        "tools": ["propose-event", "list-proposals", "get-proposal"],
        "required": ["calendar-id", "title", "start-utc", "end-utc"],
        "anti": "create-event when the policy only allows propose_hold",
    },
    {
        "intent": "approve or reject a pending proposal",
        "tools": ["list-proposals", "proposals-count", "approve-proposal", "reject-proposal"],
        "required": ["id"],
        "anti": "agents cannot decide proposals (human only)",
    },
    {
        "intent": "list read search events on the calendar",
        "tools": ["list-events", "get-event", "search-events"],
        "required": ["start-utc and end-utc for list-events", "id for get-event", "q for search-events"],
        "anti": "freebusy when only availability is needed",
    },
    {
        "intent": "create update or cancel an event",
        "tools": ["create-event", "update-event", "delete-event"],
        "required": ["calendar-id, title, start-utc, end-utc for create", "id for update/delete", "expected-version to avoid lost updates"],
        "anti": "propose-event for hold-style requests",
    },
    {
        "intent": "find calendar ids",
        "tools": ["list-calendars"],
        "required": [],
        "anti": "guessing calendar-id",
    },
    {
        "intent": "manage calendars",
        "tools": ["list-calendars", "create-calendar", "update-calendar", "delete-calendar"],
        "required": ["name for create", "id for update/delete"],
        "anti": "available in freebusy/scheduler/assistant profiles",
    },
    {
        "intent": "agent policy permission level guardrails",
        "tools": ["list-agent-policies", "upsert-agent-policy", "delete-agent-policy", "check-agent-policy"],
        "required": ["agent-user-id", "permission-level"],
        "anti": "available only in calendar_admin or full profiles; humans only",
    },
    {
        "intent": "public booking links and booking types",
        "tools": ["list-booking-types", "create-booking-type", "update-booking-type", "delete-booking-type"],
        "required": ["slug, title, calendar-id for create"],
        "anti": "create-event",
    },
    {
        "intent": "external ICS feed sync and external busy time",
        "tools": ["list-external-feeds", "create-external-feed", "sync-external-feed", "list-external-busy"],
        "required": ["name and url for create", "id for sync"],
        "anti": "import-ics (one-off file import)",
    },
    {
        "intent": "import or export ICS calendar data",
        "tools": ["import-ics", "export-ics"],
        "required": ["calendar-id", "ics text for import"],
        "anti": "create-external-feed (subscriptions)",
    },
    {
        "intent": "poll change events outbox webhooks",
        "tools": ["poll-outbox", "list-webhooks", "create-webhook", "update-webhook", "delete-webhook"],
        "required": ["after-id resume marker for poll-outbox", "url for create-webhook"],
        "anti": "polling without an after-id marker",
    },
    {
        "intent": "admin users api keys audit log",
        "tools": ["list-users", "create-user", "update-user", "list-api-keys", "create-api-key", "revoke-api-key", "list-audit-logs"],
        "required": ["admin human account"],
        "anti": "available in calendar_admin or full profiles only",
    },
]


def normalize_profile(name: str | None) -> str:
    key = (name or "full").strip().lower()
    if key not in PROFILES:
        raise ValueError(f"Unknown profile {name!r}; use one of: {', '.join(PROFILES)}")
    return key


def command_allowed(command_name: str, profile: str) -> bool:
    prof = normalize_profile(profile)
    allowed = PROFILES[prof]
    if not allowed:
        return command_name not in PROFILE_NOISE
    return command_name in allowed


def filter_plugin_description(description: Dict[str, Any], profile: str) -> Dict[str, Any]:
    prof = normalize_profile(profile)
    commands = description.get("commands") or []
    filtered = [c for c in commands if command_allowed(c.get("name") or "", prof)]
    out = dict(description)
    out["profile"] = prof
    out["commands"] = filtered
    out["command_count"] = len(filtered)
    return out


def tool_help(query: str, profile: str = "full") -> Dict[str, Any]:
    """Intent -> recommended commands, restricted to what ``profile`` exposes. Needs no API key."""
    prof = normalize_profile(profile)
    tokens = [t for t in (query or "").strip().lower().split() if len(t) > 2]
    matches: List[Dict[str, Any]] = []
    for row in TOOL_HELP_ROUTES:
        blob = " ".join([row.get("intent", ""), " ".join(row.get("tools") or []), row.get("anti", "")]).lower()
        if tokens and not any(t in blob for t in tokens):
            continue
        tools = [t for t in row.get("tools") or [] if command_allowed(t, prof)]
        if tools:
            matches.append({**row, "tools": tools})
    return {
        "status": "success",
        "profile": prof,
        "query": query,
        "matches": matches[:8],
        "hint": "Use calendar__<command> via MCP; times are ISO-8601 UTC; find calendar ids with list-calendars.",
    }
