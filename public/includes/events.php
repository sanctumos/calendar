<?php
// Sanctum Calendar - events + attendees CRUD, range expansion, search, optimistic locking.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/rrule.php';
require_once __DIR__ . '/calendars.php';

/** Thrown by calUpdateEvent when `expected_version` no longer matches. API layer answers HTTP 409. */
class CalVersionConflictException extends RuntimeException
{
    /** @param array<string,mixed> $currentEvent */
    public function __construct(public array $currentEvent, public int $expectedVersion)
    {
        parent::__construct('Event version conflict.');
    }
}

const CAL_EVENT_STATUSES = ['confirmed', 'tentative', 'cancelled'];
const CAL_EVENT_TRANSPARENCY = ['opaque', 'transparent'];
const CAL_ATTENDEE_ROLES = ['organizer', 'required', 'optional'];
const CAL_ATTENDEE_RESPONSES = ['needs_action', 'accepted', 'declined', 'tentative'];

function calEventIso(mixed $value, string $field, bool $dateOnlyInTz = false, string $tz = 'UTC'): string
{
    if (!is_string($value) || trim($value) === '') {
        throw new InvalidArgumentException("$field is required (ISO-8601).");
    }
    $iso = calNormalizeIsoUtc($value, $dateOnlyInTz && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($value)) ? $tz : 'UTC');
    if ($iso === null) {
        throw new InvalidArgumentException("$field is not a valid ISO-8601 date/time.");
    }
    return $iso;
}

function calEventOptionalText(mixed $v, string $field, int $max): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (!is_scalar($v) || mb_strlen((string)$v) > $max) {
        throw new InvalidArgumentException("$field must be text (max $max characters).");
    }
    return (string)$v;
}

/** @return list<array{name:?string,email:string,role:string,response_status:string,crm_contact_ref:?string}> */
function calNormalizeAttendees(mixed $list): array
{
    if (!is_array($list)) {
        throw new InvalidArgumentException('attendees must be a list.');
    }
    $out = [];
    foreach ($list as $a) {
        if (!is_array($a)) {
            throw new InvalidArgumentException('Each attendee must be an object.');
        }
        $email = strtolower(trim((string)($a['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Attendee email is invalid.');
        }
        $role = $a['role'] ?? 'required';
        $resp = $a['response_status'] ?? $a['rsvp_status'] ?? 'needs_action';
        if (!in_array($role, CAL_ATTENDEE_ROLES, true)) {
            throw new InvalidArgumentException('Attendee role must be organizer, required, or optional.');
        }
        if (!in_array($resp, CAL_ATTENDEE_RESPONSES, true)) {
            throw new InvalidArgumentException('Attendee response_status must be needs_action, accepted, declined, or tentative.');
        }
        $out[$email] = [
            'name' => calEventOptionalText($a['name'] ?? null, 'attendee name', 200),
            'email' => $email,
            'role' => $role,
            'response_status' => $resp,
            'crm_contact_ref' => calEventOptionalText($a['crm_contact_ref'] ?? null, 'crm_contact_ref', 200),
        ];
    }
    return array_values($out);
}

function calStoreAttendees(PDO $db, int $eventId, array $attendees): void
{
    $db->prepare('DELETE FROM event_attendees WHERE event_id = :e')->execute([':e' => $eventId]);
    $ins = $db->prepare(
        'INSERT INTO event_attendees (event_id, name, email, role, rsvp_status, crm_contact_ref, created_at)
         VALUES (:e, :n, :em, :r, :s, :c, :t)'
    );
    foreach ($attendees as $a) {
        $ins->execute([
            ':e' => $eventId, ':n' => $a['name'], ':em' => $a['email'], ':r' => $a['role'],
            ':s' => $a['response_status'], ':c' => $a['crm_contact_ref'], ':t' => calUtcNow(),
        ]);
    }
}

/**
 * @param list<int> $eventIds
 * @return array<int,list<array<string,mixed>>>
 */
function calLoadAttendees(PDO $db, array $eventIds): array
{
    $by = [];
    if (!$eventIds) {
        return $by;
    }
    $in = implode(',', array_map('intval', $eventIds));
    foreach ($db->query("SELECT * FROM event_attendees WHERE event_id IN ($in) ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $by[(int)$r['event_id']][] = [
            'id' => (int)$r['id'],
            'name' => $r['name'],
            'email' => $r['email'],
            'role' => $r['role'],
            'response_status' => $r['rsvp_status'],
            'crm_contact_ref' => $r['crm_contact_ref'],
        ];
    }
    return $by;
}

/** @return array<string,mixed> */
function calFormatEvent(array $r, ?array $attendees = null): array
{
    $ex = json_decode((string)$r['exdates_json'], true);
    $ref = $r['source_ref'] === null ? null : json_decode((string)$r['source_ref'], true);
    $e = [
        'id' => (int)$r['id'],
        'uid' => (string)$r['uid'],
        'calendar_id' => (int)$r['calendar_id'],
        'title' => (string)$r['title'],
        'description' => $r['description'],
        'location' => $r['location'],
        'meeting_url' => $r['meeting_url'],
        'start_utc' => (string)$r['starts_at'],
        'end_utc' => (string)$r['ends_at'],
        'all_day' => (bool)$r['all_day'],
        'timezone' => (string)$r['timezone'],
        'rrule' => $r['rrule'],
        'exdates' => is_array($ex) ? $ex : [],
        'status' => (string)$r['status'],
        'transparency' => (string)$r['transparency'],
        'source_type' => (string)$r['source_type'],
        'source_ref_json' => $ref,
        'source_url' => $r['source_url'],
        'recurrence_parent_id' => $r['recurrence_parent_id'] === null ? null : (int)$r['recurrence_parent_id'],
        'recurrence_original_start_utc' => $r['recurrence_original_start_utc'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'updated_by_user_id' => (int)$r['updated_by_user_id'],
        'version' => (int)$r['version'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
    if ($attendees !== null) {
        $e['attendees'] = $attendees;
    }
    return $e;
}

function calGetEvent(int $id, bool $includeAttendees = true, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $stmt = $db->prepare('SELECT * FROM events WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($r === false) {
        return null;
    }
    return calFormatEvent($r, $includeAttendees ? (calLoadAttendees($db, [$id])[$id] ?? []) : null);
}

/**
 * Validate + normalise the event fields shared by create and update.
 *
 * @param array<string,mixed> $m merged field values (start_utc, end_utc, timezone, ... )
 * @return array<string,mixed>
 */
function calValidateEventFields(array $m, array $calendar): array
{
    $title = trim((string)($m['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 300) {
        throw new InvalidArgumentException('title is required (max 300 characters).');
    }
    $tz = calValidateTimezoneValue($m['timezone'] ?? $calendar['timezone']);
    $allDay = !empty($m['all_day']);
    $start = calEventIso($m['start_utc'] ?? null, 'start_utc', $allDay, $tz);
    $end = calEventIso($m['end_utc'] ?? null, 'end_utc', $allDay, $tz);
    if ($start >= $end) {
        throw new InvalidArgumentException('start_utc must be before end_utc.');
    }
    $status = $m['status'] ?? 'confirmed';
    if (!in_array($status, CAL_EVENT_STATUSES, true)) {
        throw new InvalidArgumentException('status must be confirmed, tentative, or cancelled.');
    }
    $transparency = $m['transparency'] ?? 'opaque';
    if (!in_array($transparency, CAL_EVENT_TRANSPARENCY, true)) {
        throw new InvalidArgumentException('transparency must be opaque or transparent.');
    }
    $rrule = $m['rrule'] ?? null;
    $rrule = ($rrule === null || trim((string)$rrule) === '') ? null : calRruleValidate((string)$rrule);
    if ($rrule !== null && !empty($m['recurrence_parent_id'])) {
        throw new InvalidArgumentException('An override instance cannot itself recur.');
    }
    $exdates = $m['exdates'] ?? [];
    if (!is_array($exdates)) {
        throw new InvalidArgumentException('exdates must be a list of timestamps.');
    }
    $normEx = [];
    foreach ($exdates as $x) {
        $n = is_string($x) ? calNormalizeIsoUtc($x, $tz) : null;
        if ($n === null) {
            throw new InvalidArgumentException('exdates must contain valid ISO-8601 timestamps.');
        }
        $normEx[$n] = true;
    }
    $sourceType = trim((string)($m['source_type'] ?? 'manual'));
    if ($sourceType === '' || mb_strlen($sourceType) > 50) {
        throw new InvalidArgumentException('source_type must be 1-50 characters.');
    }
    $ref = $m['source_ref_json'] ?? null;
    if ($ref !== null && !is_array($ref) && !is_string($ref) && !is_scalar($ref)) {
        throw new InvalidArgumentException('source_ref_json must be JSON-encodable.');
    }
    return [
        'title' => $title,
        'description' => calEventOptionalText($m['description'] ?? null, 'description', 20000),
        'location' => calEventOptionalText($m['location'] ?? null, 'location', 500),
        'meeting_url' => calEventOptionalText($m['meeting_url'] ?? null, 'meeting_url', 2000),
        'starts_at' => $start,
        'ends_at' => $end,
        'all_day' => $allDay ? 1 : 0,
        'timezone' => $tz,
        'rrule' => $rrule,
        'exdates_json' => json_encode(array_keys($normEx)),
        'status' => $status,
        'transparency' => $transparency,
        'source_type' => $sourceType,
        'source_ref' => $ref === null ? null : json_encode($ref, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'source_url' => calEventOptionalText($m['source_url'] ?? null, 'source_url', 2000),
    ];
}

function calActiveCalendarOrFail(int $calendarId, PDO $db): array
{
    $cal = calGetCalendar($calendarId, $db);
    if ($cal === null) {
        throw new CalDomainException('calendar.not_found', 'Calendar not found.', 404);
    }
    if ($cal['archived_at'] !== null) {
        throw new CalDomainException('calendar.archived', 'Calendar is archived.', 409);
    }
    return $cal;
}

/**
 * Create an event (optionally an override child via recurrence_parent_id + recurrence_original_start_utc).
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed> event incl. attendees
 */
function calCreateEvent(array $data, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $calendarId = (int)($data['calendar_id'] ?? 0);
    if ($calendarId <= 0) {
        throw new InvalidArgumentException('calendar_id is required.');
    }
    $cal = calActiveCalendarOrFail($calendarId, $db);
    $f = calValidateEventFields($data, $cal);
    $attendees = calNormalizeAttendees($data['attendees'] ?? []);

    $parentId = null;
    $origStart = null;
    if (!empty($data['recurrence_parent_id'])) {
        $parent = calGetEvent((int)$data['recurrence_parent_id'], false, $db);
        if ($parent === null || $parent['rrule'] === null || $parent['calendar_id'] !== $calendarId) {
            throw new InvalidArgumentException('recurrence_parent_id must reference a recurring event in the same calendar.');
        }
        $origStart = calNormalizeIsoUtc((string)($data['recurrence_original_start_utc'] ?? ''));
        if ($origStart === null) {
            throw new InvalidArgumentException('recurrence_original_start_utc is required for override instances.');
        }
        $parentId = $parent['id'];
    }

    $uid = 'cal-' . bin2hex(random_bytes(16)) . '@sanctum';
    $now = calUtcNow();
    $db->beginTransaction();
    try {
        $db->prepare(
            'INSERT INTO events (uid, calendar_id, title, description, location, meeting_url, starts_at, ends_at, all_day, timezone,
                rrule, exdates_json, status, transparency, source_type, source_ref, source_url, created_by_user_id,
                updated_by_user_id, version, created_at, updated_at, recurrence_parent_id, recurrence_original_start_utc)
             VALUES (:uid, :cal, :title, :description, :location, :meeting_url, :starts_at, :ends_at, :all_day, :timezone,
                :rrule, :exdates_json, :status, :transparency, :source_type, :source_ref, :source_url, :u, :u, 1, :t, :t, :pid, :orig)'
        )->execute([
            ':uid' => $uid, ':cal' => $calendarId, ':u' => (int)$actorUser['id'], ':t' => $now,
            ':pid' => $parentId, ':orig' => $origStart,
            ':title' => $f['title'], ':description' => $f['description'], ':location' => $f['location'],
            ':meeting_url' => $f['meeting_url'], ':starts_at' => $f['starts_at'], ':ends_at' => $f['ends_at'],
            ':all_day' => $f['all_day'], ':timezone' => $f['timezone'], ':rrule' => $f['rrule'],
            ':exdates_json' => $f['exdates_json'], ':status' => $f['status'], ':transparency' => $f['transparency'],
            ':source_type' => $f['source_type'], ':source_ref' => $f['source_ref'], ':source_url' => $f['source_url'],
        ]);
        $id = (int)$db->lastInsertId();
        calStoreAttendees($db, $id, $attendees);
        calRecordAudit((int)$actorUser['id'], 'event.create', 'event', (string)$id, [
            'calendar_id' => $calendarId, 'title' => $f['title'], 'uid' => $uid, 'source_type' => $f['source_type'],
        ], null, $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetEvent($id, true, $db);
}

/**
 * Update an event with optimistic locking. If `expected_version` (or `version`) is supplied and differs
 * from the stored version a CalVersionConflictException carrying the current event is thrown.
 * Supplying `attendees` replaces the attendee list.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function calUpdateEvent(int $id, array $data, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $current = calGetEvent($id, true, $db);
    if ($current === null) {
        throw new CalDomainException('event.not_found', 'Event not found.', 404);
    }
    $expected = $data['expected_version'] ?? $data['version'] ?? null;
    if ($expected !== null && (!is_numeric($expected) || (int)$expected < 1)) {
        throw new InvalidArgumentException('expected_version must be a positive integer.');
    }
    if ($expected !== null && (int)$expected !== $current['version']) {
        throw new CalVersionConflictException($current, (int)$expected);
    }

    $calendarId = array_key_exists('calendar_id', $data) ? (int)$data['calendar_id'] : $current['calendar_id'];
    $cal = $calendarId === $current['calendar_id']
        ? (calGetCalendar($calendarId, $db) ?? throw new CalDomainException('calendar.not_found', 'Calendar not found.', 404))
        : calActiveCalendarOrFail($calendarId, $db);

    $merged = $current;
    foreach (['title', 'description', 'location', 'meeting_url', 'start_utc', 'end_utc', 'all_day', 'timezone', 'rrule',
        'exdates', 'status', 'transparency', 'source_type', 'source_ref_json', 'source_url'] as $k) {
        if (array_key_exists($k, $data)) {
            $merged[$k] = $data[$k];
        }
    }
    $f = calValidateEventFields($merged, $cal);
    $attendees = array_key_exists('attendees', $data) ? calNormalizeAttendees($data['attendees']) : null;
    $changed = array_values(array_filter(
        ['title', 'description', 'location', 'meeting_url', 'start_utc', 'end_utc', 'all_day', 'timezone', 'rrule',
            'exdates', 'status', 'transparency', 'source_type', 'source_ref_json', 'source_url', 'calendar_id', 'attendees'],
        static fn(string $k): bool => array_key_exists($k, $data)
    ));

    $db->beginTransaction();
    try {
        $stmt = $db->prepare(
            'UPDATE events SET calendar_id = :cal, title = :title, description = :description, location = :location,
                meeting_url = :meeting_url, starts_at = :starts_at, ends_at = :ends_at, all_day = :all_day, timezone = :timezone,
                rrule = :rrule, exdates_json = :exdates_json, status = :status, transparency = :transparency,
                source_type = :source_type, source_ref = :source_ref, source_url = :source_url,
                updated_by_user_id = :u, updated_at = :t, version = version + 1
             WHERE id = :id AND version = :v'
        );
        $stmt->execute([
            ':id' => $id, ':v' => $current['version'], ':cal' => $calendarId, ':u' => (int)$actorUser['id'], ':t' => calUtcNow(),
            ':title' => $f['title'], ':description' => $f['description'], ':location' => $f['location'],
            ':meeting_url' => $f['meeting_url'], ':starts_at' => $f['starts_at'], ':ends_at' => $f['ends_at'],
            ':all_day' => $f['all_day'], ':timezone' => $f['timezone'], ':rrule' => $f['rrule'],
            ':exdates_json' => $f['exdates_json'], ':status' => $f['status'], ':transparency' => $f['transparency'],
            ':source_type' => $f['source_type'], ':source_ref' => $f['source_ref'], ':source_url' => $f['source_url'],
        ]);
        if ($stmt->rowCount() !== 1) {
            // lost a race between the read above and this write
            throw new CalVersionConflictException(calGetEvent($id, true, $db) ?? $current, $current['version']);
        }
        if ($attendees !== null) {
            calStoreAttendees($db, $id, $attendees);
        }
        calRecordAudit((int)$actorUser['id'], 'event.update', 'event', (string)$id, [
            'fields' => $changed, 'from_version' => $current['version'], 'to_version' => $current['version'] + 1,
        ], null, $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return calGetEvent($id, true, $db);
}

/**
 * Soft-cancel (default) or hard-delete an event. Returns the cancelled event, or null after a hard delete.
 *
 * @return array<string,mixed>|null
 */
function calDeleteEvent(int $id, array $actorUser, bool $hardDelete = false, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    $current = calGetEvent($id, false, $db);
    if ($current === null) {
        throw new CalDomainException('event.not_found', 'Event not found.', 404);
    }
    $db->beginTransaction();
    try {
        if ($hardDelete) {
            $db->prepare('DELETE FROM events WHERE id = :id')->execute([':id' => $id]);
        } else {
            $db->prepare("UPDATE events SET status = 'cancelled', version = version + 1, updated_by_user_id = :u, updated_at = :t WHERE id = :id")
                ->execute([':u' => (int)$actorUser['id'], ':t' => calUtcNow(), ':id' => $id]);
        }
        calRecordAudit((int)$actorUser['id'], $hardDelete ? 'event.delete' : 'event.cancel', 'event', (string)$id, [
            'calendar_id' => $current['calendar_id'], 'title' => $current['title'], 'hard' => $hardDelete,
        ], null, $db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $hardDelete ? null : calGetEvent($id, true, $db);
}

/**
 * Events overlapping [start_utc, end_utc), recurrence expanded into concrete instances sorted by start.
 * Filters: start_utc, end_utc (required), calendar_ids[], owner_user_id, status, include_cancelled, expand_recurrence (default true).
 *
 * @param array<string,mixed> $filters
 * @return list<array<string,mixed>>
 */
function calListEventsInRange(array $filters, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $rs = calEventIso($filters['start_utc'] ?? null, 'start_utc');
    $re = calEventIso($filters['end_utc'] ?? null, 'end_utc');
    if ($rs >= $re) {
        throw new InvalidArgumentException('start_utc must be before end_utc.');
    }
    $expand = !array_key_exists('expand_recurrence', $filters) || filter_var($filters['expand_recurrence'], FILTER_VALIDATE_BOOLEAN);
    $status = $filters['status'] ?? null;
    if ($status !== null && $status !== '' && !in_array($status, CAL_EVENT_STATUSES, true)) {
        throw new InvalidArgumentException('status must be confirmed, tentative, or cancelled.');
    }

    $where = ['c.archived_at IS NULL'];
    $params = [];
    if (!empty($filters['calendar_ids'])) {
        $ids = array_map('intval', (array)$filters['calendar_ids']);
        $where[] = 'e.calendar_id IN (' . implode(',', $ids) . ')';
    }
    if (!empty($filters['owner_user_id'])) {
        $where[] = 'c.owner_user_id = :owner';
        $params[':owner'] = (int)$filters['owner_user_id'];
    }
    if ($status !== null && $status !== '') {
        $where[] = 'e.status = :status';
        $params[':status'] = $status;
    } elseif (!filter_var($filters['include_cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
        $where[] = "e.status != 'cancelled'";
    }
    $base = 'SELECT e.* FROM events e JOIN calendars c ON c.id = e.calendar_id WHERE ' . implode(' AND ', $where);

    // plain rows overlapping the range (this includes override children at their own times)
    $stmt = $db->prepare($base . ($expand ? ' AND e.rrule IS NULL' : '') . ' AND e.starts_at < :re AND e.ends_at > :rs');
    $stmt->execute($params + [':rs' => $rs, ':re' => $re]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $instances = [];
    foreach ($rows as $r) {
        $instances[] = [$r, $r['starts_at'], $r['ends_at'], $r['recurrence_parent_id'] !== null];
    }

    if ($expand) {
        $stmt = $db->prepare($base . ' AND e.rrule IS NOT NULL AND e.starts_at < :re');
        $stmt->execute($params + [':re' => $re]);
        $masters = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $overrides = [];
        if ($masters) {
            $in = implode(',', array_map(static fn(array $m): int => (int)$m['id'], $masters));
            foreach ($db->query("SELECT recurrence_parent_id, recurrence_original_start_utc FROM events WHERE recurrence_parent_id IN ($in)")
                ->fetchAll(PDO::FETCH_ASSOC) as $o) {
                $overrides[(int)$o['recurrence_parent_id']][] = $o;
            }
        }
        foreach ($masters as $m) {
            $occ = calRruleExpandEvent(
                ['start_utc' => $m['starts_at'], 'end_utc' => $m['ends_at'], 'timezone' => $m['timezone'], 'rrule' => $m['rrule'],
                    'exdates_json' => $m['exdates_json'], 'all_day' => $m['all_day']],
                $overrides[(int)$m['id']] ?? [],
                $rs,
                $re
            );
            foreach ($occ as $o) {
                $instances[] = [$m, $o['start_utc'], $o['end_utc'], true, $o['occurrence_start_utc']];
            }
        }
    }

    $att = calLoadAttendees($db, array_values(array_unique(array_map(static fn(array $i): int => (int)$i[0]['id'], $instances))));
    $out = [];
    foreach ($instances as $i) {
        [$r, $start, $end, $isInstance] = $i;
        $e = calFormatEvent($r, $att[(int)$r['id']] ?? []);
        $e['start_utc'] = $start;
        $e['end_utc'] = $end;
        $e['is_recurring_instance'] = $isInstance;
        $e['master_event_id'] = $r['recurrence_parent_id'] !== null ? (int)$r['recurrence_parent_id'] : ($isInstance ? (int)$r['id'] : null);
        $e['occurrence_start_utc'] = $i[4] ?? $r['recurrence_original_start_utc'] ?? $start;
        $out[] = $e;
    }
    usort($out, static fn(array $a, array $b): int => [$a['start_utc'], $a['id']] <=> [$b['start_utc'], $b['id']]);
    return $out;
}

/**
 * Search an owner's non-cancelled events by title/description/location/attendee email (substring, case-insensitive).
 *
 * @return list<array<string,mixed>>
 */
function calSearchEvents(int $ownerUserId, string $query, int $limit = 50, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $query = trim($query);
    if ($query === '') {
        throw new InvalidArgumentException('q is required.');
    }
    $limit = max(1, min(200, $limit));
    $like = '%' . addcslashes($query, '\\%_') . '%';
    $stmt = $db->prepare(
        "SELECT e.* FROM events e JOIN calendars c ON c.id = e.calendar_id
         WHERE c.owner_user_id = :o AND c.archived_at IS NULL AND e.status != 'cancelled'
           AND (e.title LIKE :q ESCAPE '\\' OR e.description LIKE :q ESCAPE '\\' OR e.location LIKE :q ESCAPE '\\'
                OR EXISTS (SELECT 1 FROM event_attendees a WHERE a.event_id = e.id AND a.email LIKE :q ESCAPE '\\'))
         ORDER BY e.starts_at DESC, e.id DESC LIMIT $limit"
    );
    $stmt->execute([':o' => $ownerUserId, ':q' => $like]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $att = calLoadAttendees($db, array_map(static fn(array $r): int => (int)$r['id'], $rows));
    return array_map(static fn(array $r): array => calFormatEvent($r, $att[(int)$r['id']] ?? []), $rows);
}
