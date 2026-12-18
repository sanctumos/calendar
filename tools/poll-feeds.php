<?php
// Sanctum Calendar - external feed poller (CLI only, cron-safe).
// Usage: php tools/poll-feeds.php [--force] [--feed-id=N]
// Prints a compact JSON summary; exits 0 unless the poller itself crashes.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/external_feeds.php';

$opts = getopt('', ['force', 'feed-id:']);
try {
    $feedId = isset($opts['feed-id']) ? (int)$opts['feed-id'] : null;
    $summary = calPollDueExternalFeeds(null, isset($opts['force']), null, null, $feedId);
    unset($summary['results']);
    $summary['ok'] = true;
    echo json_encode($summary), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n");
    exit(1);
}
