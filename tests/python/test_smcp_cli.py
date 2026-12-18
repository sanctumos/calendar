"""SMCP CLI contract tests: describe/profiles/tool-help/normalization (offline) and live commands (php -S)."""

from __future__ import annotations

import argparse
import json
import subprocess
import sys

import pytest

import cli_loader
import tool_profiles as tp
from conftest import PLUGIN_DIR, future, plus

cli = cli_loader.load_cli()


@pytest.fixture(autouse=True)
def clean_env(monkeypatch):
    for var in (*cli.API_KEY_ENV_VARS, *cli.BASE_URL_ENV_VARS):
        monkeypatch.delenv(var, raising=False)
    monkeypatch.setattr(cli, "DEBUG_TRACEBACKS", False)


def run(capsys, *argv):
    """Invoke cli.main in-process; returns (exit_code, parsed_json_stdout)."""
    try:
        cli.main(list(argv))
        code = 0
    except SystemExit as e:
        code = e.code if isinstance(e.code, int) else 1
    out = capsys.readouterr().out
    return code, (json.loads(out) if out.strip().startswith("{") else out)


@pytest.fixture
def live(php_server, monkeypatch):
    monkeypatch.setenv("CALENDAR_API_BASE_URL", php_server.base_url)
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", php_server.admin_key)
    return php_server


# ----------------------------------------------------------------------------- offline contract


def test_describe(capsys):
    code, desc = run(capsys, "--describe")
    assert code == 0
    assert desc["contract_version"] == "1.0"
    assert desc["plugin"]["name"] == "calendar" and desc["plugin"]["version"] and desc["plugin"]["description"]
    names = [c["name"] for c in desc["commands"]]
    assert names == sorted(names) and len(names) == 51
    required = {"freebusy", "find-slots", "propose-event", "list-proposals", "get-proposal", "proposals-count",
                "approve-proposal", "reject-proposal", "list-availability", "save-availability", "list-agent-policies",
                "upsert-agent-policy", "delete-agent-policy", "check-agent-policy", "list-booking-types",
                "create-booking-type", "update-booking-type", "delete-booking-type", "list-external-feeds",
                "sync-external-feed", "list-external-busy", "import-ics", "export-ics", "poll-outbox", "list-webhooks",
                "create-webhook", "list-users", "create-user", "list-api-keys", "create-api-key", "revoke-api-key",
                "list-audit-logs", "health", "search-events", "tool-help"}
    assert required <= set(names)
    ev = next(c for c in desc["commands"] if c["name"] == "update-event")
    params = {p["name"]: p for p in ev["parameters"]}
    assert params["id"]["required"] is True and params["id"]["type"] == "integer"
    assert params["expected-version"]["type"] == "integer"
    assert params["all-day"]["type"] == "boolean"
    assert "Choices: confirmed, tentative, cancelled" in params["status"]["description"]
    assert "help" not in params


@pytest.mark.parametrize("profile", list(tp.PROFILES))
def test_describe_profile(capsys, profile):
    code, desc = run(capsys, "--describe", "--describe-profile", profile)
    assert code == 0 and desc["profile"] == profile
    names = {c["name"] for c in desc["commands"]}
    if profile == "full":
        assert "health" not in names and desc["command_count"] == 50
    else:
        assert names == set(tp.PROFILES[profile])
    assert desc["command_count"] == len(desc["commands"])


def test_describe_profile_rejects_unknown(capsys):
    code, out = run(capsys, "--describe", "--describe-profile", "chatter")
    assert code == 2 and out["status"] == "error" and out["error_type"] == "argument_error"


def test_describe_api_key_optional_when_env_set(capsys, monkeypatch):
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", "cal_x")
    _, desc = run(capsys, "--describe")
    p = next(p for c in desc["commands"] if c["name"] == "health" for p in c["parameters"] if p["name"] == "api-key")
    assert p["required"] is False and "CALENDAR_SMCP_API_KEY" in p["description"]


def test_tool_help_needs_no_api_key(capsys):
    code, out = run(capsys, "tool-help", "freebusy", "--profile", "calendar_freebusy")
    assert code == 0 and out["status"] == "success" and out["profile"] == "calendar_freebusy"
    assert out["matches"] and all(set(m["tools"]) <= tp.PROFILES["calendar_freebusy"] for m in out["matches"])
    code, out = run(capsys, "tool-help")
    assert code == 0 and out["profile"] == "full" and out["query"] == ""


def test_missing_api_key(capsys):
    code, out = run(capsys, "list-calendars")
    assert code == 1
    assert out["status"] == "error" and out["error_type"] == "validation_error" and "CALENDAR_SMCP_API_KEY" in out["error"]


def test_no_command_prints_help(capsys):
    code, out = run(capsys)
    assert code == 1 and "usage" in out.lower()


def test_invalid_arguments(capsys):
    code, out = run(capsys, "get-event")  # missing required --id
    assert code == 2 and out["error_type"] == "argument_error"
    code, out = run(capsys, "get-event", "--id", "abc")
    assert code == 2 and out["status"] == "error"


@pytest.mark.parametrize(
    "given,expected",
    [("--eventId", "--event-id"), ("--calendar_ids", "--calendar-ids"), ("--startUtc=2030-01-01T00:00:00Z", "--start-utc=2030-01-01T00:00:00Z"),
     ("--id", "--id"), ("---x", "---x"), ("value", "value"), ("--a__B", "--a-b"), ("--expected_version=1_2", "--expected-version=1_2")],
)
def test_camel_and_snake_normalization(given, expected):
    assert cli._camel_to_kebab_option(given) == expected
    assert cli._normalize_argv(["get-event", given])[1] == expected


def test_cli_bool():
    assert [cli._cli_bool(v) for v in ("true", "1", "YES", "on", " True ")] == [True] * 5
    assert [cli._cli_bool(v) for v in ("false", "0", "no", "off")] == [False] * 4
    with pytest.raises(argparse.ArgumentTypeError):
        cli._cli_bool("maybe")


def test_ok_from_api_renames_status():
    assert cli._ok_from_api({"status": "ok", "db": "ok"}) == {"status": "success", "response_status": "ok", "db": "ok"}


def test_resolve_api_key_and_base_url(monkeypatch):
    assert cli.resolve_api_key("  flag ") == "flag" and cli.resolve_api_key(None) == ""
    monkeypatch.setenv("CALENDAR_API_KEY", "second")
    assert cli.resolve_api_key(None) == "second"
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", "first")
    assert cli.resolve_api_key(None) == "first" and cli.resolve_api_key("flag") == "flag"
    assert cli.resolve_base_url() == cli.DEFAULT_BASE_URL
    monkeypatch.setenv("CALENDAR_BASE_URL", "https://b.test/")
    assert cli.resolve_base_url() == "https://b.test"
    monkeypatch.setenv("CALENDAR_API_BASE_URL", "https://a.test")
    assert cli.resolve_base_url() == "https://a.test"
    with pytest.raises(ValueError):
        cli.get_client("")
    assert cli.get_client("k").base_url == "https://a.test"


def test_helper_parsers():
    assert cli._csv("a, b,,c") == ["a", "b", "c"] and cli._csv(None) is None
    assert cli._json_arg(None, "x") is None and cli._json_arg('{"a":1}', "x") == {"a": 1}
    with pytest.raises(ValueError, match="--attendees must be valid JSON"):
        cli._json_arg("{", "attendees")


def test_wrap_maps_every_error_class():
    from calendar_sdk import (APIError, AuthenticationError, CalendarError, ConflictError, NotFoundError,
                              PolicyDeniedError, RateLimitError, ValidationError)

    def raiser(exc):
        def f():
            raise exc
        return f

    cases = [
        (PolicyDeniedError("p", 403, "policy.x", {"a": 1}), "policy_denied"),
        (AuthenticationError("a", 401, "auth.required"), "authentication_error"),
        (NotFoundError("n", 404), "not_found"),
        (ValidationError("v", 400), "validation_error"),
        (ConflictError("c", 409, "event.version_conflict", {}, {"current_event": {"id": 1}, "conflicts": [1], "nearest_slots": [2]}), "conflict"),
        (RateLimitError("r", 429, retry_after=9), "rate_limited"),
        (RateLimitError("r", 429), "rate_limited"),
        (APIError("x", 500), "api_error"),
        (CalendarError("base"), "calendar_error"),
        (ValueError("bad"), "validation_error"),
        (RuntimeError("boom"), "unknown_error"),
    ]
    for exc, kind in cases:
        out = cli._wrap(raiser(exc))
        assert out["status"] == "error" and out["error_type"] == kind and out["error"]
    conflict = cli._wrap(raiser(cases[4][0]))
    assert conflict["current_event"] == {"id": 1} and conflict["conflicts"] == [1] and conflict["nearest_slots"] == [2]
    assert conflict["error_code"] == "event.version_conflict" and conflict["http_status"] == 409
    assert cli._wrap(raiser(cases[5][0]))["retry_after"] == 9
    assert cli._wrap(raiser(cases[0][0]))["details"] == {"a": 1}
    assert cli._wrap(lambda: {"status": "success"}) == {"status": "success"}


def test_debug_traceback(capsys, monkeypatch):
    monkeypatch.setattr(cli, "DEBUG_TRACEBACKS", True)
    try:
        raise RuntimeError("x")
    except RuntimeError:
        assert "traceback" in cli._error_response("x", "unknown_error")
    code, out = run(capsys, "--debug", "list-calendars")
    assert code == 1 and out["status"] == "error"


def test_handler_crash_becomes_error_envelope(capsys, monkeypatch):
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", "k")
    monkeypatch.setattr(cli, "command_handlers", lambda: {"health": lambda a, k: (_ for _ in ()).throw(RuntimeError("kaboom"))})
    code, out = run(capsys, "health")
    assert code == 1 and out["error"] == "kaboom" and out["error_type"] == "unknown_error"


def test_connection_error_is_json(capsys, monkeypatch):
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", "k")
    monkeypatch.setenv("CALENDAR_API_BASE_URL", "http://127.0.0.1:9")
    code, out = run(capsys, "health")
    assert code == 1 and out["status"] == "error" and out["error_type"] == "api_error"


def test_input_validation_errors(capsys, monkeypatch):
    monkeypatch.setenv("CALENDAR_SMCP_API_KEY", "k")
    code, out = run(capsys, "create-event", "--calendar-id", "1", "--title", "t", "--start-utc", "s", "--end-utc", "e", "--attendees", "{")
    assert code == 1 and out["error_type"] == "validation_error" and "valid JSON" in out["error"]
    code, out = run(capsys, "import-ics", "--calendar-id", "1")
    assert code == 1 and "--ics" in out["error"]
    code, out = run(capsys, "import-ics", "--calendar-id", "1", "--ics-file", "/nonexistent/file.ics")
    assert code == 1 and out["status"] == "error"


def test_script_is_executable_and_runs_as_subprocess():
    assert (PLUGIN_DIR / "cli.py").read_text().startswith("#!/usr/bin/env python3")
    res = subprocess.run([sys.executable, str(PLUGIN_DIR / "cli.py"), "--describe", "--describe-profile", "amy_calendar"],
                         capture_output=True, text=True, timeout=30)
    assert res.returncode == 0
    desc = json.loads(res.stdout)
    assert desc["plugin"]["name"] == "calendar" and desc["command_count"] == 19
    res = subprocess.run([sys.executable, str(PLUGIN_DIR / "cli.py"), "list-calendars"], capture_output=True, text=True,
                         timeout=30, env={"PATH": "/usr/bin:/bin"})
    assert res.returncode == 1 and json.loads(res.stdout)["error_type"] == "validation_error"


# ----------------------------------------------------------------------------- live commands


def test_live_health_and_calendars(capsys, live):
    code, out = run(capsys, "health")
    assert code == 0 and out["status"] == "success" and out["response_status"] == "ok"
    code, out = run(capsys, "list-calendars")
    assert code == 0 and out["calendars"] and out["success"] is True
    code, out = run(capsys, "list-calendars", "--api-key", "cal_" + "1" * 48)
    assert code == 1 and out["error_type"] == "authentication_error" and out["http_status"] == 401
    code, out = run(capsys, "create-calendar", "--name", "CLI Cal", "--color", "ev-3", "--includeInFreebusy", "false", "--export_mode", "busy_only")
    assert code == 0 and out["calendar"]["export_mode"] == "busy_only" and out["calendar"]["include_in_freebusy"] is False
    cid = out["calendar"]["id"]
    code, out = run(capsys, "update-calendar", "--id", str(cid), "--name", "CLI Cal 2", "--rotateFeedToken", "true")
    assert code == 0 and out["calendar"]["name"] == "CLI Cal 2"
    code, out = run(capsys, "delete-calendar", "--calendarId", str(cid))
    assert code == 0 and out["calendar"]["archived_at"]
    code, out = run(capsys, "update-calendar", "--id", "999999", "--name", "x")
    assert code == 1 and out["error_type"] == "not_found"


def test_live_events_and_optimistic_lock(capsys, live):
    _, cals = run(capsys, "list-calendars")
    cid = cals["calendars"][0]["id"]
    start = future(70, 15)
    end = plus(start, 30)
    code, out = run(capsys, "create-event", "--calendarId", str(cid), "--title", "CLI event", "--startUtc", start, "--endUtc", end,
                    "--attendees", '[{"name":"Ann","email":"ann@example.test"}]', "--allDay", "false", "--location", "HQ",
                    "--description", "d", "--meeting-url", "https://m.test/x", "--timezone", "UTC", "--transparency", "opaque",
                    "--source-type", "crm", "--source-url", "https://crm.test/1", "--status", "confirmed")
    assert code == 0, out
    eid = out["event"]["id"]
    code, out = run(capsys, "get-event", "--id", str(eid))
    assert out["event"]["title"] == "CLI event" and out["event"]["location"] == "HQ"
    code, out = run(capsys, "list-events", "--start-utc", plus(start, -60), "--end-utc", plus(end, 60), "--calendar-ids", str(cid),
                    "--include-cancelled", "false", "--expand-recurrence", "true", "--status", "confirmed")
    assert [e["id"] for e in out["events"]] == [eid]
    code, out = run(capsys, "search-events", "--q", "CLI event", "--limit", "5")
    assert out["events"][0]["id"] == eid
    code, out = run(capsys, "update-event", "--eventId", str(eid), "--expectedVersion", "1", "--title", "CLI event v2",
                    "--rrule", "FREQ=DAILY;COUNT=2")
    assert code == 0 and out["event"]["version"] == 2
    code, out = run(capsys, "update-event", "--id", str(eid), "--expected-version", "1", "--title", "stale")
    assert code == 1 and out["error_type"] == "conflict" and out["error_code"] == "event.version_conflict"
    assert out["current_event"]["version"] == 2
    code, out = run(capsys, "export-ics", "--calendar-id", str(cid), "--event-id", str(eid), "--include-cancelled", "true",
                    "--start-utc", plus(start, -24 * 60), "--end-utc", plus(start, 48 * 60))
    assert code == 0 and out["ics"].startswith("BEGIN:VCALENDAR") and "CLI event v2" in out["ics"]
    code, out = run(capsys, "delete-event", "--id", str(eid), "--hard-delete", "true")
    assert code == 0 and out["deleted"] is True


def test_live_freebusy_slots_availability(capsys, live):
    start = future(75, 15)
    s, e = plus(start, -360), plus(start, 360)
    code, out = run(capsys, "freebusy", "--start-utc", s, "--end-utc", e, "--include-sources", "true", "--buffer-before-min", "5",
                    "--buffer-after-min", "5", "--user-id", str(live.admin_id))
    assert code == 0 and out["busy"] == []
    code, out = run(capsys, "find-slots", "--start-utc", s, "--end-utc", e, "--duration-minutes", "30", "--step-minutes", "30",
                    "--max-slots", "5", "--min-notice-minutes", "0", "--buffer-before-minutes", "0", "--buffer-after-minutes", "0")
    assert code == 0 and 0 < len(out["slots"]) <= 5
    code, out = run(capsys, "list-availability")
    assert code == 0 and out["default_schedule"]
    code, out = run(capsys, "save-availability", "--name", "CLI hours", "--rules", '{"tue":[{"start":"10:00","end":"11:00"}]}',
                    "--overrides", "{}", "--timezone", "UTC", "--is-default", "false")
    assert code == 0
    sid = out["schedule"]["id"]
    code, out = run(capsys, "save-availability", "--id", str(sid), "--name", "CLI hours 2")
    assert out["schedule"]["name"] == "CLI hours 2"
    code, out = run(capsys, "delete-availability", "--scheduleId", str(sid))
    assert code == 0 and out["deleted"] is True
    code, out = run(capsys, "list-external-busy", "--start-utc", s, "--end-utc", e, "--only-freebusy", "true")
    assert code == 0 and out["blocks"] == []


def test_live_users_keys_audit_and_policies(capsys, live):
    code, out = run(capsys, "create-user", "--username", "cli-agent", "--email", "cli-agent@example.test",
                    "--account-type", "agent", "--role", "user", "--timezone", "UTC", "--skin-slug", "ledger")
    assert code == 0, out
    agent_id = out["user"]["id"]
    code, out = run(capsys, "list-users", "--account-type", "agent", "--include-inactive", "true")
    assert code == 0 and any(u["id"] == agent_id for u in out["users"])
    code, out = run(capsys, "update-user", "--user-id", str(agent_id), "--timezone", "Europe/Paris", "--is-active", "true",
                    "--role", "user")
    assert code == 0 and out["user"]["timezone"] == "Europe/Paris"
    code, out = run(capsys, "create-api-key", "--name", "cli key", "--user-id", str(agent_id), "--scopes", "calendar, read")
    assert code == 0
    key_id = out["api_key"]["id"]
    code, out = run(capsys, "list-api-keys", "--user-id", str(agent_id))
    assert [k["id"] for k in out["api_keys"]] == [key_id]
    code, out = run(capsys, "list-api-keys", "--all-users", "true")
    assert code == 0 and out["api_keys"]
    code, out = run(capsys, "revoke-api-key", "--key-id", str(key_id))
    assert code == 0 and out["revoked"] is True
    code, out = run(capsys, "list-audit-logs", "--action", "api_key.create", "--entity-type", "api_key", "--limit", "5",
                    "--actor-user-id", str(live.admin_id))
    assert code == 0 and out["audit_logs"]

    code, out = run(capsys, "upsert-agent-policy", "--agent-user-id", str(agent_id), "--permission-level", "book_within_rules",
                    "--max-duration-minutes", "30", "--min-notice-minutes", "0", "--max-advance-days", "400",
                    "--hold-ttl-minutes", "60", "--allow-double-book", "false", "--auto-confirm-max-attendees", "2",
                    "--allowed-source-types", "agent,crm", "--is-active", "true")
    assert code == 0, out
    pid = out["policy"]["id"]
    assert out["policy"]["allowed_source_types"] == ["agent", "crm"]
    code, out = run(capsys, "upsert-agent-policy", "--id", str(pid), "--max-duration-minutes", "45")
    assert out["policy"]["max_duration_minutes"] == 45
    code, out = run(capsys, "list-agent-policies", "--agent-user-id", str(agent_id))
    assert [p["id"] for p in out["policies"]] == [pid]
    start = future(80, 15)
    code, out = run(capsys, "check-agent-policy", "--action", "create_event", "--agent-user-id", str(agent_id),
                    "--start-utc", start, "--end-utc", plus(start, 120), "--source-type", "agent")
    assert code == 0 and out["decision"]["allowed"] is False and out["decision"]["code"] == "policy.guardrail_exceeded"
    code, out = run(capsys, "check-agent-policy", "--action", "freebusy", "--agent-user-id", str(agent_id))
    assert out["decision"]["allowed"] is True
    code, out = run(capsys, "delete-agent-policy", "--id", str(pid))
    assert code == 0 and out["deleted"] is True
    code, out = run(capsys, "check-agent-policy", "--action", "freebusy", "--agent-user-id", str(agent_id))
    assert out["decision"]["code"] == "policy.no_policy"


def test_live_proposals_and_booking_types(capsys, live):
    _, cals = run(capsys, "list-calendars")
    cid = cals["calendars"][0]["id"]
    start = future(85, 20)
    code, out = run(capsys, "propose-event", "--calendar-id", str(cid), "--title", "CLI hold", "--start-utc", start,
                    "--end-utc", plus(start, 30), "--rationale", "because", "--create-hold", "true", "--action-type", "create_event",
                    "--attendees", "[]", "--description", "d", "--location", "l", "--source-type", "agent",
                    "--source-url", "https://x.test/1")
    assert code == 0, out
    pid = out["proposal"]["id"]
    code, out = run(capsys, "proposals-count")
    assert code == 0 and out["pending"] >= 1
    code, out = run(capsys, "list-proposals", "--status", "pending", "--include-conflicts", "true", "--limit", "10",
                    "--calendar-id", str(cid))
    assert pid in [p["id"] for p in out["proposals"]]
    code, out = run(capsys, "get-proposal", "--proposalId", str(pid))
    assert out["proposal"]["title"] == "CLI hold"
    code, out = run(capsys, "approve-proposal", "--id", str(pid), "--edits", '{"title":"CLI hold approved"}',
                    "--force-conflicts", "false", "--decision-note", "ok")
    assert code == 0 and out["proposal"]["status"] == "approved"
    start2 = plus(start, 24 * 60)
    _, out = run(capsys, "propose-event", "--calendar-id", str(cid), "--title", "Nope", "--start-utc", start2, "--end-utc", plus(start2, 30))
    code, out = run(capsys, "reject-proposal", "--id", str(out["proposal"]["id"]), "--reason", "no")
    assert code == 0 and out["proposal"]["status"] == "rejected"

    code, out = run(capsys, "create-booking-type", "--slug", "cli-intro", "--title", "CLI intro", "--calendar-id", str(cid),
                    "--duration-minutes", "30", "--description", "d", "--buffer-before-minutes", "0", "--buffer-after-minutes", "0",
                    "--min-notice-minutes", "0", "--max-advance-days", "30", "--location-type", "phone",
                    "--location-value", "555-0100", "--requires-approval", "true", "--is-active", "true",
                    "--questions", '[{"id":"q1","label":"Why?","type":"text","required":false}]')
    assert code == 0, out
    btid = out["booking_type"]["id"]
    code, out = run(capsys, "update-booking-type", "--id", str(btid), "--title", "CLI intro v2", "--slug", "cli-intro-2")
    assert out["booking_type"]["slug"] == "cli-intro-2"
    code, out = run(capsys, "list-booking-types", "--include-inactive", "true")
    assert [b["id"] for b in out["booking_types"]] == [btid]
    code, out = run(capsys, "delete-booking-type", "--id", str(btid))
    assert code == 0 and out["deleted"] is True


def test_live_feeds_ics_outbox_webhooks(capsys, live, tmp_path):
    code, out = run(capsys, "create-external-feed", "--name", "CLI feed", "--url", "http://93.184.216.34/c.ics",
                    "--poll-interval-minutes", "30", "--include-in-freebusy", "true", "--is-enabled", "true")
    assert code == 0, out
    fid = out["feed"]["id"]
    code, out = run(capsys, "update-external-feed", "--id", str(fid), "--name", "CLI feed 2", "--is-enabled", "false")
    assert out["feed"]["name"] == "CLI feed 2"
    code, out = run(capsys, "list-external-feeds")
    assert [f["id"] for f in out["feeds"]] == [fid]
    code, out = run(capsys, "create-external-feed", "--name", "bad", "--url", "http://127.0.0.1/c.ics")
    assert code == 1 and out["error_type"] == "validation_error" and out["error_code"] == "feed.url_blocked"
    code, out = run(capsys, "delete-external-feed", "--id", str(fid))
    assert code == 0 and out["deleted"] is True
    code, out = run(capsys, "sync-external-feed", "--id", str(fid))
    assert code == 1 and out["error_type"] == "not_found"

    _, cals = run(capsys, "list-calendars")
    cid = cals["calendars"][0]["id"]
    ics = ("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//t//EN\r\nBEGIN:VEVENT\r\nUID:cli-1@example.test\r\n"
           "DTSTAMP:20301001T100000Z\r\nDTSTART:20301001T150000Z\r\nDTEND:20301001T160000Z\r\nSUMMARY:CLI import\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")
    code, out = run(capsys, "import-ics", "--calendar-id", str(cid), "--ics", ics)
    assert code == 0, out
    f = tmp_path / "more.ics"
    f.write_text(ics.replace("cli-1@", "cli-2@").replace("CLI import", "CLI import 2"))
    code, out = run(capsys, "import-ics", "--calendar-id", str(cid), "--ics-file", str(f))
    assert code == 0, out
    code, out = run(capsys, "export-ics", "--calendar-id", str(cid))
    assert "CLI import 2" in out["ics"]

    code, out = run(capsys, "create-webhook", "--url", "http://93.184.216.34/hook", "--name", "CLI hook",
                    "--event-types", "event.booked,proposal.created", "--is-active", "true")
    assert code == 0 and out["webhook"]["signing_secret"].startswith("whsec_")
    wid = out["webhook"]["id"]
    code, out = run(capsys, "update-webhook", "--id", str(wid), "--name", "hook 2", "--url", "http://93.184.216.34/h2",
                    "--event-types", "*", "--is-active", "false", "--rotate-secret", "true")
    assert code == 0 and out["webhook"]["signing_secret"]
    code, out = run(capsys, "list-webhooks")
    assert [w["id"] for w in out["webhooks"]] == [wid]
    code, out = run(capsys, "poll-outbox", "--after-id", "0", "--limit", "5", "--event-type", "event.booked")
    assert code == 0 and "events" in out
    code, out = run(capsys, "delete-webhook", "--id", str(wid))
    assert code == 0 and out["deleted"] is True
