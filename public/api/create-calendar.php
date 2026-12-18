<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $owner = isset($in['owner_user_id']) ? (int)$in['owner_user_id'] : (int)$user['id'];
    if ($owner !== (int)$user['id']) {
        calRequireAdminUser($user);
    }
    $cal = calCreateCalendar($owner, $in);
    calRecordAudit($user['id'], 'calendar.create', 'calendar', (string)$cal['id'], ['name' => $cal['name'], 'owner_user_id' => $owner]);
    calApiSuccess(['calendar' => $cal], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
