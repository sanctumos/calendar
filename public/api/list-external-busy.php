<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/external_feeds.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $start = calNormalizeIsoUtc((string)($_GET['start_utc'] ?? ''));
    $end = calNormalizeIsoUtc((string)($_GET['end_utc'] ?? ''));
    if ($start === null || $end === null || $end <= $start) {
        calApiError('validation.invalid', 'start_utc and end_utc are required and end must be after start.', 400);
    }
    $blocks = calListExternalBusyBlocks((int)$user['id'], $start, $end, filter_var($_GET['only_freebusy'] ?? false, FILTER_VALIDATE_BOOLEAN));
    calApiSuccess(['blocks' => $blocks], ['count' => count($blocks)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
