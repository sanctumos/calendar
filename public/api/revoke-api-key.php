<?php
require_once __DIR__ . '/../includes/api_auth.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $actor = calRequireApiUser();
    $in = calRequestInput();
    $keyId = (int)($in['key_id'] ?? $in['id'] ?? 0);
    $row = null;
    if ($keyId > 0) {
        $stmt = calGetDb()->prepare("SELECT user_id FROM api_keys WHERE id = :id AND key_kind = 'standard'");
        $stmt->execute([':id' => $keyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if ($row === false || $row === null) {
        calApiError('api_key.not_found', 'API key not found.', 404);
    }
    $isAdmin = $actor['role'] === 'admin' && $actor['account_type'] === 'human';
    if ((int)$row['user_id'] !== $actor['id'] && !$isAdmin) {
        calApiError('auth.forbidden', 'You may only revoke your own API keys.', 403);
    }
    if (!calRevokeApiKey($keyId, $actor['id'])) {
        calApiError('api_key.already_revoked', 'API key is already revoked.', 409);
    }
    calRecordAudit($actor['id'], 'api_key.revoke', 'api_key', (string)$keyId, ['user_id' => (int)$row['user_id']]);
    calApiSuccess(['revoked' => true, 'key_id' => $keyId]);
} catch (CalApiResponse $r) {
    throw $r;
} catch (Throwable $e) {
    calApiError('server.error', 'Internal server error.', 500);
}
