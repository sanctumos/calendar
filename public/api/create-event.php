<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $cal = calGetCalendar((int)($in['calendar_id'] ?? 0));
    if ($cal === null || !calCanAccessCalendar($user, $cal, 'write')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    calApiSuccess(['event' => calCreateEvent($in, $user)], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
