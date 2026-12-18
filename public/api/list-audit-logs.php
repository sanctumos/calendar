<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    calRequireAdminUser($user);
    $logs = calListAuditLogs([
        'actor_user_id' => $_GET['actor_user_id'] ?? null,
        'action' => $_GET['action'] ?? null,
        'entity_type' => $_GET['entity_type'] ?? null,
        'limit' => $_GET['limit'] ?? null,
    ]);
    calApiSuccess(['audit_logs' => $logs], ['count' => count($logs)]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
