<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'PUT', 'PATCH');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calRequestInput();
    calApiSuccess(['webhook' => calUpdateWebhookSubscription((int)($in['id'] ?? 0), $in, $user)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
