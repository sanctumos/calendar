<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'PUT', 'PATCH');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $event = $id > 0 ? calGetEvent($id, false) : null;
    $cal = $event === null ? null : calGetCalendar($event['calendar_id']);
    if ($event === null || $cal === null) {
        calApiError('event.not_found', 'Event not found.', 404);
    }
    calAgentGuard($user, $cal['owner_user_id'], 'update_event', ['calendar_id' => $cal['id']]);
    if (!calCanAccessCalendar($user, $cal, 'write')) {
        calApiError('event.not_found', 'Event not found.', 404);
    }
    if (isset($in['calendar_id']) && (int)$in['calendar_id'] !== $event['calendar_id']) {
        $target = calGetCalendar((int)$in['calendar_id']);
        if ($target !== null) {
            calAgentGuard($user, $target['owner_user_id'], 'update_event', ['calendar_id' => $target['id']]);
        }
        if ($target === null || !calCanAccessCalendar($user, $target, 'write')) {
            calApiError('calendar.not_found', 'Calendar not found.', 404);
        }
    }
    unset($in['id']);
    calApiSuccess(['event' => calUpdateEvent($id, $in, $user)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
