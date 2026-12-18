<?php
// Sanctum Calendar - availability schedules, unified free/busy and the open-slot finder (P3-1).
//
// Conventions
//  - day_of_week: 0 = Sunday .. 6 = Saturday (names sun..sat / mon..sun are accepted on input and normalised).
//  - Schedule rules are stored as a list of weekly windows  [{day:int, start:'HH:MM', end:'HH:MM'}]  ('24:00' allowed as end).
//  - Overrides are stored as a map {'YYYY-MM-DD': [] | [{start,end}]}; [] means "day off", windows replace the weekly rule.
//  - All instants are UTC ISO-8601 'Y-m-d\TH:i:s\Z'; schedule windows are expanded in the schedule's IANA timezone.
//  - Free/busy output never carries titles, descriptions or attendees unless `detail_access` is passed explicitly.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/events.php';

const CAL_AVAIL_DAY_NAMES = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
const CAL_AVAIL_MAX_RANGE_DAYS = 366;

// ---------------------------------------------------------------------------------------------
// Validation / normalisation helpers
// ---------------------------------------------------------------------------------------------

function calAvailParseDay(mixed $day): int
{
    if (is_int($day) || (is_string($day) && preg_match('/^[0-6]$/', $day))) {
        $d = (int)$day;
        if ($d >= 0 && $d <= 6) {
            return $d;
        }
    }
    if (is_string($day)) {
        $i = array_search(substr(strtolower(trim($day)), 0, 3), CAL_AVAIL_DAY_NAMES, true);
        if ($i !== false && strlen(trim($day)) >= 3) {
            return (int)$i;
        }
    }
    throw new InvalidArgumentException('day must be 0..6 (0 = Sunday) or mon..sun.');
}

function calAvailParseTime(mixed $t, bool $isEnd): int
{
    if (is_string($t) && preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $m)) {
        return (int)$m[1] * 60 + (int)$m[2];
    }
    if ($isEnd && $t === '24:00') {
        return 1440;
    }
    throw new InvalidArgumentException('start and end must be HH:MM (24h).');
}

function calAvailFmtTime(int $minutes): string
{
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

/** @return array{0:string,1:string} normalised [start, end] */
function calAvailValidateWindow(mixed $w): array
{
    if (!is_array($w)) {
        throw new InvalidArgumentException('Each availability window must be an object with start and end.');
    }
    $s = calAvailParseTime($w['start'] ?? null, false);
    $e = calAvailParseTime($w['end'] ?? null, true);
    if ($s >= $e) {
        throw new InvalidArgumentException('Availability window start must be before end.');
    }
    return [calAvailFmtTime($s), calAvailFmtTime($e)];
}

/**
 * Accepts a list [{day|day_of_week, start, end}] or a map {mon:[{start,end}], 1:[...]}.
 *
 * @return list<array{day:int,start:string,end:string}> sorted by day then start
 */
function calAvailNormalizeRules(mixed $rules): array
{
    if ($rules === null || $rules === '') {
        return [];
    }
    if (!is_array($rules)) {
        throw new InvalidArgumentException('rules must be a list of weekly windows.');
    }
    $out = [];
    foreach ($rules as $k => $v) {
        if (!is_array($v)) {
            throw new InvalidArgumentException('Each availability window must be an object with day, start and end.');
        }
        if (array_key_exists('start', $v) || array_key_exists('end', $v) || array_key_exists('day', $v) || array_key_exists('day_of_week', $v)) {
            // list form: {day, start, end}
            [$s, $e] = calAvailValidateWindow($v);
            $out[] = ['day' => calAvailParseDay($v['day'] ?? $v['day_of_week'] ?? null), 'start' => $s, 'end' => $e];
            continue;
        }
        // map form: day => [windows]
        $day = calAvailParseDay($k);
        foreach ($v as $w) {
            [$s, $e] = calAvailValidateWindow($w);
            $out[] = ['day' => $day, 'start' => $s, 'end' => $e];
        }
    }
    if (count($out) > 200) {
        throw new InvalidArgumentException('Too many availability windows (max 200).');
    }
    usort($out, static fn(array $a, array $b): int => [$a['day'], $a['start'], $a['end']] <=> [$b['day'], $b['start'], $b['end']]);
    return $out;
}

/**
 * @return array<string,list<array{start:string,end:string}>> date => windows ([] = day off)
 */
function calAvailNormalizeOverrides(mixed $overrides): array
{
    if ($overrides === null || $overrides === '' || $overrides === []) {
        return [];
    }
    if (!is_array($overrides) || array_is_list($overrides)) {
        throw new InvalidArgumentException('overrides must be an object of YYYY-MM-DD => [] | [{start,end}].');
    }
    if (count($overrides) > 800) {
        throw new InvalidArgumentException('Too many date overrides (max 800).');
    }
    $out = [];
    foreach ($overrides as $date => $windows) {
        $date = (string)$date;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('Override keys must be valid YYYY-MM-DD dates.');
        }
        if (!is_array($windows)) {
            throw new InvalidArgumentException('Override values must be a list of windows ([] for a day off).');
        }
        $list = [];
        foreach ($windows as $w) {
            [$s, $e] = calAvailValidateWindow($w);
            $list[] = ['start' => $s, 'end' => $e];
        }
        $out[$date] = $list;
    }
    ksort($out);
    return $out;
}

/** Accept an already-decoded structure or a JSON string. */
function calAvailDecodeInput(mixed $v, string $what): mixed
{
    if (is_string($v)) {
        $d = json_decode($v, true);
        if ($d === null && trim($v) !== 'null') {
            throw new InvalidArgumentException("$what is not valid JSON.");
        }
        return $d;
    }
    return $v;
}

/** @return list<array{day:int,start:string,end:string}> */
function calAvailDefaultRules(): array
{
    $out = [];
    foreach ([1, 2, 3, 4, 5] as $d) {
        $out[] = ['day' => $d, 'start' => '09:00', 'end' => '17:00'];
    }
    return $out;
}

// ---------------------------------------------------------------------------------------------
// Schedules CRUD
// ---------------------------------------------------------------------------------------------

/** @return array<string,mixed> */
function calAvailFormatSchedule(array $r): array
{
    try {
        $rules = calAvailNormalizeRules(json_decode((string)$r['rules_json'], true));
    } catch (InvalidArgumentException) {
        $rules = [];
    }
    try {
        $overrides = calAvailNormalizeOverrides(json_decode((string)$r['overrides_json'], true));
    } catch (InvalidArgumentException) {
        $overrides = [];
    }
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'name' => (string)$r['name'],
        'timezone' => (string)$r['timezone'],
        'rules' => $rules,
        'overrides' => $overrides,
        'is_default' => (bool)$r['is_default'],
        'is_fallback' => false,
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** JSON-safe copy (empty overrides must serialise as {}). @return array<string,mixed> */
function calAvailabilityToApi(array $schedule): array
{
    $schedule['overrides'] = $schedule['overrides'] === [] ? new stdClass() : $schedule['overrides'];
    return $schedule;
}

/** @return list<array<string,mixed>> default first, then by name */
function calListAvailabilitySchedules(int $userId, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT * FROM availability_schedules WHERE owner_user_id = :o ORDER BY is_default DESC, name COLLATE NOCASE ASC, id ASC');
    $stmt->execute([':o' => $userId]);
    return array_map('calAvailFormatSchedule', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function calGetAvailabilitySchedule(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT * FROM availability_schedules WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : calAvailFormatSchedule($r);
}

/** The user's default schedule; falls back to the first schedule, then to Mon-Fri 09:00-17:00 in the user's timezone. */
function calGetDefaultAvailabilitySchedule(int $userId, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $list = calListAvailabilitySchedules($userId, $db);
    if ($list !== []) {
        return $list[0];
    }
    $user = calGetUserById($userId, $db);
    $tz = $user !== null && calIsValidTimezone((string)$user['timezone']) ? (string)$user['timezone'] : 'UTC';
    return [
        'id' => null,
        'owner_user_id' => $userId,
        'name' => 'Default (Mon-Fri 09:00-17:00)',
        'timezone' => $tz,
        'rules' => calAvailDefaultRules(),
        'overrides' => [],
        'is_default' => true,
        'is_fallback' => true,
        'created_at' => calUtcNow(),
        'updated_at' => calUtcNow(),
    ];
}

/**
 * Create (no `id`) or update (`id` owned by $userId) a schedule. Accepts rules/rules_json and overrides/overrides_json.
 * Updates are partial: omitted fields keep their stored value.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function calSaveAvailabilitySchedule(int $userId, array $data, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $user = calGetUserById($userId, $db);
    if ($user === null) {
        throw new CalDomainException('user.not_found', 'User not found.', 404);
    }
    $id = isset($data['id']) && $data['id'] !== '' ? (int)$data['id'] : 0;
    $existing = null;
    if ($id > 0) {
        $existing = calGetAvailabilitySchedule($id, $db);
        if ($existing === null || $existing['owner_user_id'] !== $userId) {
            throw new CalDomainException('availability.not_found', 'Availability schedule not found.', 404);
        }
    }

    $name = array_key_exists('name', $data) ? trim((string)$data['name']) : ($existing['name'] ?? '');
    if ($name === '' || mb_strlen($name) > 100) {
        throw new InvalidArgumentException('name is required (max 100 characters).');
    }
    $tz = calValidateTimezoneValue(array_key_exists('timezone', $data) ? $data['timezone'] : ($existing['timezone'] ?? $user['timezone']));

    $rules = $existing['rules'] ?? calAvailDefaultRules();
    foreach (['rules', 'rules_json'] as $k) {
        if (array_key_exists($k, $data)) {
            $rules = calAvailNormalizeRules(calAvailDecodeInput($data[$k], $k));
        }
    }
    $overrides = $existing['overrides'] ?? [];
    foreach (['overrides', 'overrides_json'] as $k) {
        if (array_key_exists($k, $data)) {
            $overrides = calAvailNormalizeOverrides(calAvailDecodeInput($data[$k], $k));
        }
    }

    $count = $db->prepare('SELECT COUNT(*) FROM availability_schedules WHERE owner_user_id = :o');
    $count->execute([':o' => $userId]);
    $isFirst = (int)$count->fetchColumn() === ($existing === null ? 0 : 1);
    $isDefault = $existing['is_default'] ?? false;
    if (array_key_exists('is_default', $data)) {
        $want = filter_var($data['is_default'], FILTER_VALIDATE_BOOLEAN);
        if (!$want && $isDefault) {
            throw new CalDomainException('availability.default_required', 'Make another schedule the default instead of unsetting this one.', 409);
        }
        $isDefault = $want;
    }
    $isDefault = $isDefault || $isFirst;

    $rulesJson = json_encode($rules);
    $overridesJson = $overrides === [] ? '[]' : json_encode($overrides);
    $now = calUtcNow();
    $db->beginTransaction();
    try {
        if ($isDefault) {
            $db->prepare('UPDATE availability_schedules SET is_default = 0 WHERE owner_user_id = :o AND id != :id')
                ->execute([':o' => $userId, ':id' => $id]);
        }
        if ($existing === null) {
            $db->prepare(
                'INSERT INTO availability_schedules (owner_user_id, name, timezone, rules_json, overrides_json, is_default, created_at, updated_at)
                 VALUES (:o, :n, :tz, :r, :ov, :d, :t, :t)'
            )->execute([':o' => $userId, ':n' => $name, ':tz' => $tz, ':r' => $rulesJson, ':ov' => $overridesJson, ':d' => $isDefault ? 1 : 0, ':t' => $now]);
            $id = (int)$db->lastInsertId();
        } else {
            $db->prepare(
                'UPDATE availability_schedules SET name = :n, timezone = :tz, rules_json = :r, overrides_json = :ov, is_default = :d, updated_at = :t WHERE id = :id'
            )->execute([':n' => $name, ':tz' => $tz, ':r' => $rulesJson, ':ov' => $overridesJson, ':d' => $isDefault ? 1 : 0, ':t' => $now, ':id' => $id]);
        }
        calRecordAudit($userId, $existing === null ? 'availability.create' : 'availability.update', 'availability_schedule', (string)$id, [
            'name' => $name, 'timezone' => $tz, 'windows' => count($rules), 'overrides' => count($overrides), 'is_default' => $isDefault,
        ], null, $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetAvailabilitySchedule($id, $db);
}

/** Delete an owned schedule. Returns false when it does not exist / is not owned. Promotes another schedule if the default goes. */
function calDeleteAvailabilitySchedule(int $id, int $userId, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    $s = calGetAvailabilitySchedule($id, $db);
    if ($s === null || $s['owner_user_id'] !== $userId) {
        return false;
    }
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM availability_schedules WHERE id = :id')->execute([':id' => $id]);
        if ($s['is_default']) {
            $db->prepare(
                'UPDATE availability_schedules SET is_default = 1 WHERE id = (SELECT id FROM availability_schedules WHERE owner_user_id = :o ORDER BY id ASC LIMIT 1)'
            )->execute([':o' => $userId]);
        }
        calRecordAudit($userId, 'availability.delete', 'availability_schedule', (string)$id, ['name' => $s['name']], null, $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return true;
}

/**
 * Whose availability may $actor read / write? Defaults to the actor; other users go through the calendar
 * authorization hook (owner or human admin today; P3-2 layers agent policies there).
 */
function calAvailabilityTargetUserId(array $actor, mixed $requested, string $level = 'read'): int
{
    if ($requested === null || $requested === '' || (int)$requested === (int)$actor['id']) {
        return (int)$actor['id'];
    }
    $target = (int)$requested;
    if ($target > 0 && ($actor['account_type'] ?? '') === 'agent') {
        require_once __DIR__ . '/agent_policies.php';
        if ($level === 'write') {
            throw new CalDomainException('policy.insufficient_permission', 'Agents may not change availability schedules.', 403);
        }
        calAssertAgentCan($actor, $target, $level === 'freebusy' ? 'freebusy' : 'read_events');
        return $target;
    }
    if ($target <= 0 || !calCanAccessCalendar($actor, ['owner_user_id' => $target], $level)) {
        throw new CalDomainException('auth.forbidden', 'You may not access that user\'s availability.', 403);
    }
    return $target;
}

// ---------------------------------------------------------------------------------------------
// Interval arithmetic (unix-second pairs)
// ---------------------------------------------------------------------------------------------

/**
 * @param list<array{0:int,1:int}> $iv
 * @return list<array{0:int,1:int}> sorted, overlapping/touching intervals merged
 */
function calAvailMerge(array $iv): array
{
    usort($iv, static fn(array $a, array $b): int => $a <=> $b);
    $out = [];
    foreach ($iv as [$s, $e]) {
        if ($e <= $s) {
            continue;
        }
        $n = count($out);
        if ($n > 0 && $s <= $out[$n - 1][1]) {
            $out[$n - 1][1] = max($out[$n - 1][1], $e);
        } else {
            $out[] = [$s, $e];
        }
    }
    return $out;
}

function calAvailTs(string $iso): int
{
    return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->getTimestamp();
}

function calAvailIso(int $ts): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $ts);
}

/** Strictly validate an ISO instant param and return the normalised UTC string. */
function calAvailInstant(mixed $v, string $field): string
{
    if (!is_string($v) || trim($v) === '') {
        throw new InvalidArgumentException("$field is required (ISO-8601).");
    }
    $iso = calNormalizeIsoUtc($v);
    if ($iso === null) {
        throw new InvalidArgumentException("$field is not a valid ISO-8601 date/time.");
    }
    return $iso;
}

function calAvailIntParam(array $a, string $key, int $default, int $min, int $max): int
{
    if (!array_key_exists($key, $a) || $a[$key] === null || $a[$key] === '') {
        return $default;
    }
    if (!is_numeric($a[$key]) || (int)$a[$key] != $a[$key]) {
        throw new InvalidArgumentException("$key must be an integer.");
    }
    $n = (int)$a[$key];
    if ($n < $min || $n > $max) {
        throw new InvalidArgumentException("$key must be between $min and $max.");
    }
    return $n;
}

function calAvailRange(string $startUtc, string $endUtc): array
{
    $s = calAvailInstant($startUtc, 'start_utc');
    $e = calAvailInstant($endUtc, 'end_utc');
    if ($s >= $e) {
        throw new InvalidArgumentException('start_utc must be before end_utc.');
    }
    if (calAvailTs($e) - calAvailTs($s) > CAL_AVAIL_MAX_RANGE_DAYS * 86400) {
        throw new InvalidArgumentException('The requested range may not exceed ' . CAL_AVAIL_MAX_RANGE_DAYS . ' days.');
    }
    return [$s, $e];
}

// ---------------------------------------------------------------------------------------------
// Unified free/busy
// ---------------------------------------------------------------------------------------------

/**
 * Merge every busy source for $userId over [startUtc, endUtc).
 *
 * Options: calendar_ids[], buffer_before_min, buffer_after_min (grow each busy block), include_sources (bool),
 *          detail_access (bool, default false: sources carry NO titles/descriptions/attendees), ignore_expired_holds
 *          (default true), include_external (default true), now_utc.
 *
 * @param array<string,mixed> $options
 * @return array{busy:list<array{start_utc:string,end_utc:string}>,sources?:list<array<string,mixed>>}
 */
function calComputeBusyBlocks(int $userId, string $startUtc, string $endUtc, array $options = [], ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    [$rs, $re] = calAvailRange($startUtc, $endUtc);
    $before = calAvailIntParam($options, 'buffer_before_min', 0, 0, 1440);
    $after = calAvailIntParam($options, 'buffer_after_min', 0, 0, 1440);
    $detail = filter_var($options['detail_access'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $withSources = filter_var($options['include_sources'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $ignoreExpired = !array_key_exists('ignore_expired_holds', $options) || filter_var($options['ignore_expired_holds'], FILTER_VALIDATE_BOOLEAN);
    $withExternal = !array_key_exists('include_external', $options) || filter_var($options['include_external'], FILTER_VALIDATE_BOOLEAN);
    $now = isset($options['now_utc']) ? calAvailInstant($options['now_utc'], 'now_utc') : calUtcNow();

    $rsTs = calAvailTs($rs);
    $reTs = calAvailTs($re);
    $lookStart = calAvailIso($rsTs - $after * 60);
    $lookEnd = calAvailIso($reTs + $before * 60);

    /** @var list<array<string,mixed>> $sources */
    $sources = [];
    $intervals = [];

    // 1) internal events on the owner's calendars
    $cals = $db->prepare('SELECT id, include_in_freebusy FROM calendars WHERE owner_user_id = :o AND archived_at IS NULL');
    $cals->execute([':o' => $userId]);
    $calFlags = [];
    foreach ($cals->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $calFlags[(int)$c['id']] = (bool)$c['include_in_freebusy'];
    }
    if (!empty($options['calendar_ids'])) {
        $wanted = array_map('intval', (array)$options['calendar_ids']);
        $calIds = array_values(array_filter($wanted, static fn(int $id): bool => isset($calFlags[$id])));
    } else {
        $calIds = array_keys(array_filter($calFlags));
    }
    $events = $calIds === [] ? [] : calListEventsInRange(
        ['start_utc' => $lookStart, 'end_utc' => $lookEnd, 'calendar_ids' => $calIds, 'owner_user_id' => $userId],
        $db
    );
    $events = array_values(array_filter($events, static fn(array $e): bool => $e['transparency'] === 'opaque' && $e['status'] !== 'cancelled'));

    $expiredHolds = [];
    if ($ignoreExpired) {
        $tentative = array_values(array_unique(array_map(
            static fn(array $e): int => (int)$e['id'],
            array_filter($events, static fn(array $e): bool => $e['status'] === 'tentative')
        )));
        if ($tentative !== []) {
            $in = implode(',', $tentative);
            $stmt = $db->prepare(
                "SELECT DISTINCT hold_event_id FROM proposals
                 WHERE hold_event_id IN ($in) AND expires_at IS NOT NULL AND expires_at <= :now AND status != 'approved'"
            );
            $stmt->execute([':now' => $now]);
            $expiredHolds = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
    }
    foreach ($events as $e) {
        if ($e['status'] === 'tentative' && isset($expiredHolds[(int)$e['id']])) {
            continue;
        }
        $s = calAvailTs($e['start_utc']);
        $en = calAvailTs($e['end_utc']);
        $intervals[] = [$s - $before * 60, $en + $after * 60];
        if ($withSources) {
            $src = ['source' => 'event', 'status' => $e['status'], 'start_utc' => $e['start_utc'], 'end_utc' => $e['end_utc']];
            if ($detail) {
                $src += ['event_id' => $e['id'], 'calendar_id' => $e['calendar_id'], 'title' => $e['title']];
            }
            $sources[] = $src;
        }
    }

    // 2) external .ics busy blocks
    if ($withExternal) {
        $stmt = $db->prepare(
            "SELECT b.starts_at, b.ends_at, b.summary, b.feed_id FROM external_busy_blocks b
             JOIN external_feeds f ON f.id = b.feed_id
             WHERE f.owner_user_id = :u AND f.is_active = 1 AND f.include_in_freebusy = 1
               AND LOWER(b.transparency) = 'opaque' AND b.starts_at < :le AND b.ends_at > :ls
             ORDER BY b.starts_at ASC, b.id ASC"
        );
        $stmt->execute([':u' => $userId, ':ls' => $lookStart, ':le' => $lookEnd]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $bs = calNormalizeIsoUtc((string)$b['starts_at']);
            $be = calNormalizeIsoUtc((string)$b['ends_at']);
            if ($bs === null || $be === null || $bs >= $be) {
                continue;
            }
            $intervals[] = [calAvailTs($bs) - $before * 60, calAvailTs($be) + $after * 60];
            if ($withSources) {
                $src = ['source' => 'external', 'start_utc' => $bs, 'end_utc' => $be];
                if ($detail) {
                    $src += ['feed_id' => (int)$b['feed_id'], 'title' => $b['summary']];
                }
                $sources[] = $src;
            }
        }
    }

    // 3) merge, then clip to the requested window
    $busy = [];
    foreach (calAvailMerge($intervals) as [$s, $e]) {
        $s = max($s, $rsTs);
        $e = min($e, $reTs);
        if ($s < $e) {
            $busy[] = ['start_utc' => calAvailIso($s), 'end_utc' => calAvailIso($e)];
        }
    }
    $result = ['busy' => $busy];
    if ($withSources) {
        usort($sources, static fn(array $a, array $b): int => [$a['start_utc'], $a['source']] <=> [$b['start_utc'], $b['source']]);
        $result['sources'] = $sources;
    }
    return $result;
}

// ---------------------------------------------------------------------------------------------
// Slot finder
// ---------------------------------------------------------------------------------------------

/** Load the schedule to use: explicit id (must be owned), else the user's default / fallback. */
function calAvailResolveSchedule(int $userId, mixed $scheduleId, PDO $db): array
{
    if ($scheduleId === null || $scheduleId === '') {
        return calGetDefaultAvailabilitySchedule($userId, $db);
    }
    $s = calGetAvailabilitySchedule((int)$scheduleId, $db);
    if ($s === null || $s['owner_user_id'] !== $userId) {
        throw new CalDomainException('availability.not_found', 'Availability schedule not found.', 404);
    }
    return $s;
}

/**
 * Expand a schedule into concrete UTC windows (DST-safe: each local day is resolved in the schedule's zone).
 * Windows are NOT clipped to the range; every window touching [startTs, endTs) is returned, merged per overlap.
 *
 * @return list<array{0:int,1:int}>
 */
function calAvailExpandWindows(array $schedule, int $startTs, int $endTs): array
{
    $zone = new DateTimeZone($schedule['timezone']);
    $byDay = [];
    foreach ($schedule['rules'] as $r) {
        $byDay[$r['day']][] = [$r['start'], $r['end']];
    }
    $day = (new DateTimeImmutable('@' . ($startTs - 86400)))->setTimezone($zone)->setTime(0, 0);
    $last = (new DateTimeImmutable('@' . ($endTs + 86400)))->setTimezone($zone);
    $out = [];
    while ($day <= $last) {
        $date = $day->format('Y-m-d');
        if (array_key_exists($date, $schedule['overrides'])) {
            $wins = array_map(static fn(array $w): array => [$w['start'], $w['end']], $schedule['overrides'][$date]);
        } else {
            $wins = $byDay[(int)$day->format('w')] ?? [];
        }
        foreach ($wins as [$s, $e]) {
            $startLocal = new DateTimeImmutable($date . ' ' . $s . ':00', $zone);
            $endLocal = $e === '24:00'
                ? $day->modify('+1 day')->setTime(0, 0)
                : new DateTimeImmutable($date . ' ' . $e . ':00', $zone);
            $ws = $startLocal->getTimestamp();
            $we = $endLocal->getTimestamp();
            if ($we > $ws && $we > $startTs && $ws < $endTs) {
                $out[] = [$ws, $we];
            }
        }
        $day = $day->modify('+1 day')->setTime(0, 0);
    }
    return calAvailMerge($out);
}

/**
 * Find open candidate slots. Params: start_utc, end_utc, duration_minutes (30; 5..480), step_minutes (15; 5..480),
 * schedule_id, min_notice_minutes, buffer_before_minutes, buffer_after_minutes, calendar_ids, max_slots (200; 1..1000), now_utc.
 * Slots are aligned to step_minutes from the start of each schedule window.
 *
 * @param array<string,mixed> $params
 * @return list<array{start_utc:string,end_utc:string,local_start:string,local_end:string,timezone:string}>
 */
function calFindOpenSlots(int $userId, array $params, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    [$rs, $re] = calAvailRange((string)($params['start_utc'] ?? ''), (string)($params['end_utc'] ?? ''));
    $duration = calAvailIntParam($params, 'duration_minutes', 30, 5, 480);
    $step = calAvailIntParam($params, 'step_minutes', 15, 5, 480);
    $notice = calAvailIntParam($params, 'min_notice_minutes', 0, 0, 525600);
    $bBefore = calAvailIntParam($params, 'buffer_before_minutes', 0, 0, 1440);
    $bAfter = calAvailIntParam($params, 'buffer_after_minutes', 0, 0, 1440);
    $max = calAvailIntParam($params, 'max_slots', 200, 1, 1000);
    $now = isset($params['now_utc']) && $params['now_utc'] !== '' ? calAvailInstant($params['now_utc'], 'now_utc') : calUtcNow();
    $schedule = calAvailResolveSchedule($userId, $params['schedule_id'] ?? null, $db);

    $rsTs = calAvailTs($rs);
    $reTs = calAvailTs($re);
    $floor = max($rsTs, calAvailTs($now) + $notice * 60);

    // A slot needs [start - before, end + after] free, so busy blocks grow by `after` ahead of them and `before` behind them.
    $busyOpts = ['buffer_before_min' => $bAfter, 'buffer_after_min' => $bBefore, 'now_utc' => $now];
    if (!empty($params['calendar_ids'])) {
        $busyOpts['calendar_ids'] = $params['calendar_ids'];
    }
    $busy = array_map(
        static fn(array $b): array => [calAvailTs($b['start_utc']), calAvailTs($b['end_utc'])],
        calComputeBusyBlocks($userId, $rs, $re, $busyOpts, $db)['busy']
    );

    $zone = new DateTimeZone($schedule['timezone']);
    $fmt = 'Y-m-d\TH:i:sP';
    $durS = $duration * 60;
    $stepS = $step * 60;
    $slots = [];
    $bi = 0;
    $nb = count($busy);
    foreach (calAvailExpandWindows($schedule, $rsTs, $reTs) as [$ws, $we]) {
        $first = $ws + (int)ceil(max(0, $floor - $ws) / $stepS) * $stepS;
        for ($s = $first; $s + $durS <= $we && $s + $durS <= $reTs; $s += $stepS) {
            $e = $s + $durS;
            while ($bi < $nb && $busy[$bi][1] <= $s) {
                $bi++;
            }
            if ($bi < $nb && $busy[$bi][0] < $e) {
                continue;
            }
            $slots[] = [
                'start_utc' => calAvailIso($s),
                'end_utc' => calAvailIso($e),
                'local_start' => (new DateTimeImmutable('@' . $s))->setTimezone($zone)->format($fmt),
                'local_end' => (new DateTimeImmutable('@' . $e))->setTimezone($zone)->format($fmt),
                'timezone' => $schedule['timezone'],
            ];
            if (count($slots) >= $max) {
                return $slots;
            }
        }
    }
    return $slots;
}

/**
 * Is [startUtc, endUtc) free for $userId? Options: buffer_before_minutes, buffer_after_minutes, calendar_ids, now_utc,
 * min_notice_minutes (checked when > 0), enforce_schedule (bool) / schedule_id (implies enforce).
 * Conflict entries carry only times/types - never event details.
 *
 * @param array<string,mixed> $options
 * @return array{available:bool,conflicts:list<array<string,mixed>>}
 */
function calIsSlotAvailable(int $userId, string $startUtc, string $endUtc, array $options = [], ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    [$s, $e] = calAvailRange($startUtc, $endUtc);
    $bBefore = calAvailIntParam($options, 'buffer_before_minutes', 0, 0, 1440);
    $bAfter = calAvailIntParam($options, 'buffer_after_minutes', 0, 0, 1440);
    $notice = calAvailIntParam($options, 'min_notice_minutes', 0, 0, 525600);
    $now = isset($options['now_utc']) && $options['now_utc'] !== '' ? calAvailInstant($options['now_utc'], 'now_utc') : calUtcNow();
    $conflicts = [];

    $busyOpts = ['buffer_before_min' => $bAfter, 'buffer_after_min' => $bBefore, 'now_utc' => $now];
    if (!empty($options['calendar_ids'])) {
        $busyOpts['calendar_ids'] = $options['calendar_ids'];
    }
    foreach (calComputeBusyBlocks($userId, $s, $e, $busyOpts, $db)['busy'] as $b) {
        $conflicts[] = ['type' => 'busy', 'start_utc' => $b['start_utc'], 'end_utc' => $b['end_utc']];
    }

    if ($notice > 0 && calAvailTs($s) < calAvailTs($now) + $notice * 60) {
        $conflicts[] = ['type' => 'min_notice', 'earliest_start_utc' => calAvailIso(calAvailTs($now) + $notice * 60)];
    }

    $enforce = filter_var($options['enforce_schedule'] ?? false, FILTER_VALIDATE_BOOLEAN)
        || (isset($options['schedule_id']) && $options['schedule_id'] !== '');
    if ($enforce) {
        $schedule = calAvailResolveSchedule($userId, $options['schedule_id'] ?? null, $db);
        $sTs = calAvailTs($s);
        $eTs = calAvailTs($e);
        $inside = false;
        foreach (calAvailExpandWindows($schedule, $sTs, $eTs) as [$ws, $we]) {
            if ($ws <= $sTs && $we >= $eTs) {
                $inside = true;
                break;
            }
        }
        if (!$inside) {
            $conflicts[] = ['type' => 'outside_schedule', 'schedule_id' => $schedule['id'], 'timezone' => $schedule['timezone']];
        }
    }
    return ['available' => $conflicts === [], 'conflicts' => $conflicts];
}
