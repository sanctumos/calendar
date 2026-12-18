<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/external_feeds.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $owner = (int)$user['id'];
    if (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '' && (int)$_GET['owner_user_id'] !== $owner) {
        calRequireAdminUser($user);
        $owner = (int)$_GET['owner_user_id'];
    }
    $feeds = calListExternalFeeds($owner);
    calApiSuccess(['feeds' => $feeds], ['count' => count($feeds)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
