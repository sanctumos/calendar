<?php
// Sanctum Calendar - deliver pending outbox events to signed webhooks (CLI only, cron-safe).
// Usage: php tools/dispatch-outbox.php [--limit=50]
// Prints a compact JSON summary; exits 0 unless the runner itself crashes.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/outbox.php';

$opts = getopt('', ['limit:']);
try {
    $summary = calDispatchOutboxWebhooks(null, null, null, isset($opts['limit']) ? (int)$opts['limit'] : 50);
    $summary['ok'] = true;
    echo json_encode($summary), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n");
    exit(1);
}
