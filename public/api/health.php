<?php
require_once __DIR__ . '/../includes/security_headers.php';
require_once __DIR__ . '/../includes/database.php';

calSendSecurityHeaders(true);
header('Content-Type: application/json; charset=utf-8');

try {
    $db = calGetDb();
    $db->query('SELECT 1 FROM users LIMIT 1');
    $db->query('SELECT 1 FROM events LIMIT 1');
    $time = calUtcNow();
    echo json_encode([
        'success' => true,
        'data' => ['status' => 'ok', 'db' => 'ok', 'version' => CALENDAR_VERSION, 'time_utc' => $time],
        'status' => 'ok',
        'db' => 'ok',
        'version' => CALENDAR_VERSION,
    ]);
} catch (Throwable $e) {
    http_response_code(503);
    echo json_encode(['success' => false, 'error' => 'database unavailable', 'status' => 'error', 'db' => 'error', 'version' => CALENDAR_VERSION]);
}
