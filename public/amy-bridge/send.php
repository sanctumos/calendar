<?php
// Ask Amy: browser enqueues a message (session + CSRF) with its Layer B page context.
require_once __DIR__ . '/../includes/amy_bridge.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calAmyRequireBrowserUser(true);
    if (!calAmyBridgeEnabled()) {
        calApiError('amy_bridge.unconfigured', 'Ask Amy is not configured yet. An administrator needs to set the bridge secret.', 503);
    }
    calAssertRateLimit('amy_send:' . $user['id'], 30, 60);
    $in = calRequestInput();
    $ctx = $in['context'] ?? [];
    if (is_string($ctx)) {
        $ctx = json_decode($ctx, true);
    }
    $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : null;
    $result = calAmyEnqueueUserMessage($user, (string)($in['body'] ?? $in['message'] ?? ''), is_array($ctx) ? $ctx : [], $thread);
    calApiSuccess($result, [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
