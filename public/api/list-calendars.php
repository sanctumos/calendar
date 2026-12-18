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
    $cals = calListCalendars($owner, filter_var($_GET['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN));
    $scope = calAgentScopeCalendarIds($user, $owner);
    if ($scope !== []) {
        $cals = array_values(array_filter($cals, static fn(array $c): bool => in_array($c['id'], $scope, true)));
    }
    calApiSuccess(['calendars' => $cals], ['count' => count($cals)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
