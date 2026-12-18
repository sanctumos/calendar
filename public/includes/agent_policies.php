<?php
// Sanctum Calendar - 5-level agent policy CRUD + enforcement engine (P3-2).
//
// Levels (least -> most privileged): freebusy_only < read_details < propose_hold < book_within_rules < full_manage.
// Deny by default: an agent acting on someone else's calendar needs an active policy row.
//
// Guardrail columns (001_initial.sql is frozen; these are the REAL agent_policies columns):
//   max_duration_minutes, min_notice_minutes, max_advance_days, allowed_schedule_id (working hours),
//   allow_double_book, auto_confirm_max_attendees, allowed_source_types_json, hold_ttl_minutes.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/availability.php';

const CAL_POLICY_LEVELS = ['freebusy_only', 'read_details', 'propose_hold', 'book_within_rules', 'full_manage'];
const CAL_POLICY_ACTIONS = ['freebusy', 'read_events', 'propose_hold', 'create_event', 'update_event', 'delete_event'];
const CAL_POLICY_SOURCE_TYPES = ['crm', 'tasks', 'email', 'agent'];

/** Minimum level rank (1..5) needed for each action. */
const CAL_POLICY_ACTION_RANK = [
    'freebusy' => 1, 'read_events' => 2, 'propose_hold' => 3,
    'create_event' => 4, 'update_event' => 5, 'delete_event' => 5,
];

function calPolicyRank(string $level): int
{
    $i = array_search($level, CAL_POLICY_LEVELS, true);
    return $i === false ? 0 : $i + 1;
}

/** @return array<string,mixed> */
function calFormatAgentPolicy(array $r): array
{
    $sources = json_decode((string)$r['allowed_source_types_json'], true);
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'agent_user_id' => (int)$r['agent_user_id'],
        'calendar_id' => $r['calendar_id'] === null ? null : (int)$r['calendar_id'],
        'permission_level' => (string)$r['permission_level'],
        'max_duration_minutes' => (int)$r['max_duration_minutes'],
        'min_notice_minutes' => (int)$r['min_notice_minutes'],
        'max_advance_days' => (int)$r['max_advance_days'],
        'allowed_schedule_id' => $r['allowed_schedule_id'] === null ? null : (int)$r['allowed_schedule_id'],
        'hold_ttl_minutes' => (int)$r['hold_ttl_minutes'],
        'allow_double_book' => (bool)$r['allow_double_book'],
        'auto_confirm_max_attendees' => (int)$r['auto_confirm_max_attendees'],
        'allowed_source_types' => is_array($sources) ? array_values($sources) : [],
        'is_active' => (bool)$r['is_active'],
        'created_at' => (string)$r['created_at'],
        'updated_at' => (string)$r['updated_at'],
    ];
}

/** @return list<array<string,mixed>> */
function calListAgentPolicies(int $ownerUserId, ?int $agentUserId = null, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $sql = 'SELECT * FROM agent_policies WHERE owner_user_id = :o' . ($agentUserId !== null ? ' AND agent_user_id = :a' : '')
        . ' ORDER BY agent_user_id ASC, calendar_id IS NOT NULL ASC, calendar_id ASC, id ASC';
    $p = [':o' => $ownerUserId];
    if ($agentUserId !== null) {
        $p[':a'] = $agentUserId;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($p);
    return array_map('calFormatAgentPolicy', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Policies granted TO an agent (any owner). @return list<array<string,mixed>> */
function calListPoliciesForAgent(int $agentUserId, bool $activeOnly = true, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY owner_user_id, id');
    $stmt->execute([':a' => $agentUserId]);
    return array_map('calFormatAgentPolicy', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function calGetAgentPolicy(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare('SELECT * FROM agent_policies WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : calFormatAgentPolicy($r);
}

/**
 * Policy governing (agent, owner[, calendar]): a calendar-specific row wins over the wildcard row
 * (calendar_id IS NULL). A matching row is returned even if inactive so that disabling a calendar-specific
 * policy can never silently fall back to a broader wildcard grant; callers must check `is_active`.
 * With $calendarId = null the wildcard row is used, else the lowest-id calendar-pinned row.
 * Returns null when nothing exists (deny by default).
 */
function calFindEffectiveAgentPolicy(int $agentUserId, int $ownerUserId, ?int $calendarId = null, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    if ($calendarId !== null) {
        $stmt = $db->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a AND owner_user_id = :o AND calendar_id = :c ORDER BY id LIMIT 1');
        $stmt->execute([':a' => $agentUserId, ':o' => $ownerUserId, ':c' => $calendarId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($r !== false) {
            return calFormatAgentPolicy($r);
        }
    }
    $stmt = $db->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a AND owner_user_id = :o AND calendar_id IS NULL ORDER BY id LIMIT 1');
    $stmt->execute([':a' => $agentUserId, ':o' => $ownerUserId]);
    $r = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($r === false && $calendarId === null) {
        $stmt = $db->prepare('SELECT * FROM agent_policies WHERE agent_user_id = :a AND owner_user_id = :o AND is_active = 1 ORDER BY id LIMIT 1');
        $stmt->execute([':a' => $agentUserId, ':o' => $ownerUserId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    return $r === false ? null : calFormatAgentPolicy($r);
}

function calPolicyIsOwnerOrAdmin(array $actor, int $ownerUserId): bool
{
    if (($actor['account_type'] ?? '') !== 'human') {
        return false;
    }
    return (int)$actor['id'] === $ownerUserId || ($actor['role'] ?? '') === 'admin';
}

function calPolicyInt(array $d, string $key, int $default, int $min, int $max): int
{
    if (!array_key_exists($key, $d) || $d[$key] === null || $d[$key] === '') {
        return $default;
    }
    if (!is_numeric($d[$key]) || (int)$d[$key] != $d[$key]) {
        throw new InvalidArgumentException("$key must be an integer.");
    }
    $n = (int)$d[$key];
    if ($n < $min || $n > $max) {
        throw new InvalidArgumentException("$key must be between $min and $max.");
    }
    return $n;
}

/**
 * Create or update (matched by `id`, else by agent_user_id + calendar_id) an agent policy. Humans only
 * (the owner, or a human admin). On update, omitted fields keep their stored value.
 * Accepts `max_horizon_days` as an alias of max_advance_days and `allow_override_conflicts` of allow_double_book.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function calUpsertAgentPolicy(int $ownerUserId, array $data, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    if (!calPolicyIsOwnerOrAdmin($actorUser, $ownerUserId)) {
        throw new CalDomainException('auth.forbidden', 'Only the calendar owner or an administrator may change agent policies.', 403);
    }
    if (calGetUserById($ownerUserId, $db) === null) {
        throw new CalDomainException('user.not_found', 'Owner user not found.', 404);
    }
    $aliases = ['max_horizon_days' => 'max_advance_days', 'allow_override_conflicts' => 'allow_double_book'];
    foreach ($aliases as $from => $to) {
        if (array_key_exists($from, $data) && !array_key_exists($to, $data)) {
            $data[$to] = $data[$from];
        }
    }

    $existing = null;
    if (!empty($data['id'])) {
        $existing = calGetAgentPolicy((int)$data['id'], $db);
        if ($existing === null || $existing['owner_user_id'] !== $ownerUserId) {
            throw new CalDomainException('policy.not_found', 'Agent policy not found.', 404);
        }
    }
    $agentId = (int)($data['agent_user_id'] ?? ($existing['agent_user_id'] ?? 0));
    $agent = $agentId > 0 ? calGetUserById($agentId, $db) : null;
    if ($agent === null) {
        throw new CalDomainException('agent.not_found', 'Agent user not found.', 404);
    }
    if (($agent['account_type'] ?? '') !== 'agent') {
        throw new InvalidArgumentException('agent_user_id must reference an account of type agent.');
    }

    $calendarId = array_key_exists('calendar_id', $data) ? $data['calendar_id'] : ($existing['calendar_id'] ?? null);
    $calendarId = ($calendarId === null || $calendarId === '') ? null : (int)$calendarId;
    if ($calendarId !== null) {
        $cal = calGetCalendar($calendarId, $db);
        if ($cal === null || $cal['owner_user_id'] !== $ownerUserId) {
            throw new CalDomainException('calendar.not_found', 'Calendar not found.', 404);
        }
    }
    if ($existing === null) {
        $stmt = $db->prepare('SELECT id FROM agent_policies WHERE owner_user_id = :o AND agent_user_id = :a AND calendar_id IS :c LIMIT 1');
        $stmt->execute([':o' => $ownerUserId, ':a' => $agentId, ':c' => $calendarId]);
        $found = $stmt->fetchColumn();
        $existing = $found === false ? null : calGetAgentPolicy((int)$found, $db);
    }
    $base = $existing ?? [
        'permission_level' => 'propose_hold', 'max_duration_minutes' => 60, 'min_notice_minutes' => 60, 'max_advance_days' => 30,
        'allowed_schedule_id' => null, 'hold_ttl_minutes' => 1440, 'allow_double_book' => false,
        'auto_confirm_max_attendees' => 5, 'allowed_source_types' => [], 'is_active' => true,
    ];

    $level = $data['permission_level'] ?? $base['permission_level'];
    if (!is_string($level) || !in_array($level, CAL_POLICY_LEVELS, true)) {
        throw new InvalidArgumentException('permission_level must be one of: ' . implode(', ', CAL_POLICY_LEVELS) . '.');
    }
    $scheduleId = array_key_exists('allowed_schedule_id', $data) ? $data['allowed_schedule_id'] : $base['allowed_schedule_id'];
    $scheduleId = ($scheduleId === null || $scheduleId === '') ? null : (int)$scheduleId;
    if ($scheduleId !== null) {
        $sched = calGetAvailabilitySchedule($scheduleId, $db);
        if ($sched === null || $sched['owner_user_id'] !== $ownerUserId) {
            throw new CalDomainException('availability.not_found', 'Availability schedule not found.', 404);
        }
    }
    $sources = $data['allowed_source_types'] ?? $data['allowed_source_types_json'] ?? $base['allowed_source_types'];
    if (is_string($sources)) {
        $sources = json_decode($sources, true);
    }
    if (!is_array($sources) || array_diff($sources, CAL_POLICY_SOURCE_TYPES) !== []) {
        throw new InvalidArgumentException('allowed_source_types must be a list drawn from: ' . implode(', ', CAL_POLICY_SOURCE_TYPES) . '.');
    }
    $row = [
        ':level' => $level,
        ':dur' => calPolicyInt($data, 'max_duration_minutes', (int)$base['max_duration_minutes'], 1, 1440),
        ':notice' => calPolicyInt($data, 'min_notice_minutes', (int)$base['min_notice_minutes'], 0, 525600),
        ':adv' => calPolicyInt($data, 'max_advance_days', (int)$base['max_advance_days'], 0, 3650),
        ':sched' => $scheduleId,
        ':ttl' => calPolicyInt($data, 'hold_ttl_minutes', (int)$base['hold_ttl_minutes'], 15, 10080),
        ':dbl' => (array_key_exists('allow_double_book', $data) ? (bool)$data['allow_double_book'] : (bool)$base['allow_double_book']) ? 1 : 0,
        ':auto' => calPolicyInt($data, 'auto_confirm_max_attendees', (int)$base['auto_confirm_max_attendees'], 0, 500),
        ':src' => json_encode(array_values(array_unique($sources))),
        ':act' => (array_key_exists('is_active', $data) ? (bool)$data['is_active'] : (bool)$base['is_active']) ? 1 : 0,
        ':t' => calUtcNow(),
    ];

    if ($existing !== null) {
        $db->prepare(
            'UPDATE agent_policies SET permission_level = :level, max_duration_minutes = :dur, min_notice_minutes = :notice,
                max_advance_days = :adv, allowed_schedule_id = :sched, hold_ttl_minutes = :ttl, allow_double_book = :dbl,
                auto_confirm_max_attendees = :auto, allowed_source_types_json = :src, is_active = :act, updated_at = :t
             WHERE id = :id'
        )->execute($row + [':id' => $existing['id']]);
        $id = $existing['id'];
    } else {
        $db->prepare(
            'INSERT INTO agent_policies (owner_user_id, agent_user_id, calendar_id, permission_level, max_duration_minutes,
                min_notice_minutes, max_advance_days, allowed_schedule_id, hold_ttl_minutes, allow_double_book,
                auto_confirm_max_attendees, allowed_source_types_json, is_active, created_at, updated_at)
             VALUES (:o, :a, :c, :level, :dur, :notice, :adv, :sched, :ttl, :dbl, :auto, :src, :act, :t, :t)'
        )->execute($row + [':o' => $ownerUserId, ':a' => $agentId, ':c' => $calendarId]);
        $id = (int)$db->lastInsertId();
    }
    $policy = calGetAgentPolicy($id, $db);
    calRecordAudit((int)$actorUser['id'], $existing === null ? 'agent_policy.create' : 'agent_policy.update', 'agent_policy', (string)$id, [
        'owner_user_id' => $ownerUserId, 'agent_user_id' => $agentId, 'calendar_id' => $calendarId,
        'permission_level' => $level, 'from_level' => $existing['permission_level'] ?? null, 'is_active' => $policy['is_active'],
    ], null, $db);
    return $policy;
}

function calDeleteAgentPolicy(int $id, array $actorUser, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    $policy = calGetAgentPolicy($id, $db);
    if ($policy === null) {
        throw new CalDomainException('policy.not_found', 'Agent policy not found.', 404);
    }
    if (!calPolicyIsOwnerOrAdmin($actorUser, $policy['owner_user_id'])) {
        throw new CalDomainException('auth.forbidden', 'Only the calendar owner or an administrator may delete agent policies.', 403);
    }
    $db->prepare('DELETE FROM agent_policies WHERE id = :id')->execute([':id' => $id]);
    calRecordAudit((int)$actorUser['id'], 'agent_policy.delete', 'agent_policy', (string)$id, [
        'owner_user_id' => $policy['owner_user_id'], 'agent_user_id' => $policy['agent_user_id'],
        'calendar_id' => $policy['calendar_id'], 'permission_level' => $policy['permission_level'],
    ], null, $db);
    return true;
}

// ---------------------------------------------------------------------------------------------
// Evaluator
// ---------------------------------------------------------------------------------------------

/** @return array<string,mixed> */
function calPolicyDecision(bool $allowed, string $mode, ?array $policy, array $extra = []): array
{
    return array_merge([
        'allowed' => $allowed, 'mode' => $mode, 'policy' => $policy, 'violations' => [],
        'code' => $allowed ? null : 'policy.denied', 'status' => $allowed ? 200 : 403,
        'message' => null, 'fallback_action' => null,
    ], $extra);
}

/**
 * Decide whether $actorUser may perform $action on $ownerUserId's calendars.
 * Context: calendar_id, start_utc, end_utc, all_day, timezone, attendees, source_type, rrule, now_utc (tests/dry-runs).
 * book_within_rules + create_event additionally requires start_utc/end_utc and checks every guardrail.
 *
 * @param array<string,mixed> $context
 * @return array{allowed:bool,mode:string,policy:?array,violations:list<array<string,mixed>>,code:?string,status:int,message:?string,fallback_action:?string}
 */
function calEvaluateAgentAction(array $actorUser, int $ownerUserId, string $action, array $context = [], ?PDO $db = null): array
{
    if (!in_array($action, CAL_POLICY_ACTIONS, true)) {
        throw new InvalidArgumentException('action must be one of: ' . implode(', ', CAL_POLICY_ACTIONS) . '.');
    }
    $db = $db ?? calGetDb();
    $actorId = (int)$actorUser['id'];
    if (calPolicyIsOwnerOrAdmin($actorUser, $ownerUserId)) {
        return calPolicyDecision(true, 'human', null);
    }
    if ($actorId === $ownerUserId) {
        return calPolicyDecision(true, 'owner', null);
    }
    if (($actorUser['account_type'] ?? '') !== 'agent') {
        return calPolicyDecision(false, 'denied', null, ['code' => 'policy.not_owner', 'message' => 'You do not have access to this calendar.']);
    }

    $calendarId = isset($context['calendar_id']) && $context['calendar_id'] !== '' ? (int)$context['calendar_id'] : null;
    $policy = calFindEffectiveAgentPolicy($actorId, $ownerUserId, $calendarId, $db);
    if ($policy === null || !$policy['is_active']) {
        return calPolicyDecision(false, 'agent', $policy, [
            'code' => 'policy.no_policy',
            'message' => $policy === null ? 'No agent policy grants this account access to that calendar.' : 'The agent policy for this calendar is inactive.',
        ]);
    }

    $rank = calPolicyRank($policy['permission_level']);
    $need = CAL_POLICY_ACTION_RANK[$action];
    $mutation = in_array($action, ['create_event', 'update_event', 'delete_event'], true);
    if ($rank < $need) {
        $approval = $mutation && $rank >= 3;
        return calPolicyDecision(false, 'agent', $policy, [
            'code' => $approval ? 'policy.approval_required' : 'policy.insufficient_permission',
            'message' => $approval
                ? 'This agent policy requires owner approval: submit a proposal instead.'
                : "Permission level '{$policy['permission_level']}' does not allow '$action'.",
            'fallback_action' => $rank >= 3 ? 'propose_hold' : null,
        ]);
    }
    if ($action !== 'create_event' || $rank >= 5 || !empty($context['precheck'])) {
        return calPolicyDecision(true, 'agent', $policy);
    }

    $violations = calCheckPolicyGuardrails($policy, $ownerUserId, $context, $db);
    if ($violations !== []) {
        return calPolicyDecision(false, 'agent', $policy, [
            'code' => 'policy.guardrail_exceeded',
            'message' => 'Request exceeds this agent\'s guardrails: ' . implode(', ', array_column($violations, 'rule')) . '. Submit a proposal instead.',
            'violations' => $violations,
            'fallback_action' => 'propose_hold',
        ]);
    }
    return calPolicyDecision(true, 'agent', $policy);
}

/**
 * Every book_within_rules guardrail. Returns the list of violated rules (empty = all pass).
 *
 * @param array<string,mixed> $policy
 * @param array<string,mixed> $ctx
 * @return list<array<string,mixed>>
 */
function calCheckPolicyGuardrails(array $policy, int $ownerUserId, array $ctx, PDO $db): array
{
    $tz = 'UTC';
    if (!empty($ctx['calendar_id']) && ($cal = calGetCalendar((int)$ctx['calendar_id'], $db)) !== null) {
        $tz = $cal['timezone'];
    }
    $tz = is_string($ctx['timezone'] ?? null) && calIsValidTimezone($ctx['timezone']) ? $ctx['timezone'] : $tz;
    $allDay = !empty($ctx['all_day']);
    $start = calNormalizeIsoUtc((string)($ctx['start_utc'] ?? ''), $allDay ? $tz : 'UTC');
    $end = calNormalizeIsoUtc((string)($ctx['end_utc'] ?? ''), $allDay ? $tz : 'UTC');
    if ($start === null || $end === null || $start >= $end) {
        throw new InvalidArgumentException('start_utc and end_utc are required and start_utc must be before end_utc.');
    }
    $now = isset($ctx['now_utc']) && $ctx['now_utc'] !== '' ? calAvailInstant($ctx['now_utc'], 'now_utc') : calUtcNow();
    $startTs = calAvailTs($start);
    $durationMin = (int)ceil((calAvailTs($end) - $startTs) / 60);
    $v = [];
    $add = static function (string $rule, string $message, mixed $limit, mixed $actual) use (&$v): void {
        $v[] = ['rule' => $rule, 'message' => $message, 'limit' => $limit, 'actual' => $actual];
    };

    if ($durationMin > $policy['max_duration_minutes']) {
        $add('max_duration_minutes', "Duration {$durationMin} min exceeds the allowed {$policy['max_duration_minutes']} min.", $policy['max_duration_minutes'], $durationMin);
    }
    if ($startTs < calAvailTs($now) + $policy['min_notice_minutes'] * 60) {
        $add('min_notice_minutes', "Start must be at least {$policy['min_notice_minutes']} min from now.", $policy['min_notice_minutes'], (int)floor(($startTs - calAvailTs($now)) / 60));
    }
    if ($startTs > calAvailTs($now) + $policy['max_advance_days'] * 86400) {
        $add('max_advance_days', "Start is more than {$policy['max_advance_days']} days ahead.", $policy['max_advance_days'], (int)floor(($startTs - calAvailTs($now)) / 86400));
    }
    if (isset($ctx['rrule']) && trim((string)$ctx['rrule']) !== '') {
        $add('recurrence', 'Recurring events cannot be booked automatically.', false, true);
    }
    if (isset($ctx['attendees']) && count(is_array($ctx['attendees']) ? $ctx['attendees'] : []) > $policy['auto_confirm_max_attendees']) {
        $add('auto_confirm_max_attendees', "More than {$policy['auto_confirm_max_attendees']} attendees.", $policy['auto_confirm_max_attendees'], count($ctx['attendees']));
    }
    if ($policy['allowed_source_types'] !== []) {
        $src = (string)($ctx['source_type'] ?? 'agent');
        if (!in_array($src, $policy['allowed_source_types'], true)) {
            $add('allowed_source_types', "Source type '$src' is not allowed.", $policy['allowed_source_types'], $src);
        }
    }
    $opts = ['now_utc' => $now];
    if ($policy['allowed_schedule_id'] !== null) {
        $opts['schedule_id'] = $policy['allowed_schedule_id'];
    }
    foreach (calIsSlotAvailable($ownerUserId, $start, $end, $opts, $db)['conflicts'] as $c) {
        if ($c['type'] === 'outside_schedule') {
            $add('allowed_schedule_id', 'Outside the owner\'s allowed working hours.', $policy['allowed_schedule_id'], 'outside_schedule');
        } elseif ($c['type'] === 'busy' && !$policy['allow_double_book']) {
            $add('allow_double_book', 'Conflicts with an existing busy block.', false, ['start_utc' => $c['start_utc'], 'end_utc' => $c['end_utc']]);
        }
    }
    return $v;
}

/**
 * Like calEvaluateAgentAction but throws CalDomainException (403) carrying violations on denial.
 * Returns the (allowed) decision.
 *
 * @param array<string,mixed> $context
 * @return array<string,mixed>
 */
function calAssertAgentCan(array $actorUser, int $ownerUserId, string $action, array $context = [], ?PDO $db = null): array
{
    $d = calEvaluateAgentAction($actorUser, $ownerUserId, $action, $context, $db);
    if (!$d['allowed']) {
        throw new CalDomainException((string)$d['code'], (string)$d['message'], (int)$d['status'], [
            'action' => $action,
            'permission_level' => $d['policy']['permission_level'] ?? null,
            'violations' => $d['violations'],
            'fallback_action' => $d['fallback_action'],
        ]);
    }
    return $d;
}

/** True when $user is an agent acting on someone else's data (i.e. policies apply). */
function calIsAgentActingFor(array $user, int $ownerUserId): bool
{
    return ($user['account_type'] ?? '') === 'agent' && (int)$user['id'] !== $ownerUserId;
}

/** Endpoint guard: enforce policy only for agents acting on another user's calendars. */
function calAgentGuard(array $user, int $ownerUserId, string $action, array $context = []): void
{
    if (calIsAgentActingFor($user, $ownerUserId)) {
        calAssertAgentCan($user, $ownerUserId, $action, $context);
    }
}

/** Coarse yes/no used by calCanAccessCalendar (levels: freebusy | read | write). Never throws. */
function calAgentHasAccess(array $agent, array $calendar, string $level): bool
{
    if ($level === 'write' && !isset($calendar['id'])) {
        return false; // agents never write availability schedules
    }
    $action = ['freebusy' => 'freebusy', 'read' => 'read_events'][$level] ?? 'create_event';
    $ctx = ['precheck' => true];
    if (isset($calendar['id'])) {
        $ctx['calendar_id'] = (int)$calendar['id'];
    }
    return calEvaluateAgentAction($agent, (int)$calendar['owner_user_id'], $action, $ctx)['allowed'];
}

/**
 * Restrict a requested calendar-id list to the agent's policy scope. Returns $requested unchanged for
 * non-agents/owners and wildcard policies; a pinned-only agent is clamped to its calendars ([0] = none).
 *
 * @return list<int>|array
 */
function calAgentScopeCalendarIds(array $user, int $ownerUserId, mixed $requested = []): array
{
    $requested = is_array($requested) ? $requested : [];
    if (!calIsAgentActingFor($user, $ownerUserId)) {
        return $requested;
    }
    $pinned = [];
    foreach (calListAgentPolicies($ownerUserId, (int)$user['id']) as $p) {
        if (!$p['is_active']) {
            continue;
        }
        if ($p['calendar_id'] === null) {
            return $requested;
        }
        $pinned[] = $p['calendar_id'];
    }
    $ids = $requested === [] ? $pinned : array_values(array_intersect(array_map('intval', $requested), $pinned));
    return $ids === [] ? [0] : $ids;
}
