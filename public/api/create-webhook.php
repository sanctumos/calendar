<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/proposals.php';
require_once __DIR__ . '/../includes/outbox.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    calRequireHumanUser($user);
    $in = calRequestInput();
    $owner = calOutboxOwnerForViewer($user, $in['owner_user_id'] ?? null);
    // `signing_secret` is returned exactly once, here.
    calApiSuccess(['webhook' => calCreateWebhookSubscription($owner, $in, $user)], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
