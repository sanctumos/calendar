<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $actor = calRequireApiUser();
    $in = calRequestInput();
    $targetId = isset($in['user_id']) ? (int)$in['user_id'] : $actor['id'];
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if (!$isAdmin && $targetId !== $actor['id']) {
        calApiError('auth.forbidden', 'You may only update your own account.', 403);
    }
    $allowed = $isAdmin
        ? ['email', 'password', 'role', 'timezone', 'skin_slug', 'is_active', 'must_change_password']
        : ['timezone', 'skin_slug'];
    $fields = array_intersect_key($in, array_flip($allowed));
    if (!$isAdmin) {
        $denied = array_intersect_key($in, array_flip(['email', 'password', 'role', 'is_active', 'must_change_password']));
        if ($denied) {
            calApiError('auth.forbidden', 'Only timezone and skin_slug can be changed on your own account.', 403);
        }
    }
    if (!$fields) {
        calApiError('validation.no_changes', 'No updatable fields supplied.', 400);
    }
    if ($targetId === $actor['id'] && $isAdmin
        && ((isset($fields['role']) && $fields['role'] !== 'admin')
            || (isset($fields['is_active']) && !filter_var($fields['is_active'], FILTER_VALIDATE_BOOLEAN)))) {
        calApiError('validation.self_lockout', 'You cannot demote or deactivate your own admin account.', 400);
    }
    try {
        $updated = calUpdateUser($targetId, $fields);
    } catch (InvalidArgumentException $e) {
        $exists = str_contains($e->getMessage(), 'already exists');
        calApiError($exists ? 'user.exists' : 'validation.invalid', $e->getMessage(), $exists ? 409 : 400);
    }
    if ($updated === null) {
        calApiError('user.not_found', 'User not found.', 404);
    }
    calRecordAudit($actor['id'], 'user.update', 'user', (string)$targetId, ['fields' => array_keys($fields)]);
    calApiSuccess(['user' => $updated]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
