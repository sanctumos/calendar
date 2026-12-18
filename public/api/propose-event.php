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
    $proposal = calCreateProposal(calRequestInput(), $user);
    calApiSuccess(['proposal' => $proposal], [], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
