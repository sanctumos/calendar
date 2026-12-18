<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calRequestInput();
    $owner = isset($in['owner_user_id']) ? (int)$in['owner_user_id'] : (int)$user['id'];
    calApiSuccess(['booking_type' => calCreateBookingType($owner, $in, $user)], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
