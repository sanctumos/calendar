<?php
// Ask Amy: Broca worker claims pending messages (Bearer AMY_BRIDGE_POLL_SECRET). Includes per-user amy_bridge keys.
require_once __DIR__ . '/../includes/amy_bridge.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET', 'POST');
    calAmyBridgeRequirePollSecret();
    $limit = (int)($_GET['limit'] ?? $_POST['limit'] ?? 20);
    calApiSuccess(['messages' => calAmyPollPendingMessages(null, $limit > 0 ? $limit : 20)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
