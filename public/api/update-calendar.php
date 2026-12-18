<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'PUT', 'PATCH');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $existing = $id > 0 ? calGetCalendar($id) : null;
    if ($existing === null || !calCanAccessCalendar($user, $existing, 'write')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    $cal = calUpdateCalendar($id, $in);
    calRecordAudit($user['id'], !empty($in['rotate_feed_token']) ? 'calendar.rotate_feed_token' : 'calendar.update', 'calendar', (string)$id, ['fields' => array_keys($in)]);
    calApiSuccess(['calendar' => $cal]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
