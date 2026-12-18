<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $f = $_GET;
    $isAdmin = $user['role'] === 'admin' && $user['account_type'] === 'human';
    if (isset($f['calendar_ids']) && is_string($f['calendar_ids'])) {
        $f['calendar_ids'] = array_filter(explode(',', $f['calendar_ids']), 'strlen');
    }
    // Scope to the caller unless an admin asks for another owner / all owners.
    if (!isset($f['owner_user_id']) || $f['owner_user_id'] === '') {
        if (!$isAdmin || !isset($f['all'])) {
            $f['owner_user_id'] = $user['id'];
        }
    } elseif ((int)$f['owner_user_id'] !== (int)$user['id']) {
        if (calIsAgentActingFor($user, (int)$f['owner_user_id'])) {
            calAssertAgentCan($user, (int)$f['owner_user_id'], 'read_events');
            $f['calendar_ids'] = calAgentScopeCalendarIds($user, (int)$f['owner_user_id'], $f['calendar_ids'] ?? []);
        } else {
            calRequireAdminUser($user);
        }
    }
    $events = calListEventsInRange($f);
    calApiSuccess(['events' => $events], ['count' => count($events)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
