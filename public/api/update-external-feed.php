<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/external_feeds.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST', 'PATCH');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
    $existing = $id > 0 ? calGetExternalFeed($id) : null;
    if ($existing === null || !calCanAccessExternalFeed($user, $existing)) {
        calApiError('feed.not_found', 'External feed not found.', 404);
    }
    calApiSuccess(['feed' => calUpdateExternalFeed($id, $in)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
