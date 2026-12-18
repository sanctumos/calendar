<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $event = calGetEvent((int)($_GET['id'] ?? 0));
    $cal = $event === null ? null : calGetCalendar($event['calendar_id']);
    if ($event === null || $cal === null || !calCanAccessCalendar($user, $cal, 'read')) {
        calApiError('event.not_found', 'Event not found.', 404);
    }
    calApiSuccess(['event' => $event]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
