<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $reason = isset($in['reason']) ? (string)$in['reason'] : (isset($in['decision_note']) ? (string)$in['decision_note'] : null);
    calApiSuccess(['proposal' => calRejectProposal((int)($in['id'] ?? $in['proposal_id'] ?? 0), $user, $reason)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
