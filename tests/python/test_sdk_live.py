"""Live end-to-end tests: CalendarClient against an ephemeral `php -S` server (see conftest.php_server)."""

from __future__ import annotations

import pytest

from calendar_sdk import (
    APIError,
    AuthenticationError,
    CalendarClient,
    ConflictError,
    NotFoundError,
    PolicyDeniedError,
    ValidationError,
)
from conftest import future, plus


def test_health_and_auth_errors(php_server, anon):
    h = anon.health()
    assert h["success"] is True and h["status"] == "ok" and h["db"] == "ok"
    with pytest.raises(AuthenticationError) as ei:
        anon.list_calendars()
    assert ei.value.status_code == 401 and ei.value.code == "auth.required"
    bad = CalendarClient(api_key="cal_" + "0" * 48, base_url=php_server.base_url)
    with pytest.raises(AuthenticationError) as ei:
        bad.list_calendars()
    assert ei.value.code == "auth.invalid_api_key"


def test_users_api_keys_audit(admin, php_server):
    users = admin.list_users()
    assert any(u["username"] == "admin" for u in users["users"])
    assert admin.list_users(account_type="human")["users"]
    with pytest.raises(ValidationError):
        admin.list_users(account_type="bogus")

    u = admin.create_user("bob", "bob@example.test", password="bob-password-1", timezone="America/New_York")["user"]
    with pytest.raises(ConflictError) as ei:
        admin.create_user("bob", "bob@example.test", password="bob-password-1")
    assert ei.value.code == "user.exists"
    upd = admin.update_user(u["id"], timezone="Europe/Paris")["user"]
    assert upd["timezone"] == "Europe/Paris"
    with pytest.raises(ValidationError):
        admin.update_user(php_server.admin_id, is_active=False)  # self lockout

    created = admin.create_api_key("bob key", user_id=u["id"], scopes=["calendar"])
    assert created["api_key"]["api_key"].startswith("cal_")
    keys = admin.list_api_keys(user_id=u["id"])["api_keys"]
    assert [k["name"] for k in keys] == ["bob key"]
    assert admin.list_api_keys(all_users=True)["api_keys"]
    key_id = created["api_key"]["id"]
    assert admin.revoke_api_key(key_id)["revoked"] is True
    with pytest.raises(APIError) as ei:
        admin.revoke_api_key(key_id)
    assert ei.value.status_code == 409

    bob = CalendarClient(api_key=created["api_key"]["api_key"], base_url=php_server.base_url)
    with pytest.raises(AuthenticationError):
        bob.list_calendars()  # revoked
    logs = admin.list_audit_logs(action="user.create", limit=5)["audit_logs"]
    assert logs and all(entry["action"] == "user.create" for entry in logs)


def test_calendars_crud(admin):
    cal = admin.create_calendar("Work", color="ev-2", timezone="America/Chicago", export_mode="busy_only")["calendar"]
    assert cal["name"] == "Work" and cal["export_mode"] == "busy_only"
    upd = admin.update_calendar(cal["id"], name="Work 2", rotate_feed_token=True)["calendar"]
    assert upd["name"] == "Work 2"
    names = [c["name"] for c in admin.list_calendars()["calendars"]]
    assert "Work 2" in names
    assert admin.delete_calendar(cal["id"])["calendar"]["archived_at"]
    assert "Work 2" not in [c["name"] for c in admin.list_calendars()["calendars"]]
    assert "Work 2" in [c["name"] for c in admin.list_calendars(include_archived=True)["calendars"]]
    with pytest.raises(NotFoundError):
        admin.update_calendar(999999, name="x")
    with pytest.raises(ValidationError):
        admin.create_calendar("Bad TZ", timezone="Mars/Olympus")


def test_events_crud_and_optimistic_lock(admin, calendar_id):
    start = future(20, 15)
    end = plus(start, 60)
    ev = admin.create_event(
        calendar_id, "Planning", start, end, description="Quarterly", location="Room 1",
        attendees=[{"name": "Ann", "email": "ann@example.test"}],
    )["event"]
    assert ev["version"] == 1 and ev["attendees"][0]["email"] == "ann@example.test"

    got = admin.get_event(ev["id"])["event"]
    assert got["title"] == "Planning"

    listed = admin.list_events(plus(start, -60), plus(end, 60), calendar_ids=[calendar_id])["events"]
    assert [e["id"] for e in listed] == [ev["id"]]
    assert admin.search_events("Planning")["events"][0]["id"] == ev["id"]

    v2 = admin.update_event(ev["id"], expected_version=1, title="Planning v2")["event"]
    assert v2["version"] == 2 and v2["title"] == "Planning v2"

    with pytest.raises(ConflictError) as ei:
        admin.update_event(ev["id"], expected_version=1, title="stale write")
    err = ei.value
    assert err.status_code == 409 and err.code == "event.version_conflict"
    assert err.current_event["version"] == 2 and err.current_event["title"] == "Planning v2"

    cancelled = admin.delete_event(ev["id"])
    assert cancelled["deleted"] is False and cancelled["event"]["status"] == "cancelled"
    assert admin.list_events(plus(start, -60), plus(end, 60))["events"] == []
    assert len(admin.list_events(plus(start, -60), plus(end, 60), include_cancelled=True)["events"]) == 1
    assert admin.delete_event(ev["id"], hard_delete=True)["deleted"] is True
    with pytest.raises(NotFoundError):
        admin.get_event(ev["id"])
    with pytest.raises(ValidationError):
        admin.create_event(calendar_id, "Backwards", end, start)


def test_recurring_event_expansion(admin, calendar_id):
    start = future(40, 15)
    admin.create_event(calendar_id, "Standup", start, plus(start, 15), rrule="FREQ=DAILY;COUNT=3")
    got = admin.list_events(plus(start, -60), plus(start, 4 * 24 * 60), calendar_ids=str(calendar_id))["events"]
    assert len(got) == 3
    assert len(admin.list_events(plus(start, -60), plus(start, 4 * 24 * 60), expand_recurrence=False)["events"]) == 1


def test_freebusy_and_find_slots(admin, calendar_id):
    start = future(25, 15)
    admin.create_event(calendar_id, "Secret meeting", start, plus(start, 60))
    day_start, day_end = plus(start, -6 * 60), plus(start, 6 * 60)
    fb = admin.freebusy(day_start, day_end, include_sources=True)
    assert fb["busy"] == [{"start_utc": start, "end_utc": plus(start, 60)}]
    assert "Secret meeting" not in str(fb)
    buffered = admin.freebusy(day_start, day_end, buffer_before_min=15, buffer_after_min=15)
    assert buffered["busy"][0]["start_utc"] == plus(start, -15)
    assert "Secret meeting" in str(admin.freebusy(day_start, day_end, include_sources=True, include_details=True))

    slots = admin.find_slots(day_start, day_end, duration_minutes=60, step_minutes=30, max_slots=50)["slots"]
    assert slots
    assert all(s["start_utc"] >= plus(start, 60) or s["end_utc"] <= start for s in slots)
    assert admin.find_slots(day_start, day_end, duration_minutes=30, calendar_ids=[calendar_id])["slots"]
    with pytest.raises(ValidationError):
        admin.freebusy(day_end, day_start)


def test_availability_crud(admin):
    listed = admin.list_availability()
    assert listed["default_schedule"]["name"] == "Working hours"
    s = admin.save_availability(
        name="Mornings", timezone="America/Chicago",
        rules={"mon": [{"start": "08:00", "end": "12:00"}]}, overrides={"2030-12-25": []},
    )["schedule"]
    assert s["name"] == "Mornings"
    s2 = admin.save_availability(schedule_id=s["id"], name="Mornings v2")["schedule"]
    assert s2["name"] == "Mornings v2" and s2["id"] == s["id"]
    assert admin.delete_availability(s["id"])["deleted"] is True
    with pytest.raises(NotFoundError):
        admin.delete_availability(s["id"])


def test_agent_policy_enforcement(admin, agent, php_server, calendar_id):
    agent_client, agent_id = agent
    owner = php_server.admin_id
    start = future(30, 15)
    end = plus(start, 30)
    day = (plus(start, -6 * 60), plus(start, 6 * 60))

    # deny by default
    with pytest.raises(PolicyDeniedError) as ei:
        agent_client.freebusy(*day, user_id=owner)
    assert ei.value.status_code == 403 and ei.value.code.startswith("policy.")
    assert isinstance(ei.value, AuthenticationError)

    decision = admin.check_agent_policy("freebusy", agent_user_id=agent_id)["decision"]
    assert decision["allowed"] is False and decision["code"] == "policy.no_policy"

    pol = admin.upsert_agent_policy(agent_user_id=agent_id, permission_level="freebusy_only")["policy"]
    assert pol["permission_level"] == "freebusy_only" and pol["calendar_id"] is None
    assert agent_client.freebusy(*day, user_id=owner)["user_id"] == owner
    with pytest.raises(PolicyDeniedError) as ei:
        agent_client.list_events(*day, owner_user_id=owner)
    assert ei.value.code == "policy.insufficient_permission"
    with pytest.raises(PolicyDeniedError) as ei:
        agent_client.create_event(calendar_id, "Nope", start, end)
    assert ei.value.details["permission_level"] == "freebusy_only"

    # book_within_rules enforces guardrails
    admin.upsert_agent_policy(
        policy_id=pol["id"], agent_user_id=agent_id, permission_level="book_within_rules",
        max_duration_minutes=45, min_notice_minutes=0, max_advance_days=90,
    )
    ok = agent_client.create_event(calendar_id, "Agent booking", start, end)["event"]
    assert ok["source_type"] == "agent"
    with pytest.raises(PolicyDeniedError) as ei:
        agent_client.create_event(calendar_id, "Too long", plus(start, 120), plus(start, 300))
    assert ei.value.code == "policy.guardrail_exceeded"
    assert ei.value.fallback_action == "propose_hold"
    assert any(v["rule"] == "max_duration_minutes" for v in ei.value.violations)
    with pytest.raises(PolicyDeniedError) as ei:
        agent_client.update_event(ok["id"], title="rename")
    assert ei.value.code == "policy.approval_required"

    dec = admin.check_agent_policy(
        "create_event", agent_user_id=agent_id, calendar_id=calendar_id,
        start_utc=plus(start, 120), end_utc=plus(start, 300),
    )["decision"]
    assert dec["allowed"] is False and dec["violations"]

    assert [p["id"] for p in admin.list_agent_policies(agent_user_id=agent_id)["policies"]] == [pol["id"]]
    assert agent_client.list_agent_policies()["policies"][0]["agent_user_id"] == agent_id
    with pytest.raises(AuthenticationError) as ei:
        agent_client.upsert_agent_policy(agent_user_id=agent_id, permission_level="full_manage")
    assert ei.value.code == "auth.human_required"
    with pytest.raises(ValidationError):
        admin.upsert_agent_policy(agent_user_id=agent_id, permission_level="superuser")

    assert admin.delete_agent_policy(pol["id"])["deleted"] is True
    with pytest.raises(NotFoundError):
        admin.delete_agent_policy(pol["id"])
    with pytest.raises(PolicyDeniedError):
        agent_client.freebusy(*day, user_id=owner)


def test_proposals_flow(admin, agent, php_server, calendar_id):
    agent_client, agent_id = agent
    owner = php_server.admin_id
    pol = admin.upsert_agent_policy(agent_user_id=agent_id, permission_level="propose_hold")["policy"]
    try:
        start = future(35, 19)
        before = admin.proposals_count()["pending"]
        prop = agent_client.propose_event(
            calendar_id=calendar_id, title="Intro call", start_utc=start, end_utc=plus(start, 30),
            rationale="Customer asked for a call",
        )["proposal"]
        assert prop["status"] == "pending" and prop["event"]["status"] == "tentative"
        assert admin.proposals_count()["pending"] == before + 1

        # the hold blocks the slot
        busy = admin.freebusy(plus(start, -60), plus(start, 120))["busy"]
        assert busy and busy[0]["start_utc"] == start

        listed = admin.list_proposals(status="pending", include_conflicts=True)["proposals"]
        assert prop["id"] in [p["id"] for p in listed]
        assert admin.get_proposal(prop["id"])["proposal"]["title"] == "Intro call"
        agent_view = agent_client.list_proposals(owner_user_id=owner)["proposals"]
        assert [p["id"] for p in agent_view] == [prop["id"]]
        with pytest.raises(AuthenticationError):
            agent_client.proposals_count()
        with pytest.raises(AuthenticationError) as ei:
            agent_client.approve_proposal(prop["id"])
        assert ei.value.code == "auth.human_required"

        approved = admin.approve_proposal(prop["id"], edits={"title": "Intro call (approved)"}, decision_note="ok")["proposal"]
        assert approved["status"] == "approved" and approved["event"]["status"] == "confirmed"
        assert approved["event"]["title"] == "Intro call (approved)"
        with pytest.raises(ConflictError) as ei:
            admin.approve_proposal(prop["id"])
        assert ei.value.code == "proposal.not_pending"

        # reject path frees the hold
        start2 = future(36, 20)
        p2 = agent_client.propose_event(
            calendar_id=calendar_id, title="Rejected", start_utc=start2, end_utc=plus(start2, 30)
        )["proposal"]
        rejected = admin.reject_proposal(p2["id"], reason="Not now")["proposal"]
        assert rejected["status"] == "rejected" and rejected["decision_note"] == "Not now"
        assert admin.freebusy(plus(start2, -15), plus(start2, 45))["busy"] == []

        # approval conflict detection
        start3 = future(37, 21)
        p3 = agent_client.propose_event(
            calendar_id=calendar_id, title="Clash", start_utc=start3, end_utc=plus(start3, 30)
        )["proposal"]
        admin.create_event(calendar_id, "Appeared meanwhile", start3, plus(start3, 30))
        with pytest.raises(ConflictError) as ei:
            admin.approve_proposal(p3["id"])
        assert ei.value.code == "proposal.conflict_detected" and ei.value.conflicts
        assert admin.approve_proposal(p3["id"], force_conflicts=True)["proposal"]["status"] == "approved"
    finally:
        admin.delete_agent_policy(pol["id"])


def test_booking_types_and_public_booking(admin, anon, calendar_id):
    bt = admin.create_booking_type(
        "intro-30", "Intro call", calendar_id, duration_minutes=30, min_notice_minutes=0, max_advance_days=60,
        location_type="video", location_value="https://meet.example.test/room",
        questions=[{"id": "topic", "label": "Topic", "type": "text", "required": True}],
    )["booking_type"]
    assert bt["slug"] == "intro-30"
    with pytest.raises(ConflictError) as ei:
        admin.create_booking_type("intro-30", "Dup", calendar_id)
    assert ei.value.code == "booking.slug_taken"
    assert admin.update_booking_type(bt["id"], title="Intro call v2")["booking_type"]["title"] == "Intro call v2"
    assert [b["slug"] for b in admin.list_booking_types()["booking_types"]] == ["intro-30"]

    info = anon.public_booking_info("intro-30")["booking"]
    assert info["title"] == "Intro call v2" and "email" not in str(info["host"])
    start = future(14, 0)
    slots = anon.public_booking_slots("intro-30", start, plus(start, 48 * 60), timezone="Europe/London")
    assert slots["visitor_timezone"] == "Europe/London" and slots["slots"]
    slot = slots["slots"][0]

    booked = anon.public_book(
        "intro-30", slot["start_utc"], "Grace Hopper", "grace@example.test",
        guest_timezone="Europe/London", notes="Looking forward", answers={"topic": "Compilers"},
    )
    assert booked["booking"]["status"] == "confirmed" and booked["ics"].startswith("BEGIN:VCALENDAR")
    assert "Compilers" in admin.get_event(booked["event"]["id"])["event"]["description"]

    with pytest.raises(ConflictError) as ei:
        anon.public_book("intro-30", slot["start_utc"], "Ada", "ada@example.test", answers={"topic": "Engines"})
    assert ei.value.code == "booking.slot_taken" and ei.value.nearest_slots
    with pytest.raises(ValidationError):
        anon.public_book("intro-30", slots["slots"][1]["start_utc"], "Ada", "not-an-email", answers={"topic": "x"})
    with pytest.raises(NotFoundError):
        anon.public_booking_info("missing-slug")

    assert admin.delete_booking_type(bt["id"])["deleted"] is True
    with pytest.raises(NotFoundError):
        anon.public_booking_info("intro-30")


def test_external_feeds_crud(admin):
    feed = admin.create_external_feed("Partner", "http://93.184.216.34/cal.ics", poll_interval_minutes=30)["feed"]
    assert feed["name"] == "Partner" and "93.184.216.34" in str(feed.get("url_masked", feed))
    assert [f["id"] for f in admin.list_external_feeds()["feeds"]] == [feed["id"]]
    upd = admin.update_external_feed(feed["id"], name="Partner 2", include_in_freebusy=False, is_enabled=True)["feed"]
    assert upd["name"] == "Partner 2"
    start = future(10, 12)
    assert admin.list_external_busy(start, plus(start, 600), only_freebusy=True)["blocks"] == []
    with pytest.raises(ValidationError) as ei:
        admin.create_external_feed("Local", "http://127.0.0.1/cal.ics")
    assert ei.value.status_code == 422 and ei.value.code == "feed.url_blocked"
    assert admin.delete_external_feed(feed["id"])["deleted"] is True
    with pytest.raises(NotFoundError):
        admin.sync_external_feed(feed["id"])


def test_ics_import_export(admin, calendar_id):
    start = future(50, 15).replace("-", "").replace(":", "")
    end = plus(future(50, 15), 60).replace("-", "").replace(":", "")
    ics = (
        "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//pytest//EN\r\nBEGIN:VEVENT\r\nUID:pytest-import-1@example.test\r\n"
        f"DTSTAMP:{start}\r\nDTSTART:{start}\r\nDTEND:{end}\r\nSUMMARY:Imported thing\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n"
    )
    res = admin.import_ics(calendar_id, ics)
    assert res["success"] is True
    text = admin.export_ics(calendar_id)
    assert text.startswith("BEGIN:VCALENDAR") and "Imported thing" in text
    ev = admin.search_events("Imported thing")["events"][0]
    single = admin.export_ics(calendar_id, event_id=ev["id"], include_cancelled=True)
    assert "Imported thing" in single
    with pytest.raises(NotFoundError):
        admin.export_ics(999999)
    with pytest.raises(ValidationError):
        admin.import_ics(calendar_id, "   ")


def test_webhooks_and_outbox(admin, calendar_id):
    start = future(60, 15)
    hook = admin.create_webhook("http://93.184.216.34/hook", name="pytest hook", event_types=["event.booked", "proposal.created"])["webhook"]
    assert hook["signing_secret"].startswith("whsec_")
    assert [w["id"] for w in admin.list_webhooks()["webhooks"]] == [hook["id"]]
    assert "signing_secret" not in admin.list_webhooks()["webhooks"][0]
    rotated = admin.update_webhook(hook["id"], is_active=False, rotate_secret=True)["webhook"]
    assert rotated["is_active"] is False and rotated["signing_secret"] != hook["signing_secret"]
    with pytest.raises(ValidationError):
        admin.create_webhook("ftp://example.test/hook")

    page = admin.poll_outbox(limit=10)
    assert "events" in page and "next_after_id" in page
    assert admin.poll_outbox(after_id=page["next_after_id"], event_type="event.booked")["events"] == []
    assert admin.delete_webhook(hook["id"])["deleted"] is True
    with pytest.raises(NotFoundError):
        admin.delete_webhook(hook["id"])
