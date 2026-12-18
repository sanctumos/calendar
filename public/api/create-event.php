<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $cal = calGetCalendar((int)($in['calendar_id'] ?? 0));
    if ($cal === null) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    if (calIsAgentActingFor($user, $cal['owner_user_id'])) {
        $in['source_type'] = $in['source_type'] ?? 'agent';
        calAssertAgentCan($user, $cal['owner_user_id'], 'create_event', [
            'calendar_id' => $cal['id'], 'start_utc' => $in['start_utc'] ?? null, 'end_utc' => $in['end_utc'] ?? null,
            'all_day' => $in['all_day'] ?? false, 'timezone' => $in['timezone'] ?? null, 'attendees' => $in['attendees'] ?? [],
            'source_type' => $in['source_type'], 'rrule' => $in['rrule'] ?? null,
        ]);
    }
    if (!calCanAccessCalendar($user, $cal, 'write')) {
        calApiError('calendar.not_found', 'Calendar not found.', 404);
    }
    calApiSuccess(['event' => calCreateEvent($in, $user)], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
