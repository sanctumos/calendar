<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $in = calRequestInput();
    $login = trim((string)($in['username'] ?? $in['email'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if ($login === '' || $password === '') {
        calApiError('validation.missing_fields', 'username (or email) and password are required.', 400);
    }
    $user = calVerifyPassword($login, $password);
    if ($user === null || $user['account_type'] !== 'human') {
        calRecordAudit(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100)]);
        calApiError('auth.invalid_credentials', 'Invalid username or password.', 401);
    }
    calLoginSession($user['id']);
    calRecordAudit($user['id'], 'auth.login', 'user', (string)$user['id']);
    calApiSuccess(['user' => $user, 'csrf_token' => calCsrfToken()]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
