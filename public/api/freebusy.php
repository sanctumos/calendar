<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/availability.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

// Safe for freebusy_only callers: only merged intervals (and title-free source tags) are ever returned.
try {
    calRequireMethod('GET', 'POST');
    $user = calRequireApiUser();
    $in = array_merge($_GET, strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'POST' ? calRequestInput() : []);
    $target = calAvailabilityTargetUserId($user, $in['user_id'] ?? null, 'freebusy');
    if (isset($in['calendar_ids']) && is_string($in['calendar_ids'])) {
        $in['calendar_ids'] = array_filter(explode(',', $in['calendar_ids']), 'strlen');
    }
    $in['calendar_ids'] = calAgentScopeCalendarIds($user, $target, $in['calendar_ids'] ?? []);
    $opts = [
        'calendar_ids' => $in['calendar_ids'],
        'buffer_before_min' => $in['buffer_before_min'] ?? 0,
        'buffer_after_min' => $in['buffer_after_min'] ?? 0,
        'include_sources' => $in['include_sources'] ?? false,
        // details only for a human reading their own calendar and explicitly asking for them
        'detail_access' => $target === (int)$user['id'] && $user['account_type'] === 'human'
            && filter_var($in['include_details'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ];
    $r = calComputeBusyBlocks($target, (string)($in['start_utc'] ?? ''), (string)($in['end_utc'] ?? ''), $opts);
    $payload = ['user_id' => $target, 'start_utc' => calAvailInstant($in['start_utc'], 'start_utc'), 'end_utc' => calAvailInstant($in['end_utc'], 'end_utc'), 'busy' => $r['busy']];
    if (isset($r['sources'])) {
        $payload['sources'] = $r['sources'];
    }
    calApiSuccess($payload, ['count' => count($r['busy'])]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
