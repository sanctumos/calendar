<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/availability.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET', 'POST');
    $user = calRequireApiUser();
    $in = array_merge($_GET, strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'POST' ? calRequestInput() : []);
    $target = calAvailabilityTargetUserId($user, $in['user_id'] ?? null, 'freebusy');
    if (isset($in['calendar_ids']) && is_string($in['calendar_ids'])) {
        $in['calendar_ids'] = array_filter(explode(',', $in['calendar_ids']), 'strlen');
    }
    $in['calendar_ids'] = calAgentScopeCalendarIds($user, $target, $in['calendar_ids'] ?? []);
    unset($in['now_utc']); // clients may not fake the clock
    $slots = calFindOpenSlots($target, $in);
    calApiSuccess(['slots' => $slots], ['count' => count($slots)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
