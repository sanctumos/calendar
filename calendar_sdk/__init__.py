"""Python SDK for the Sanctum Calendar HTTP API."""

from .client import CalendarClient
from .exceptions import (
    APIError,
    AuthenticationError,
    CalendarError,
    ConflictError,
    NotFoundError,
    PolicyDeniedError,
    RateLimitError,
    ValidationError,
)

__version__ = "0.1.0"

__all__ = [
    "CalendarClient",
    "CalendarError",
    "APIError",
    "AuthenticationError",
    "PolicyDeniedError",
    "NotFoundError",
    "ValidationError",
    "ConflictError",
    "RateLimitError",
    "__version__",
]
