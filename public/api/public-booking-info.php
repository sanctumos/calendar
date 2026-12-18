<?php
// Unauthenticated: public booking page metadata (safe fields only).
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calBookingPublicHeaders();

try {
    calRequireMethod('GET');
    calAssertRateLimit('public_read:' . calBookingClientIp(), 120, 300);
    calApiSuccess(['booking' => calPublicBookingMetadata((string)($_GET['slug'] ?? ''))]);
} catch (Throwable $e) {
    calBookingApiHandleException($e);
}
