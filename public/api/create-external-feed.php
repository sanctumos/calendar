<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/external_feeds.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('POST');
    $user = calRequireApiUser();
    $in = calRequestInput();
    $owner = (int)$user['id'];
    if (isset($in['owner_user_id']) && (int)$in['owner_user_id'] !== $owner) {
        calRequireAdminUser($user);
        $owner = (int)$in['owner_user_id'];
    }
    $feed = calCreateExternalFeed($owner, $in);
    calJsonResponse(['success' => true, 'data' => ['feed' => $feed], 'feed' => $feed], 201);
} catch (Throwable $e) {
    calApiHandleException($e);
}
