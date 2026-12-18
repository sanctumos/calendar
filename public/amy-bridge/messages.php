<?php
// Ask Amy: browser polls its own thread (session only). Never returns page context or API keys.
require_once __DIR__ . '/../includes/amy_bridge.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calAmyRequireBrowserUser(false);
    $thread = isset($_GET['thread_id']) && is_string($_GET['thread_id']) && $_GET['thread_id'] !== '' ? $_GET['thread_id'] : null;
    $result = calAmyListThreadMessages((int)$user['id'], $thread, (int)($_GET['after_id'] ?? 0), (int)($_GET['limit'] ?? 100));
    $result['enabled'] = calAmyBridgeEnabled();
    calApiSuccess($result);
} catch (Throwable $e) {
    calApiHandleException($e);
}
