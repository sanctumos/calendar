<?php
// Sanctum Calendar - Ask Amy pull bridge (SQLite). Modeled on the Ask Q pull bridge:
// the browser enqueues messages; Sanctum's Broca plugin polls poll.php (Bearer poll secret), runs Amy,
// and posts the reply to reply.php. This code never makes an outbound network call.
//
// The per-user hidden `amy_bridge` API key is only ever returned by calAmyPollPendingMessages()
// (worker-authenticated poll.php) - never by the browser-facing list/enqueue functions.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/rate_limit.php';

const CAL_AMY_MAX_BODY = 4000;
const CAL_AMY_PAGES = ['calendar', 'proposals', 'booking-types', 'agents', 'settings', 'feeds'];
const CAL_AMY_VIEWS = ['day', 'week', 'month', 'agenda'];

/**
 * Idempotent additive schema (001_initial.sql is frozen).
 */
function calAmyEnsureSchema(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) {
        return;
    }
    $db->exec(
        "CREATE TABLE IF NOT EXISTS amy_bridge_threads (
            id TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_amy_threads_user ON amy_bridge_threads(user_id);
        CREATE TABLE IF NOT EXISTS amy_bridge_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id TEXT NOT NULL REFERENCES amy_bridge_threads(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            direction TEXT NOT NULL CHECK (direction IN ('in','out')),
            body TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','claimed','replied','error','delivered')),
            page_context_json TEXT DEFAULT NULL,
            meta_json TEXT DEFAULT NULL,
            in_reply_to_id INTEGER DEFAULT NULL,
            error TEXT DEFAULT NULL,
            created_at TEXT NOT NULL,
            claimed_at TEXT DEFAULT NULL,
            replied_at TEXT DEFAULT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_amy_msgs_thread ON amy_bridge_messages(thread_id, id);
        CREATE INDEX IF NOT EXISTS idx_amy_msgs_pending ON amy_bridge_messages(direction, status, id);"
    );
    $done[$db] = true;
}

// ------------------------------------------------------------ poll secret

function calAmyBridgePollSecret(?PDO $db = null): ?string
{
    $env = getenv('CALENDAR_AMY_BRIDGE_POLL_SECRET');
    if ($env !== false && trim($env) !== '') {
        return trim($env);
    }
    $stored = calGetSetting('amy_bridge_poll_secret', null, $db);
    return $stored !== null && trim($stored) !== '' ? trim($stored) : null;
}

function calAmyBridgeEnabled(?PDO $db = null): bool
{
    return calAmyBridgePollSecret($db) !== null;
}

/** 503 when no secret is configured; 401 when the Bearer / X-Amy-Bridge-Secret credential is missing or wrong. */
function calAmyBridgeRequirePollSecret(?PDO $db = null): void
{
    $secret = calAmyBridgePollSecret($db);
    if ($secret === null) {
        calApiError('amy_bridge.unconfigured', 'Ask Amy bridge is not configured.', 503);
        return;
    }
    $given = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $m)) {
        $given = $m[1];
    } elseif (isset($_SERVER['HTTP_X_AMY_BRIDGE_SECRET'])) {
        $given = trim((string)$_SERVER['HTTP_X_AMY_BRIDGE_SECRET']);
    }
    if ($given === '' || !hash_equals($secret, $given)) {
        calApiError('amy_bridge.unauthorized', 'Invalid bridge secret.', 401);
    }
}

/** Human browser session only (API keys are rejected); writes require the CSRF token. */
function calAmyRequireBrowserUser(bool $write): array
{
    $user = calCurrentSessionUser();
    if ($user === null) {
        calApiError('auth.required', 'Authentication required.', 401);
    }
    calRequireHumanUser($user);
    if ($write) {
        calRequireCsrf();
    }
    return $user;
}

// ------------------------------------------------------------ page context (Layer B)

/**
 * Whitelist + normalise the browser-supplied `data-amy-context` JSON (same keys as VISUAL-SPEC §2.3).
 *
 * @param array<string,mixed> $ctx
 * @return array<string,mixed>
 */
function calAmyNormalizePageContext(array $ctx): array
{
    $id = static fn($v) => is_int($v) || (is_string($v) && ctype_digit($v) && strlen($v) < 12) ? (int)$v : null;
    $str = static fn($v) => is_string($v) && $v !== '' ? mb_substr($v, 0, 64) : null;
    $tz = $str($ctx['tz'] ?? null);
    return [
        'page' => in_array($ctx['page'] ?? null, CAL_AMY_PAGES, true) ? $ctx['page'] : null,
        'view' => in_array($ctx['view'] ?? null, CAL_AMY_VIEWS, true) ? $ctx['view'] : null,
        'range_start' => $str($ctx['range_start'] ?? null),
        'range_end' => $str($ctx['range_end'] ?? null),
        'tz' => $tz !== null && calIsValidTimezone($tz) ? $tz : null,
        'selected_event_id' => $id($ctx['selected_event_id'] ?? null),
        'focused_proposal_id' => $id($ctx['focused_proposal_id'] ?? null),
    ];
}

// ------------------------------------------------------------ rows

/** Browser-safe projection: no page context, no keys. */
function calAmyFormatMessage(array $r): array
{
    $meta = $r['meta_json'] !== null ? json_decode((string)$r['meta_json'], true) : null;
    return [
        'id' => (int)$r['id'],
        'thread_id' => (string)$r['thread_id'],
        'direction' => (string)$r['direction'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'meta' => is_array($meta) ? $meta : null,
        'in_reply_to_id' => $r['in_reply_to_id'] !== null ? (int)$r['in_reply_to_id'] : null,
        'created_at' => (string)$r['created_at'],
    ];
}

function calAmyFindUserThread(int $userId, PDO $db): ?string
{
    $stmt = $db->prepare('SELECT id FROM amy_bridge_threads WHERE user_id = :u ORDER BY updated_at DESC, rowid DESC LIMIT 1');
    $stmt->execute([':u' => $userId]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (string)$id;
}

function calAmyThreadOwnedBy(string $threadId, int $userId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM amy_bridge_threads WHERE id = :t AND user_id = :u');
    $stmt->execute([':t' => $threadId, ':u' => $userId]);
    return $stmt->fetchColumn() !== false;
}

// ------------------------------------------------------------ browser side

/**
 * Create/reuse the user's thread and queue an inbound message for Amy.
 *
 * @param array<string,mixed> $user
 * @param array<string,mixed> $pageContext
 * @return array{thread_id:string,message:array<string,mixed>}
 */
function calAmyEnqueueUserMessage(array $user, string $body, array $pageContext = [], ?string $threadId = null, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    $body = trim($body);
    if ($body === '') {
        throw new InvalidArgumentException('Message body is required.');
    }
    if (mb_strlen($body) > CAL_AMY_MAX_BODY) {
        throw new InvalidArgumentException('Message is too long (max ' . CAL_AMY_MAX_BODY . ' characters).');
    }
    $userId = (int)$user['id'];
    $now = calUtcNow();
    if ($threadId !== null && $threadId !== '' && !calAmyThreadOwnedBy($threadId, $userId, $db)) {
        throw new CalDomainException('amy_bridge.thread_not_found', 'Thread not found.', 404);
    }
    if ($threadId === null || $threadId === '') {
        $threadId = calAmyFindUserThread($userId, $db);
    }
    if ($threadId === null) {
        $threadId = bin2hex(random_bytes(16));
        $db->prepare('INSERT INTO amy_bridge_threads (id, user_id, created_at, updated_at) VALUES (:i, :u, :t, :t)')
            ->execute([':i' => $threadId, ':u' => $userId, ':t' => $now]);
    }
    $ctx = calAmyNormalizePageContext($pageContext);
    $ctx['tz'] ??= isset($user['timezone']) && is_string($user['timezone']) ? $user['timezone'] : null;
    $db->prepare(
        "INSERT INTO amy_bridge_messages (thread_id, user_id, direction, body, status, page_context_json, created_at)
         VALUES (:t, :u, 'in', :b, 'pending', :c, :n)"
    )->execute([':t' => $threadId, ':u' => $userId, ':b' => $body, ':c' => json_encode($ctx), ':n' => $now]);
    $id = (int)$db->lastInsertId();
    $db->prepare('UPDATE amy_bridge_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
    $row = $db->query('SELECT * FROM amy_bridge_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    return ['thread_id' => $threadId, 'message' => calAmyFormatMessage($row)];
}

/**
 * Messages of one of the user's own threads (default: their current thread), oldest first.
 * A thread owned by someone else yields [] - existence is never revealed.
 *
 * @return array{thread_id:?string,messages:list<array<string,mixed>>}
 */
function calAmyListThreadMessages(int $userId, ?string $threadId = null, int $afterId = 0, int $limit = 100, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    if ($threadId === null || $threadId === '') {
        $threadId = calAmyFindUserThread($userId, $db);
    } elseif (!calAmyThreadOwnedBy($threadId, $userId, $db)) {
        $threadId = null;
    }
    if ($threadId === null) {
        return ['thread_id' => null, 'messages' => []];
    }
    $stmt = $db->prepare(
        'SELECT * FROM amy_bridge_messages WHERE thread_id = :t AND user_id = :u AND id > :a ORDER BY id ASC LIMIT :l'
    );
    $stmt->bindValue(':t', $threadId);
    $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':a', max(0, $afterId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(500, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return ['thread_id' => $threadId, 'messages' => array_map('calAmyFormatMessage', $stmt->fetchAll(PDO::FETCH_ASSOC))];
}

/** Delete the user's thread and its messages. False if the thread does not exist or is not theirs. */
function calAmyClearThread(int $userId, string $threadId, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    if (!calAmyThreadOwnedBy($threadId, $userId, $db)) {
        return false;
    }
    $db->beginTransaction();
    $db->prepare('DELETE FROM amy_bridge_messages WHERE thread_id = :t AND user_id = :u')->execute([':t' => $threadId, ':u' => $userId]);
    $db->prepare('DELETE FROM amy_bridge_threads WHERE id = :t AND user_id = :u')->execute([':t' => $threadId, ':u' => $userId]);
    $db->commit();
    return true;
}

// ------------------------------------------------------------ worker side

/**
 * Atomically claim up to $limit pending inbound messages (oldest first). Each item carries the user's decrypted
 * hidden amy_bridge key so Broca/Amy can call Calendar tools on that user's behalf. Worker-authenticated callers only.
 *
 * @return list<array<string,mixed>>
 */
function calAmyPollPendingMessages(?PDO $db = null, int $limit = 20): array
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    $limit = max(1, min(100, $limit));
    $now = calUtcNow();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $rows = $db->query("SELECT * FROM amy_bridge_messages WHERE direction = 'in' AND status = 'pending' ORDER BY id ASC LIMIT " . $limit)
            ->fetchAll(PDO::FETCH_ASSOC);
        $claim = $db->prepare("UPDATE amy_bridge_messages SET status = 'claimed', claimed_at = :n WHERE id = :i AND status = 'pending'");
        $claimed = [];
        foreach ($rows as $r) {
            $claim->execute([':n' => $now, ':i' => $r['id']]);
            if ($claim->rowCount() === 1) {
                $claimed[] = $r;
            }
        }
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    $out = [];
    $users = [];
    foreach ($claimed as $r) {
        $uid = (int)$r['user_id'];
        $users[$uid] ??= calGetUserById($uid, $db);
        $u = $users[$uid];
        if ($u === null) {
            calAmyMarkMessageError((int)$r['id'], 'User no longer exists.', $db);
            continue;
        }
        $ctx = $r['page_context_json'] !== null ? json_decode((string)$r['page_context_json'], true) : null;
        $out[] = [
            'message_id' => (int)$r['id'],
            'thread_id' => (string)$r['thread_id'],
            'user_id' => $uid,
            'username' => (string)$u['username'],
            'timezone' => (string)($u['timezone'] ?? 'UTC'),
            'body' => (string)$r['body'],
            'page_context' => is_array($ctx) ? $ctx : calAmyNormalizePageContext([]),
            'created_at' => (string)$r['created_at'],
            'api_key' => calGetOrCreateAmyBridgeApiKeyPlaintext($uid, $db),
        ];
    }
    return $out;
}

/**
 * Store Amy's reply (direction 'out') and mark the inbound message replied.
 * Without $inReplyToId the oldest claimed inbound message of the thread is answered.
 *
 * @param array<string,mixed> $meta optional structured payload (e.g. draft_event, proposal_id action chips)
 * @return array<string,mixed> browser-safe message
 */
function calAmyPostAgentReply(string $threadId, string $body, ?int $inReplyToId = null, array $meta = [], ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    $body = trim($body);
    if ($body === '') {
        throw new InvalidArgumentException('Reply body is required.');
    }
    if (mb_strlen($body) > 20000) {
        throw new InvalidArgumentException('Reply is too long.');
    }
    $stmt = $db->prepare('SELECT user_id FROM amy_bridge_threads WHERE id = :t');
    $stmt->execute([':t' => $threadId]);
    $userId = $stmt->fetchColumn();
    if ($userId === false) {
        throw new CalDomainException('amy_bridge.thread_not_found', 'Thread not found.', 404);
    }
    $now = calUtcNow();
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($inReplyToId === null) {
            $q = $db->prepare("SELECT id FROM amy_bridge_messages WHERE thread_id = :t AND direction = 'in' AND status = 'claimed' ORDER BY id ASC LIMIT 1");
            $q->execute([':t' => $threadId]);
            $found = $q->fetchColumn();
            $inReplyToId = $found === false ? null : (int)$found;
        } else {
            $q = $db->prepare("SELECT 1 FROM amy_bridge_messages WHERE id = :i AND thread_id = :t AND direction = 'in'");
            $q->execute([':i' => $inReplyToId, ':t' => $threadId]);
            if ($q->fetchColumn() === false) {
                throw new CalDomainException('amy_bridge.message_not_found', 'Inbound message not found in this thread.', 404);
            }
        }
        $db->prepare(
            "INSERT INTO amy_bridge_messages (thread_id, user_id, direction, body, status, meta_json, in_reply_to_id, created_at)
             VALUES (:t, :u, 'out', :b, 'delivered', :m, :r, :n)"
        )->execute([
            ':t' => $threadId, ':u' => (int)$userId, ':b' => $body,
            ':m' => $meta === [] ? null : json_encode($meta), ':r' => $inReplyToId, ':n' => $now,
        ]);
        $id = (int)$db->lastInsertId();
        if ($inReplyToId !== null) {
            $db->prepare("UPDATE amy_bridge_messages SET status = 'replied', replied_at = :n WHERE id = :i")
                ->execute([':n' => $now, ':i' => $inReplyToId]);
        }
        $db->prepare('UPDATE amy_bridge_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
    return calAmyFormatMessage($db->query('SELECT * FROM amy_bridge_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC));
}

function calAmyMarkMessageError(int $messageId, string $error, ?PDO $db = null): void
{
    $db = $db ?? calGetDb();
    calAmyEnsureSchema($db);
    $db->prepare("UPDATE amy_bridge_messages SET status = 'error', error = :e WHERE id = :i AND direction = 'in'")
        ->execute([':e' => mb_substr($error, 0, 500), ':i' => $messageId]);
}
