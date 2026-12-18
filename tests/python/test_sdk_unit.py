"""Unit tests for calendar_sdk with a stubbed HTTP transport (no network)."""

from __future__ import annotations

import json
from typing import Any, Dict, Optional
from unittest import mock

import pytest
import requests

from calendar_sdk import (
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


def make_response(status: int = 200, body: Any = None, headers: Optional[Dict[str, str]] = None, text: Optional[str] = None):
    r = requests.Response()
    r.status_code = status
    r.headers.update(headers or {})
    if text is not None:
        r._content = text.encode()
    else:
        r._content = json.dumps(body if body is not None else {"success": True}).encode()
        r.headers.setdefault("Content-Type", "application/json")
    return r


def err_body(code: str, message: str = "boom", details: Optional[dict] = None, **extra: Any) -> dict:
    return {"success": False, "error": message, "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


@pytest.fixture
def client():
    c = CalendarClient(api_key="cal_test", base_url="https://cal.test/")
    with mock.patch.object(c.session, "request", return_value=make_response()) as m:
        c._m = m
        yield c


def last_call(c):
    args, kwargs = c._m.call_args
    return args[0], args[1], kwargs


def test_client_basics():
    c = CalendarClient(api_key="k", base_url="https://x.test///", timeout=5)
    assert c.base_url == "https://x.test" and c.api_base == "https://x.test/api" and c.timeout == 5
    assert c.session.headers["X-API-Key"] == "k"
    anon = CalendarClient()
    assert "X-API-Key" not in anon.session.headers and anon.base_url == "https://calendar.example.com"


def test_query_serialization(client):
    client.list_events("2030-01-01T00:00:00Z", "2030-01-02T00:00:00Z", calendar_ids=[1, 2, 3],
                       include_cancelled=True, expand_recurrence=False, all_owners=True, status=None)
    method, url, kw = last_call(client)
    assert (method, url) == ("GET", "https://cal.test/api/list-events.php")
    assert kw["params"] == {"start_utc": "2030-01-01T00:00:00Z", "end_utc": "2030-01-02T00:00:00Z",
                            "calendar_ids": "1,2,3", "include_cancelled": "true", "expand_recurrence": "false", "all": 1}
    assert "json" not in kw and kw["timeout"] == 30.0
    client.health()
    assert last_call(client)[2]["params"] is None


def test_body_serialization_drops_none(client):
    client.update_event(7, expected_version=3, title="x", description=None, attendees=[{"email": "a@b.c"}])
    method, url, kw = last_call(client)
    assert (method, url) == ("POST", "https://cal.test/api/update-event.php")
    assert kw["json"] == {"id": 7, "expected_version": 3, "title": "x", "attendees": [{"email": "a@b.c"}]}
    client.delete_event(4, hard_delete=False)
    assert last_call(client)[2]["json"] == {"id": 4, "hard_delete": False}


# (method, callable, endpoint, expected params/json subset)
CASES = [
    ("list_users", lambda c: c.list_users(account_type="agent", include_inactive=True), "GET", "list-users.php", {"account_type": "agent", "include_inactive": "true"}),
    ("create_user", lambda c: c.create_user("u", "u@x.t", role="admin", account_type="human", timezone="UTC", skin_slug="hey", password="pw"), "POST", "create-user.php", {"username": "u", "role": "admin", "skin_slug": "hey"}),
    ("update_user", lambda c: c.update_user(3, role="user", is_active=False, must_change_password=True), "POST", "update-user.php", {"user_id": 3, "is_active": False}),
    ("list_api_keys", lambda c: c.list_api_keys(user_id=2, all_users=True), "GET", "list-api-keys.php", {"user_id": 2, "all": 1}),
    ("create_api_key", lambda c: c.create_api_key("n", user_id=2, scopes=["a"], expires_at="2031-01-01T00:00:00Z"), "POST", "create-api-key.php", {"name": "n", "scopes": ["a"]}),
    ("revoke_api_key", lambda c: c.revoke_api_key(5), "POST", "revoke-api-key.php", {"key_id": 5}),
    ("list_audit_logs", lambda c: c.list_audit_logs(actor_user_id=1, action="a", entity_type="e", limit=3), "GET", "list-audit-logs.php", {"limit": 3, "entity_type": "e"}),
    ("list_calendars", lambda c: c.list_calendars(owner_user_id=2, include_archived=True), "GET", "list-calendars.php", {"include_archived": "true"}),
    ("create_calendar", lambda c: c.create_calendar("Cal", color="ev-1", timezone="UTC", is_default=True, include_in_freebusy=False, export_mode="full", owner_user_id=2), "POST", "create-calendar.php", {"name": "Cal", "include_in_freebusy": False}),
    ("update_calendar", lambda c: c.update_calendar(9, name="n", rotate_feed_token=True), "POST", "update-calendar.php", {"id": 9, "rotate_feed_token": True}),
    ("delete_calendar", lambda c: c.delete_calendar(9), "POST", "delete-calendar.php", {"id": 9}),
    ("get_event", lambda c: c.get_event(4), "GET", "get-event.php", {"id": 4}),
    ("search_events", lambda c: c.search_events("q", limit=5, owner_user_id=2), "GET", "search-events.php", {"q": "q", "limit": 5}),
    ("create_event", lambda c: c.create_event(1, "T", "s", "e", location="L", rrule="FREQ=DAILY", source_type="crm", priority=1), "POST", "create-event.php", {"calendar_id": 1, "location": "L", "priority": 1}),
    ("import_ics", lambda c: c.import_ics(1, "BEGIN:VCALENDAR"), "POST", "import-ics.php", {"calendar_id": 1, "ics": "BEGIN:VCALENDAR"}),
    ("list_external_feeds", lambda c: c.list_external_feeds(owner_user_id=2), "GET", "list-external-feeds.php", {"owner_user_id": 2}),
    ("create_external_feed", lambda c: c.create_external_feed("n", "https://x.t/c.ics", poll_interval_minutes=15, include_in_freebusy=True, is_enabled=True), "POST", "create-external-feed.php", {"url": "https://x.t/c.ics", "is_enabled": True}),
    ("update_external_feed", lambda c: c.update_external_feed(3, name="n", poll_interval_minutes=30), "POST", "update-external-feed.php", {"id": 3}),
    ("delete_external_feed", lambda c: c.delete_external_feed(3), "POST", "delete-external-feed.php", {"id": 3}),
    ("sync_external_feed", lambda c: c.sync_external_feed(3), "POST", "sync-external-feed.php", {"id": 3}),
    ("list_external_busy", lambda c: c.list_external_busy("s", "e", only_freebusy=True), "GET", "list-external-busy.php", {"only_freebusy": "true"}),
    ("list_availability", lambda c: c.list_availability(user_id=2), "GET", "list-availability.php", {"user_id": 2}),
    ("save_availability", lambda c: c.save_availability(name="n", rules={"mon": []}, overrides={}, timezone="UTC", is_default=True, schedule_id=4, user_id=2), "POST", "save-availability.php", {"id": 4, "rules": {"mon": []}}),
    ("delete_availability", lambda c: c.delete_availability(4), "POST", "delete-availability.php", {"id": 4}),
    ("freebusy", lambda c: c.freebusy("s", "e", user_id=2, calendar_ids=[1], buffer_before_min=5, buffer_after_min=5, include_sources=True, include_details=False), "GET", "freebusy.php", {"calendar_ids": "1", "include_details": "false", "buffer_before_min": 5}),
    ("find_slots", lambda c: c.find_slots("s", "e", duration_minutes=45, step_minutes=15, schedule_id=1, min_notice_minutes=0, buffer_before_minutes=5, buffer_after_minutes=5, calendar_ids="1,2", max_slots=10, user_id=2), "GET", "find-slots.php", {"duration_minutes": 45, "calendar_ids": "1,2", "max_slots": 10}),
    ("list_agent_policies", lambda c: c.list_agent_policies(owner_user_id=1, agent_user_id=2), "GET", "list-agent-policies.php", {"agent_user_id": 2}),
    ("upsert_agent_policy", lambda c: c.upsert_agent_policy(agent_user_id=2, permission_level="propose_hold", calendar_id=1, policy_id=3, max_duration_minutes=30, min_notice_minutes=1, max_advance_days=2, allowed_schedule_id=1, hold_ttl_minutes=60, allow_double_book=False, auto_confirm_max_attendees=2, allowed_source_types=["crm"], is_active=True, owner_user_id=1), "POST", "upsert-agent-policy.php", {"id": 3, "allowed_source_types": ["crm"], "allow_double_book": False}),
    ("delete_agent_policy", lambda c: c.delete_agent_policy(3), "POST", "delete-agent-policy.php", {"id": 3}),
    ("check_agent_policy", lambda c: c.check_agent_policy("create_event", agent_user_id=2, calendar_id=1, start_utc="s"), "POST", "check-agent-policy.php", {"action": "create_event", "calendar_id": 1}),
    ("propose_event", lambda c: c.propose_event(calendar_id=1, title="T", start_utc="s", end_utc="e", action_type="create_event", target_event_id=2, rationale="r", description="d", location="l", attendees=[], source_type="crm", source_ref_json={"a": 1}, source_url="u", create_hold=True), "POST", "propose-event.php", {"rationale": "r", "create_hold": True}),
    ("list_proposals", lambda c: c.list_proposals(status="pending", calendar_id=1, limit=5, include_conflicts=True, owner_user_id=2), "GET", "list-proposals.php", {"status": "pending", "include_conflicts": "true"}),
    ("get_proposal", lambda c: c.get_proposal(8), "GET", "get-proposal.php", {"id": 8}),
    ("proposals_count", lambda c: c.proposals_count(owner_user_id=2), "GET", "proposals-count.php", {"owner_user_id": 2}),
    ("approve_proposal", lambda c: c.approve_proposal(8, edits={"title": "x"}, force_conflicts=True, decision_note="n"), "POST", "approve-proposal.php", {"id": 8, "force_conflicts": True, "edits": {"title": "x"}}),
    ("reject_proposal", lambda c: c.reject_proposal(8, reason="no"), "POST", "reject-proposal.php", {"id": 8, "reason": "no"}),
    ("poll_outbox", lambda c: c.poll_outbox(after_id=3, limit=5, event_type="event.booked", owner_user_id=2), "GET", "poll-outbox.php", {"after_id": 3, "event_type": "event.booked"}),
    ("list_webhooks", lambda c: c.list_webhooks(owner_user_id=2), "GET", "list-webhooks.php", {"owner_user_id": 2}),
    ("create_webhook", lambda c: c.create_webhook("https://h.t", name="n", event_types=["a.b"], is_active=True, owner_user_id=2), "POST", "create-webhook.php", {"url": "https://h.t", "event_types": ["a.b"]}),
    ("update_webhook", lambda c: c.update_webhook(2, name="n", url="https://h.t", event_types="*", is_active=False, rotate_secret=True), "POST", "update-webhook.php", {"id": 2, "rotate_secret": True}),
    ("delete_webhook", lambda c: c.delete_webhook(2), "POST", "delete-webhook.php", {"id": 2}),
    ("list_booking_types", lambda c: c.list_booking_types(owner_user_id=2, include_inactive=False), "GET", "list-booking-types.php", {"include_inactive": "false"}),
    ("create_booking_type", lambda c: c.create_booking_type("s-1", "T", 1, duration_minutes=30, description="d", availability_schedule_id=1, buffer_before_minutes=1, buffer_after_minutes=1, min_notice_minutes=1, max_advance_days=1, location_type="video", location_value="v", requires_approval=True, questions=[], is_active=True, owner_user_id=2), "POST", "create-booking-type.php", {"slug": "s-1", "requires_approval": True}),
    ("update_booking_type", lambda c: c.update_booking_type(2, title="x", is_active=False), "POST", "update-booking-type.php", {"id": 2, "is_active": False}),
    ("delete_booking_type", lambda c: c.delete_booking_type(2), "POST", "delete-booking-type.php", {"id": 2}),
    ("public_booking_info", lambda c: c.public_booking_info("slug-1"), "GET", "public-booking-info.php", {"slug": "slug-1"}),
    ("public_booking_slots", lambda c: c.public_booking_slots("slug-1", "s", "e", timezone="UTC"), "GET", "public-booking-slots.php", {"slug": "slug-1", "timezone": "UTC"}),
    ("public_book", lambda c: c.public_book("slug-1", "s", "G", "g@x.t", guest_timezone="UTC", notes="n", answers={"a": "b"}), "POST", "public-book.php", {"slug": "slug-1", "guest_email": "g@x.t", "answers": {"a": "b"}}),
]


@pytest.mark.parametrize("name,call,method,endpoint,expected", CASES, ids=[c[0] for c in CASES])
def test_method_routes_and_fields(client, name, call, method, endpoint, expected):
    assert call(client) == {"success": True}
    m, url, kw = last_call(client)
    assert (m, url) == (method, f"https://cal.test/api/{endpoint}")
    sent = kw["json"] if method == "POST" else kw["params"]
    for k, v in expected.items():
        assert sent[k] == v, (k, sent)
    assert all(v is not None for v in sent.values())


def test_export_ics_returns_raw_text(client):
    client._m.return_value = make_response(200, text="BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n", headers={"Content-Type": "text/calendar"})
    out = client.export_ics(2, include_cancelled=True, start_utc="s", end_utc="e", event_id=9)
    assert out.startswith("BEGIN:VCALENDAR")
    _, url, kw = last_call(client)
    assert url.endswith("export-ics.php")
    assert kw["params"] == {"calendar_id": 2, "include_cancelled": "true", "start_utc": "s", "end_utc": "e", "event_id": 9}
    client._m.return_value = make_response(404, err_body("calendar.not_found", "Calendar not found."))
    with pytest.raises(NotFoundError):
        client.export_ics(2)


@pytest.mark.parametrize(
    "status,code,cls",
    [(401, "auth.required", AuthenticationError), (403, "auth.forbidden", AuthenticationError),
     (403, "policy.no_policy", PolicyDeniedError), (404, "event.not_found", NotFoundError),
     (400, "validation.invalid", ValidationError), (422, "feed.url_blocked", ValidationError),
     (413, "validation.invalid", ValidationError), (409, "x.y", ConflictError), (429, "rate_limit.exceeded", RateLimitError),
     (405, "request.method_not_allowed", APIError), (500, "server.error", APIError)],
)
def test_error_mapping(client, status, code, cls):
    client._m.return_value = make_response(status, err_body(code, "msg", {"k": "v"}))
    with pytest.raises(cls) as ei:
        client.get_event(1)
    e = ei.value
    assert type(e) is cls and isinstance(e, CalendarError) and isinstance(e, APIError)
    assert (e.status_code, e.code, e.details, str(e)) == (status, code, {"k": "v"}, "msg")
    assert e.response["success"] is False


def test_policy_denied_is_authentication_error(client):
    client._m.return_value = make_response(403, err_body("policy.guardrail_exceeded", "no", {
        "action": "create_event", "permission_level": "book_within_rules", "fallback_action": "propose_hold",
        "violations": [{"rule": "max_duration_minutes"}]}))
    with pytest.raises(AuthenticationError) as ei:
        client.create_event(1, "t", "s", "e")
    e = ei.value
    assert isinstance(e, PolicyDeniedError)
    assert e.fallback_action == "propose_hold" and e.violations == [{"rule": "max_duration_minutes"}]
    plain = PolicyDeniedError("x")
    assert plain.violations == [] and plain.fallback_action is None


def test_conflict_error_current_event(client):
    ev = {"id": 1, "version": 4}
    client._m.return_value = make_response(409, err_body("event.version_conflict", "stale", {"current_version": 4}, current_event=ev))
    with pytest.raises(ConflictError) as ei:
        client.update_event(1, expected_version=1, title="x")
    assert ei.value.current_event == ev and ei.value.conflicts == [] and ei.value.nearest_slots == []
    # current_event only exposed for the version conflict code
    other = ConflictError("m", 409, "proposal.not_pending", {}, {"current_event": ev})
    assert other.current_event is None
    assert ConflictError("m", 409, "event.version_conflict", {}, {"current_event": "junk"}).current_event is None


def test_conflict_error_conflicts_and_nearest_slots(client):
    blocks = [{"type": "busy", "start_utc": "a", "end_utc": "b"}]
    client._m.return_value = make_response(409, err_body("proposal.conflict_detected", "clash", {"conflicts": blocks}, conflicts=blocks))
    with pytest.raises(ConflictError) as ei:
        client.approve_proposal(1)
    assert ei.value.conflicts == blocks
    slots = [{"start_utc": "x"}]
    client._m.return_value = make_response(409, err_body("booking.slot_taken", "taken", {"nearest_slots": slots}, nearest_slots=slots))
    with pytest.raises(ConflictError) as ei:
        client.public_book("s", "t", "n", "e@x.t")
    assert ei.value.nearest_slots == slots
    # fall back to details when the top-level key is absent
    e = ConflictError("m", 409, "booking.slot_taken", {"nearest_slots": slots, "conflicts": blocks})
    assert e.nearest_slots == slots and e.conflicts == blocks


def test_rate_limit_retry_after(client):
    client._m.return_value = make_response(429, err_body("rate_limit.exceeded", "slow", {"retry_after": 12}), headers={"Retry-After": "30"})
    with pytest.raises(RateLimitError) as ei:
        client.public_book("s", "t", "n", "e@x.t")
    assert ei.value.retry_after == 30
    client._m.return_value = make_response(429, err_body("rate_limit.exceeded", "slow", {"retry_after": 12}))
    with pytest.raises(RateLimitError) as ei:
        client.public_book("s", "t", "n", "e@x.t")
    assert ei.value.retry_after == 12
    client._m.return_value = make_response(429, err_body("rate_limit.exceeded", "slow"), headers={"Retry-After": "soon"})
    with pytest.raises(RateLimitError) as ei:
        client.public_book("s", "t", "n", "e@x.t")
    assert ei.value.retry_after is None


def test_non_json_and_odd_error_bodies(client):
    client._m.return_value = make_response(502, text="<html>Bad gateway</html>")
    with pytest.raises(APIError) as ei:
        client.health()
    assert ei.value.status_code == 502 and "Bad gateway" in str(ei.value) and ei.value.response == {}
    client._m.return_value = make_response(500, text="")
    with pytest.raises(APIError, match="HTTP 500"):
        client.health()
    client._m.return_value = make_response(400, {"success": False, "error": "plain"})
    with pytest.raises(ValidationError) as ei:
        client.health()
    assert str(ei.value) == "plain" and ei.value.code is None and ei.value.details == {}
    client._m.return_value = make_response(404, {"success": False, "error_object": {"code": "a.b", "message": "from object"}})
    with pytest.raises(NotFoundError, match="from object"):
        client.health()
    client._m.return_value = make_response(500, [1, 2])
    with pytest.raises(APIError):
        client.health()


def test_success_body_must_be_json_object(client):
    client._m.return_value = make_response(200, text="not json")
    with pytest.raises(APIError) as ei:
        client.health()
    assert ei.value.code == "http.invalid_json"
    client._m.return_value = make_response(200, [1])
    with pytest.raises(APIError):
        client.health()


def test_transport_errors_wrapped(client):
    client._m.side_effect = requests.ConnectionError("refused")
    with pytest.raises(APIError, match="Request failed"):
        client.health()
    with pytest.raises(CalendarError):
        client.export_ics(1)


def test_exception_defaults():
    e = CalendarError("m", details="not-a-dict")
    assert e.details == {} and e.status_code is None and e.message == "m"
    assert APIError("m", response="junk").response == {}
