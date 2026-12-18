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
    $proposal = calGetProposal((int)($_GET['id'] ?? $_GET['proposal_id'] ?? 0), null, null, ($user['account_type'] ?? '') !== 'agent');
    calProposalAssertViewable($user, $proposal);
    calApiSuccess(['proposal' => $proposal]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
