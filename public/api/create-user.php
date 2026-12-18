<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $actor = calRequireApiUser();
    calRequireAdminUser($actor);
    $in = calRequestInput();
    try {
        $new = calCreateUser($in);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        calApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    calRecordAudit($actor['id'], 'user.create', 'user', (string)$new['id'], [
        'username' => $new['username'], 'role' => $new['role'], 'account_type' => $new['account_type'],
    ]);
    calApiSuccess(['user' => $new], [], 201);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
