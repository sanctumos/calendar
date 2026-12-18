<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $owner = calOutboxOwnerForViewer($user, $_GET['owner_user_id'] ?? null);
    $res = calPollOutboxEvents(
        $owner,
        (int)($_GET['after_id'] ?? 0),
        (int)($_GET['limit'] ?? 50),
        isset($_GET['event_type']) && $_GET['event_type'] !== '' ? (string)$_GET['event_type'] : null
    );
    calApiSuccess($res, ['count' => count($res['events'])]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
