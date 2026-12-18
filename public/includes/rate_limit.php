<?php
// Sanctum Calendar - SQLite-backed fixed-window rate limiter (table `rate_limits`).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/calendars.php';

/** CalDomainException that also carries structured `details` and extra response headers (e.g. Retry-After). */
class CalDetailedException extends CalDomainException
{
    /**
     * @param array<string,mixed> $details
     * @param array<string,string> $headers
     */
    public function __construct(string $errorCode, string $message, int $status = 409, array $details = [], public array $headers = [])
    {
        parent::__construct($errorCode, $message, $status, $details);
    }
}

/**
 * Consume one hit from `$bucketKey` (fixed window). Atomic: runs in BEGIN IMMEDIATE unless the caller already
 * holds a transaction. Denied hits are not counted. Expired buckets are purged on every call.
 *
 * @return array{allowed:bool,remaining:int,retry_after:int,reset_at:int}
 */
function calCheckRateLimit(string $bucketKey, int $limit, int $windowSeconds, ?PDO $db = null, ?int $nowTs = null): array
{
    if ($bucketKey === '' || $limit < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException('Invalid rate limit parameters.');
    }
    $db = $db ?? calGetDb();
    $now = $nowTs ?? time();
    $own = !$db->inTransaction();
    if ($own) {
        $db->exec('BEGIN IMMEDIATE');
    }
    try {
        // Buckets may use different window sizes, so only purge rows older than the longest sane window (1 day).
        $db->prepare('DELETE FROM rate_limits WHERE window_start <= :cut AND bucket_key != :k')
            ->execute([':cut' => $now - max($windowSeconds, 86400), ':k' => $bucketKey]);

        $stmt = $db->prepare('SELECT window_start, count FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => $bucketKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || (int)$row['window_start'] + $windowSeconds <= $now) {
            $start = $now;
            $count = 0;
        } else {
            $start = (int)$row['window_start'];
            $count = (int)$row['count'];
        }
        $resetAt = $start + $windowSeconds;
        $allowed = $count < $limit;
        if ($allowed) {
            $count++;
        }
        $db->prepare(
            'INSERT INTO rate_limits (bucket_key, window_start, count) VALUES (:k, :s, :c)
             ON CONFLICT(bucket_key) DO UPDATE SET window_start = excluded.window_start, count = excluded.count'
        )->execute([':k' => $bucketKey, ':s' => $start, ':c' => $count]);
        if ($own) {
            $db->exec('COMMIT');
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->exec('ROLLBACK');
        }
        throw $e;
    }
    return [
        'allowed' => $allowed,
        'remaining' => max(0, $limit - $count),
        'retry_after' => $allowed ? 0 : max(1, $resetAt - $now),
        'reset_at' => $resetAt,
    ];
}

/**
 * Like calCheckRateLimit() but throws HTTP 429 `rate_limit.exceeded` (details.retry_after + Retry-After header).
 *
 * @return array{allowed:bool,remaining:int,retry_after:int,reset_at:int}
 */
function calAssertRateLimit(string $bucketKey, int $limit, int $windowSeconds, ?PDO $db = null, ?int $nowTs = null): array
{
    $r = calCheckRateLimit($bucketKey, $limit, $windowSeconds, $db, $nowTs);
    if (!$r['allowed']) {
        throw new CalDetailedException(
            'rate_limit.exceeded',
            'Too many requests. Please try again later.',
            429,
            ['retry_after' => $r['retry_after'], 'reset_at' => $r['reset_at']],
            ['Retry-After' => (string)$r['retry_after']]
        );
    }
    return $r;
}
