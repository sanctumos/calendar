<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'DELETE');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = array_merge($_GET, calRequestInput());
    calApiSuccess(['deleted' => calDeleteWebhookSubscription((int)($in['id'] ?? 0), $user)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
