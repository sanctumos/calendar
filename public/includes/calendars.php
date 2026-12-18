<?php
// Sanctum Calendar - calendars CRUD, feed-token rotation, authorization hook, API error mapping.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';

/** Domain-rule failure (not-found / conflict). `$status` is the HTTP status an API layer should use. */
class CalDomainException extends RuntimeException
{
    /** @param array<string,mixed> $details structured extras (e.g. policy violations) surfaced in the API error */
    public function __construct(public string $errorCode, string $message, public int $status = 409, public array $details = [])
    {
        parent::__construct($message);
    }
}

/**
 * Idempotent additive schema for P1-3 (001_initial.sql is frozen):
 *  - calendars.archived_at            (soft delete)
 *  - events.recurrence_parent_id / events.recurrence_original_start_utc (override children)
 * The calendar "feed token" lives in the existing export_token_hash / export_token_ciphertext columns.
 */
function calEnsureEventSchema(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) {
        return;
    }
    $has = static function (string $table, string $col) use ($db): bool {
        foreach ($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if ($c['name'] === $col) {
                return true;
            }
        }
        return false;
    };
    if (!$has('calendars', 'archived_at')) {
        $db->exec('ALTER TABLE calendars ADD COLUMN archived_at TEXT DEFAULT NULL');
    }
    if (!$has('events', 'recurrence_parent_id')) {
        $db->exec('ALTER TABLE events ADD COLUMN recurrence_parent_id INTEGER DEFAULT NULL REFERENCES events(id) ON DELETE CASCADE');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_events_parent ON events(recurrence_parent_id)');
    }
    if (!$has('events', 'recurrence_original_start_utc')) {
        $db->exec('ALTER TABLE events ADD COLUMN recurrence_original_start_utc TEXT DEFAULT NULL');
    }
    $done[$db] = true;
}

function calIsValidCalendarColor(string $color): bool
{
    return (bool)preg_match('/^(ev-[1-6]|#[0-9a-fA-F]{6})$/', $color);
}

/** @return array<string,mixed> */
function calFormatCalendar(array $r, ?PDO $db = null): array
{
    $token = null;
    if (!empty($r['export_token_ciphertext'])) {
        $token = calDecryptSecret((string)$r['export_token_ciphertext'], $db);
    }
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'name' => (string)$r['name'],
        'slug' => (string)$r['slug'],
        'color' => (string)$r['color'],
        'timezone' => (string)$r['timezone'],
        'is_default' => (bool)$r['is_default'],
        'include_in_freebusy' => (bool)$r['include_in_freebusy'],
        'export_mode' => (string)$r['export_mode'],
        'feed_token' => $token,
        'archived_at' => $r['archived_at'] ?? null,
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** @return list<array<string,mixed>> */
function calListCalendars(int $ownerUserId, bool $includeArchived = false, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $sql = 'SELECT * FROM calendars WHERE owner_user_id = :o' . ($includeArchived ? '' : ' AND archived_at IS NULL')
        . ' ORDER BY is_default DESC, name COLLATE NOCASE ASC, id ASC';
    $stmt = $db->prepare($sql);
    $stmt->execute([':o' => $ownerUserId]);
    return array_map(static fn(array $r): array => calFormatCalendar($r, $db), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function calGetCalendar(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $stmt = $db->prepare('SELECT * FROM calendars WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : calFormatCalendar($r, $db);
}

/** @return array{0:string,1:string,2:string} plaintext token, sha256 hash, ciphertext */
function calNewFeedToken(?PDO $db): array
{
    $token = bin2hex(random_bytes(24));
    return [$token, hash('sha256', $token), calEncryptSecret($token, $db)];
}

function calUniqueSlug(PDO $db, int $ownerUserId, string $name, ?int $excludeId = null): string
{
    $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    $base = $base === '' ? 'calendar' : substr($base, 0, 60);
    $slug = $base;
    $n = 1;
    $stmt = $db->prepare('SELECT 1 FROM calendars WHERE owner_user_id = :o AND slug = :s AND id != :id');
    while (true) {
        $stmt->execute([':o' => $ownerUserId, ':s' => $slug, ':id' => $excludeId ?? 0]);
        if ($stmt->fetchColumn() === false) {
            return $slug;
        }
        $slug = $base . '-' . (++$n);
    }
}

function calValidateCalendarName(mixed $name): string
{
    $name = trim((string)$name);
    if ($name === '' || mb_strlen($name) > 100) {
        throw new InvalidArgumentException('name is required (max 100 characters).');
    }
    return $name;
}

function calValidateCalendarColor(mixed $color): string
{
    if (!is_string($color) || !calIsValidCalendarColor($color)) {
        throw new InvalidArgumentException('color must be ev-1..ev-6 or #rrggbb.');
    }
    return strtolower($color);
}

function calValidateExportMode(mixed $mode): string
{
    if (!in_array($mode, ['full', 'busy_only'], true)) {
        throw new InvalidArgumentException("export_mode must be 'full' or 'busy_only'.");
    }
    return $mode;
}

function calValidateTimezoneValue(mixed $tz): string
{
    if (!is_string($tz) || !calIsValidTimezone($tz)) {
        throw new InvalidArgumentException('timezone must be a valid IANA timezone identifier.');
    }
    return $tz;
}

/**
 * Create a calendar. The owner's first active calendar becomes the default automatically.
 *
 * @param array<string,mixed> $data name, color, timezone, is_default, include_in_freebusy, export_mode
 * @return array<string,mixed>
 */
function calCreateCalendar(int $ownerUserId, array $data, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $owner = calGetUserById($ownerUserId, $db);
    if ($owner === null) {
        throw new CalDomainException('user.not_found', 'Owner user not found.', 404);
    }
    $name = calValidateCalendarName($data['name'] ?? '');
    $color = calValidateCalendarColor($data['color'] ?? 'ev-1');
    $tz = calValidateTimezoneValue($data['timezone'] ?? $owner['timezone']);
    $mode = calValidateExportMode($data['export_mode'] ?? 'full');
    $freebusy = array_key_exists('include_in_freebusy', $data) ? ((bool)$data['include_in_freebusy'] ? 1 : 0) : 1;

    $db->beginTransaction();
    try {
        $count = $db->prepare('SELECT COUNT(*) FROM calendars WHERE owner_user_id = :o AND archived_at IS NULL');
        $count->execute([':o' => $ownerUserId]);
        $isDefault = !empty($data['is_default']) || (int)$count->fetchColumn() === 0;
        if ($isDefault) {
            $db->prepare('UPDATE calendars SET is_default = 0 WHERE owner_user_id = :o')->execute([':o' => $ownerUserId]);
        }
        [$token, $hash, $cipher] = calNewFeedToken($db);
        $now = calUtcNow();
        $db->prepare(
            'INSERT INTO calendars (owner_user_id, name, slug, color, timezone, is_default, include_in_freebusy,
                export_token_hash, export_token_ciphertext, export_mode, created_at, updated_at)
             VALUES (:o, :n, :s, :c, :tz, :d, :f, :h, :ct, :m, :t, :t)'
        )->execute([
            ':o' => $ownerUserId, ':n' => $name, ':s' => calUniqueSlug($db, $ownerUserId, $name), ':c' => $color,
            ':tz' => $tz, ':d' => $isDefault ? 1 : 0, ':f' => $freebusy, ':h' => $hash, ':ct' => $cipher,
            ':m' => $mode, ':t' => $now,
        ]);
        $id = (int)$db->lastInsertId();
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetCalendar($id, $db);
}

/**
 * Update a calendar. `rotate_feed_token: true` issues a new feed token (old one stops working);
 * `is_default: true` atomically makes it the owner's only default.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function calUpdateCalendar(int $id, array $data, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $cal = calGetCalendar($id, $db);
    if ($cal === null) {
        throw new CalDomainException('calendar.not_found', 'Calendar not found.', 404);
    }
    if ($cal['archived_at'] !== null) {
        throw new CalDomainException('calendar.archived', 'Calendar is archived.', 409);
    }
    $set = [];
    $params = [':id' => $id];
    if (array_key_exists('name', $data)) {
        $set['name'] = calValidateCalendarName($data['name']);
        $set['slug'] = calUniqueSlug($db, $cal['owner_user_id'], $set['name'], $id);
    }
    if (array_key_exists('color', $data)) {
        $set['color'] = calValidateCalendarColor($data['color']);
    }
    if (array_key_exists('timezone', $data)) {
        $set['timezone'] = calValidateTimezoneValue($data['timezone']);
    }
    if (array_key_exists('export_mode', $data)) {
        $set['export_mode'] = calValidateExportMode($data['export_mode']);
    }
    if (array_key_exists('include_in_freebusy', $data)) {
        $set['include_in_freebusy'] = (bool)$data['include_in_freebusy'] ? 1 : 0;
    }
    $makeDefault = false;
    if (array_key_exists('is_default', $data)) {
        if ((bool)$data['is_default']) {
            $makeDefault = !$cal['is_default'];
        } elseif ($cal['is_default']) {
            throw new CalDomainException('calendar.default_required', 'Make another calendar the default instead of unsetting this one.', 409);
        }
    }
    if (!empty($data['rotate_feed_token'])) {
        [, $set['export_token_hash'], $set['export_token_ciphertext']] = calNewFeedToken($db);
    }

    $db->beginTransaction();
    try {
        if ($makeDefault) {
            $db->prepare('UPDATE calendars SET is_default = 0 WHERE owner_user_id = :o')->execute([':o' => $cal['owner_user_id']]);
            $set['is_default'] = 1;
        }
        $set['updated_at'] = calUtcNow();
        $cols = [];
        foreach ($set as $k => $v) {
            $cols[] = "$k = :$k";
            $params[":$k"] = $v;
        }
        $db->prepare('UPDATE calendars SET ' . implode(', ', $cols) . ' WHERE id = :id')->execute($params);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetCalendar($id, $db);
}

/**
 * Soft-archive a calendar. The default calendar can only be archived when another active
 * calendar exists; the oldest one is then promoted to default.
 *
 * @return array<string,mixed> the archived calendar
 */
function calDeleteCalendar(int $id, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $cal = calGetCalendar($id, $db);
    if ($cal === null) {
        throw new CalDomainException('calendar.not_found', 'Calendar not found.', 404);
    }
    if ($cal['archived_at'] !== null) {
        throw new CalDomainException('calendar.archived', 'Calendar is already archived.', 409);
    }
    $db->beginTransaction();
    try {
        if ($cal['is_default']) {
            $other = $db->prepare('SELECT id FROM calendars WHERE owner_user_id = :o AND archived_at IS NULL AND id != :id ORDER BY id ASC LIMIT 1');
            $other->execute([':o' => $cal['owner_user_id'], ':id' => $id]);
            $otherId = $other->fetchColumn();
            if ($otherId === false) {
                throw new CalDomainException('calendar.default_required', 'Cannot archive the only active default calendar.', 409);
            }
            $db->prepare('UPDATE calendars SET is_default = 1, updated_at = :t WHERE id = :id')
                ->execute([':t' => calUtcNow(), ':id' => $otherId]);
        }
        $now = calUtcNow();
        $db->prepare('UPDATE calendars SET archived_at = :t, is_default = 0, updated_at = :t WHERE id = :id')
            ->execute([':t' => $now, ':id' => $id]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetCalendar($id, $db);
}

/**
 * Authorization hook for calendar access. $level is 'freebusy', 'read' or 'write'.
 * The owner, or a human admin; agents acting on someone else's calendar go through agent_policies (P3-2).
 */
function calCanAccessCalendar(array $user, array $calendar, string $level = 'read'): bool
{
    if ((int)$calendar['owner_user_id'] === (int)$user['id']) {
        return true;
    }
    if (($user['account_type'] ?? '') === 'agent') {
        require_once __DIR__ . '/agent_policies.php';
        return calAgentHasAccess($user, $calendar, $level);
    }
    return ($user['role'] ?? '') === 'admin' && ($user['account_type'] ?? '') === 'human';
}

/**
 * Map a thrown exception onto the standard API error envelope (call from endpoint catch blocks).
 * Rethrows CalApiResponse so test mode keeps working.
 */
function calApiHandleException(Throwable $e): void
{
    if ($e instanceof CalApiResponse) {
        throw $e;
    }
    if ($e instanceof CalVersionConflictException) {
        calApiError(
            'event.version_conflict',
            'Event was modified by someone else. Reload and retry with the current version.',
            409,
            ['current_version' => $e->currentEvent['version'] ?? null],
            ['current_event' => $e->currentEvent]
        );
        return;
    }
    if ($e instanceof CalDomainException) {
        calApiError($e->errorCode, $e->getMessage(), $e->status, $e->details, $e->details);
        return;
    }
    if ($e instanceof InvalidArgumentException) {
        calApiError('validation.invalid', $e->getMessage(), 400);
        return;
    }
    calApiError('server.error', 'Internal server error.', 500);
}
