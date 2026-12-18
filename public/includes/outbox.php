<?php
// Sanctum Calendar - durable pollable outbox + HMAC-SHA256 signed webhooks (P3-3).
//
// 001_initial.sql is frozen, so the outbox adds (idempotently, see calEnsureOutboxSchema):
//   outbox_events.owner_user_id, outbox_events.delivered_at, and the outbox_deliveries table
//   (one row per event x webhook so multi-subscriber delivery and retries are tracked independently).
// Webhook subscriptions live in the existing `webhooks` table; the signing secret is encrypted at rest and
// shown in full exactly once (on create / rotate).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/external_feeds.php';

const CAL_OUTBOX_MAX_ATTEMPTS = 8;
const CAL_OUTBOX_BACKOFF_BASE_SECONDS = 30;
const CAL_OUTBOX_BACKOFF_MAX_SECONDS = 3600;
const CAL_OUTBOX_EVENT_TYPE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

function calEnsureOutboxSchema(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) {
        return;
    }
    $cols = array_column($db->query('PRAGMA table_info(outbox_events)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('owner_user_id', $cols, true)) {
        $db->exec('ALTER TABLE outbox_events ADD COLUMN owner_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE CASCADE');
    }
    if (!in_array('delivered_at', $cols, true)) {
        $db->exec('ALTER TABLE outbox_events ADD COLUMN delivered_at TEXT DEFAULT NULL');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_outbox_owner ON outbox_events(owner_user_id, id)');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS outbox_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id INTEGER NOT NULL REFERENCES outbox_events(id) ON DELETE CASCADE,
            webhook_id INTEGER NOT NULL REFERENCES webhooks(id) ON DELETE CASCADE,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','delivered','failed')),
            attempts INTEGER NOT NULL DEFAULT 0,
            next_attempt_at TEXT DEFAULT NULL,
            last_status_code INTEGER DEFAULT NULL,
            last_error TEXT DEFAULT NULL,
            delivered_at TEXT DEFAULT NULL,
            UNIQUE (event_id, webhook_id)
        )"
    );
    $done[$db] = true;
}

// ---------------------------------------------------------------------------------------------
// Emit + poll
// ---------------------------------------------------------------------------------------------

/** @return array<string,mixed> */
function calFormatOutboxEvent(array $r): array
{
    $payload = json_decode((string)$r['payload_json'], true);
    return [
        'id' => (int)$r['id'],
        'event_type' => (string)$r['event_type'],
        'owner_user_id' => $r['owner_user_id'] === null ? null : (int)$r['owner_user_id'],
        'payload' => is_array($payload) ? $payload : [],
        'status' => (string)$r['status'],
        'attempts' => (int)$r['attempts'],
        'created_at' => (string)$r['created_at'],
        'delivered_at' => $r['delivered_at'],
    ];
}

/**
 * Append an event to the owner's outbox. Safe to call inside the caller's transaction (no transaction of its own).
 *
 * @param array<string,mixed> $payload
 * @return array<string,mixed> the stored event
 */
function calEmitOutboxEvent(int $ownerUserId, string $eventType, array $payload, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    if (preg_match(CAL_OUTBOX_EVENT_TYPE_PATTERN, $eventType) !== 1 || strlen($eventType) > 100) {
        throw new InvalidArgumentException('event_type must look like "proposal.created".');
    }
    $json = json_encode($payload === [] ? new stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    $db->prepare(
        'INSERT INTO outbox_events (owner_user_id, event_type, payload_json, status, attempts, created_at)
         VALUES (:o, :t, :p, :s, 0, :c)'
    )->execute([':o' => $ownerUserId, ':t' => $eventType, ':p' => $json, ':s' => 'pending', ':c' => calUtcNow()]);
    $id = (int)$db->lastInsertId();
    $row = $db->query('SELECT * FROM outbox_events WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    return calFormatOutboxEvent($row);
}

/**
 * Cursor-based poll: events with id > $afterId, ascending. Feed `next_after_id` back in to never miss or repeat an event.
 *
 * @return array{events:list<array<string,mixed>>,next_after_id:int}
 */
function calPollOutboxEvents(int $ownerUserId, int $afterId = 0, int $limit = 50, ?string $eventType = null, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    $afterId = max(0, $afterId);
    $limit = max(1, min(500, $limit));
    $sql = 'SELECT * FROM outbox_events WHERE owner_user_id = :o AND id > :a';
    $params = [':o' => $ownerUserId, ':a' => $afterId];
    if ($eventType !== null && $eventType !== '') {
        $sql .= ' AND event_type = :t';
        $params[':t'] = $eventType;
    }
    $stmt = $db->prepare($sql . ' ORDER BY id ASC LIMIT ' . $limit);
    $stmt->execute($params);
    $events = array_map('calFormatOutboxEvent', $stmt->fetchAll(PDO::FETCH_ASSOC));
    return ['events' => $events, 'next_after_id' => $events === [] ? $afterId : $events[count($events) - 1]['id']];
}

// ---------------------------------------------------------------------------------------------
// Webhook subscriptions
// ---------------------------------------------------------------------------------------------

/** Never exposes the signing secret - only a short non-sensitive prefix. */
function calFormatWebhookSubscription(array $r, ?PDO $db = null): array
{
    $secret = calDecryptSecret((string)$r['secret_ciphertext'], $db);
    $types = json_decode((string)$r['event_types_json'], true);
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'name' => (string)$r['name'],
        'url' => calMaskFeedUrl((string)$r['url']),
        'event_types' => is_array($types) && $types !== [] ? array_values($types) : ['*'],
        'secret_prefix' => $secret === null ? null : substr($secret, 0, 10) . '…',
        'is_active' => (bool)$r['is_active'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

function calGetWebhookRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare('SELECT * FROM webhooks WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

/** @return list<array<string,mixed>> */
function calListWebhookSubscriptions(int $ownerUserId, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT * FROM webhooks WHERE owner_user_id = :o ORDER BY id ASC');
    $stmt->execute([':o' => $ownerUserId]);
    return array_map(static fn(array $r): array => calFormatWebhookSubscription($r, $db), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** @return list<string> */
function calValidateWebhookEventTypes(mixed $v): array
{
    if ($v === null || $v === '' || $v === '*') {
        return ['*'];
    }
    if (is_string($v)) {
        $v = array_filter(array_map('trim', explode(',', $v)), 'strlen');
    }
    if (!is_array($v) || $v === []) {
        throw new InvalidArgumentException('event_types must be "*" or a list of event types.');
    }
    $out = [];
    foreach ($v as $t) {
        if (!is_string($t) || ($t !== '*' && preg_match(CAL_OUTBOX_EVENT_TYPE_PATTERN, $t) !== 1)) {
            throw new InvalidArgumentException('event_types entries must look like "proposal.created" or "*".');
        }
        $out[$t] = true;
    }
    return isset($out['*']) ? ['*'] : array_keys($out);
}

function calValidateWebhookUrlOrThrow(mixed $url, ?callable $dnsResolver): string
{
    if (!is_string($url) || trim($url) === '') {
        throw new InvalidArgumentException('url is required.');
    }
    $v = calValidateExternalFeedUrl($url, $dnsResolver);
    if (!$v['ok']) {
        throw new InvalidArgumentException('Webhook URL rejected: ' . $v['error']);
    }
    return trim($url);
}

function calWebhookName(mixed $name, string $url): string
{
    $name = trim((string)($name ?? ''));
    if ($name === '') {
        $name = (string)(parse_url($url, PHP_URL_HOST) ?: 'webhook');
    }
    if (mb_strlen($name) > 120) {
        throw new InvalidArgumentException('name must be at most 120 characters.');
    }
    return $name;
}

function calNewWebhookSecret(): string
{
    return 'whsec_' . bin2hex(random_bytes(24));
}

function calWebhookManager(array $actorUser, int $ownerUserId): void
{
    if (($actorUser['account_type'] ?? '') !== 'human'
        || ((int)$actorUser['id'] !== $ownerUserId && ($actorUser['role'] ?? '') !== 'admin')) {
        throw new CalDomainException('auth.forbidden', 'Only the owner or an administrator may manage webhooks.', 403);
    }
}

/**
 * Create a subscription. The returned array carries `signing_secret` exactly once.
 *
 * @param array<string,mixed> $data name?, url, event_types? ('*' | list), is_active?, owner_user_id? (admins)
 * @return array<string,mixed>
 */
function calCreateWebhookSubscription(int $ownerUserId, array $data, array $actorUser, ?PDO $db = null, ?callable $dnsResolver = null): array
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    calWebhookManager($actorUser, $ownerUserId);
    $url = calValidateWebhookUrlOrThrow($data['url'] ?? null, $dnsResolver);
    $name = calWebhookName($data['name'] ?? null, $url);
    $types = calValidateWebhookEventTypes($data['event_types'] ?? null);
    $secret = calNewWebhookSecret();
    $now = calUtcNow();
    $db->prepare(
        'INSERT INTO webhooks (owner_user_id, name, url, secret_ciphertext, event_types_json, is_active, created_at, updated_at)
         VALUES (:o, :n, :u, :s, :e, :a, :t, :t)'
    )->execute([
        ':o' => $ownerUserId, ':n' => $name, ':u' => $url, ':s' => calEncryptSecret($secret, $db),
        ':e' => json_encode($types), ':a' => array_key_exists('is_active', $data) && !filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN) ? 0 : 1,
        ':t' => $now,
    ]);
    $id = (int)$db->lastInsertId();
    calRecordAudit((int)$actorUser['id'], 'webhook.create', 'webhook', (string)$id, ['name' => $name, 'url' => calMaskFeedUrl($url), 'event_types' => $types], null, $db);
    return calFormatWebhookSubscription(calGetWebhookRow($id, $db), $db) + ['signing_secret' => $secret];
}

/**
 * Update name / url / event_types / is_active; `rotate_secret: true` issues a new secret (returned once).
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function calUpdateWebhookSubscription(int $id, array $data, array $actorUser, ?PDO $db = null, ?callable $dnsResolver = null): array
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    $row = calGetWebhookRow($id, $db);
    if ($row === null) {
        throw new CalDomainException('webhook.not_found', 'Webhook not found.', 404);
    }
    calWebhookManager($actorUser, (int)$row['owner_user_id']);
    $url = array_key_exists('url', $data) ? calValidateWebhookUrlOrThrow($data['url'], $dnsResolver) : (string)$row['url'];
    $name = array_key_exists('name', $data) ? calWebhookName($data['name'], $url) : (string)$row['name'];
    $types = array_key_exists('event_types', $data) ? calValidateWebhookEventTypes($data['event_types']) : (json_decode((string)$row['event_types_json'], true) ?: ['*']);
    $active = array_key_exists('is_active', $data) ? (filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0) : (int)$row['is_active'];
    $secret = null;
    $cipher = (string)$row['secret_ciphertext'];
    if (!empty($data['rotate_secret'])) {
        $secret = calNewWebhookSecret();
        $cipher = calEncryptSecret($secret, $db);
    }
    $db->prepare(
        'UPDATE webhooks SET name = :n, url = :u, secret_ciphertext = :s, event_types_json = :e, is_active = :a, updated_at = :t WHERE id = :id'
    )->execute([':n' => $name, ':u' => $url, ':s' => $cipher, ':e' => json_encode($types), ':a' => $active, ':t' => calUtcNow(), ':id' => $id]);
    calRecordAudit((int)$actorUser['id'], 'webhook.update', 'webhook', (string)$id, [
        'fields' => array_values(array_intersect(['name', 'url', 'event_types', 'is_active', 'rotate_secret'], array_keys($data))),
    ], null, $db);
    $out = calFormatWebhookSubscription(calGetWebhookRow($id, $db), $db);
    return $secret === null ? $out : $out + ['signing_secret' => $secret];
}

function calDeleteWebhookSubscription(int $id, array $actorUser, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    $row = calGetWebhookRow($id, $db);
    if ($row === null) {
        throw new CalDomainException('webhook.not_found', 'Webhook not found.', 404);
    }
    calWebhookManager($actorUser, (int)$row['owner_user_id']);
    $db->prepare('DELETE FROM webhooks WHERE id = :id')->execute([':id' => $id]);
    calRecordAudit((int)$actorUser['id'], 'webhook.delete', 'webhook', (string)$id, ['name' => $row['name']], null, $db);
    return true;
}

// ---------------------------------------------------------------------------------------------
// Delivery
// ---------------------------------------------------------------------------------------------

/** `sha256=<hex>` over "<timestamp>.<body>". Receivers should also reject stale timestamps. */
function calOutboxSignature(string $secret, int $timestamp, string $body): string
{
    return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
}

/** Exponential backoff in seconds for the Nth failed attempt (1-based), capped. */
function calOutboxBackoffSeconds(int $attempt): int
{
    return (int)min(CAL_OUTBOX_BACKOFF_MAX_SECONDS, CAL_OUTBOX_BACKOFF_BASE_SECONDS * (2 ** max(0, $attempt - 1)));
}

/**
 * Real transport: single POST, never follows redirects, connection pinned to the already-validated IP.
 *
 * @param array<string,string> $headers
 * @return array{status:int,error:?string}
 */
function calOutboxCurlSend(string $url, array $headers, string $body, ?string $pinnedIp): array
{
    $p = parse_url($url);
    $hdrs = [];
    foreach ($headers as $k => $v) {
        $hdrs[] = $k . ': ' . $v;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_USERAGENT => 'SanctumCalendar-Webhook/1.0',
    ]);
    if ($pinnedIp !== null) {
        $port = (int)($p['port'] ?? (strtolower((string)$p['scheme']) === 'https' ? 443 : 80));
        curl_setopt($ch, CURLOPT_RESOLVE, [$p['host'] . ':' . $port . ':' . (str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp)]);
    }
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'error' => $ok === false ? ($err !== '' ? $err : 'transport error') : null];
}

/**
 * Deliver pending outbox events to each matching active webhook. Cron-safe and idempotent: per-(event, webhook)
 * delivery rows make retries independent; success is any 2xx. Failures back off exponentially up to
 * CAL_OUTBOX_MAX_ATTEMPTS, after which the delivery is `failed` for good (the event stays pollable).
 *
 * @param (callable(string,array<string,string>,string,?string):array)|null $httpSender (url, headers, body, pinnedIp) => ['status'=>int,'error'=>?string]
 * @param (callable(string):array)|null $dnsResolver
 * @return array{processed:int,delivered:int,retry_scheduled:int,failed:int,skipped:int}
 */
function calDispatchOutboxWebhooks(?PDO $db = null, ?callable $httpSender = null, ?callable $dnsResolver = null, int $limit = 50, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureOutboxSchema($db);
    $httpSender = $httpSender ?? 'calOutboxCurlSend';
    $now = $nowUtc ?? calUtcNow();
    $nowTs = (int)strtotime($now);
    $summary = ['processed' => 0, 'delivered' => 0, 'retry_scheduled' => 0, 'failed' => 0, 'skipped' => 0];

    $events = $db->prepare(
        "SELECT * FROM outbox_events WHERE status = 'pending' AND owner_user_id IS NOT NULL
           AND (next_attempt_at IS NULL OR next_attempt_at <= :now) ORDER BY id ASC LIMIT " . max(1, min(500, $limit))
    );
    $events->execute([':now' => $now]);
    $hooksStmt = $db->prepare('SELECT * FROM webhooks WHERE owner_user_id = :o AND is_active = 1 ORDER BY id ASC');
    $getDelivery = $db->prepare('SELECT * FROM outbox_deliveries WHERE event_id = :e AND webhook_id = :w');
    $upsert = $db->prepare(
        'INSERT INTO outbox_deliveries (event_id, webhook_id, status, attempts, next_attempt_at, last_status_code, last_error, delivered_at)
         VALUES (:e, :w, :s, :a, :n, :c, :err, :d)
         ON CONFLICT(event_id, webhook_id) DO UPDATE SET status = excluded.status, attempts = excluded.attempts,
            next_attempt_at = excluded.next_attempt_at, last_status_code = excluded.last_status_code,
            last_error = excluded.last_error, delivered_at = excluded.delivered_at'
    );

    foreach ($events->fetchAll(PDO::FETCH_ASSOC) as $ev) {
        $summary['processed']++;
        $hooksStmt->execute([':o' => (int)$ev['owner_user_id']]);
        $hooks = array_values(array_filter($hooksStmt->fetchAll(PDO::FETCH_ASSOC), static function (array $h) use ($ev): bool {
            $types = json_decode((string)$h['event_types_json'], true);
            return !is_array($types) || $types === [] || in_array('*', $types, true) || in_array($ev['event_type'], $types, true);
        }));
        if ($hooks === []) {
            // Nobody subscribed: nothing to push; the event remains available through polling.
            $db->prepare("UPDATE outbox_events SET status = 'delivered' WHERE id = :id")->execute([':id' => $ev['id']]);
            $summary['skipped']++;
            continue;
        }

        $body = json_encode([
            'id' => (int)$ev['id'], 'event_type' => $ev['event_type'], 'created_at' => $ev['created_at'],
            'payload' => json_decode((string)$ev['payload_json'], true) ?: new stdClass(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $pendingNext = null;
        $anyFailed = false;
        $maxAttempts = (int)$ev['attempts'];
        foreach ($hooks as $h) {
            $getDelivery->execute([':e' => $ev['id'], ':w' => $h['id']]);
            $del = $getDelivery->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($del !== null && $del['status'] === 'delivered') {
                continue;
            }
            if ($del !== null && $del['status'] === 'failed') {
                $anyFailed = true;
                continue;
            }
            if ($del !== null && $del['next_attempt_at'] !== null && $del['next_attempt_at'] > $now) {
                $pendingNext = $pendingNext === null ? $del['next_attempt_at'] : min($pendingNext, $del['next_attempt_at']);
                continue;
            }
            $attempts = (int)($del['attempts'] ?? 0) + 1;
            $code = null;
            $error = null;
            $secret = calDecryptSecret((string)$h['secret_ciphertext'], $db);
            $v = calValidateExternalFeedUrl((string)$h['url'], $dnsResolver);
            if ($secret === null) {
                $error = 'Signing secret could not be decrypted.';
            } elseif (!$v['ok']) {
                $error = 'Blocked: ' . $v['error'];
            } else {
                $headers = [
                    'Content-Type' => 'application/json',
                    'X-Sanctum-Event' => (string)$ev['event_type'],
                    'X-Sanctum-Delivery' => (string)$ev['id'],
                    'X-Sanctum-Timestamp' => (string)$nowTs,
                    'X-Sanctum-Signature' => calOutboxSignature($secret, $nowTs, (string)$body),
                ];
                try {
                    $r = $httpSender((string)$h['url'], $headers, (string)$body, $v['literal'] ? null : $v['ips'][0]);
                    $code = (int)($r['status'] ?? 0);
                    if ($code < 200 || $code >= 300) {
                        $error = (string)($r['error'] ?? '') !== '' ? (string)$r['error'] : "HTTP $code";
                    }
                } catch (Throwable $t) {
                    $error = substr($t->getMessage(), 0, 300);
                }
            }
            $maxAttempts = max($maxAttempts, $attempts);
            if ($error === null) {
                $upsert->execute([':e' => $ev['id'], ':w' => $h['id'], ':s' => 'delivered', ':a' => $attempts, ':n' => null, ':c' => $code, ':err' => null, ':d' => $now]);
                $summary['delivered']++;
            } elseif ($attempts >= CAL_OUTBOX_MAX_ATTEMPTS) {
                $upsert->execute([':e' => $ev['id'], ':w' => $h['id'], ':s' => 'failed', ':a' => $attempts, ':n' => null, ':c' => $code, ':err' => $error, ':d' => null]);
                $anyFailed = true;
                $summary['failed']++;
            } else {
                $next = gmdate('Y-m-d\TH:i:s\Z', $nowTs + calOutboxBackoffSeconds($attempts));
                $upsert->execute([':e' => $ev['id'], ':w' => $h['id'], ':s' => 'pending', ':a' => $attempts, ':n' => $next, ':c' => $code, ':err' => $error, ':d' => null]);
                $pendingNext = $pendingNext === null ? $next : min($pendingNext, $next);
                $summary['retry_scheduled']++;
            }
        }

        if ($pendingNext !== null) {
            $db->prepare('UPDATE outbox_events SET attempts = :a, next_attempt_at = :n WHERE id = :id')
                ->execute([':a' => $maxAttempts, ':n' => $pendingNext, ':id' => $ev['id']]);
        } else {
            $db->prepare('UPDATE outbox_events SET status = :s, attempts = :a, next_attempt_at = NULL, delivered_at = :d WHERE id = :id')
                ->execute([':s' => $anyFailed ? 'failed' : 'delivered', ':a' => $maxAttempts, ':d' => $anyFailed ? null : $now, ':id' => $ev['id']]);
        }
    }
    return $summary;
}

/**
 * Owner whose outbox $user may poll / manage hooks for: humans their own (admins any); agents an explicit owner
 * they hold at least read_details on.
 */
function calOutboxOwnerForViewer(array $user, mixed $requestedOwner, ?PDO $db = null): int
{
    require_once __DIR__ . '/agent_policies.php';
    $uid = (int)$user['id'];
    $owner = ($requestedOwner === null || $requestedOwner === '') ? 0 : (int)$requestedOwner;
    if (($user['account_type'] ?? '') === 'agent') {
        if ($owner <= 0) {
            throw new InvalidArgumentException('owner_user_id is required for agent accounts.');
        }
        if ($owner !== $uid) {
            calAssertAgentCan($user, $owner, 'read_events', [], $db);
        }
        return $owner;
    }
    if ($owner > 0 && $owner !== $uid && ($user['role'] ?? '') !== 'admin') {
        throw new CalDomainException('auth.forbidden', 'You may only access your own outbox.', 403);
    }
    return $owner > 0 ? $owner : $uid;
}
