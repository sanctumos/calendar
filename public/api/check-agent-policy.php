<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

// Dry-run: "would this agent be allowed to <action> on <owner>'s calendar?" Always HTTP 200 with the decision.
try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    if ($user['account_type'] === 'agent') {
        $agent = $user;
        $owner = (int)($in['owner_user_id'] ?? 0);
        if ($owner <= 0) {
            throw new InvalidArgumentException('owner_user_id is required.');
        }
    } else {
        $owner = (int)$user['id'];
        if (isset($in['owner_user_id']) && (int)$in['owner_user_id'] !== $owner) {
            calRequireAdminUser($user);
            $owner = (int)$in['owner_user_id'];
        }
        $agent = calGetUserById((int)($in['agent_user_id'] ?? 0));
        if ($agent === null || $agent['account_type'] !== 'agent') {
            throw new InvalidArgumentException('agent_user_id must reference an agent account.');
        }
    }
    $ctx = $in;
    unset($ctx['now_utc'], $ctx['precheck']); // clients may not fake the clock or skip guardrails
    $d = calEvaluateAgentAction($agent, $owner, (string)($in['action'] ?? ''), $ctx);
    calApiSuccess(['decision' => $d]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
