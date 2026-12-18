"""Tool exposure profiles (no network)."""

from __future__ import annotations

import pytest

import cli_loader
import tool_profiles as tp

PROFILE_NAMES = ["calendar_freebusy", "calendar_scheduler", "calendar_assistant", "calendar_admin", "amy_calendar", "full"]

EVENT_DETAIL_TOOLS = {"list-events", "get-event", "search-events", "create-event", "update-event", "delete-event",
                      "export-ics", "poll-outbox", "list-external-busy", "list-booking-types"}
ADMIN_ONLY_MUTATIONS = {"create-user", "update-user", "list-users", "create-api-key", "revoke-api-key", "list-api-keys",
                        "list-audit-logs", "create-webhook", "update-webhook", "delete-webhook", "list-webhooks",
                        "create-external-feed", "update-external-feed", "delete-external-feed", "sync-external-feed",
                        "upsert-agent-policy", "delete-agent-policy", "import-ics", "create-calendar",
                        "delete-calendar", "update-calendar", "save-availability", "delete-availability",
                        "create-booking-type", "update-booking-type", "delete-booking-type"}


def test_all_profiles_defined():
    assert list(tp.PROFILES) == PROFILE_NAMES
    assert tp.PROFILES["full"] == frozenset()
    assert tp.PROFILE_NOISE == frozenset({"health"})


def test_freebusy_profile_has_no_event_detail_tools():
    assert tp.PROFILES["calendar_freebusy"] == {"freebusy", "find-slots", "list-calendars", "tool-help"}
    assert not (tp.PROFILES["calendar_freebusy"] & EVENT_DETAIL_TOOLS)


def test_profiles_are_nested():
    f, s, a, adm = (tp.PROFILES[n] for n in ("calendar_freebusy", "calendar_scheduler", "calendar_assistant", "calendar_admin"))
    assert f < s < a < adm
    assert s - f == {"propose-event", "list-proposals", "get-proposal", "proposals-count", "list-availability"}
    assert a - s == {"list-events", "get-event", "search-events", "create-event", "update-event", "delete-event",
                     "list-booking-types", "list-external-busy", "export-ics", "poll-outbox"}
    assert not (s & EVENT_DETAIL_TOOLS)
    assert {"approve-proposal", "reject-proposal", "list-users", "create-api-key", "list-audit-logs",
            "upsert-agent-policy", "import-ics", "create-webhook"} <= adm


def test_amy_profile_excludes_destructive_admin_tools():
    amy = tp.PROFILES["amy_calendar"]
    assert not (amy & ADMIN_ONLY_MUTATIONS)
    assert {"create-event", "update-event", "delete-event", "propose-event", "approve-proposal", "reject-proposal",
            "freebusy", "find-slots", "tool-help"} <= amy
    assert len(amy) == 19


def test_every_profile_command_exists_in_cli():
    cli = cli_loader.load_cli()
    names = {c.name for c in cli.COMMANDS} | {"tool-help"}
    for name, cmds in tp.PROFILES.items():
        assert cmds <= names, (name, cmds - names)
    assert len(names) == 51  # 50 API commands + tool-help


def test_normalize_profile():
    assert tp.normalize_profile(None) == "full"
    assert tp.normalize_profile("  Amy_Calendar ") == "amy_calendar"
    with pytest.raises(ValueError, match="Unknown profile"):
        tp.normalize_profile("chatter")


@pytest.mark.parametrize("profile", PROFILE_NAMES)
def test_command_allowed_matches_membership(profile):
    for cmd in ("freebusy", "list-events", "create-user", "health", "tool-help"):
        expected = (cmd != "health") if profile == "full" else cmd in tp.PROFILES[profile]
        assert tp.command_allowed(cmd, profile) is expected
    with pytest.raises(ValueError):
        tp.command_allowed("freebusy", "nope")


def test_filter_plugin_description():
    desc = {"plugin": {"name": "calendar"}, "commands": [{"name": n} for n in
            ("health", "freebusy", "list-events", "tool-help", "find-slots", "list-calendars")]}
    out = tp.filter_plugin_description(desc, "calendar_freebusy")
    assert [c["name"] for c in out["commands"]] == ["freebusy", "tool-help", "find-slots", "list-calendars"]
    assert out["profile"] == "calendar_freebusy" and out["command_count"] == 4
    assert len(desc["commands"]) == 6  # input untouched
    full = tp.filter_plugin_description(desc, "full")
    assert "health" not in [c["name"] for c in full["commands"]] and full["command_count"] == 5
    assert tp.filter_plugin_description({}, "full")["commands"] == []


def test_tool_help():
    out = tp.tool_help("freebusy availability", "calendar_freebusy")
    assert out["status"] == "success" and out["profile"] == "calendar_freebusy"
    tools = {t for m in out["matches"] for t in m["tools"]}
    assert tools and tools <= tp.PROFILES["calendar_freebusy"]
    assert "list-events" not in tools

    admin = tp.tool_help("api keys audit", "calendar_admin")
    assert any("create-api-key" in m["tools"] for m in admin["matches"])
    assert tp.tool_help("api keys audit", "amy_calendar")["matches"] == []
    assert len(tp.tool_help("", "full")["matches"]) == 8  # capped
    assert tp.tool_help("zzzzzz", "full")["matches"] == []
    assert tp.tool_help("propose hold", "calendar_scheduler")["matches"]
    with pytest.raises(ValueError):
        tp.tool_help("x", "bogus")


def test_routes_reference_real_commands():
    cli = cli_loader.load_cli()
    names = {c.name for c in cli.COMMANDS}
    for route in tp.TOOL_HELP_ROUTES:
        assert set(route["tools"]) <= names
