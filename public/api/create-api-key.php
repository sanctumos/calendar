<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $actor = calRequireApiUser();
    $in = calRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    if ($targetId !== $actor['id']) {
        calRequireAdminUser($actor);
    } elseif (!($actor['role'] === 'admin' && $actor['account_type'] === 'human')) {
        calRequireHumanUser($actor);
    }
    $name = trim((string)($in['name'] ?? ''));
    $scopes = $in['scopes'] ?? [];
    if ($name === '' || mb_strlen($name) > 100) {
        calApiError('validation.invalid_name', 'name is required (max 100 characters).', 400);
    }
    if (!is_array($scopes)) {
        calApiError('validation.invalid_scopes', 'scopes must be an array of strings.', 400);
    }
    $expires = isset($in['expires_at']) && $in['expires_at'] !== '' ? (string)$in['expires_at'] : null;
    if ($expires !== null) {
        $norm = calNormalizeIsoUtc($expires);
        if ($norm === null || $norm <= calUtcNow()) {
            calApiError('validation.invalid_expires_at', 'expires_at must be a future date/time.', 400);
        }
    }
    if (calGetUserById($targetId) === null) {
        calApiError('user.not_found', 'User not found.', 404);
    }
    $key = calCreateApiKey($targetId, $name, $scopes, $expires);
    calRecordAudit($actor['id'], 'api_key.create', 'api_key', (string)$key['id'], [
        'user_id' => $targetId, 'name' => $name, 'key_prefix' => $key['key_prefix'],
    ]);
    calApiSuccess(['api_key' => $key], ['note' => 'Store this key now; it cannot be shown again.'], 201);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
