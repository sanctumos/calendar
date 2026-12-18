<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $event = $id > 0 ? calGetEvent($id, false) : null;
    $cal = $event === null ? null : calGetCalendar($event['calendar_id']);
    if ($event === null || $cal === null) {
        calApiError('event.not_found', 'Event not found.', 404);
    }
    calAgentGuard($user, $cal['owner_user_id'], 'delete_event', ['calendar_id' => $cal['id']]);
    if (!calCanAccessCalendar($user, $cal, 'write')) {
        calApiError('event.not_found', 'Event not found.', 404);
    }
    $hard = filter_var($in['hard_delete'] ?? $_GET['hard_delete'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $result = calDeleteEvent($id, $user, $hard);
    calApiSuccess(['deleted' => $hard, 'event' => $result]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
