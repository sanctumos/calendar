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
    $edits = isset($in['edits']) && is_array($in['edits']) ? $in['edits'] : [];
    $edits['force_conflicts'] = !empty($in['force_conflicts']);
    if (isset($in['decision_note'])) {
        $edits['decision_note'] = (string)$in['decision_note'];
    }
    calApiSuccess(['proposal' => calApproveProposal((int)($in['id'] ?? $in['proposal_id'] ?? 0), $user, $edits)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
