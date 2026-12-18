"""HTTP client for the Sanctum Calendar API (``public/api/*.php``)."""

from __future__ import annotations

from typing import Any, Dict, List, Optional, Sequence, Union

import requests

from .exceptions import (
    APIError,
    AuthenticationError,
    ConflictError,
    NotFoundError,
    PolicyDeniedError,
    RateLimitError,
    ValidationError,
)

JSON = Dict[str, Any]
IdList = Union[str, Sequence[int]]


def _compact(**fields: Any) -> JSON:
    """Drop ``None`` values so the server applies its own defaults."""
    return {k: v for k, v in fields.items() if v is not None}


def _query_value(value: Any) -> Any:
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, (list, tuple, set)):
        return ",".join(str(v) for v in value)
    return value


class CalendarClient:
    """Client for a Sanctum Calendar server.

    Every method returns the decoded JSON envelope (``{"success": true, <payload keys>, "data": {...}}``)
    except :meth:`export_ics`, which returns the raw ``.ics`` text.

    Args:
        api_key: Sent as ``X-API-Key``. May be omitted for the public booking endpoints.
        base_url: Server root, e.g. ``https://calendar.example.com``.
        timeout: Per-request timeout in seconds.
    """

    def __init__(self, api_key: Optional[str] = None, base_url: str = "https://calendar.example.com", timeout: float = 30.0):
        self.api_key = api_key
        self.base_url = base_url.rstrip("/")
        self.api_base = f"{self.base_url}/api"
        self.timeout = timeout
        self.session = requests.Session()
        self.session.headers.update({"Accept": "application/json"})
        if api_key:
            self.session.headers["X-API-Key"] = api_key

    # ------------------------------------------------------------------ transport

    def _send(self, method: str, endpoint: str, params: Optional[JSON] = None, data: Optional[JSON] = None) -> requests.Response:
        query = {k: _query_value(v) for k, v in (params or {}).items() if v is not None}
        kwargs: Dict[str, Any] = {"params": query or None, "timeout": self.timeout}
        if data is not None:
            kwargs["json"] = data
        try:
            return self.session.request(method, f"{self.api_base}/{endpoint}", **kwargs)
        except requests.RequestException as exc:
            raise APIError(f"Request failed: {exc}") from exc

    @staticmethod
    def _raise_for_error(resp: requests.Response) -> None:
        try:
            body = resp.json()
        except ValueError:
            body = None
        if not isinstance(body, dict):
            text = (resp.text or "").strip()[:200]
            raise APIError(text or f"HTTP {resp.status_code}", status_code=resp.status_code, code="http.error")
        obj = body.get("error_object") if isinstance(body.get("error_object"), dict) else {}
        message = str(body.get("error") or obj.get("message") or f"HTTP {resp.status_code}")
        code = obj.get("code")
        details = obj.get("details") if isinstance(obj.get("details"), dict) else {}
        status = resp.status_code
        common = dict(status_code=status, code=code, details=details, response=body)
        if status == 401:
            raise AuthenticationError(message, **common)
        if status == 403:
            if isinstance(code, str) and code.startswith("policy."):
                raise PolicyDeniedError(message, **common)
            raise AuthenticationError(message, **common)
        if status == 404:
            raise NotFoundError(message, **common)
        if status == 409:
            raise ConflictError(message, **common)
        if status == 429:
            retry = resp.headers.get("Retry-After", details.get("retry_after"))
            try:
                retry_after: Optional[int] = int(retry) if retry is not None else None
            except (TypeError, ValueError):
                retry_after = None
            raise RateLimitError(message, retry_after=retry_after, **common)
        if status in (400, 413, 422):
            raise ValidationError(message, **common)
        raise APIError(message, **common)

    def _request(self, method: str, endpoint: str, params: Optional[JSON] = None, data: Optional[JSON] = None) -> JSON:
        resp = self._send(method, endpoint, params, data)
        if resp.status_code >= 400:
            self._raise_for_error(resp)
        try:
            body = resp.json()
        except ValueError:
            raise APIError("Response was not valid JSON", status_code=resp.status_code, code="http.invalid_json")
        if not isinstance(body, dict):
            raise APIError("Unexpected JSON response shape", status_code=resp.status_code, code="http.invalid_json")
        return body

    def _get(self, endpoint: str, **params: Any) -> JSON:
        return self._request("GET", endpoint, params=params)

    def _post(self, endpoint: str, **fields: Any) -> JSON:
        return self._request("POST", endpoint, data=_compact(**fields))

    # ------------------------------------------------------------------ health

    def health(self) -> JSON:
        """GET health.php (no auth needed)."""
        return self._get("health.php")

    # ------------------------------------------------------------------ users / keys / audit

    def list_users(self, account_type: Optional[str] = None, include_inactive: Optional[bool] = None) -> JSON:
        """Admin only. ``account_type``: ``human`` or ``agent``."""
        return self._get("list-users.php", account_type=account_type, include_inactive=include_inactive)

    def create_user(
        self,
        username: str,
        email: str,
        password: Optional[str] = None,
        role: Optional[str] = None,
        account_type: Optional[str] = None,
        timezone: Optional[str] = None,
        skin_slug: Optional[str] = None,
        **extra: Any,
    ) -> JSON:
        """Admin only. Agents get a random password when none is supplied."""
        return self._post(
            "create-user.php", username=username, email=email, password=password, role=role,
            account_type=account_type, timezone=timezone, skin_slug=skin_slug, **extra,
        )

    def update_user(
        self,
        user_id: Optional[int] = None,
        email: Optional[str] = None,
        password: Optional[str] = None,
        role: Optional[str] = None,
        timezone: Optional[str] = None,
        skin_slug: Optional[str] = None,
        is_active: Optional[bool] = None,
        must_change_password: Optional[bool] = None,
    ) -> JSON:
        """Admins may change any field of any user; others only ``timezone``/``skin_slug`` of themselves."""
        return self._post(
            "update-user.php", user_id=user_id, email=email, password=password, role=role, timezone=timezone,
            skin_slug=skin_slug, is_active=is_active, must_change_password=must_change_password,
        )

    def list_api_keys(self, user_id: Optional[int] = None, all_users: bool = False) -> JSON:
        """Own keys by default; ``user_id`` / ``all_users`` need an admin."""
        return self._get("list-api-keys.php", user_id=user_id, all=1 if all_users else None)

    def create_api_key(
        self,
        name: str,
        user_id: Optional[int] = None,
        scopes: Optional[List[str]] = None,
        expires_at: Optional[str] = None,
    ) -> JSON:
        """The plaintext key is returned once in ``api_key.api_key`` / ``api_key``."""
        return self._post("create-api-key.php", name=name, user_id=user_id, scopes=scopes, expires_at=expires_at)

    def revoke_api_key(self, key_id: int) -> JSON:
        return self._post("revoke-api-key.php", key_id=key_id)

    def list_audit_logs(
        self,
        actor_user_id: Optional[int] = None,
        action: Optional[str] = None,
        entity_type: Optional[str] = None,
        limit: Optional[int] = None,
    ) -> JSON:
        """Admin only."""
        return self._get(
            "list-audit-logs.php", actor_user_id=actor_user_id, action=action, entity_type=entity_type, limit=limit
        )

    # ------------------------------------------------------------------ calendars

    def list_calendars(self, owner_user_id: Optional[int] = None, include_archived: Optional[bool] = None) -> JSON:
        return self._get("list-calendars.php", owner_user_id=owner_user_id, include_archived=include_archived)

    def create_calendar(
        self,
        name: str,
        color: Optional[str] = None,
        timezone: Optional[str] = None,
        is_default: Optional[bool] = None,
        include_in_freebusy: Optional[bool] = None,
        export_mode: Optional[str] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        return self._post(
            "create-calendar.php", name=name, color=color, timezone=timezone, is_default=is_default,
            include_in_freebusy=include_in_freebusy, export_mode=export_mode, owner_user_id=owner_user_id,
        )

    def update_calendar(
        self,
        calendar_id: int,
        name: Optional[str] = None,
        color: Optional[str] = None,
        timezone: Optional[str] = None,
        is_default: Optional[bool] = None,
        include_in_freebusy: Optional[bool] = None,
        export_mode: Optional[str] = None,
        rotate_feed_token: Optional[bool] = None,
    ) -> JSON:
        return self._post(
            "update-calendar.php", id=calendar_id, name=name, color=color, timezone=timezone, is_default=is_default,
            include_in_freebusy=include_in_freebusy, export_mode=export_mode, rotate_feed_token=rotate_feed_token,
        )

    def delete_calendar(self, calendar_id: int) -> JSON:
        """Archives the calendar (soft delete)."""
        return self._post("delete-calendar.php", id=calendar_id)

    # ------------------------------------------------------------------ events

    def list_events(
        self,
        start_utc: str,
        end_utc: str,
        calendar_ids: Optional[IdList] = None,
        owner_user_id: Optional[int] = None,
        status: Optional[str] = None,
        include_cancelled: Optional[bool] = None,
        expand_recurrence: Optional[bool] = None,
        all_owners: bool = False,
    ) -> JSON:
        """Events overlapping ``[start_utc, end_utc)``; recurring series are expanded by default."""
        return self._get(
            "list-events.php", start_utc=start_utc, end_utc=end_utc, calendar_ids=calendar_ids,
            owner_user_id=owner_user_id, status=status, include_cancelled=include_cancelled,
            expand_recurrence=expand_recurrence, all=1 if all_owners else None,
        )

    def get_event(self, event_id: int) -> JSON:
        return self._get("get-event.php", id=event_id)

    def search_events(self, q: str, limit: Optional[int] = None, owner_user_id: Optional[int] = None) -> JSON:
        return self._get("search-events.php", q=q, limit=limit, owner_user_id=owner_user_id)

    def create_event(
        self,
        calendar_id: int,
        title: str,
        start_utc: str,
        end_utc: str,
        description: Optional[str] = None,
        location: Optional[str] = None,
        meeting_url: Optional[str] = None,
        all_day: Optional[bool] = None,
        timezone: Optional[str] = None,
        rrule: Optional[str] = None,
        exdates: Optional[List[str]] = None,
        status: Optional[str] = None,
        transparency: Optional[str] = None,
        attendees: Optional[List[Dict[str, Any]]] = None,
        source_type: Optional[str] = None,
        source_ref_json: Optional[Any] = None,
        source_url: Optional[str] = None,
        **extra: Any,
    ) -> JSON:
        return self._post(
            "create-event.php", calendar_id=calendar_id, title=title, start_utc=start_utc, end_utc=end_utc,
            description=description, location=location, meeting_url=meeting_url, all_day=all_day, timezone=timezone,
            rrule=rrule, exdates=exdates, status=status, transparency=transparency, attendees=attendees,
            source_type=source_type, source_ref_json=source_ref_json, source_url=source_url, **extra,
        )

    def update_event(self, event_id: int, expected_version: Optional[int] = None, **fields: Any) -> JSON:
        """Partial update. With ``expected_version`` a stale write raises :class:`ConflictError`
        (``code == 'event.version_conflict'``, ``.current_event`` set)."""
        return self._post("update-event.php", id=event_id, expected_version=expected_version, **fields)

    def delete_event(self, event_id: int, hard_delete: Optional[bool] = None) -> JSON:
        """Soft-cancels by default; ``hard_delete=True`` removes the row."""
        return self._post("delete-event.php", id=event_id, hard_delete=hard_delete)

    # ------------------------------------------------------------------ ICS

    def import_ics(self, calendar_id: int, ics: str) -> JSON:
        return self._post("import-ics.php", calendar_id=calendar_id, ics=ics)

    def export_ics(
        self,
        calendar_id: int,
        include_cancelled: Optional[bool] = None,
        start_utc: Optional[str] = None,
        end_utc: Optional[str] = None,
        event_id: Optional[int] = None,
    ) -> str:
        """Returns the raw ``text/calendar`` body."""
        resp = self._send(
            "GET",
            "export-ics.php",
            params=_compact(
                calendar_id=calendar_id, include_cancelled=include_cancelled, start_utc=start_utc,
                end_utc=end_utc, event_id=event_id,
            ),
        )
        if resp.status_code >= 400:
            self._raise_for_error(resp)
        return resp.text

    # ------------------------------------------------------------------ external feeds

    def list_external_feeds(self, owner_user_id: Optional[int] = None) -> JSON:
        return self._get("list-external-feeds.php", owner_user_id=owner_user_id)

    def create_external_feed(
        self,
        name: str,
        url: str,
        poll_interval_minutes: Optional[int] = None,
        include_in_freebusy: Optional[bool] = None,
        is_enabled: Optional[bool] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        """The URL is SSRF-validated server side (blocked -> 422 ``feed.url_blocked``)."""
        return self._post(
            "create-external-feed.php", name=name, url=url, poll_interval_minutes=poll_interval_minutes,
            include_in_freebusy=include_in_freebusy, is_enabled=is_enabled, owner_user_id=owner_user_id,
        )

    def update_external_feed(
        self,
        feed_id: int,
        name: Optional[str] = None,
        url: Optional[str] = None,
        poll_interval_minutes: Optional[int] = None,
        include_in_freebusy: Optional[bool] = None,
        is_enabled: Optional[bool] = None,
    ) -> JSON:
        return self._post(
            "update-external-feed.php", id=feed_id, name=name, url=url, poll_interval_minutes=poll_interval_minutes,
            include_in_freebusy=include_in_freebusy, is_enabled=is_enabled,
        )

    def delete_external_feed(self, feed_id: int) -> JSON:
        return self._post("delete-external-feed.php", id=feed_id)

    def sync_external_feed(self, feed_id: int) -> JSON:
        return self._post("sync-external-feed.php", id=feed_id)

    def list_external_busy(self, start_utc: str, end_utc: str, only_freebusy: Optional[bool] = None) -> JSON:
        return self._get("list-external-busy.php", start_utc=start_utc, end_utc=end_utc, only_freebusy=only_freebusy)

    # ------------------------------------------------------------------ availability / free-busy

    def list_availability(self, user_id: Optional[int] = None) -> JSON:
        return self._get("list-availability.php", user_id=user_id)

    def save_availability(
        self,
        name: Optional[str] = None,
        rules: Optional[Any] = None,
        overrides: Optional[Any] = None,
        timezone: Optional[str] = None,
        is_default: Optional[bool] = None,
        schedule_id: Optional[int] = None,
        user_id: Optional[int] = None,
    ) -> JSON:
        """Create (no ``schedule_id``) or partially update a schedule.

        ``rules`` is a list ``[{"day": "mon", "start": "09:00", "end": "17:00"}]`` or a map
        ``{"mon": [{"start": "09:00", "end": "17:00"}]}``; ``overrides`` maps ``YYYY-MM-DD`` to windows.
        """
        return self._post(
            "save-availability.php", id=schedule_id, name=name, rules=rules, overrides=overrides, timezone=timezone,
            is_default=is_default, user_id=user_id,
        )

    def delete_availability(self, schedule_id: int) -> JSON:
        return self._post("delete-availability.php", id=schedule_id)

    def freebusy(
        self,
        start_utc: str,
        end_utc: str,
        user_id: Optional[int] = None,
        calendar_ids: Optional[IdList] = None,
        buffer_before_min: Optional[int] = None,
        buffer_after_min: Optional[int] = None,
        include_sources: Optional[bool] = None,
        include_details: Optional[bool] = None,
    ) -> JSON:
        """Merged busy intervals. Never returns titles unless a human asks for ``include_details`` on their own calendar."""
        return self._get(
            "freebusy.php", start_utc=start_utc, end_utc=end_utc, user_id=user_id, calendar_ids=calendar_ids,
            buffer_before_min=buffer_before_min, buffer_after_min=buffer_after_min,
            include_sources=include_sources, include_details=include_details,
        )

    def find_slots(
        self,
        start_utc: str,
        end_utc: str,
        duration_minutes: Optional[int] = None,
        step_minutes: Optional[int] = None,
        schedule_id: Optional[int] = None,
        min_notice_minutes: Optional[int] = None,
        buffer_before_minutes: Optional[int] = None,
        buffer_after_minutes: Optional[int] = None,
        calendar_ids: Optional[IdList] = None,
        max_slots: Optional[int] = None,
        user_id: Optional[int] = None,
    ) -> JSON:
        return self._get(
            "find-slots.php", start_utc=start_utc, end_utc=end_utc, duration_minutes=duration_minutes,
            step_minutes=step_minutes, schedule_id=schedule_id, min_notice_minutes=min_notice_minutes,
            buffer_before_minutes=buffer_before_minutes, buffer_after_minutes=buffer_after_minutes,
            calendar_ids=calendar_ids, max_slots=max_slots, user_id=user_id,
        )

    # ------------------------------------------------------------------ agent policies

    def list_agent_policies(self, owner_user_id: Optional[int] = None, agent_user_id: Optional[int] = None) -> JSON:
        return self._get("list-agent-policies.php", owner_user_id=owner_user_id, agent_user_id=agent_user_id)

    def upsert_agent_policy(
        self,
        agent_user_id: Optional[int] = None,
        permission_level: Optional[str] = None,
        calendar_id: Optional[int] = None,
        policy_id: Optional[int] = None,
        max_duration_minutes: Optional[int] = None,
        min_notice_minutes: Optional[int] = None,
        max_advance_days: Optional[int] = None,
        allowed_schedule_id: Optional[int] = None,
        hold_ttl_minutes: Optional[int] = None,
        allow_double_book: Optional[bool] = None,
        auto_confirm_max_attendees: Optional[int] = None,
        allowed_source_types: Optional[List[str]] = None,
        is_active: Optional[bool] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        """Humans only. ``calendar_id=None`` is a wildcard policy over all of the owner's calendars."""
        return self._post(
            "upsert-agent-policy.php", id=policy_id, agent_user_id=agent_user_id, permission_level=permission_level,
            calendar_id=calendar_id, max_duration_minutes=max_duration_minutes, min_notice_minutes=min_notice_minutes,
            max_advance_days=max_advance_days, allowed_schedule_id=allowed_schedule_id,
            hold_ttl_minutes=hold_ttl_minutes, allow_double_book=allow_double_book,
            auto_confirm_max_attendees=auto_confirm_max_attendees, allowed_source_types=allowed_source_types,
            is_active=is_active, owner_user_id=owner_user_id,
        )

    def delete_agent_policy(self, policy_id: int) -> JSON:
        return self._post("delete-agent-policy.php", id=policy_id)

    def check_agent_policy(
        self,
        action: str,
        agent_user_id: Optional[int] = None,
        owner_user_id: Optional[int] = None,
        **context: Any,
    ) -> JSON:
        """Dry-run policy check; always HTTP 200 with ``decision``.

        ``action``: freebusy, read_events, propose_hold, create_event, update_event, delete_event.
        ``context`` may carry calendar_id, start_utc, end_utc, all_day, timezone, attendees, source_type, rrule.
        """
        return self._post(
            "check-agent-policy.php", action=action, agent_user_id=agent_user_id, owner_user_id=owner_user_id, **context
        )

    # ------------------------------------------------------------------ proposals / holds

    def propose_event(
        self,
        calendar_id: Optional[int] = None,
        title: Optional[str] = None,
        start_utc: Optional[str] = None,
        end_utc: Optional[str] = None,
        action_type: Optional[str] = None,
        target_event_id: Optional[int] = None,
        rationale: Optional[str] = None,
        description: Optional[str] = None,
        location: Optional[str] = None,
        attendees: Optional[List[Dict[str, Any]]] = None,
        source_type: Optional[str] = None,
        source_ref_json: Optional[Any] = None,
        source_url: Optional[str] = None,
        create_hold: Optional[bool] = None,
        **extra: Any,
    ) -> JSON:
        """Create a proposal. ``action_type``: create_event (default; places a tentative hold),
        reschedule_event or cancel_event (both need ``target_event_id``)."""
        return self._post(
            "propose-event.php", calendar_id=calendar_id, title=title, start_utc=start_utc, end_utc=end_utc,
            action_type=action_type, target_event_id=target_event_id, rationale=rationale, description=description,
            location=location, attendees=attendees, source_type=source_type, source_ref_json=source_ref_json,
            source_url=source_url, create_hold=create_hold, **extra,
        )

    def list_proposals(
        self,
        status: Optional[str] = None,
        calendar_id: Optional[int] = None,
        limit: Optional[int] = None,
        include_conflicts: Optional[bool] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        return self._get(
            "list-proposals.php", status=status, calendar_id=calendar_id, limit=limit,
            include_conflicts=include_conflicts, owner_user_id=owner_user_id,
        )

    def get_proposal(self, proposal_id: int) -> JSON:
        return self._get("get-proposal.php", id=proposal_id)

    def proposals_count(self, owner_user_id: Optional[int] = None) -> JSON:
        """Humans only. Returns ``count``, ``pending`` and ``urgent``."""
        return self._get("proposals-count.php", owner_user_id=owner_user_id)

    def approve_proposal(
        self,
        proposal_id: int,
        edits: Optional[Dict[str, Any]] = None,
        force_conflicts: Optional[bool] = None,
        decision_note: Optional[str] = None,
    ) -> JSON:
        """Humans (owner/admin) only. A live clash raises :class:`ConflictError` (``.conflicts``) unless forced."""
        return self._post(
            "approve-proposal.php", id=proposal_id, edits=edits, force_conflicts=force_conflicts,
            decision_note=decision_note,
        )

    def reject_proposal(self, proposal_id: int, reason: Optional[str] = None) -> JSON:
        return self._post("reject-proposal.php", id=proposal_id, reason=reason)

    # ------------------------------------------------------------------ outbox / webhooks

    def poll_outbox(
        self,
        after_id: Optional[int] = None,
        limit: Optional[int] = None,
        event_type: Optional[str] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        """Poll outbox events after an ``after_id`` marker. Returns ``events`` and ``next_after_id``."""
        return self._get(
            "poll-outbox.php", after_id=after_id, limit=limit, event_type=event_type, owner_user_id=owner_user_id
        )

    def list_webhooks(self, owner_user_id: Optional[int] = None) -> JSON:
        return self._get("list-webhooks.php", owner_user_id=owner_user_id)

    def create_webhook(
        self,
        url: str,
        name: Optional[str] = None,
        event_types: Optional[Union[str, List[str]]] = None,
        is_active: Optional[bool] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        """``webhook.signing_secret`` is returned exactly once."""
        return self._post(
            "create-webhook.php", url=url, name=name, event_types=event_types, is_active=is_active,
            owner_user_id=owner_user_id,
        )

    def update_webhook(
        self,
        webhook_id: int,
        name: Optional[str] = None,
        url: Optional[str] = None,
        event_types: Optional[Union[str, List[str]]] = None,
        is_active: Optional[bool] = None,
        rotate_secret: Optional[bool] = None,
    ) -> JSON:
        return self._post(
            "update-webhook.php", id=webhook_id, name=name, url=url, event_types=event_types, is_active=is_active,
            rotate_secret=rotate_secret,
        )

    def delete_webhook(self, webhook_id: int) -> JSON:
        return self._post("delete-webhook.php", id=webhook_id)

    # ------------------------------------------------------------------ booking types / public booking

    def list_booking_types(self, owner_user_id: Optional[int] = None, include_inactive: Optional[bool] = None) -> JSON:
        return self._get("list-booking-types.php", owner_user_id=owner_user_id, include_inactive=include_inactive)

    def create_booking_type(
        self,
        slug: str,
        title: str,
        calendar_id: int,
        duration_minutes: Optional[int] = None,
        description: Optional[str] = None,
        availability_schedule_id: Optional[int] = None,
        buffer_before_minutes: Optional[int] = None,
        buffer_after_minutes: Optional[int] = None,
        min_notice_minutes: Optional[int] = None,
        max_advance_days: Optional[int] = None,
        location_type: Optional[str] = None,
        location_value: Optional[str] = None,
        requires_approval: Optional[bool] = None,
        questions: Optional[List[Dict[str, Any]]] = None,
        is_active: Optional[bool] = None,
        owner_user_id: Optional[int] = None,
    ) -> JSON:
        return self._post(
            "create-booking-type.php", slug=slug, title=title, calendar_id=calendar_id,
            duration_minutes=duration_minutes, description=description,
            availability_schedule_id=availability_schedule_id, buffer_before_minutes=buffer_before_minutes,
            buffer_after_minutes=buffer_after_minutes, min_notice_minutes=min_notice_minutes,
            max_advance_days=max_advance_days, location_type=location_type, location_value=location_value,
            requires_approval=requires_approval, questions=questions, is_active=is_active,
            owner_user_id=owner_user_id,
        )

    def update_booking_type(self, booking_type_id: int, **fields: Any) -> JSON:
        """Partial update; accepts the same fields as :meth:`create_booking_type`."""
        return self._post("update-booking-type.php", id=booking_type_id, **fields)

    def delete_booking_type(self, booking_type_id: int) -> JSON:
        return self._post("delete-booking-type.php", id=booking_type_id)

    def public_booking_info(self, slug: str) -> JSON:
        """Unauthenticated: safe booking page metadata."""
        return self._get("public-booking-info.php", slug=slug)

    def public_booking_slots(
        self, slug: str, start_utc: str, end_utc: str, timezone: Optional[str] = None
    ) -> JSON:
        """Unauthenticated: open slots (host + visitor local times)."""
        return self._get("public-booking-slots.php", slug=slug, start_utc=start_utc, end_utc=end_utc, timezone=timezone)

    def public_book(
        self,
        slug: str,
        start_utc: str,
        guest_name: str,
        guest_email: str,
        guest_timezone: Optional[str] = None,
        notes: Optional[str] = None,
        answers: Optional[Dict[str, str]] = None,
    ) -> JSON:
        """Unauthenticated: book a slot. A taken slot raises :class:`ConflictError` with ``.nearest_slots``."""
        return self._post(
            "public-book.php", slug=slug, start_utc=start_utc, guest_name=guest_name, guest_email=guest_email,
            guest_timezone=guest_timezone, notes=notes, answers=answers,
        )
