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
    calRequireHumanUser($user);
    $hooks = calListWebhookSubscriptions(calOutboxOwnerForViewer($user, $_GET['owner_user_id'] ?? null));
    calApiSuccess(['webhooks' => $hooks], ['count' => count($hooks)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
