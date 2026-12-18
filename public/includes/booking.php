<?php
// Sanctum Calendar - booking types CRUD, public slot discovery and atomic public booking.
//
// 001_initial.sql is frozen. booking_types there has `schedule_id` / `location_text`; this file adds two columns
// idempotently (questions_json, location_type) and exposes them to callers as `availability_schedule_id`,
// `location_value`, `location_type`, `questions_json`.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/availability.php';
require_once __DIR__ . '/ics.php';
require_once __DIR__ . '/skin.php';
require_once __DIR__ . '/rate_limit.php';

const CAL_BOOKING_LOCATION_TYPES = ['video', 'in_person', 'phone', 'custom'];
const CAL_BOOKING_QUESTION_TYPES = ['text', 'textarea', 'select'];
const CAL_BOOKING_SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{1,63}$/';
const CAL_BOOKING_MAX_RANGE_DAYS = 31;
const CAL_BOOKING_BOOK_LIMIT = 10;
const CAL_BOOKING_BOOK_WINDOW = 900;

function calEnsureBookingSchema(PDO $db): void
{
    static $done = null;
    $done ??= new WeakMap();
    if (isset($done[$db])) {
        return;
    }
    $cols = [];
    foreach ($db->query('PRAGMA table_info(booking_types)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[$c['name']] = true;
    }
    if (!isset($cols['questions_json'])) {
        $db->exec("ALTER TABLE booking_types ADD COLUMN questions_json TEXT NOT NULL DEFAULT '[]'");
    }
    if (!isset($cols['location_type'])) {
        $db->exec("ALTER TABLE booking_types ADD COLUMN location_type TEXT NOT NULL DEFAULT 'video'");
    }
    $done[$db] = true;
}

/** @return array<string,mixed> */
function calFormatBookingType(array $r): array
{
    $q = json_decode((string)($r['questions_json'] ?? '[]'), true);
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'calendar_id' => (int)$r['calendar_id'],
        'availability_schedule_id' => $r['schedule_id'] === null ? null : (int)$r['schedule_id'],
        'slug' => (string)$r['slug'],
        'title' => (string)$r['title'],
        'description' => $r['description'],
        'duration_minutes' => (int)$r['duration_minutes'],
        'buffer_before_minutes' => (int)$r['buffer_before_minutes'],
        'buffer_after_minutes' => (int)$r['buffer_after_minutes'],
        'min_notice_minutes' => (int)$r['min_notice_minutes'],
        'max_advance_days' => (int)$r['max_advance_days'],
        'location_type' => (string)$r['location_type'],
        'location_value' => $r['location_text'],
        'requires_approval' => (bool)$r['requires_approval'],
        'questions_json' => is_array($q) ? $q : [],
        'is_active' => (bool)$r['is_active'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** @return list<array<string,mixed>> */
function calListBookingTypes(int $ownerUserId, bool $includeInactive = true, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureBookingSchema($db);
    $sql = 'SELECT * FROM booking_types WHERE owner_user_id = :o' . ($includeInactive ? '' : ' AND is_active = 1') . ' ORDER BY title COLLATE NOCASE ASC, id ASC';
    $stmt = $db->prepare($sql);
    $stmt->execute([':o' => $ownerUserId]);
    return array_map('calFormatBookingType', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function calGetBookingType(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    calEnsureBookingSchema($db);
    $stmt = $db->prepare('SELECT * FROM booking_types WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : calFormatBookingType($r);
}

function calGetBookingTypeBySlug(string $slug, bool $activeOnly = true, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    calEnsureBookingSchema($db);
    $stmt = $db->prepare('SELECT * FROM booking_types WHERE slug = :s' . ($activeOnly ? ' AND is_active = 1' : ''));
    $stmt->execute([':s' => $slug]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : calFormatBookingType($r);
}

// ---------------------------------------------------------------------------------------------
// Validation
// ---------------------------------------------------------------------------------------------

function calBookingInt(array $d, string $key, int $default, int $min, int $max): int
{
    if (!array_key_exists($key, $d) || $d[$key] === null || $d[$key] === '') {
        return $default;
    }
    if (!is_int($d[$key]) && !(is_string($d[$key]) && preg_match('/^-?\d+$/', $d[$key]) === 1)) {
        throw new InvalidArgumentException("$key must be an integer.");
    }
    $v = (int)$d[$key];
    if ($v < $min || $v > $max) {
        throw new InvalidArgumentException("$key must be between $min and $max.");
    }
    return $v;
}

function calBookingText(array $d, string $key, ?string $default, int $max, bool $required = false): ?string
{
    if (!array_key_exists($key, $d)) {
        return $default;
    }
    $v = $d[$key];
    if ($v === null || (is_string($v) && trim($v) === '')) {
        if ($required) {
            throw new InvalidArgumentException("$key is required.");
        }
        return null;
    }
    if (!is_string($v)) {
        throw new InvalidArgumentException("$key must be a string.");
    }
    $v = trim($v);
    if (mb_strlen($v) > $max) {
        throw new InvalidArgumentException("$key must be at most $max characters.");
    }
    return $v;
}

/** @return list<array<string,mixed>> */
function calBookingNormalizeQuestions(mixed $q): array
{
    if (is_string($q)) {
        $q = json_decode($q, true);
        if (!is_array($q)) {
            throw new InvalidArgumentException('questions_json must be a JSON array.');
        }
    }
    if (!is_array($q) || (!array_is_list($q))) {
        throw new InvalidArgumentException('questions_json must be a list of questions.');
    }
    if (count($q) > 10) {
        throw new InvalidArgumentException('At most 10 questions are allowed.');
    }
    $out = [];
    $seen = [];
    foreach ($q as $i => $item) {
        if (!is_array($item)) {
            throw new InvalidArgumentException('Each question must be an object.');
        }
        $id = isset($item['id']) ? (string)$item['id'] : 'q' . ($i + 1);
        if (!preg_match('/^[a-z][a-z0-9_]{0,31}$/', $id) || isset($seen[$id])) {
            throw new InvalidArgumentException("Invalid or duplicate question id: $id");
        }
        $seen[$id] = true;
        $label = trim((string)($item['label'] ?? ''));
        if ($label === '' || mb_strlen($label) > 200) {
            throw new InvalidArgumentException("Question $id needs a label (max 200 characters).");
        }
        $type = (string)($item['type'] ?? 'text');
        if (!in_array($type, CAL_BOOKING_QUESTION_TYPES, true)) {
            throw new InvalidArgumentException("Question $id has an unsupported type.");
        }
        $entry = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => filter_var($item['required'] ?? false, FILTER_VALIDATE_BOOLEAN)];
        if ($type === 'select') {
            $opts = $item['options'] ?? null;
            if (!is_array($opts) || $opts === [] || count($opts) > 20) {
                throw new InvalidArgumentException("Question $id needs 1-20 options.");
            }
            $entry['options'] = array_values(array_map(static function ($o): string {
                $o = trim((string)$o);
                if ($o === '' || mb_strlen($o) > 100) {
                    throw new InvalidArgumentException('Question options must be 1-100 characters.');
                }
                return $o;
            }, $opts));
        }
        $out[] = $entry;
    }
    return $out;
}

/**
 * Merge $data over $base (existing row in API shape, or defaults) and validate everything.
 *
 * @return array<string,mixed> DB-column values
 */
function calBookingBuildRow(int $ownerUserId, array $data, array $base, ?int $excludeId, PDO $db): array
{
    $slug = strtolower((string)calBookingText($data, 'slug', $base['slug'] ?? null, 64, true));
    if (!preg_match(CAL_BOOKING_SLUG_PATTERN, $slug)) {
        throw new InvalidArgumentException('slug must match [a-z0-9][a-z0-9-]{1,63}.');
    }
    $stmt = $db->prepare('SELECT id FROM booking_types WHERE slug = :s AND id != :id');
    $stmt->execute([':s' => $slug, ':id' => $excludeId ?? 0]);
    if ($stmt->fetch() !== false) {
        throw new CalDomainException('booking.slug_taken', 'That slug is already in use.', 409);
    }
    $title = calBookingText($data, 'title', $base['title'] ?? null, 120, true);

    $calendarId = (int)($data['calendar_id'] ?? $base['calendar_id'] ?? 0);
    $cal = $calendarId > 0 ? calGetCalendar($calendarId, $db) : null;
    if ($cal === null || $cal['owner_user_id'] !== $ownerUserId || $cal['archived_at'] !== null) {
        throw new InvalidArgumentException('calendar_id must reference one of the owner\'s active calendars.');
    }

    $scheduleId = array_key_exists('availability_schedule_id', $data) ? $data['availability_schedule_id'] : ($base['availability_schedule_id'] ?? null);
    if ($scheduleId === '' || $scheduleId === null) {
        $scheduleId = null;
    } else {
        $sched = calGetAvailabilitySchedule((int)$scheduleId, $db);
        if ($sched === null || $sched['owner_user_id'] !== $ownerUserId) {
            throw new InvalidArgumentException('availability_schedule_id must reference one of the owner\'s schedules.');
        }
        $scheduleId = (int)$scheduleId;
    }

    $locType = (string)($data['location_type'] ?? $base['location_type'] ?? 'video');
    if (!in_array($locType, CAL_BOOKING_LOCATION_TYPES, true)) {
        throw new InvalidArgumentException('location_type must be one of: ' . implode(', ', CAL_BOOKING_LOCATION_TYPES) . '.');
    }
    $questions = array_key_exists('questions_json', $data) ? $data['questions_json']
        : (array_key_exists('questions', $data) ? $data['questions'] : ($base['questions_json'] ?? []));

    return [
        'slug' => $slug,
        'title' => $title,
        'calendar_id' => $calendarId,
        'schedule_id' => $scheduleId,
        'description' => calBookingText($data, 'description', $base['description'] ?? null, 2000),
        'duration_minutes' => calBookingInt($data, 'duration_minutes', (int)($base['duration_minutes'] ?? 30), 5, 480),
        'buffer_before_minutes' => calBookingInt($data, 'buffer_before_minutes', (int)($base['buffer_before_minutes'] ?? 0), 0, 240),
        'buffer_after_minutes' => calBookingInt($data, 'buffer_after_minutes', (int)($base['buffer_after_minutes'] ?? 0), 0, 240),
        'min_notice_minutes' => calBookingInt($data, 'min_notice_minutes', (int)($base['min_notice_minutes'] ?? 60), 0, 525600),
        'max_advance_days' => calBookingInt($data, 'max_advance_days', (int)($base['max_advance_days'] ?? 30), 1, 365),
        'location_type' => $locType,
        'location_text' => calBookingText($data, 'location_value', $base['location_value'] ?? null, 500),
        'requires_approval' => (int)filter_var($data['requires_approval'] ?? $base['requires_approval'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'questions_json' => json_encode(calBookingNormalizeQuestions($questions), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'is_active' => (int)filter_var($data['is_active'] ?? $base['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN),
    ];
}

function calBookingAuthorize(array $actor, int $ownerUserId): void
{
    if (($actor['account_type'] ?? '') !== 'human') {
        throw new CalDomainException('auth.human_required', 'Booking types can only be managed by a human account.', 403);
    }
    if ((int)$actor['id'] !== $ownerUserId && ($actor['role'] ?? '') !== 'admin') {
        throw new CalDomainException('auth.forbidden', 'You cannot manage this user\'s booking types.', 403);
    }
}

// ---------------------------------------------------------------------------------------------
// CRUD
// ---------------------------------------------------------------------------------------------

function calCreateBookingType(int $ownerUserId, array $data, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureBookingSchema($db);
    calBookingAuthorize($actorUser, $ownerUserId);
    if (calGetUserById($ownerUserId, $db) === null) {
        throw new CalDomainException('user.not_found', 'Owner not found.', 404);
    }
    $r = calBookingBuildRow($ownerUserId, $data, [], null, $db);
    $now = calUtcNow();
    $db->prepare(
        'INSERT INTO booking_types (owner_user_id, calendar_id, schedule_id, slug, title, description, duration_minutes,
            buffer_before_minutes, buffer_after_minutes, min_notice_minutes, max_advance_days, location_type, location_text,
            requires_approval, questions_json, is_active, created_at, updated_at)
         VALUES (:owner, :calendar_id, :schedule_id, :slug, :title, :description, :duration_minutes, :buffer_before_minutes,
            :buffer_after_minutes, :min_notice_minutes, :max_advance_days, :location_type, :location_text, :requires_approval,
            :questions_json, :is_active, :t, :t)'
    )->execute(array_merge(array_combine(array_map(static fn($k) => ':' . $k, array_keys($r)), array_values($r)), [':owner' => $ownerUserId, ':t' => $now]));
    $id = (int)$db->lastInsertId();
    calRecordAudit((int)$actorUser['id'], 'booking_type.create', 'booking_type', (string)$id, ['slug' => $r['slug'], 'owner_user_id' => $ownerUserId], null, $db);
    return calGetBookingType($id, $db);
}

function calUpdateBookingType(int $id, array $data, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $cur = calGetBookingType($id, $db);
    if ($cur === null) {
        throw new CalDomainException('booking.type_not_found', 'Booking type not found.', 404);
    }
    calBookingAuthorize($actorUser, $cur['owner_user_id']);
    $r = calBookingBuildRow($cur['owner_user_id'], $data, $cur, $id, $db);
    $sets = [];
    foreach (array_keys($r) as $k) {
        $sets[] = "$k = :$k";
    }
    $params = array_combine(array_map(static fn($k) => ':' . $k, array_keys($r)), array_values($r));
    $params[':id'] = $id;
    $params[':t'] = calUtcNow();
    $db->prepare('UPDATE booking_types SET ' . implode(', ', $sets) . ', updated_at = :t WHERE id = :id')->execute($params);
    calRecordAudit((int)$actorUser['id'], 'booking_type.update', 'booking_type', (string)$id, ['slug' => $r['slug'], 'fields' => array_keys($data)], null, $db);
    return calGetBookingType($id, $db);
}

function calDeleteBookingType(int $id, array $actorUser, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    $cur = calGetBookingType($id, $db);
    if ($cur === null) {
        throw new CalDomainException('booking.type_not_found', 'Booking type not found.', 404);
    }
    calBookingAuthorize($actorUser, $cur['owner_user_id']);
    $db->prepare('DELETE FROM booking_types WHERE id = :id')->execute([':id' => $id]);
    calRecordAudit((int)$actorUser['id'], 'booking_type.delete', 'booking_type', (string)$id, ['slug' => $cur['slug']], null, $db);
    return true;
}

// ---------------------------------------------------------------------------------------------
// Public discovery
// ---------------------------------------------------------------------------------------------

/** Active booking type + its (active) host, or 404. @return array{0:array<string,mixed>,1:array<string,mixed>,2:string} */
function calBookingLoadPublic(string $slug, PDO $db): array
{
    $bt = preg_match(CAL_BOOKING_SLUG_PATTERN, $slug) ? calGetBookingTypeBySlug($slug, true, $db) : null;
    $host = $bt === null ? null : calGetUserById($bt['owner_user_id'], $db);
    if ($bt === null || $host === null || !$host['is_active']) {
        throw new CalDomainException('booking.not_found', 'Booking page not found.', 404);
    }
    $tz = calIsValidTimezone((string)$host['timezone']) ? (string)$host['timezone'] : 'UTC';
    return [$bt, $host, $tz];
}

/** Safe public fields only: never owner email, ids of private objects, API keys or events. */
function calPublicBookingMetadata(string $slug, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    [$bt, $host, $tz] = calBookingLoadPublic($slug, $db);
    return [
        'slug' => $bt['slug'],
        'title' => $bt['title'],
        'description' => $bt['description'],
        'duration_minutes' => $bt['duration_minutes'],
        'location_type' => $bt['location_type'],
        'requires_approval' => $bt['requires_approval'],
        'max_advance_days' => $bt['max_advance_days'],
        'questions' => $bt['questions_json'],
        'host' => ['display_name' => $host['username'], 'username' => $host['username'], 'timezone' => $tz],
        'host_timezone' => $tz,
        'book_accent' => calGetBookAccent($db),
    ];
}

function calBookingVisitorTz(?string $tz, string $hostTz): string
{
    if ($tz === null || trim($tz) === '') {
        return $hostTz;
    }
    if (!calIsValidTimezone(trim($tz))) {
        throw new CalDomainException('booking.invalid_timezone', 'Unknown timezone.', 400);
    }
    return trim($tz);
}

function calBookingLocal(string $utcIso, string $tz): string
{
    return (new DateTimeImmutable($utcIso))->setTimezone(new DateTimeZone($tz))->format('Y-m-d\TH:i:sP');
}

/** @return array<string,string> */
function calBookingSlotView(string $startUtc, string $endUtc, string $hostTz, string $guestTz): array
{
    return [
        'start_utc' => $startUtc,
        'end_utc' => $endUtc,
        'host_start' => calBookingLocal($startUtc, $hostTz),
        'host_end' => calBookingLocal($endUtc, $hostTz),
        'guest_start' => calBookingLocal($startUtc, $guestTz),
        'guest_end' => calBookingLocal($endUtc, $guestTz),
    ];
}

/** Open slots for a booking type in [startTs, endTs), already clipped by the caller. @return list<array{start_utc:string,end_utc:string}> */
function calBookingOpenSlots(array $bt, int $ownerId, int $startTs, int $endTs, string $nowUtc, PDO $db, int $max = 500): array
{
    $slots = calFindOpenSlots($ownerId, [
        'start_utc' => gmdate('Y-m-d\TH:i:s\Z', $startTs),
        'end_utc' => gmdate('Y-m-d\TH:i:s\Z', $endTs),
        'duration_minutes' => $bt['duration_minutes'],
        'buffer_before_minutes' => $bt['buffer_before_minutes'],
        'buffer_after_minutes' => $bt['buffer_after_minutes'],
        'min_notice_minutes' => $bt['min_notice_minutes'],
        'schedule_id' => $bt['availability_schedule_id'],
        'max_slots' => $max,
        'now_utc' => $nowUtc,
    ], $db);
    return array_map(static fn(array $s): array => ['start_utc' => $s['start_utc'], 'end_utc' => $s['end_utc']], $slots);
}

function calPublicBookingSlots(string $slug, string $startUtc, string $endUtc, ?string $visitorTz = null, ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    [$bt, , $hostTz] = calBookingLoadPublic($slug, $db);
    $guestTz = calBookingVisitorTz($visitorTz, $hostTz);
    $now = $nowUtc ?? calUtcNow();
    $nowTs = strtotime($now);
    $s = calNormalizeIsoUtc($startUtc);
    $e = calNormalizeIsoUtc($endUtc);
    if ($s === null || $e === null || strtotime($e) <= strtotime($s)) {
        throw new CalDomainException('booking.invalid_range', 'start_utc and end_utc must be valid instants with end after start.', 400);
    }
    $from = max(strtotime($s), $nowTs);
    $to = min(strtotime($e), $nowTs + $bt['max_advance_days'] * 86400, $from + CAL_BOOKING_MAX_RANGE_DAYS * 86400);
    $slots = [];
    if ($to > $from) {
        foreach (calBookingOpenSlots($bt, $bt['owner_user_id'], $from, $to, $now, $db) as $slot) {
            $slots[] = calBookingSlotView($slot['start_utc'], $slot['end_utc'], $hostTz, $guestTz);
        }
    }
    return [
        'slug' => $bt['slug'],
        'duration_minutes' => $bt['duration_minutes'],
        'host_timezone' => $hostTz,
        'visitor_timezone' => $guestTz,
        'range' => ['start_utc' => gmdate('Y-m-d\TH:i:s\Z', $from), 'end_utc' => gmdate('Y-m-d\TH:i:s\Z', max($from, $to))],
        'slots' => $slots,
    ];
}

// ---------------------------------------------------------------------------------------------
// Public booking
// ---------------------------------------------------------------------------------------------

/** @return list<array<string,string>> up to $limit open slots nearest to $aroundTs, chronological */
function calBookingNearestSlots(array $bt, int $aroundTs, string $nowUtc, string $hostTz, PDO $db, int $limit = 5): array
{
    $nowTs = strtotime($nowUtc);
    $from = max($nowTs, $aroundTs - 2 * 86400);
    $to = min($nowTs + $bt['max_advance_days'] * 86400, $aroundTs + 7 * 86400);
    if ($to <= $from) {
        return [];
    }
    $slots = calBookingOpenSlots($bt, $bt['owner_user_id'], $from, $to, $nowUtc, $db, 1000);
    usort($slots, static fn(array $a, array $b): int => abs(strtotime($a['start_utc']) - $aroundTs) <=> abs(strtotime($b['start_utc']) - $aroundTs));
    $slots = array_slice($slots, 0, $limit);
    usort($slots, static fn(array $a, array $b): int => strcmp($a['start_utc'], $b['start_utc']));
    return array_map(static fn(array $s): array => array_merge($s, ['host_start' => calBookingLocal($s['start_utc'], $hostTz)]), $slots);
}

function calBookingCleanLine(string $s): string
{
    return trim((string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $s));
}

/** @return array<string,string> */
function calBookingValidateAnswers(array $bt, mixed $answers): array
{
    if ($answers === null || $answers === '') {
        $answers = [];
    }
    if (!is_array($answers)) {
        throw new CalDomainException('booking.invalid_answers', 'answers must be an object.', 400);
    }
    $out = [];
    foreach ($bt['questions_json'] as $q) {
        $v = $answers[$q['id']] ?? '';
        if (!is_string($v) && !is_numeric($v)) {
            throw new CalDomainException('booking.invalid_answers', 'Answer to "' . $q['label'] . '" must be text.', 400);
        }
        $v = trim((string)$v);
        if ($v === '') {
            if ($q['required']) {
                throw new CalDomainException('booking.invalid_answers', 'Please answer: ' . $q['label'], 400);
            }
            continue;
        }
        if (mb_strlen($v) > 2000 || ($q['type'] === 'select' && !in_array($v, $q['options'], true))) {
            throw new CalDomainException('booking.invalid_answers', 'Invalid answer for: ' . $q['label'], 400);
        }
        $out[$q['id']] = $v;
    }
    return $out;
}

/**
 * Atomically book a public slot.
 *
 * @param array<string,mixed> $payload slug-independent fields: start_utc, guest_name, guest_email, guest_timezone, notes, answers, website|hp_token
 * @return array<string,mixed> {booking, event, proposal, ics, ics_filename}
 */
function calSubmitPublicBooking(string $slug, array $payload, string $clientIp, ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    foreach (['website', 'hp_token'] as $hp) {
        if (isset($payload[$hp]) && trim((string)(is_scalar($payload[$hp]) ? $payload[$hp] : 'x')) !== '') {
            throw new CalDomainException('booking.spam_rejected', 'Request rejected.', 400);
        }
    }
    $now = $nowUtc ?? calUtcNow();
    $nowTs = strtotime($now);
    calAssertRateLimit('public_book:' . $clientIp, CAL_BOOKING_BOOK_LIMIT, CAL_BOOKING_BOOK_WINDOW, $db, $nowUtc === null ? null : $nowTs);

    [$bt, $host, $hostTz] = calBookingLoadPublic($slug, $db);

    $name = calBookingCleanLine(is_string($payload['guest_name'] ?? null) ? $payload['guest_name'] : '');
    if ($name === '' || mb_strlen($name) > 120) {
        throw new CalDomainException('booking.invalid_guest', 'guest_name is required (max 120 characters).', 400);
    }
    $email = is_string($payload['guest_email'] ?? null) ? trim($payload['guest_email']) : '';
    if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new CalDomainException('booking.invalid_guest', 'A valid guest_email is required.', 400);
    }
    $guestTz = calBookingVisitorTz(isset($payload['guest_timezone']) ? (string)$payload['guest_timezone'] : null, $hostTz);
    $notes = $payload['notes'] ?? null;
    if ($notes !== null && (!is_string($notes) || mb_strlen($notes) > 2000)) {
        throw new CalDomainException('booking.invalid_notes', 'notes must be text of at most 2000 characters.', 400);
    }
    $notes = $notes === null || trim($notes) === '' ? null : trim($notes);
    $answers = calBookingValidateAnswers($bt, $payload['answers'] ?? []);

    $startUtc = is_string($payload['start_utc'] ?? null) ? calNormalizeIsoUtc($payload['start_utc']) : null;
    if ($startUtc === null) {
        throw new CalDomainException('booking.invalid_start', 'start_utc must be a valid instant.', 400);
    }
    $startTs = strtotime($startUtc);
    if ($startTs % 300 !== 0) {
        throw new CalDomainException('booking.invalid_start', 'start_utc must fall on a 5-minute boundary.', 400);
    }
    if ($startTs > $nowTs + $bt['max_advance_days'] * 86400) {
        throw new CalDomainException('booking.too_far_ahead', 'That time is too far in the future.', 400);
    }
    $endUtc = gmdate('Y-m-d\TH:i:s\Z', $startTs + $bt['duration_minutes'] * 60);

    calEnsureEventSchema($db);
    calEnsureBookingSchema($db);
    $db->exec('BEGIN IMMEDIATE');
    try {
        $opts = [
            'buffer_before_minutes' => $bt['buffer_before_minutes'],
            'buffer_after_minutes' => $bt['buffer_after_minutes'],
            'min_notice_minutes' => $bt['min_notice_minutes'],
            'now_utc' => $now,
        ];
        if ($bt['availability_schedule_id'] !== null) {
            $opts['schedule_id'] = $bt['availability_schedule_id'];
        } else {
            $opts['enforce_schedule'] = true;
        }
        $check = calIsSlotAvailable($bt['owner_user_id'], $startUtc, $endUtc, $opts, $db);
        if (!$check['available'] || $startTs < $nowTs) {
            $db->exec('ROLLBACK');
            throw new CalDetailedException(
                'booking.slot_taken',
                'That time is no longer available. Please pick another slot.',
                409,
                [],
                []
            );
        }

        $approval = $bt['requires_approval'];
        $uid = 'cal-' . bin2hex(random_bytes(16)) . '@sanctum';
        $desc = ['Booked via ' . $bt['title'] . ' (' . $bt['slug'] . ')', 'Guest: ' . $name . ' <' . $email . '>'];
        if ($notes !== null) {
            $desc[] = "Notes: $notes";
        }
        foreach ($bt['questions_json'] as $q) {
            if (isset($answers[$q['id']])) {
                $desc[] = $q['label'] . ': ' . $answers[$q['id']];
            }
        }
        $loc = $bt['location_value'];
        $isUrl = $loc !== null && preg_match('#^https?://\S+$#i', $loc) === 1;
        $ownerId = $bt['owner_user_id'];
        $db->prepare(
            'INSERT INTO events (uid, calendar_id, title, description, location, meeting_url, starts_at, ends_at, all_day, timezone,
                rrule, exdates_json, status, transparency, source_type, source_ref, created_by_user_id, updated_by_user_id,
                version, created_at, updated_at)
             VALUES (:uid, :cal, :title, :d, :loc, :url, :s, :e, 0, :tz, NULL, \'[]\', :status, \'opaque\', \'booking_link\', :ref,
                :u, :u, 1, :t, :t)'
        )->execute([
            ':uid' => $uid, ':cal' => $bt['calendar_id'], ':title' => $bt['title'] . ' with ' . $name,
            ':d' => implode("\n", $desc), ':loc' => $isUrl ? null : $loc, ':url' => $isUrl ? $loc : null,
            ':s' => $startUtc, ':e' => $endUtc, ':tz' => $hostTz, ':status' => $approval ? 'tentative' : 'confirmed',
            ':ref' => json_encode(['booking_type_id' => $bt['id'], 'slug' => $bt['slug']]), ':u' => $ownerId, ':t' => $now,
        ]);
        $eventId = (int)$db->lastInsertId();
        $db->prepare(
            'INSERT INTO event_attendees (event_id, name, email, role, rsvp_status, created_at)
             VALUES (:e, :n, :m, \'required\', :r, :t)'
        )->execute([':e' => $eventId, ':n' => $name, ':m' => $email, ':r' => $approval ? 'tentative' : 'accepted', ':t' => $now]);

        $proposalId = null;
        $expiresAt = null;
        $summary = [
            'event_id' => $eventId, 'event_uid' => $uid, 'booking_type_id' => $bt['id'], 'slug' => $bt['slug'],
            'guest_name' => $name, 'guest_email' => $email, 'start_utc' => $startUtc, 'end_utc' => $endUtc,
        ];
        if ($approval) {
            $guard = $startTs - 7200;
            $expiresAt = $guard <= $nowTs ? null : gmdate('Y-m-d\TH:i:s\Z', min($nowTs + 86400, $guard));
            $db->prepare(
                'INSERT INTO proposals (calendar_id, proposed_by_user_id, action, hold_event_id, payload_json, source_type, source_ref,
                    status, expires_at, created_at, updated_at)
                 VALUES (:cal, :u, \'create\', :h, :p, \'booking_link\', :ref, \'pending\', :x, :t, :t)'
            )->execute([
                ':cal' => $bt['calendar_id'], ':u' => $ownerId, ':h' => $eventId, ':p' => json_encode($summary + ['notes' => $notes, 'answers' => $answers]),
                ':ref' => $bt['slug'], ':x' => $expiresAt, ':t' => $now,
            ]);
            $proposalId = (int)$db->lastInsertId();
            $summary['proposal_id'] = $proposalId;
        }
        $outbox = $db->prepare('INSERT INTO outbox_events (event_type, payload_json, ics_payload, status, created_at) VALUES (:t, :p, :i, \'pending\', :c)');
        $event = calGetEvent($eventId, true, $db);
        $ics = calRenderSingleEventIcs($event, ['name' => $bt['title'], 'timezone' => $hostTz]);
        $outbox->execute([':t' => $approval ? 'proposal.created' : 'event.booked', ':p' => json_encode($summary), ':i' => $ics, ':c' => $now]);
        calRecordAudit(null, $approval ? 'booking.request' : 'booking.create', 'event', (string)$eventId, [
            'booking_type_id' => $bt['id'], 'slug' => $bt['slug'], 'proposal_id' => $proposalId,
        ], $clientIp, $db);
        $db->exec('COMMIT');
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->exec('ROLLBACK');
        }
        if ($ex instanceof CalDetailedException && $ex->errorCode === 'booking.slot_taken') {
            $ex->details = ['nearest_slots' => calBookingNearestSlots($bt, $startTs, $now, $hostTz, $db)];
        }
        throw $ex;
    }

    $view = calBookingSlotView($startUtc, $endUtc, $hostTz, $guestTz);
    return [
        'booking' => [
            'status' => $approval ? 'pending_approval' : 'confirmed',
            'requires_approval' => $approval,
            'title' => $bt['title'],
            'slug' => $bt['slug'],
            'start_utc' => $startUtc,
            'end_utc' => $endUtc,
            'guest_name' => $name,
            'guest_email' => $email,
            'location_type' => $bt['location_type'],
            'location_value' => $bt['location_value'],
            'host_time' => ['timezone' => $hostTz, 'start' => $view['host_start'], 'end' => $view['host_end']],
            'guest_time' => ['timezone' => $guestTz, 'start' => $view['guest_start'], 'end' => $view['guest_end']],
        ],
        'event' => [
            'id' => $eventId, 'uid' => $uid, 'title' => $event['title'], 'start_utc' => $startUtc, 'end_utc' => $endUtc,
            'status' => $event['status'],
        ],
        'proposal' => $proposalId === null ? null : ['id' => $proposalId, 'status' => 'pending', 'expires_at' => $expiresAt],
        'ics' => $ics,
        'ics_filename' => 'booking-' . $bt['slug'] . '-' . gmdate('Ymd\THis\Z', $startTs) . '.ics',
    ];
}

// ---------------------------------------------------------------------------------------------
// Public API plumbing
// ---------------------------------------------------------------------------------------------

/** Client IP for rate limiting: the socket address only (forwarded headers are spoofable). */
function calBookingClientIp(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : 'unknown';
}

/** Strict headers for unauthenticated endpoints (no CORS grants: same-origin only). */
function calBookingPublicHeaders(): void
{
    calSendSecurityHeaders(true);
    if (!headers_sent()) {
        header('Cross-Origin-Resource-Policy: same-origin');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    }
}

/** Error mapper for public endpoints: adds Retry-After and `nearest_slots`. */
function calBookingApiHandleException(Throwable $e): void
{
    if ($e instanceof CalDetailedException) {
        $extra = isset($e->details['nearest_slots']) ? ['nearest_slots' => $e->details['nearest_slots']] : [];
        $body = array_merge([
            'success' => false,
            'error' => $e->getMessage(),
            'error_object' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details],
        ], $extra);
        calJsonResponse($body, $e->status, $e->headers);
        return;
    }
    calApiHandleException($e);
}
