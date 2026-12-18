<?php
// Unauthenticated: submit a booking. Rate limited per IP (10 / 15 min); honeypot-protected.
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calBookingPublicHeaders();

try {
    calRequireMethod('POST');
    $in = calRequestInput();
    $result = calSubmitPublicBooking((string)($in['slug'] ?? ''), $in, calBookingClientIp());
    calApiSuccess($result, [], 201);
} catch (Throwable $e) {
    calBookingApiHandleException($e);
}
