<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $isAdmin = $user['role'] === 'admin' && $user['account_type'] === 'human';
    $target = $user['id'];
    if (isset($_GET['user_id']) && $_GET['user_id'] !== '') {
        if ((int)$_GET['user_id'] !== $user['id']) {
            calRequireAdminUser($user);
        }
        $target = (int)$_GET['user_id'];
    } elseif ($isAdmin && isset($_GET['all'])) {
        $target = null;
    }
    $keys = calListApiKeys($target, false);
    calApiSuccess(['api_keys' => $keys], ['count' => count($keys)]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
