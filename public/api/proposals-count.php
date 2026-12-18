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
    calRequireHumanUser($user);
    $scope = calProposalScope($user, $_GET['owner_user_id'] ?? null);
    $count = calCountPendingProposals($scope['owner_user_id']);
    $urgent = 0;
    foreach (calListProposals($scope['owner_user_id'], ['status' => 'pending']) as $p) {
        if (!empty($p['urgent'])) {
            $urgent++;
        }
    }
    calApiSuccess(['count' => $count, 'pending' => $count, 'urgent' => $urgent]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
