<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $scope = calProposalScope($user, $_GET['owner_user_id'] ?? null);
    $filters = array_merge(array_intersect_key($_GET, array_flip(['status', 'calendar_id', 'limit', 'include_conflicts'])), $scope['filters']);
    $list = calListProposals($scope['owner_user_id'], $filters);
    calApiSuccess(['proposals' => $list], ['count' => count($list)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
