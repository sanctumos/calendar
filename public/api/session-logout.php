<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    if (calCurrentSessionUser() === null) {
        calApiError('auth.required', 'Authentication required.', 401);
    }
    calRequireCsrf();
    $user = calCurrentSessionUser();
    calRecordAudit($user['id'], 'auth.logout', 'user', (string)$user['id']);
    calLogoutSession();
    calApiSuccess(['logged_out' => true]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
