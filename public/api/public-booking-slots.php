<?php
// Unauthenticated: open slots for a booking page. The clock cannot be overridden by clients.
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calBookingPublicHeaders();

try {
    calRequireMethod('GET');
    calAssertRateLimit('public_read:' . calBookingClientIp(), 120, 300);
    $tz = $_GET['timezone'] ?? null;
    calApiSuccess(calPublicBookingSlots(
        (string)($_GET['slug'] ?? ''),
        (string)($_GET['start_utc'] ?? ''),
        (string)($_GET['end_utc'] ?? ''),
        is_string($tz) ? $tz : null
    ));
} catch (Throwable $e) {
    calBookingApiHandleException($e);
}
