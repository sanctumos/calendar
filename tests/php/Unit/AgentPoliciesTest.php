<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalDomainException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class AgentPoliciesTest extends TestCase
{
    private const NOW = '2026-01-01T00:00:00Z';
    private const GOOD_START = '2026-01-05T16:00:00Z'; // Monday 10:00 America/Chicago
    private const GOOD_END = '2026-01-05T16:30:00Z';

    private PDO $db;
    private array $alice;
    private array $bob;
    private array $admin;
    private array $agent;
    private int $cal;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/agent_policies.php';
        $GLOBALS['__cal_test_mode'] = true;
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $mk = fn(string $n, array $x = []) => calCreateUser(array_merge(['username' => $n, 'email' => "$n@example.com", 'password' => 'correct-horse', 'timezone' => 'America/Chicago'], $x), $this->db);
        $this->alice = $mk('alice');
        $this->bob = $mk('bob');
        $this->admin = $mk('root', ['role' => 'admin']);
        $this->agent = $mk('amy', ['account_type' => 'agent']);
        $this->cal = calCreateCalendar($this->alice['id'], ['name' => 'Work'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode']);
        parent::tearDown();
    }

    private function policy(string $level, array $extra = []): array
    {
        return calUpsertAgentPolicy($this->alice['id'], array_merge(['agent_user_id' => $this->agent['id'], 'permission_level' => $level], $extra), $this->alice, $this->db);
    }

    private function ctx(array $extra = []): array
    {
        return array_merge([
            'calendar_id' => $this->cal, 'start_utc' => self::GOOD_START, 'end_utc' => self::GOOD_END, 'now_utc' => self::NOW,
        ], $extra);
    }

    private function eval(string $action, array $extra = [], ?array $actor = null): array
    {
        return calEvaluateAgentAction($actor ?? $this->agent, $this->alice['id'], $action, $this->ctx($extra), $this->db);
    }

    /** @return array<string,array{0:string,1:string,2:bool,3:?string}> */
    public static function truthTable(): array
    {
        $ins = 'policy.insufficient_permission';
        $app = 'policy.approval_required';
        $rows = [
            'freebusy_only' => ['freebusy' => [true, null], 'read_events' => [false, $ins], 'propose_hold' => [false, $ins], 'create_event' => [false, $ins], 'update_event' => [false, $ins], 'delete_event' => [false, $ins]],
            'read_details' => ['freebusy' => [true, null], 'read_events' => [true, null], 'propose_hold' => [false, $ins], 'create_event' => [false, $ins], 'update_event' => [false, $ins], 'delete_event' => [false, $ins]],
            'propose_hold' => ['freebusy' => [true, null], 'read_events' => [true, null], 'propose_hold' => [true, null], 'create_event' => [false, $app], 'update_event' => [false, $app], 'delete_event' => [false, $app]],
            'book_within_rules' => ['freebusy' => [true, null], 'read_events' => [true, null], 'propose_hold' => [true, null], 'create_event' => [true, null], 'update_event' => [false, $app], 'delete_event' => [false, $app]],
            'full_manage' => ['freebusy' => [true, null], 'read_events' => [true, null], 'propose_hold' => [true, null], 'create_event' => [true, null], 'update_event' => [true, null], 'delete_event' => [true, null]],
        ];
        $out = [];
        foreach ($rows as $level => $actions) {
            foreach ($actions as $action => [$allowed, $code]) {
                $out["$level x $action"] = [$level, $action, $allowed, $code];
            }
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('truthTable')]
    public function testTruthTable(string $level, string $action, bool $allowed, ?string $code): void
    {
        $this->policy($level);
        $d = $this->eval($action);
        $this->assertSame($allowed, $d['allowed'], json_encode($d));
        $this->assertSame($code, $d['code']);
        $this->assertSame($allowed ? 200 : 403, $d['status']);
        $this->assertSame('agent', $d['mode']);
        if (!$allowed && in_array($level, ['propose_hold', 'book_within_rules'], true)) {
            $this->assertSame('propose_hold', $d['fallback_action']);
        }
    }

    public function testHumansBypassAndStrangersDenied(): void
    {
        foreach ([$this->alice, $this->admin] as $u) {
            $d = $this->eval('delete_event', [], $u);
            $this->assertTrue($d['allowed']);
            $this->assertSame('human', $d['mode']);
            $this->assertNull($d['policy']);
        }
        $d = $this->eval('freebusy', [], $this->bob);
        $this->assertFalse($d['allowed']);
        $this->assertSame('policy.not_owner', $d['code']);
        // an agent owning the calendar itself is the owner
        $own = calCreateCalendar($this->agent['id'], ['name' => 'Mine'], $this->db);
        $d = calEvaluateAgentAction($this->agent, $this->agent['id'], 'delete_event', ['calendar_id' => $own['id']], $this->db);
        $this->assertSame('owner', $d['mode']);
        $this->assertTrue($d['allowed']);
        $this->expectException(InvalidArgumentException::class);
        $this->eval('teleport');
    }

    public function testNoPolicyAndInactivePolicyDenied(): void
    {
        $d = $this->eval('freebusy');
        $this->assertSame('policy.no_policy', $d['code']);
        $p = $this->policy('full_manage', ['is_active' => false]);
        $d = $this->eval('freebusy');
        $this->assertFalse($d['allowed']);
        $this->assertSame('policy.no_policy', $d['code']);
        $this->assertStringContainsString('inactive', $d['message']);
        $this->policy('full_manage', ['id' => $p['id'], 'is_active' => true]);
        $this->assertTrue($this->eval('delete_event')['allowed']);
    }

    public function testCalendarSpecificBeatsWildcard(): void
    {
        $other = calCreateCalendar($this->alice['id'], ['name' => 'Personal'], $this->db)['id'];
        $this->policy('full_manage');
        $pinned = $this->policy('freebusy_only', ['calendar_id' => $other]);
        $this->assertTrue($this->eval('delete_event')['allowed']);
        $this->assertSame('policy.insufficient_permission', $this->eval('read_events', ['calendar_id' => $other])['code']);
        // disabling the pinned row must NOT fall back to the broader wildcard grant
        $this->policy('freebusy_only', ['id' => $pinned['id'], 'is_active' => false]);
        $this->assertSame('policy.no_policy', $this->eval('freebusy', ['calendar_id' => $other])['code']);
        $found = calFindEffectiveAgentPolicy($this->agent['id'], $this->alice['id'], $other, $this->db);
        $this->assertSame($pinned['id'], $found['id']);
        $this->assertSame('full_manage', calFindEffectiveAgentPolicy($this->agent['id'], $this->alice['id'], $this->cal, $this->db)['permission_level']);
    }

    public function testPinnedOnlyPolicyScope(): void
    {
        $other = calCreateCalendar($this->alice['id'], ['name' => 'Personal'], $this->db)['id'];
        $this->policy('read_details', ['calendar_id' => $this->cal]);
        $this->assertTrue($this->eval('read_events')['allowed']);
        $this->assertSame('policy.no_policy', $this->eval('read_events', ['calendar_id' => $other])['code']);
        $this->assertTrue($this->eval('read_events', ['calendar_id' => null])['allowed']); // owner-wide (no calendar) falls to pinned row
        $this->assertSame([$this->cal], calAgentScopeCalendarIds($this->agent, $this->alice['id']));
        $this->assertSame([$this->cal], calAgentScopeCalendarIds($this->agent, $this->alice['id'], [$this->cal, $other]));
        $this->assertSame([0], calAgentScopeCalendarIds($this->agent, $this->alice['id'], [$other]));
        $this->assertSame([5], calAgentScopeCalendarIds($this->alice, $this->alice['id'], [5]));
        $this->assertSame([0], calAgentScopeCalendarIds($this->agent, $this->bob['id'])); // no policy at all => nothing in scope
        $this->policy('full_manage'); // wildcard => unrestricted
        $this->assertSame([$other], calAgentScopeCalendarIds($this->agent, $this->alice['id'], [$other]));
    }

    public function testBookWithinRulesHappyPath(): void
    {
        $this->policy('book_within_rules');
        $d = $this->eval('create_event', ['attendees' => [['email' => 'a@x.com']]]);
        $this->assertTrue($d['allowed'], json_encode($d));
        $this->assertSame([], $d['violations']);
    }

    private function violated(array $policyExtra, array $ctx, string $rule): array
    {
        $this->policy('book_within_rules', $policyExtra);
        $d = $this->eval('create_event', $ctx);
        $this->assertFalse($d['allowed'], json_encode($d));
        $this->assertSame('policy.guardrail_exceeded', $d['code']);
        $this->assertSame('propose_hold', $d['fallback_action']);
        $this->assertContains($rule, array_column($d['violations'], 'rule'));
        return $d;
    }

    public function testGuardrailMaxDuration(): void
    {
        $this->violated(['max_duration_minutes' => 15], [], 'max_duration_minutes');
    }

    public function testGuardrailMinNotice(): void
    {
        $this->violated(['min_notice_minutes' => 60 * 24 * 10], [], 'min_notice_minutes');
    }

    public function testGuardrailMaxAdvanceDays(): void
    {
        $this->violated(['max_horizon_days' => 2], [], 'max_advance_days'); // alias accepted
        $this->assertSame(2, calFindEffectiveAgentPolicy($this->agent['id'], $this->alice['id'], null, $this->db)['max_advance_days']);
    }

    public function testGuardrailWorkingHoursSchedule(): void
    {
        $sched = calListAvailabilitySchedules($this->alice['id'], $this->db)[0]['id'];
        $this->policy('book_within_rules', ['allowed_schedule_id' => $sched]);
        $this->assertTrue($this->eval('create_event')['allowed']);
        $this->violated(['allowed_schedule_id' => $sched], ['start_utc' => '2026-01-10T16:00:00Z', 'end_utc' => '2026-01-10T16:30:00Z'], 'allowed_schedule_id'); // Saturday
    }

    public function testGuardrailConflictsAndOverride(): void
    {
        calCreateEvent(['calendar_id' => $this->cal, 'title' => 'Busy', 'start_utc' => self::GOOD_START, 'end_utc' => self::GOOD_END], $this->alice, $this->db);
        $this->violated([], [], 'allow_double_book');
        $d = $this->violated(['allow_double_book' => false], ['start_utc' => '2026-01-05T16:15:00Z', 'end_utc' => '2026-01-05T16:45:00Z'], 'allow_double_book');
        $this->assertArrayNotHasKey('title', $d['violations'][0]['actual']);
        $this->policy('book_within_rules', ['allow_override_conflicts' => true]); // alias
        $this->assertTrue($this->eval('create_event')['allowed']);
    }

    public function testGuardrailAttendeeCountSourcesAndRecurrence(): void
    {
        $many = array_map(static fn(int $i): array => ['email' => "p$i@x.com"], range(1, 3));
        $this->violated(['auto_confirm_max_attendees' => 2], ['attendees' => $many], 'auto_confirm_max_attendees');
        $this->violated(['allowed_source_types' => ['crm'], 'auto_confirm_max_attendees' => 5], ['source_type' => 'email'], 'allowed_source_types');
        $this->violated(['allowed_source_types' => ['crm']], [], 'allowed_source_types'); // default source is 'agent'
        $this->policy('book_within_rules', ['allowed_source_types' => ['agent']]);
        $this->assertTrue($this->eval('create_event')['allowed']);
        $this->violated(['allowed_source_types' => []], ['rrule' => 'FREQ=DAILY'], 'recurrence');
    }

    public function testAllDayAndBadTimesAndTimezoneContext(): void
    {
        $this->policy('book_within_rules', ['max_duration_minutes' => 1440, 'min_notice_minutes' => 0]);
        $d = $this->eval('create_event', ['all_day' => true, 'start_utc' => '2026-01-06', 'end_utc' => '2026-01-07', 'timezone' => 'Europe/Paris']);
        $this->assertTrue($d['allowed'], json_encode($d));
        $this->expectException(InvalidArgumentException::class);
        $this->eval('create_event', ['start_utc' => 'nope']);
    }

    public function testAssertThrowsStructured(): void
    {
        $this->policy('book_within_rules', ['max_duration_minutes' => 5]);
        try {
            calAssertAgentCan($this->agent, $this->alice['id'], 'create_event', $this->ctx(), $this->db);
            $this->fail('expected exception');
        } catch (CalDomainException $e) {
            $this->assertSame('policy.guardrail_exceeded', $e->errorCode);
            $this->assertSame(403, $e->status);
            $this->assertSame('propose_hold', $e->details['fallback_action']);
            $this->assertNotEmpty($e->details['violations']);
        }
        $this->assertTrue(calAssertAgentCan($this->agent, $this->alice['id'], 'freebusy', [], $this->db)['allowed']);
        calAgentGuard($this->alice, $this->alice['id'], 'delete_event'); // owners pass
        $this->expectException(CalDomainException::class);
        calAgentGuard($this->agent, $this->alice['id'], 'delete_event', ['calendar_id' => $this->cal]);
    }

    public function testCrudValidationAndAudit(): void
    {
        $p = $this->policy('propose_hold');
        $this->assertSame(1440, $p['hold_ttl_minutes']);
        $this->assertTrue($p['is_active']);
        $this->assertSame($p['id'], calGetAgentPolicy($p['id'], $this->db)['id']);
        $this->assertNull(calGetAgentPolicy(9999, $this->db));
        // same (agent, calendar) updates in place, keeping untouched fields
        $p2 = $this->policy('read_details', ['hold_ttl_minutes' => 60]);
        $this->assertSame($p['id'], $p2['id']);
        $this->assertSame('read_details', $p2['permission_level']);
        $p3 = $this->policy('read_details', ['id' => $p['id'], 'max_duration_minutes' => 90]);
        $this->assertSame(60, $p3['hold_ttl_minutes']);
        $this->assertCount(1, calListAgentPolicies($this->alice['id'], null, $this->db));
        $this->assertCount(0, calListAgentPolicies($this->alice['id'], 999, $this->db));
        $this->assertCount(1, calListAgentPolicies($this->alice['id'], $this->agent['id'], $this->db));
        $this->assertCount(1, calListPoliciesForAgent($this->agent['id'], true, $this->db));
        $this->policy('read_details', ['id' => $p['id'], 'is_active' => false]);
        $this->assertCount(0, calListPoliciesForAgent($this->agent['id'], true, $this->db));
        $this->assertCount(1, calListPoliciesForAgent($this->agent['id'], false, $this->db));
        // admin may manage on behalf of the owner
        calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->agent['id'], 'id' => $p['id'], 'is_active' => true], $this->admin, $this->db);

        $bad = [
            ['permission_level' => 'god'], ['hold_ttl_minutes' => 14], ['hold_ttl_minutes' => 10081], ['hold_ttl_minutes' => 'x'],
            ['max_duration_minutes' => 0], ['min_notice_minutes' => -1], ['max_advance_days' => 99999], ['auto_confirm_max_attendees' => 1.5],
            ['allowed_source_types' => ['fax']], ['allowed_source_types' => 'zzz'],
        ];
        foreach ($bad as $b) {
            try {
                $this->policy('propose_hold', $b);
                $this->fail('accepted ' . json_encode($b));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['crm'], $this->policy('propose_hold', ['allowed_source_types_json' => '["crm"]'])['allowed_source_types']);
        $this->assertSame(10080, $this->policy('propose_hold', ['hold_ttl_minutes' => 10080])['hold_ttl_minutes']);
        $this->assertNull($this->policy('propose_hold', ['allowed_schedule_id' => ''])['allowed_schedule_id']);

        $codes = [];
        foreach ([
            fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => 9999], $this->alice, $this->db),
            fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->bob['id']], $this->alice, $this->db) ?: null,
            fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->agent['id'], 'calendar_id' => 9999], $this->alice, $this->db),
            fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->agent['id'], 'id' => 9999], $this->alice, $this->db),
            fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->agent['id'], 'allowed_schedule_id' => 9999], $this->alice, $this->db),
            fn() => calUpsertAgentPolicy(99999, ['agent_user_id' => $this->agent['id']], $this->admin, $this->db),
            fn() => calDeleteAgentPolicy(9999, $this->alice, $this->db),
        ] as $fn) {
            try {
                $fn();
            } catch (CalDomainException $e) {
                $codes[] = $e->errorCode;
            } catch (InvalidArgumentException) {
                $codes[] = 'invalid';
            }
        }
        $this->assertSame(['agent.not_found', 'invalid', 'calendar.not_found', 'policy.not_found', 'availability.not_found', 'user.not_found', 'policy.not_found'], $codes);

        // someone else's calendar / schedule cannot be pinned
        $bobCal = calCreateCalendar($this->bob['id'], ['name' => 'B'], $this->db)['id'];
        $this->expectException(CalDomainException::class);
        $this->policy('propose_hold', ['calendar_id' => $bobCal]);
    }

    public function testAuditAndDelete(): void
    {
        $p = $this->policy('full_manage');
        $this->policy('read_details', ['id' => $p['id']]);
        $this->assertTrue(calDeleteAgentPolicy($p['id'], $this->alice, $this->db));
        $this->assertNull(calGetAgentPolicy($p['id'], $this->db));
        $actions = array_column(calListAuditLogs(['entity_type' => 'agent_policy'], $this->db), 'action');
        sort($actions);
        $this->assertSame(['agent_policy.create', 'agent_policy.delete', 'agent_policy.update'], $actions);
        $this->assertSame('policy.no_policy', $this->eval('freebusy')['code']);
    }

    public function testAgentsAndStrangersCannotMutatePolicies(): void
    {
        $p = $this->policy('propose_hold');
        foreach ([$this->agent, $this->bob] as $actor) {
            foreach ([
                fn() => calUpsertAgentPolicy($this->alice['id'], ['agent_user_id' => $this->agent['id'], 'permission_level' => 'full_manage'], $actor, $this->db),
                fn() => calDeleteAgentPolicy($p['id'], $actor, $this->db),
            ] as $fn) {
                try {
                    $fn();
                    $this->fail('mutation allowed');
                } catch (CalDomainException $e) {
                    $this->assertSame(403, $e->status);
                }
            }
        }
        $this->assertSame('propose_hold', calGetAgentPolicy($p['id'], $this->db)['permission_level']);
        // an agent that owns itself still cannot grant itself access to its own data as a "human"
        try {
            calUpsertAgentPolicy($this->agent['id'], ['agent_user_id' => $this->agent['id']], $this->agent, $this->db);
            $this->fail('agent self-grant allowed');
        } catch (CalDomainException $e) {
            $this->assertSame('auth.forbidden', $e->errorCode);
        }
    }

    public function testHooks(): void
    {
        $ev = calCreateEvent(['calendar_id' => $this->cal, 'title' => 'X', 'start_utc' => self::GOOD_START, 'end_utc' => self::GOOD_END], $this->alice, $this->db);
        $cal = calGetCalendar($this->cal, $this->db);
        $this->assertFalse(calCanAccessCalendar($this->agent, $cal, 'read')); // no policy
        $this->policy('freebusy_only');
        $this->assertTrue(calCanAccessCalendar($this->agent, $cal, 'freebusy'));
        $this->assertFalse(calCanAccessCalendar($this->agent, $cal, 'read'));
        $this->assertFalse(calCanAccessCalendar($this->agent, $cal, 'write'));
        $this->policy('read_details');
        $this->assertTrue(calCanAccessCalendar($this->agent, $cal, 'read'));
        $this->assertFalse(calCanAccessCalendar($this->agent, $cal, 'write'));
        $this->policy('book_within_rules');
        $this->assertTrue(calCanAccessCalendar($this->agent, $cal, 'write'));
        $this->assertFalse(calCanAccessCalendar($this->agent, ['owner_user_id' => $this->alice['id']], 'write')); // availability
        $this->assertTrue(calCanAccessCalendar($this->agent, ['owner_user_id' => $this->alice['id']], 'read'));

        // availability target resolution
        $this->assertSame($this->alice['id'], calAvailabilityTargetUserId($this->agent, $this->alice['id'], 'freebusy'));
        try {
            calAvailabilityTargetUserId($this->agent, $this->alice['id'], 'write');
            $this->fail();
        } catch (CalDomainException $e) {
            $this->assertSame('policy.insufficient_permission', $e->errorCode);
        }
        $this->policy('freebusy_only');
        $this->assertSame($this->alice['id'], calAvailabilityTargetUserId($this->agent, $this->alice['id'], 'freebusy'));
        $this->expectException(CalDomainException::class);
        calAvailabilityTargetUserId($this->agent, $this->alice['id'], 'read');
        unset($ev);
    }
}
