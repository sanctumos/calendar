<?php
// Sanctum Calendar - tentative holds + proposals lifecycle (P3-3).
//
// A proposal is an agent's (or human's) "please approve this" request. For create_event it places a tentative,
// opaque hold event so the slot is protected until a human decides. Hold TTL + imminent-slot guard: VISUAL-SPEC §6.4.
//
// Mapping onto the frozen `proposals` table (no owner / title / rationale columns):
//   owner         = calendars.owner_user_id of proposals.calendar_id
//   action        = create | reschedule | cancel   (API: create_event | reschedule_event | cancel_event)
//   hold_event_id = the tentative hold event       (API alias: event_id)
//   payload_json  = {title,start_utc,end_utc,location,description,meeting_url,timezone,attendees,rationale,...}

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/availability.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/outbox.php';

const CAL_PROPOSAL_ACTION_TYPES = ['create_event' => 'create', 'reschedule_event' => 'reschedule', 'cancel_event' => 'cancel'];
const CAL_PROPOSAL_IMMINENT_SECONDS = 7200;
const CAL_PROPOSAL_DEFAULT_TTL_MINUTES = 1440;
const CAL_PROPOSAL_EDIT_KEYS = ['title', 'start_utc', 'end_utc', 'location', 'description', 'attendees', 'calendar_id', 'meeting_url', 'timezone'];

// ---------------------------------------------------------------------------------------------
// TTL + imminent-slot guard (locked #2)
// ---------------------------------------------------------------------------------------------

/**
 * @return array{expires_at:?string,is_imminent:bool}
 * @throws CalDomainException 422 proposal.past_slot when the slot has already started
 */
function calComputeProposalExpiresAt(string $slotStartUtc, int $policyTtlMinutes, ?string $nowUtc = null): array
{
    $slot = calAvailTs(calAvailInstant($slotStartUtc, 'slot_start'));
    $now = calAvailTs($nowUtc !== null ? calAvailInstant($nowUtc, 'now_utc') : calUtcNow());
    if ($slot <= $now) {
        throw new CalDomainException('proposal.past_slot', 'Cannot propose a hold for a slot in the past.', 422);
    }
    $cutoff = $slot - CAL_PROPOSAL_IMMINENT_SECONDS;
    if ($cutoff <= $now) {
        return ['expires_at' => null, 'is_imminent' => true];
    }
    $ttl = max(1, $policyTtlMinutes);
    return ['expires_at' => calAvailIso(min($now + $ttl * 60, $cutoff)), 'is_imminent' => false];
}

// ---------------------------------------------------------------------------------------------
// Internals
// ---------------------------------------------------------------------------------------------

function calProposalNow(?string $nowUtc): string
{
    return $nowUtc !== null ? calAvailInstant($nowUtc, 'now_utc') : calUtcNow();
}

function calProposalLoadRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare(
        'SELECT p.*, c.owner_user_id AS owner_user_id, u.username AS proposed_by_username
           FROM proposals p JOIN calendars c ON c.id = p.calendar_id JOIN users u ON u.id = p.proposed_by_user_id
          WHERE p.id = :id'
    );
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
}

/** @return array{0:?string,1:?string} slot start/end (UTC) the proposal is about */
function calProposalSlot(array $row, array $payload, ?array $hold, ?array $target): array
{
    if ($row['action'] === 'cancel') {
        return [$target['start_utc'] ?? null, $target['end_utc'] ?? null];
    }
    if ($row['action'] === 'create' && $hold !== null) {
        return [$hold['start_utc'], $hold['end_utc']];
    }
    return [$payload['start_utc'] ?? null, $payload['end_utc'] ?? null];
}

/**
 * Live conflicts for a slot against internal events (incl. other holds) and external busy feeds.
 * Titles only when $detail (human owner views); agents get times/types only.
 *
 * @param list<int> $excludeEventIds
 * @return list<array<string,mixed>>
 */
function calProposalConflicts(int $ownerUserId, string $start, string $end, array $excludeEventIds, PDO $db, string $now, bool $detail = true): array
{
    $res = calComputeBusyBlocks($ownerUserId, $start, $end, ['include_sources' => true, 'detail_access' => true, 'now_utc' => $now], $db);
    $out = [];
    foreach ($res['sources'] ?? [] as $s) {
        if ($s['source'] === 'event' && in_array((int)($s['event_id'] ?? 0), $excludeEventIds, true)) {
            continue;
        }
        $c = ['type' => 'busy', 'source' => $s['source'], 'start_utc' => $s['start_utc'], 'end_utc' => $s['end_utc']];
        if ($s['source'] === 'event') {
            $c['status'] = $s['status'];
        }
        if ($detail && isset($s['title'])) {
            $c['title'] = $s['title'];
        }
        $out[] = $c;
    }
    return $out;
}

/**
 * Conflicts for one stored proposal row; empty when not applicable. Never throws on odd ranges.
 *
 * @return list<array<string,mixed>>
 */
function calProposalRowConflicts(array $row, array $payload, ?array $hold, ?array $target, PDO $db, string $now, bool $detail): array
{
    if ($row['action'] === 'cancel') {
        return [];
    }
    [$s, $e] = calProposalSlot($row, $payload, $hold, $target);
    if ($s === null || $e === null) {
        return [];
    }
    $exclude = array_values(array_filter([(int)($row['hold_event_id'] ?? 0), (int)($row['target_event_id'] ?? 0)]));
    try {
        return calProposalConflicts((int)$row['owner_user_id'], $s, $e, $exclude, $db, $now, $detail);
    } catch (InvalidArgumentException) {
        return [];
    }
}

/**
 * Public shape of a proposal.
 *
 * @return array<string,mixed>
 */
function calFormatProposal(array $r, PDO $db, ?string $nowUtc = null, bool $withConflicts = false, bool $detail = true): array
{
    $now = calProposalNow($nowUtc);
    $payload = json_decode((string)$r['payload_json'], true);
    $payload = is_array($payload) ? $payload : [];
    $hold = $r['hold_event_id'] === null ? null : calGetEvent((int)$r['hold_event_id'], true, $db);
    $target = $r['target_event_id'] === null ? null : calGetEvent((int)$r['target_event_id'], false, $db);
    [$start, $end] = calProposalSlot($r, $payload, $hold, $target);
    $pending = $r['status'] === 'pending';
    $imminent = $pending && $r['expires_at'] === null;
    $ref = $r['source_ref'] === null ? null : json_decode((string)$r['source_ref'], true);
    $p = [
        'id' => (int)$r['id'],
        'calendar_id' => (int)$r['calendar_id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'proposed_by_user_id' => (int)$r['proposed_by_user_id'],
        'proposed_by' => (string)$r['proposed_by_username'],
        'action' => (string)$r['action'],
        'action_type' => array_search($r['action'], CAL_PROPOSAL_ACTION_TYPES, true),
        'target_event_id' => $r['target_event_id'] === null ? null : (int)$r['target_event_id'],
        'hold_event_id' => $r['hold_event_id'] === null ? null : (int)$r['hold_event_id'],
        'event_id' => $r['hold_event_id'] === null ? null : (int)$r['hold_event_id'],
        'title' => $hold['title'] ?? ($payload['title'] ?? ($target['title'] ?? null)),
        'start_utc' => $start,
        'end_utc' => $end,
        'rationale' => $payload['rationale'] ?? null,
        'source_type' => (string)$r['source_type'],
        'source_ref' => $ref ?? $r['source_ref'],
        'source_url' => $r['source_url'],
        'status' => (string)$r['status'],
        'expires_at' => $r['expires_at'],
        'is_imminent' => $imminent,
        'urgent' => $imminent,
        'decided_by_user_id' => $r['decided_by_user_id'] === null ? null : (int)$r['decided_by_user_id'],
        'decided_at' => $r['decided_at'],
        'decision_note' => $r['decision_note'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
        'event' => $hold,
        'target_event' => $target,
    ];
    if ($withConflicts) {
        $p['conflicts'] = $pending ? calProposalRowConflicts($r, $payload, $hold, $target, $db, $now, $detail) : [];
    }
    return $p;
}

/**
 * SQLite `BEGIN IMMEDIATE` (write lock up front, so decisions serialize). PDO::inTransaction() does not see raw
 * BEGIN statements in pdo_sqlite, so COMMIT/ROLLBACK are always issued explicitly.
 */
function calProposalBegin(PDO $db): void
{
    $db->exec('BEGIN IMMEDIATE');
}

function calProposalEnd(PDO $db, bool $commit): void
{
    try {
        $db->exec($commit ? 'COMMIT' : 'ROLLBACK');
    } catch (PDOException $e) {
        if ($commit) {
            throw $e; // a failed COMMIT must surface
        }
        // ROLLBACK with no active transaction (e.g. BEGIN itself failed): nothing to undo
    }
}

/** Insert an event row inside the caller's transaction. @return int event id */
function calProposalInsertEvent(PDO $db, int $calendarId, array $f, array $attendees, int $actorId): int
{
    $now = calUtcNow();
    $db->prepare(
        'INSERT INTO events (uid, calendar_id, title, description, location, meeting_url, starts_at, ends_at, all_day, timezone,
            rrule, exdates_json, status, transparency, source_type, source_ref, source_url, created_by_user_id,
            updated_by_user_id, version, created_at, updated_at)
         VALUES (:uid, :cal, :title, :description, :location, :meeting_url, :starts_at, :ends_at, :all_day, :timezone,
            :rrule, :exdates_json, :status, :transparency, :source_type, :source_ref, :source_url, :u, :u, 1, :t, :t)'
    )->execute([
        ':uid' => 'cal-' . bin2hex(random_bytes(16)) . '@sanctum', ':cal' => $calendarId, ':u' => $actorId, ':t' => $now,
        ':title' => $f['title'], ':description' => $f['description'], ':location' => $f['location'],
        ':meeting_url' => $f['meeting_url'], ':starts_at' => $f['starts_at'], ':ends_at' => $f['ends_at'],
        ':all_day' => $f['all_day'], ':timezone' => $f['timezone'], ':rrule' => $f['rrule'],
        ':exdates_json' => $f['exdates_json'], ':status' => $f['status'], ':transparency' => $f['transparency'],
        ':source_type' => $f['source_type'], ':source_ref' => $f['source_ref'], ':source_url' => $f['source_url'],
    ]);
    $id = (int)$db->lastInsertId();
    calStoreAttendees($db, $id, $attendees);
    calRecordAudit($actorId, 'event.create', 'event', (string)$id, [
        'calendar_id' => $calendarId, 'title' => $f['title'], 'status' => $f['status'], 'via' => 'proposal',
    ], null, $db);
    return $id;
}

/** Update an event row (all editable fields + status) inside the caller's transaction. */
function calProposalUpdateEvent(PDO $db, int $eventId, int $calendarId, array $f, string $status, int $actorId): void
{
    $db->prepare(
        'UPDATE events SET calendar_id = :cal, title = :title, description = :description, location = :location,
            meeting_url = :meeting_url, starts_at = :starts_at, ends_at = :ends_at, all_day = :all_day, timezone = :timezone,
            rrule = :rrule, exdates_json = :exdates_json, status = :status, transparency = :transparency,
            source_type = :source_type, source_ref = :source_ref, source_url = :source_url,
            updated_by_user_id = :u, updated_at = :t, version = version + 1
         WHERE id = :id'
    )->execute([
        ':id' => $eventId, ':cal' => $calendarId, ':u' => $actorId, ':t' => calUtcNow(), ':status' => $status,
        ':title' => $f['title'], ':description' => $f['description'], ':location' => $f['location'],
        ':meeting_url' => $f['meeting_url'], ':starts_at' => $f['starts_at'], ':ends_at' => $f['ends_at'],
        ':all_day' => $f['all_day'], ':timezone' => $f['timezone'], ':rrule' => $f['rrule'],
        ':exdates_json' => $f['exdates_json'], ':transparency' => $f['transparency'],
        ':source_type' => $f['source_type'], ':source_ref' => $f['source_ref'], ':source_url' => $f['source_url'],
    ]);
}

/** Free a hold: soft-cancel the still-tentative hold event. Returns true if an event was cancelled. */
function calProposalCancelHold(PDO $db, ?int $holdEventId, ?int $actorId): bool
{
    if ($holdEventId === null) {
        return false;
    }
    $stmt = $db->prepare(
        "UPDATE events SET status = 'cancelled', version = version + 1, updated_by_user_id = COALESCE(:u, updated_by_user_id), updated_at = :t
          WHERE id = :id AND status = 'tentative'"
    );
    $stmt->execute([':u' => $actorId, ':t' => calUtcNow(), ':id' => $holdEventId]);
    return $stmt->rowCount() > 0;
}

function calProposalSetDecision(PDO $db, int $id, string $status, ?int $actorId, ?string $note, string $now): void
{
    $db->prepare(
        'UPDATE proposals SET status = :s, decided_by_user_id = :u, decided_at = :d, decision_note = :n, updated_at = :d WHERE id = :id'
    )->execute([':s' => $status, ':u' => $actorId, ':d' => $now, ':n' => $note, ':id' => $id]);
}

/** Humans who own the calendar, or human admins. */
function calProposalAssertDecider(array $actor, int $ownerUserId): void
{
    if (($actor['account_type'] ?? '') !== 'human') {
        throw new CalDomainException('auth.human_required', 'Only a human can approve or reject proposals.', 403);
    }
    if (!calPolicyIsOwnerOrAdmin($actor, $ownerUserId)) {
        throw new CalDomainException('auth.forbidden', 'Only the calendar owner or an administrator may decide this proposal.', 403);
    }
}

// ---------------------------------------------------------------------------------------------
// Create
// ---------------------------------------------------------------------------------------------

/**
 * Create a proposal (and, for create_event with create_hold, a tentative opaque hold event).
 *
 * @param array<string,mixed> $data calendar_id, action_type, title, start_utc, end_utc, location, description, attendees,
 *        rationale, source_type, source_ref_json, source_url, create_hold (default true), target_event_id (reschedule/cancel)
 * @return array<string,mixed> proposal incl. live `conflicts`
 */
function calCreateProposal(array $data, array $actorUser, ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    calEnsureOutboxSchema($db);
    $now = calProposalNow($nowUtc);
    $actionType = (string)($data['action_type'] ?? 'create_event');
    if (!isset(CAL_PROPOSAL_ACTION_TYPES[$actionType])) {
        throw new InvalidArgumentException('action_type must be create_event, reschedule_event, or cancel_event.');
    }
    $action = CAL_PROPOSAL_ACTION_TYPES[$actionType];

    $target = null;
    if ($action !== 'create') {
        $target = calGetEvent((int)($data['target_event_id'] ?? 0), true, $db);
        if ($target === null) {
            throw new CalDomainException('event.not_found', 'target_event_id does not reference an event.', 404);
        }
        if ($target['status'] === 'cancelled') {
            throw new CalDomainException('event.cancelled', 'The target event is already cancelled.', 409);
        }
        $data['calendar_id'] = $target['calendar_id'];
    }
    $calendarId = (int)($data['calendar_id'] ?? 0);
    if ($calendarId <= 0) {
        throw new InvalidArgumentException('calendar_id is required.');
    }
    $cal = calActiveCalendarOrFail($calendarId, $db);
    $ownerId = (int)$cal['owner_user_id'];

    $ttl = CAL_PROPOSAL_DEFAULT_TTL_MINUTES;
    if (($actorUser['account_type'] ?? '') === 'agent' && (int)$actorUser['id'] !== $ownerId) {
        calAssertAgentCan($actorUser, $ownerId, 'propose_hold', ['calendar_id' => $calendarId], $db);
        $policy = calFindEffectiveAgentPolicy((int)$actorUser['id'], $ownerId, $calendarId, $db);
        $ttl = (int)($policy['hold_ttl_minutes'] ?? $ttl);
    } elseif (!calCanAccessCalendar($actorUser, $cal, 'write')) {
        throw new CalDomainException('auth.forbidden', 'You do not have access to this calendar.', 403);
    }

    $rationale = trim((string)($data['rationale'] ?? ''));
    if (mb_strlen($rationale) > 2000) {
        throw new InvalidArgumentException('rationale must be at most 2000 characters.');
    }
    $sourceType = trim((string)($data['source_type'] ?? 'agent')) ?: 'agent';
    $sourceRef = $data['source_ref_json'] ?? $data['source_ref'] ?? null;
    $sourceUrl = calEventOptionalText($data['source_url'] ?? null, 'source_url', 2000);
    $attendees = calNormalizeAttendees($data['attendees'] ?? []);
    $createHold = $action === 'create' && (!array_key_exists('create_hold', $data) || filter_var($data['create_hold'], FILTER_VALIDATE_BOOLEAN));

    // Slot + payload
    $f = null;
    if ($action === 'cancel') {
        $slotStart = $target['start_utc'];
        $payload = ['title' => $target['title']];
    } else {
        $merged = $data;
        if ($action === 'reschedule') {
            $merged += ['title' => $target['title']];
        }
        $f = calValidateEventFields(array_merge($merged, [
            'status' => 'tentative', 'source_type' => $sourceType, 'source_ref_json' => $sourceRef, 'source_url' => $sourceUrl,
        ]), $cal);
        $slotStart = $f['starts_at'];
        $payload = [
            'title' => $f['title'], 'start_utc' => $f['starts_at'], 'end_utc' => $f['ends_at'], 'location' => $f['location'],
            'description' => $f['description'], 'meeting_url' => $f['meeting_url'], 'timezone' => $f['timezone'],
            'all_day' => (bool)$f['all_day'], 'attendees' => $attendees,
        ];
    }
    $payload['rationale'] = $rationale === '' ? null : $rationale;
    $exp = calComputeProposalExpiresAt($slotStart, $ttl, $now);

    $actorId = (int)$actorUser['id'];
    calProposalBegin($db);
    try {
        $holdId = null;
        if ($createHold) {
            $holdId = calProposalInsertEvent($db, $calendarId, $f, $attendees, $actorId);
        }
        $db->prepare(
            'INSERT INTO proposals (calendar_id, proposed_by_user_id, action, target_event_id, hold_event_id, payload_json, source_type,
                source_ref, source_url, status, expires_at, created_at, updated_at)
             VALUES (:cal, :by, :a, :t, :h, :p, :st, :sr, :su, :s, :x, :n, :n)'
        )->execute([
            ':cal' => $calendarId, ':by' => $actorId, ':a' => $action, ':t' => $target['id'] ?? null, ':h' => $holdId,
            ':p' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':st' => $sourceType,
            ':sr' => $sourceRef === null ? null : json_encode($sourceRef, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ':su' => $sourceUrl, ':s' => 'pending', ':x' => $exp['expires_at'], ':n' => $now,
        ]);
        $id = (int)$db->lastInsertId();
        calRecordAudit($actorId, 'proposal.create', 'proposal', (string)$id, [
            'action' => $action, 'calendar_id' => $calendarId, 'hold_event_id' => $holdId, 'expires_at' => $exp['expires_at'],
            'is_imminent' => $exp['is_imminent'], 'source_type' => $sourceType,
        ], null, $db);
        calEmitOutboxEvent($ownerId, 'proposal.created', ['proposal' => calFormatProposal(calProposalLoadRow($id, $db), $db, $now)], $db);
        calProposalEnd($db, true);
    } catch (Throwable $e) {
        calProposalEnd($db, false);
        throw $e;
    }
    $detail = calPolicyIsOwnerOrAdmin($actorUser, $ownerId);
    $out = calFormatProposal(calProposalLoadRow($id, $db), $db, $now, true, $detail);
    return $out;
}

// ---------------------------------------------------------------------------------------------
// Read
// ---------------------------------------------------------------------------------------------

function calGetProposal(int $id, ?PDO $db = null, ?string $nowUtc = null, bool $detail = true): ?array
{
    $db = $db ?? calGetDb();
    calExpireStaleProposals($db, $nowUtc);
    $r = calProposalLoadRow($id, $db);
    return $r === null ? null : calFormatProposal($r, $db, $nowUtc, true, $detail);
}

/**
 * Proposals for an owner. Filters: status (pending default | approved | rejected | expired | withdrawn | all),
 * proposed_by_user_id, calendar_id, limit (1..500), include_conflicts (default true), detail (default true).
 * Pending: imminent (expires_at NULL) first, then expires_at ascending.
 *
 * @param array<string,mixed> $filters
 * @return list<array<string,mixed>>
 */
function calListProposals(int $ownerUserId, array $filters = [], ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $now = calProposalNow($nowUtc);
    calExpireStaleProposals($db, $now);

    $status = (string)($filters['status'] ?? 'pending');
    if (!in_array($status, ['pending', 'approved', 'rejected', 'expired', 'withdrawn', 'all'], true)) {
        throw new InvalidArgumentException('status must be pending, approved, rejected, expired, withdrawn, or all.');
    }
    $where = ['c.owner_user_id = :o'];
    $params = [':o' => $ownerUserId];
    if ($status !== 'all') {
        $where[] = 'p.status = :s';
        $params[':s'] = $status;
    }
    if (!empty($filters['proposed_by_user_id'])) {
        $where[] = 'p.proposed_by_user_id = :by';
        $params[':by'] = (int)$filters['proposed_by_user_id'];
    }
    if (!empty($filters['calendar_id'])) {
        $where[] = 'p.calendar_id = :cal';
        $params[':cal'] = (int)$filters['calendar_id'];
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 100;
    $stmt = $db->prepare(
        'SELECT p.*, c.owner_user_id AS owner_user_id, u.username AS proposed_by_username
           FROM proposals p JOIN calendars c ON c.id = p.calendar_id JOIN users u ON u.id = p.proposed_by_user_id
          WHERE ' . implode(' AND ', $where) . ' ORDER BY p.id ASC'
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    usort($rows, static function (array $a, array $b): int {
        $ap = $a['status'] === 'pending';
        $bp = $b['status'] === 'pending';
        if ($ap !== $bp) {
            return $ap ? -1 : 1;
        }
        if ($ap) {
            return [$a['expires_at'] === null ? 0 : 1, (string)$a['expires_at'], (int)$a['id']]
                <=> [$b['expires_at'] === null ? 0 : 1, (string)$b['expires_at'], (int)$b['id']];
        }
        return [(string)$b['decided_at'], (int)$b['id']] <=> [(string)$a['decided_at'], (int)$a['id']];
    });
    $withConflicts = !array_key_exists('include_conflicts', $filters) || filter_var($filters['include_conflicts'], FILTER_VALIDATE_BOOLEAN);
    $detail = !array_key_exists('detail', $filters) || filter_var($filters['detail'], FILTER_VALIDATE_BOOLEAN);
    return array_map(
        static fn(array $r): array => calFormatProposal($r, $db, $now, $withConflicts, $detail),
        array_slice($rows, 0, $limit)
    );
}

function calCountPendingProposals(int $ownerUserId, ?PDO $db = null, ?string $nowUtc = null): int
{
    $db = $db ?? calGetDb();
    calExpireStaleProposals($db, $nowUtc);
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM proposals p JOIN calendars c ON c.id = p.calendar_id WHERE c.owner_user_id = :o AND p.status = 'pending'"
    );
    $stmt->execute([':o' => $ownerUserId]);
    return (int)$stmt->fetchColumn();
}

// ---------------------------------------------------------------------------------------------
// Decide
// ---------------------------------------------------------------------------------------------

/**
 * Approve a pending proposal (human owner / admin only). `$edits` may carry title, start_utc, end_utc, location,
 * description, attendees, calendar_id (Edit & Approve) plus `force_conflicts` (bool) and `decision_note`.
 * A NEW live conflict without force_conflicts rolls back and raises 409 proposal.conflict_detected with `conflicts`.
 *
 * @param array<string,mixed> $edits
 * @return array<string,mixed> the approved proposal
 */
function calApproveProposal(int $proposalId, array $actorUser, array $edits = [], ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    calEnsureOutboxSchema($db);
    $now = calProposalNow($nowUtc);
    $row = calProposalLoadRow($proposalId, $db);
    if ($row === null) {
        throw new CalDomainException('proposal.not_found', 'Proposal not found.', 404);
    }
    calProposalAssertDecider($actorUser, (int)$row['owner_user_id']);
    calExpireStaleProposals($db, $now);

    $force = !empty($edits['force_conflicts']);
    $note = isset($edits['decision_note']) ? trim((string)$edits['decision_note']) : null;
    $edits = array_intersect_key($edits, array_flip(CAL_PROPOSAL_EDIT_KEYS));
    $actorId = (int)$actorUser['id'];
    $ownerId = (int)$row['owner_user_id'];

    calProposalBegin($db);
    try {
        $row = calProposalLoadRow($proposalId, $db);
        if ($row['status'] === 'expired' || ($row['status'] === 'pending' && $row['expires_at'] !== null && $row['expires_at'] <= $now)) {
            throw new CalDomainException('proposal.expired', 'This proposal has expired.', 409);
        }
        if ($row['status'] !== 'pending') {
            throw new CalDomainException('proposal.not_pending', 'This proposal has already been ' . $row['status'] . '.', 409);
        }
        $payload = json_decode((string)$row['payload_json'], true);
        $payload = is_array($payload) ? $payload : [];
        $hold = $row['hold_event_id'] === null ? null : calGetEvent((int)$row['hold_event_id'], true, $db);
        $target = $row['target_event_id'] === null ? null : calGetEvent((int)$row['target_event_id'], true, $db);
        $calendarId = (int)$row['calendar_id'];
        if (array_key_exists('calendar_id', $edits) && (int)$edits['calendar_id'] !== $calendarId) {
            $newCal = calActiveCalendarOrFail((int)$edits['calendar_id'], $db);
            if ((int)$newCal['owner_user_id'] !== $ownerId) {
                throw new CalDomainException('auth.forbidden', 'The calendar must belong to the proposal owner.', 403);
            }
            $calendarId = (int)$newCal['id'];
        }
        $cal = calActiveCalendarOrFail($calendarId, $db);
        $eventPayload = [];
        $result = ['kind' => 'cancel', 'event_id' => null];

        if ($row['action'] === 'cancel') {
            if ($target === null || $target['status'] === 'cancelled') {
                throw new CalDomainException('proposal.target_missing', 'The event to cancel no longer exists.', 409);
            }
            $db->prepare("UPDATE events SET status = 'cancelled', version = version + 1, updated_by_user_id = :u, updated_at = :t WHERE id = :id")
                ->execute([':u' => $actorId, ':t' => calUtcNow(), ':id' => $target['id']]);
            $result = ['kind' => 'cancel', 'event_id' => (int)$target['id']];
        } else {
            $isReschedule = $row['action'] === 'reschedule';
            if ($isReschedule && ($target === null || $target['status'] === 'cancelled')) {
                throw new CalDomainException('proposal.target_missing', 'The event to reschedule no longer exists.', 409);
            }
            $useHold = !$isReschedule && $hold !== null && $hold['status'] === 'tentative';
            $base = $isReschedule ? $target : ($useHold ? $hold : []);
            $fields = array_merge(
                $isReschedule ? ['start_utc' => $payload['start_utc'] ?? null, 'end_utc' => $payload['end_utc'] ?? null] : $payload,
                $edits
            );
            $merged = array_merge($base, array_filter($fields, static fn($v, $k) => $k !== 'attendees' && $k !== 'rationale', ARRAY_FILTER_USE_BOTH));
            $merged['status'] = 'confirmed';
            if (!$isReschedule) {
                $merged['source_type'] = $row['source_type'];
                $merged['source_ref_json'] = $row['source_ref'] === null ? null : json_decode((string)$row['source_ref'], true);
                $merged['source_url'] = $row['source_url'];
            }
            $f = calValidateEventFields($merged, $cal);
            $attendees = array_key_exists('attendees', $edits)
                ? calNormalizeAttendees($edits['attendees'])
                : ($useHold || $isReschedule ? null : calNormalizeAttendees($payload['attendees'] ?? []));
            // Re-check live conflicts, excluding the event(s) this proposal itself occupies.
            if (!$force) {
                $exclude = array_values(array_filter([(int)($hold['id'] ?? 0), (int)($target['id'] ?? 0)]));
                $conflicts = calProposalConflicts($ownerId, $f['starts_at'], $f['ends_at'], $exclude, $db, $now, true);
                if ($conflicts !== []) {
                    throw new CalDomainException('proposal.conflict_detected', 'The slot now conflicts with another event. Resolve it or force approval.', 409, ['conflicts' => $conflicts]);
                }
            }
            if ($isReschedule) {
                calProposalUpdateEvent($db, (int)$target['id'], $calendarId, $f, $target['status'] === 'tentative' ? 'tentative' : 'confirmed', $actorId);
                if ($attendees !== null) {
                    calStoreAttendees($db, (int)$target['id'], $attendees);
                }
                $result = ['kind' => 'update', 'event_id' => (int)$target['id']];
            } elseif ($useHold) {
                calProposalUpdateEvent($db, (int)$hold['id'], $calendarId, $f, 'confirmed', $actorId);
                if ($attendees !== null) {
                    calStoreAttendees($db, (int)$hold['id'], $attendees);
                }
                $result = ['kind' => 'create', 'event_id' => (int)$hold['id']];
            } else {
                $newId = calProposalInsertEvent($db, $calendarId, $f, $attendees, $actorId);
                $db->prepare('UPDATE proposals SET hold_event_id = :h WHERE id = :id')->execute([':h' => $newId, ':id' => $proposalId]);
                $result = ['kind' => 'create', 'event_id' => $newId];
            }
            $eventPayload = ['edited' => array_keys($edits), 'forced' => $force];
        }

        $db->prepare('UPDATE proposals SET calendar_id = :c WHERE id = :id')->execute([':c' => $calendarId, ':id' => $proposalId]);
        calProposalSetDecision($db, $proposalId, 'approved', $actorId, $note === '' ? null : $note, $now);
        calRecordAudit($actorId, 'proposal.approve', 'proposal', (string)$proposalId, [
            'event_id' => $result['event_id'], 'action' => $row['action'],
        ] + $eventPayload, null, $db);
        $proposal = calFormatProposal(calProposalLoadRow($proposalId, $db), $db, $now);
        calEmitOutboxEvent($ownerId, 'proposal.approved', ['proposal' => $proposal], $db);
        $evType = ['create' => 'event.created', 'update' => 'event.updated', 'cancel' => 'event.cancelled'][$result['kind']];
        calEmitOutboxEvent($ownerId, $evType, ['event_id' => $result['event_id'], 'proposal_id' => $proposalId], $db);
        calProposalEnd($db, true);
    } catch (Throwable $e) {
        calProposalEnd($db, false);
        throw $e;
    }
    return calFormatProposal(calProposalLoadRow($proposalId, $db), $db, $now);
}

/** Reject a pending proposal (human owner / admin only) and free the hold immediately. */
function calRejectProposal(int $proposalId, array $actorUser, ?string $reason = null, ?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    calEnsureOutboxSchema($db);
    $now = calProposalNow($nowUtc);
    $row = calProposalLoadRow($proposalId, $db);
    if ($row === null) {
        throw new CalDomainException('proposal.not_found', 'Proposal not found.', 404);
    }
    calProposalAssertDecider($actorUser, (int)$row['owner_user_id']);
    calExpireStaleProposals($db, $now);
    $reason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, 1000);
    $actorId = (int)$actorUser['id'];

    calProposalBegin($db);
    try {
        $row = calProposalLoadRow($proposalId, $db);
        if ($row['status'] === 'expired') {
            throw new CalDomainException('proposal.expired', 'This proposal has expired.', 409);
        }
        if ($row['status'] !== 'pending') {
            throw new CalDomainException('proposal.not_pending', 'This proposal has already been ' . $row['status'] . '.', 409);
        }
        calProposalCancelHold($db, $row['hold_event_id'] === null ? null : (int)$row['hold_event_id'], $actorId);
        calProposalSetDecision($db, $proposalId, 'rejected', $actorId, $reason, $now);
        calRecordAudit($actorId, 'proposal.reject', 'proposal', (string)$proposalId, ['hold_event_id' => $row['hold_event_id'], 'reason' => $reason], null, $db);
        calEmitOutboxEvent((int)$row['owner_user_id'], 'proposal.rejected', ['proposal' => calFormatProposal(calProposalLoadRow($proposalId, $db), $db, $now)], $db);
        calProposalEnd($db, true);
    } catch (Throwable $e) {
        calProposalEnd($db, false);
        throw $e;
    }
    return calFormatProposal(calProposalLoadRow($proposalId, $db), $db, $now);
}

/**
 * Garbage-collect stale pending proposals: `expires_at <= now`, or (imminent, expires_at NULL) slot start <= now.
 * Marks them expired, frees the hold, emits proposal.expired. Idempotent.
 *
 * @return array{expired:int,proposal_ids:list<int>}
 */
function calExpireStaleProposals(?PDO $db = null, ?string $nowUtc = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    calEnsureOutboxSchema($db);
    $now = calProposalNow($nowUtc);
    $stmt = $db->prepare(
        "SELECT p.*, c.owner_user_id AS owner_user_id, u.username AS proposed_by_username
           FROM proposals p JOIN calendars c ON c.id = p.calendar_id JOIN users u ON u.id = p.proposed_by_user_id
          WHERE p.status = 'pending' ORDER BY p.id ASC"
    );
    $stmt->execute();
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['expires_at'] !== null) {
            $stale = $r['expires_at'] <= $now;
        } else {
            $payload = json_decode((string)$r['payload_json'], true);
            $hold = $r['hold_event_id'] === null ? null : calGetEvent((int)$r['hold_event_id'], false, $db);
            $target = $r['target_event_id'] === null ? null : calGetEvent((int)$r['target_event_id'], false, $db);
            $start = calProposalSlot($r, is_array($payload) ? $payload : [], $hold, $target)[0];
            $stale = $start === null || $start <= $now;
        }
        if (!$stale) {
            continue;
        }
        calProposalBegin($db);
        try {
            $cur = calProposalLoadRow((int)$r['id'], $db);
            if ($cur !== null && $cur['status'] === 'pending') {
                calProposalCancelHold($db, $cur['hold_event_id'] === null ? null : (int)$cur['hold_event_id'], null);
                calProposalSetDecision($db, (int)$cur['id'], 'expired', null, null, $now);
                calRecordAudit(null, 'proposal.expire', 'proposal', (string)$cur['id'], ['hold_event_id' => $cur['hold_event_id'], 'expires_at' => $cur['expires_at']], null, $db);
                calEmitOutboxEvent((int)$cur['owner_user_id'], 'proposal.expired', ['proposal' => calFormatProposal(calProposalLoadRow((int)$cur['id'], $db), $db, $now)], $db);
                $ids[] = (int)$cur['id'];
            }
            calProposalEnd($db, true);
        } catch (Throwable $e) {
            calProposalEnd($db, false);
            throw $e;
        }
    }
    return ['expired' => count($ids), 'proposal_ids' => $ids];
}

// ---------------------------------------------------------------------------------------------
// Viewer scoping (used by the API layer)
// ---------------------------------------------------------------------------------------------

/**
 * Whose proposals may $user list? Humans: their own (admins may pass another owner). Agents: an explicit owner they
 * hold a propose_hold policy for, restricted to proposals they proposed and without event titles.
 *
 * @return array{owner_user_id:int,filters:array<string,mixed>}
 */
function calProposalScope(array $user, mixed $requestedOwner, ?PDO $db = null): array
{
    $uid = (int)$user['id'];
    $owner = ($requestedOwner === null || $requestedOwner === '') ? 0 : (int)$requestedOwner;
    if (($user['account_type'] ?? '') === 'agent') {
        if ($owner <= 0) {
            throw new InvalidArgumentException('owner_user_id is required for agent accounts.');
        }
        if ($owner !== $uid) {
            calAssertAgentCan($user, $owner, 'propose_hold', [], $db);
        }
        return ['owner_user_id' => $owner, 'filters' => ['proposed_by_user_id' => $uid, 'detail' => false]];
    }
    if ($owner > 0 && $owner !== $uid && ($user['role'] ?? '') !== 'admin') {
        throw new CalDomainException('auth.forbidden', 'You may only view your own proposals.', 403);
    }
    return ['owner_user_id' => $owner > 0 ? $owner : $uid, 'filters' => ['detail' => true]];
}

/** Throws 404 unless $user may see $proposal (404, not 403, so ids are not probeable). */
function calProposalAssertViewable(array $user, ?array $proposal, ?PDO $db = null): void
{
    if ($proposal === null) {
        throw new CalDomainException('proposal.not_found', 'Proposal not found.', 404);
    }
    try {
        $scope = calProposalScope($user, $proposal['owner_user_id'], $db);
    } catch (CalDomainException | InvalidArgumentException) {
        throw new CalDomainException('proposal.not_found', 'Proposal not found.', 404);
    }
    $by = $scope['filters']['proposed_by_user_id'] ?? null;
    if ($by !== null && $by !== $proposal['proposed_by_user_id']) {
        throw new CalDomainException('proposal.not_found', 'Proposal not found.', 404);
    }
}
