<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/agent_policies.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    if ($user['account_type'] === 'agent') {
        // an agent sees only the active policies granted to itself
        $policies = calListPoliciesForAgent((int)$user['id'], true);
    } else {
        $owner = (int)$user['id'];
        if (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '' && (int)$_GET['owner_user_id'] !== $owner) {
            calRequireAdminUser($user);
            $owner = (int)$_GET['owner_user_id'];
        }
        $agent = isset($_GET['agent_user_id']) && $_GET['agent_user_id'] !== '' ? (int)$_GET['agent_user_id'] : null;
        $policies = calListAgentPolicies($owner, $agent);
    }
    calApiSuccess(['policies' => $policies], ['count' => count($policies)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
