<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $owner = isset($_GET['owner_user_id']) ? (int)$_GET['owner_user_id'] : (int)$user['id'];
    if ($owner !== (int)$user['id']) {
        calRequireAdminUser($user);
    }
    $inactive = !isset($_GET['include_inactive']) || filter_var($_GET['include_inactive'], FILTER_VALIDATE_BOOLEAN);
    $list = calListBookingTypes($owner, $inactive);
    calApiSuccess(['booking_types' => $list], ['count' => count($list)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
