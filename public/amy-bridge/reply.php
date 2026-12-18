<?php
// Ask Amy: Broca worker posts Amy's reply (Bearer AMY_BRIDGE_POLL_SECRET), or reports a failure for a message.
require_once __DIR__ . '/../includes/amy_bridge.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    calAmyBridgeRequirePollSecret();
    $in = calRequestInput();
    if (isset($in['error']) && is_string($in['error']) && $in['error'] !== '' && isset($in['message_id'])) {
        calAmyMarkMessageError((int)$in['message_id'], $in['error']);
        calApiSuccess(['recorded' => true]);
    }
    $meta = isset($in['meta']) && is_array($in['meta']) ? $in['meta'] : [];
    $replyTo = isset($in['in_reply_to_id']) && is_numeric($in['in_reply_to_id']) ? (int)$in['in_reply_to_id'] : null;
    $msg = calAmyPostAgentReply((string)($in['thread_id'] ?? ''), (string)($in['body'] ?? ''), $replyTo, $meta);
    calApiSuccess(['message' => $msg], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
