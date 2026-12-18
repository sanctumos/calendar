<?php
// Sanctum Calendar - expire stale tentative holds (CLI only, cron-safe, idempotent).
// Usage: php tools/expire-holds.php   (run every minute)
// Prints a compact JSON summary; exits 0 unless the runner itself crashes.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/proposals.php';

try {
    $res = calExpireStaleProposals();
    echo json_encode(['ok' => true, 'expired' => $res['expired'], 'proposal_ids' => $res['proposal_ids']]), "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()]) . "\n");
    exit(1);
}
