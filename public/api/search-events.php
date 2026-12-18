<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $owner = (int)$user['id'];
    if (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '' && (int)$_GET['owner_user_id'] !== $owner) {
        if (calIsAgentActingFor($user, (int)$_GET['owner_user_id'])) {
            calAssertAgentCan($user, (int)$_GET['owner_user_id'], 'read_events');
        } else {
            calRequireAdminUser($user);
        }
        $owner = (int)$_GET['owner_user_id'];
    }
    $events = calSearchEvents($owner, (string)($_GET['q'] ?? ''), (int)($_GET['limit'] ?? 50));
    $scope = calAgentScopeCalendarIds($user, $owner);
    if ($scope !== []) {
        $events = array_values(array_filter($events, static fn(array $e): bool => in_array($e['calendar_id'], $scope, true)));
    }
    calApiSuccess(['events' => $events], ['count' => count($events)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
