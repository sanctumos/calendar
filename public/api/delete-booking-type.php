<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/booking.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calReadJsonBody() ?? [];
    $id = (int)($in['id'] ?? $_POST['id'] ?? $_GET['id'] ?? 0);
    calApiSuccess(['deleted' => calDeleteBookingType($id, $user), 'id' => $id]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
