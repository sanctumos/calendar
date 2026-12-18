<?php
// Ask Amy: reset the signed-in user's thread (session + CSRF).
require_once __DIR__ . '/../includes/amy_bridge.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calAmyRequireBrowserUser(true);
    $in = calRequestInput();
    $thread = (string)($in['thread_id'] ?? '');
    if ($thread === '' || !calAmyClearThread((int)$user['id'], $thread)) {
        calApiError('amy_bridge.thread_not_found', 'Thread not found.', 404);
    }
    calApiSuccess(['cleared' => true]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
