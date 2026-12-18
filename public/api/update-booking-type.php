<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'PUT', 'PATCH');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    calApiSuccess(['booking_type' => calUpdateBookingType($id, $in, $user)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
