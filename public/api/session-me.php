<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calCurrentSessionUser();
    if ($user === null) {
        calApiError('auth.required', 'Authentication required.', 401);
    }
    calApiSuccess(['user' => $user, 'csrf_token' => calCsrfToken()]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
