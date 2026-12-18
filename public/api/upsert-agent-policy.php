<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    calRequireHumanUser($user); // agents can never change policies (403 auth.human_required)
    $in = calRequestInput();
    $owner = (int)$user['id'];
    if (isset($in['owner_user_id']) && (int)$in['owner_user_id'] !== $owner) {
        calRequireAdminUser($user);
        $owner = (int)$in['owner_user_id'];
    }
    unset($in['owner_user_id']);
    $existing = !empty($in['id']) ? calGetAgentPolicy((int)$in['id']) : null;
    calApiSuccess(['policy' => calUpsertAgentPolicy($owner, $in, $user)], [], $existing === null ? 201 : 200);
} catch (Throwable $e) {
    calApiHandleException($e);
}
