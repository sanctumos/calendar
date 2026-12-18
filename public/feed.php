<?php
// Sanctum Calendar - token-gated private ICS subscription feed: GET /feed.php?token=<hex>
require_once __DIR__ . '/includes/security_headers.php';
require_once __DIR__ . '/includes/ics.php';

calSendSecurityHeaders(false);

try {
    $r = calIcsFeedResponse(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        $_GET,
        isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string)$_SERVER['HTTP_IF_NONE_MATCH'] : null
    );
} catch (Throwable $e) {
    $r = ['status' => 500, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => "Internal server error\n"];
}
http_response_code($r['status']);
foreach ($r['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
echo $r['body'];
