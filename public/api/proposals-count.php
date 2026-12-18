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
    calApiSuccess(['count' => calCountPendingProposals($scope['owner_user_id'])]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
