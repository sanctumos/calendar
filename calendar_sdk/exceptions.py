"""Exceptions raised by the Sanctum Calendar SDK.

The Calendar API answers errors with::

    {"success": false, "error": "<message>",
     "error_object": {"code": "event.not_found", "message": "...", "details": {...}}}

plus, for some codes, extra top-level keys (``current_event``, ``conflicts``, ``nearest_slots``, ...).
"""

from __future__ import annotations

from typing import Any, Dict, List, Optional


class CalendarError(Exception):
    """Base class for every SDK error."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
    ) -> None:
        super().__init__(message)
        self.message = message
        self.status_code = status_code
        self.code = code
        self.details: Dict[str, Any] = details if isinstance(details, dict) else {}


class APIError(CalendarError):
    """The API answered with an error response (or an unparseable one)."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
        response: Optional[Dict[str, Any]] = None,
    ) -> None:
        super().__init__(message, status_code, code, details)
        #: The full decoded JSON error body (``{}`` when the body was not JSON).
        self.response: Dict[str, Any] = response if isinstance(response, dict) else {}


class AuthenticationError(APIError):
    """401 / 403: missing, invalid or insufficient credentials."""


class PolicyDeniedError(AuthenticationError):
    """403 raised by the agent policy engine (``policy.*`` codes).

    ``details`` carries ``action``, ``permission_level``, ``violations`` and ``fallback_action``.
    """

    @property
    def violations(self) -> List[Dict[str, Any]]:
        v = self.details.get("violations")
        return v if isinstance(v, list) else []

    @property
    def fallback_action(self) -> Optional[str]:
        v = self.details.get("fallback_action")
        return v if isinstance(v, str) else None


class NotFoundError(APIError):
    """404: the requested object does not exist (or is not visible to the caller)."""


class ValidationError(APIError):
    """400 / 413 / 422: the request was rejected as invalid."""


class ConflictError(APIError):
    """409: a state conflict.

    * ``event.version_conflict``  -> :attr:`current_event` holds the stored event.
    * ``proposal.conflict_detected`` -> :attr:`conflicts` lists the clashing busy blocks.
    * ``booking.slot_taken`` -> :attr:`nearest_slots` lists alternative open slots.
    """

    @property
    def current_event(self) -> Optional[Dict[str, Any]]:
        if self.code != "event.version_conflict":
            return None
        ev = self.response.get("current_event", self.details.get("current_event"))
        return ev if isinstance(ev, dict) else None

    @property
    def conflicts(self) -> List[Dict[str, Any]]:
        c = self.response.get("conflicts", self.details.get("conflicts"))
        return c if isinstance(c, list) else []

    @property
    def nearest_slots(self) -> List[Dict[str, Any]]:
        s = self.response.get("nearest_slots", self.details.get("nearest_slots"))
        return s if isinstance(s, list) else []


class RateLimitError(APIError):
    """429: too many requests. ``retry_after`` is the number of seconds to wait (or ``None``)."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
        response: Optional[Dict[str, Any]] = None,
        retry_after: Optional[int] = None,
    ) -> None:
        super().__init__(message, status_code, code, details, response)
        self.retry_after = retry_after
