<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $policy = $id > 0 ? calGetAgentPolicy($id) : null;
    if ($policy === null || !calPolicyIsOwnerOrAdmin($user, $policy['owner_user_id'])) {
        calApiError('policy.not_found', 'Agent policy not found.', 404);
    }
    calDeleteAgentPolicy($id, $user);
    calApiSuccess(['deleted' => true, 'id' => $id]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
