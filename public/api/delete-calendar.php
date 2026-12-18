<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $existing = $id > 0 ? calGetCalendar($id) : null;
    if ($existing === null || !calCanAccessCalendar($user, $existing, 'write')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    $cal = calDeleteCalendar($id);
    calRecordAudit($user['id'], 'calendar.archive', 'calendar', (string)$id, ['name' => $cal['name']]);
    calApiSuccess(['calendar' => $cal]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
