<?php
require_once __DIR__ . '/../includes/api_auth.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/events.php';
calSendSecurityHeaders(true);

try {
    calRequireMethod('GET');
    $user = calRequireApiUser();
    $owner = (int)$user['id'];
    if (isset($_GET['owner_user_id']) && $_GET['owner_user_id'] !== '' && (int)$_GET['owner_user_id'] !== $owner) {
        calRequireAdminUser($user);
        $owner = (int)$_GET['owner_user_id'];
    }
    $events = calSearchEvents($owner, (string)($_GET['q'] ?? ''), (int)($_GET['limit'] ?? 50));
    calApiSuccess(['events' => $events], ['count' => count($events)]);
} catch (Throwable $e) {
    calApiHandleException($e);
}
