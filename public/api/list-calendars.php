<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $owner = (int)$user['id'];
    if (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '' && (int)$_GET['owner_user_id'] !== $owner) {
        calRequireAdminUser($user);
        $owner = (int)$_GET['owner_user_id'];
    }
    $cals = calListCalendars($owner, filter_var($_GET['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN));
    calApiSuccess(['calendars' => $cals], ['count' => count($cals)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
