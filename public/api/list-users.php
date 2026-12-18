<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    calRequireAdminUser($user);
    $type = isset($_GET['account_type']) ? (string)$_GET['account_type'] : '';
    if ($type !== '' && !in_array($type, ['human', 'agent'], true)) {
        calApiError('validation.invalid_account_type', 'account_type must be human or agent.', 400);
    }
    $users = calListUsers([
        'account_type' => $type,
        'include_inactive' => filter_var($_GET['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN),
    ]);
    calApiSuccess(['users' => $users], ['count' => count($users)]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
