<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalApiResponse;
use CalDomainException;
use CalVersionConflictException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class CalendarsAndEventsTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $bob;
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/calendars.php';
        require_once __DIR__ . '/../../../public/includes/events.php';
        $GLOBALS['__cal_test_mode'] = true;
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->alice = calCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'correct-horse'], $this->db);
        $this->bob = calCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'correct-horse'], $this->db);
        $this->admin = calCreateUser(['username' => 'root', 'email' => 'root@example.com', 'password' => 'correct-horse', 'role' => 'admin'], $this->db);
        // calCreateUser seeds a "Personal" default calendar per human; start each test from a clean slate
        $this->db->exec('DELETE FROM calendars');
    }

    public function testUserSeededCalendarWorksWithoutFeedToken(): void
    {
        $u = calCreateUser(['username' => 'carol', 'email' => 'carol@example.com', 'password' => 'correct-horse'], $this->db);
        $seeded = calListCalendars($u['id'], false, $this->db);
        $this->assertCount(1, $seeded);
        $this->assertNull($seeded[0]['feed_token']);
        $this->assertTrue($seeded[0]['is_default']);
        $rot = calUpdateCalendar($seeded[0]['id'], ['rotate_feed_token' => true], $this->db);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $rot['feed_token']);
        $this->assertSame($u['id'], $this->ev($seeded[0]['id'])['calendar_id'] === $seeded[0]['id'] ? $u['id'] : 0);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode']);
        parent::tearDown();
    }

    private function cal(array $extra = [], ?array $owner = null): array
    {
        return calCreateCalendar(($owner ?? $this->alice)['id'], array_merge(['name' => 'Work'], $extra), $this->db);
    }

    private function ev(int $calId, array $extra = []): array
    {
        return calCreateEvent(array_merge([
            'calendar_id' => $calId, 'title' => 'Standup',
            'start_utc' => '2026-03-06T15:00:00Z', 'end_utc' => '2026-03-06T16:00:00Z',
        ], $extra), $this->alice, $this->db);
    }

    private function expectInvalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    private function expectDomain(callable $fn, string $code, int $status): void
    {
        try {
            $fn();
            $this->fail('expected CalDomainException');
        } catch (CalDomainException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($status, $e->status);
        }
    }

    // ---------------------------------------------------------------- calendars

    public function testCreateCalendarDefaultsAndFeedToken(): void
    {
        $c = $this->cal();
        $this->assertSame('Work', $c['name']);
        $this->assertSame('work', $c['slug']);
        $this->assertSame('ev-1', $c['color']);
        $this->assertSame('America/Chicago', $c['timezone']);
        $this->assertTrue($c['is_default'], 'first calendar becomes the default');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $c['feed_token']);
        $this->assertArrayNotHasKey('export_token_hash', $c);
        $row = $this->db->query('SELECT export_token_hash, export_token_ciphertext FROM calendars')->fetch();
        $this->assertSame(hash('sha256', $c['feed_token']), $row['export_token_hash']);
        $this->assertStringNotContainsString($c['feed_token'], $row['export_token_ciphertext']);

        $second = $this->cal(['color' => '#AABBCC', 'timezone' => 'UTC', 'export_mode' => 'busy_only', 'include_in_freebusy' => false]);
        $this->assertSame('work-2', $second['slug']);
        $this->assertSame('#aabbcc', $second['color']);
        $this->assertSame('busy_only', $second['export_mode']);
        $this->assertFalse($second['include_in_freebusy']);
        $this->assertFalse($second['is_default']);
        $this->assertNotSame($c['feed_token'], $second['feed_token']);
        $this->assertSame('calendar', calCreateCalendar($this->bob['id'], ['name' => '!!!'], $this->db)['slug']);
    }

    public function testCreateCalendarValidation(): void
    {
        foreach ([
            ['name' => ''], ['name' => str_repeat('x', 101)], ['name' => 'a', 'color' => 'red'], ['name' => 'a', 'color' => 'ev-7'],
            ['name' => 'a', 'color' => 5], ['name' => 'a', 'timezone' => 'Mars/Base'], ['name' => 'a', 'timezone' => 5],
            ['name' => 'a', 'export_mode' => 'weird'],
        ] as $data) {
            $this->expectInvalid(fn() => calCreateCalendar($this->alice['id'], $data, $this->db));
        }
        $this->expectDomain(fn() => calCreateCalendar(9999, ['name' => 'x'], $this->db), 'user.not_found', 404);
        foreach (range(1, 6) as $i) {
            $this->assertSame("ev-$i", calCreateCalendar($this->alice['id'], ['name' => "c$i", 'color' => "ev-$i"], $this->db)['color']);
        }
    }

    public function testCreateWithIsDefaultMovesDefault(): void
    {
        $a = $this->cal(['name' => 'A']);
        $b = $this->cal(['name' => 'B', 'is_default' => true]);
        $this->assertTrue($b['is_default']);
        $this->assertFalse(calGetCalendar($a['id'], $this->db)['is_default']);
        $this->assertNull(calGetCalendar(9999, $this->db));
    }

    public function testListCalendarsOwnerScopingAndArchived(): void
    {
        $a = $this->cal(['name' => 'Alpha']);
        $b = $this->cal(['name' => 'beta']);
        $this->cal(['name' => 'Bobs'], $this->bob);
        $names = array_column(calListCalendars($this->alice['id'], false, $this->db), 'name');
        $this->assertSame(['Alpha', 'beta'], $names); // default first, then by name
        calDeleteCalendar($b['id'], $this->db);
        $this->assertSame(['Alpha'], array_column(calListCalendars($this->alice['id'], false, $this->db), 'name'));
        $this->assertCount(2, calListCalendars($this->alice['id'], true, $this->db));
        $this->assertNotNull($a);
    }

    public function testUpdateCalendarAndFeedTokenRotation(): void
    {
        $a = $this->cal();
        $b = $this->cal(['name' => 'Home']);
        $u = calUpdateCalendar($b['id'], ['name' => 'Home Base', 'color' => 'ev-3', 'timezone' => 'UTC', 'export_mode' => 'busy_only', 'include_in_freebusy' => false], $this->db);
        $this->assertSame('home-base', $u['slug']);
        $this->assertSame(['ev-3', 'UTC', 'busy_only', false], [$u['color'], $u['timezone'], $u['export_mode'], $u['include_in_freebusy']]);
        $this->assertSame($b['feed_token'], $u['feed_token'], 'token unchanged without rotate flag');

        $r = calUpdateCalendar($b['id'], ['rotate_feed_token' => true], $this->db);
        $this->assertNotSame($b['feed_token'], $r['feed_token']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $r['feed_token']);
        $hash = $this->db->query('SELECT export_token_hash FROM calendars WHERE id = ' . $b['id'])->fetchColumn();
        $this->assertSame(hash('sha256', $r['feed_token']), $hash);

        // is_default flips atomically
        $d = calUpdateCalendar($b['id'], ['is_default' => true], $this->db);
        $this->assertTrue($d['is_default']);
        $this->assertFalse(calGetCalendar($a['id'], $this->db)['is_default']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM calendars WHERE owner_user_id = ' . $this->alice['id'] . ' AND is_default = 1')->fetchColumn());
        // true on the existing default is a no-op, unsetting the default is refused
        $this->assertTrue(calUpdateCalendar($b['id'], ['is_default' => true], $this->db)['is_default']);
        $this->expectDomain(fn() => calUpdateCalendar($b['id'], ['is_default' => false], $this->db), 'calendar.default_required', 409);
        // false on a non-default is fine
        $this->assertFalse(calUpdateCalendar($a['id'], ['is_default' => false], $this->db)['is_default']);
    }

    public function testUpdateCalendarErrors(): void
    {
        $a = $this->cal();
        $this->expectDomain(fn() => calUpdateCalendar(9999, ['name' => 'x'], $this->db), 'calendar.not_found', 404);
        $this->expectInvalid(fn() => calUpdateCalendar($a['id'], ['name' => ''], $this->db));
        $this->expectInvalid(fn() => calUpdateCalendar($a['id'], ['color' => 'nope'], $this->db));
        $b = $this->cal(['name' => 'Other']);
        calDeleteCalendar($b['id'], $this->db);
        $this->expectDomain(fn() => calUpdateCalendar($b['id'], ['name' => 'x'], $this->db), 'calendar.archived', 409);
    }

    public function testDeleteCalendarArchivesAndPromotesDefault(): void
    {
        $a = $this->cal(['name' => 'A']);
        $this->expectDomain(fn() => calDeleteCalendar($a['id'], $this->db), 'calendar.default_required', 409);
        $this->assertNull(calGetCalendar($a['id'], $this->db)['archived_at']);

        $b = $this->cal(['name' => 'B']);
        $arch = calDeleteCalendar($a['id'], $this->db);
        $this->assertNotNull($arch['archived_at']);
        $this->assertFalse($arch['is_default']);
        $this->assertTrue(calGetCalendar($b['id'], $this->db)['is_default'], 'other calendar promoted');
        $this->expectDomain(fn() => calDeleteCalendar($a['id'], $this->db), 'calendar.archived', 409);
        $this->expectDomain(fn() => calDeleteCalendar(9999, $this->db), 'calendar.not_found', 404);
        // an archived default-less owner: archiving a non-default calendar is always fine
        $c = $this->cal(['name' => 'C']);
        $this->assertNotNull(calDeleteCalendar($c['id'], $this->db)['archived_at']);
    }

    public function testAuthorizationHook(): void
    {
        $c = $this->cal();
        $this->assertTrue(calCanAccessCalendar($this->alice, $c, 'write'));
        $this->assertFalse(calCanAccessCalendar($this->bob, $c, 'read'));
        $this->assertTrue(calCanAccessCalendar($this->admin, $c, 'write'));
        $agent = calCreateUser(['username' => 'amy', 'email' => 'amy@example.com', 'password' => 'correct-horse', 'role' => 'admin', 'account_type' => 'agent'], $this->db);
        $this->assertFalse(calCanAccessCalendar($agent, $c, 'read'), 'agents never get admin bypass');
        $own = calCreateCalendar($agent['id'], ['name' => 'Agent'], $this->db);
        $this->assertTrue(calCanAccessCalendar($agent, $own, 'write'));
    }

    public function testApiHandleExceptionMapping(): void
    {
        $capture = function (\Throwable $e): array {
            try {
                calApiHandleException($e);
            } catch (CalApiResponse $r) {
                return [$r->status, $r->body];
            }
            $this->fail('no response');
        };
        [$s, $b] = $capture(new InvalidArgumentException('bad'));
        $this->assertSame([400, 'validation.invalid'], [$s, $b['error_object']['code']]);
        [$s, $b] = $capture(new CalDomainException('x.y', 'nope', 404));
        $this->assertSame([404, 'x.y'], [$s, $b['error_object']['code']]);
        [$s, $b] = $capture(new \RuntimeException('boom'));
        $this->assertSame([500, 'server.error'], [$s, $b['error_object']['code']]);
        [$s, $b] = $capture(new CalVersionConflictException(['id' => 1, 'version' => 4], 2));
        $this->assertSame([409, 'event.version_conflict', 4], [$s, $b['error_object']['code'], $b['current_event']['version']]);
        $this->assertSame(4, $b['error_object']['details']['current_version']);
        // CalApiResponse is passed through untouched
        $this->expectException(CalApiResponse::class);
        calApiHandleException(new CalApiResponse(418, []));
    }

    // ---------------------------------------------------------------- events

    public function testCreateEventDefaultsAuditAndAttendees(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id'], [
            'description' => 'daily sync', 'location' => 'Room 1', 'meeting_url' => 'https://meet.example/x',
            'attendees' => [
                ['email' => 'Dev@Example.com', 'name' => 'Dev', 'role' => 'organizer', 'response_status' => 'accepted'],
                ['email' => 'qa@example.com'],
                ['email' => 'dev@example.com', 'name' => 'Dup wins last'],
            ],
            'source_type' => 'agent', 'source_ref_json' => ['thread' => 7],
        ]);
        $this->assertMatchesRegularExpression('/^cal-[0-9a-f]{32}@sanctum$/', $e['uid']);
        $this->assertSame(1, $e['version']);
        $this->assertSame('confirmed', $e['status']);
        $this->assertSame('opaque', $e['transparency']);
        $this->assertSame('America/Chicago', $e['timezone'], 'inherits calendar timezone');
        $this->assertFalse($e['all_day']);
        $this->assertNull($e['rrule']);
        $this->assertSame(['thread' => 7], $e['source_ref_json']);
        $this->assertSame('agent', $e['source_type']);
        $this->assertSame($this->alice['id'], $e['created_by_user_id']);
        $this->assertSame(['dev@example.com', 'qa@example.com'], array_column($e['attendees'], 'email'));
        $this->assertSame('Dup wins last', $e['attendees'][0]['name']);
        $this->assertSame('needs_action', $e['attendees'][1]['response_status']);
        $this->assertSame('required', $e['attendees'][1]['role']);

        $audit = calListAuditLogs(['entity_type' => 'event', 'action' => 'event.create'], $this->db);
        $this->assertCount(1, $audit);
        $this->assertSame((string)$e['id'], $audit[0]['entity_id']);
        $this->assertSame($this->alice['id'], $audit[0]['actor_user_id']);

        $this->assertNull(calGetEvent(9999, true, $this->db));
        $this->assertArrayNotHasKey('attendees', calGetEvent($e['id'], false, $this->db));
        $this->assertCount(2, calGetEvent($e['id'], true, $this->db)['attendees']);
    }

    public function testCreateEventNormalisesTimesAndAllDay(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id'], ['start_utc' => '2026-03-06T09:00:00-06:00', 'end_utc' => '2026-03-06 16:30:00']);
        $this->assertSame(['2026-03-06T15:00:00Z', '2026-03-06T16:30:00Z'], [$e['start_utc'], $e['end_utc']]);
        // all-day date-only strings are read as local midnight in the event timezone
        $d = $this->ev($c['id'], ['all_day' => true, 'start_utc' => '2026-03-07', 'end_utc' => '2026-03-08', 'transparency' => 'transparent', 'status' => 'tentative']);
        $this->assertSame(['2026-03-07T06:00:00Z', '2026-03-08T06:00:00Z'], [$d['start_utc'], $d['end_utc']]);
        $this->assertTrue($d['all_day']);
        $this->assertSame(['tentative', 'transparent'], [$d['status'], $d['transparency']]);
    }

    public function testCreateEventValidation(): void
    {
        $c = $this->cal();
        $bad = [
            ['calendar_id' => 0], ['title' => ''], ['title' => str_repeat('t', 301)], ['timezone' => 'Nope/Zone'],
            ['start_utc' => null], ['start_utc' => 'nonsense'], ['end_utc' => ''], ['end_utc' => '2026-03-06T15:00:00Z'],
            ['end_utc' => '2026-03-06T14:00:00Z'], ['status' => 'maybe'], ['transparency' => 'glass'],
            ['rrule' => 'FREQ=NOPE'], ['exdates' => 'x'], ['exdates' => ['junk']], ['exdates' => [5]], ['source_type' => ''],
            ['description' => ['array']], ['description' => str_repeat('d', 20001)],
            ['attendees' => 'x'], ['attendees' => ['x']], ['attendees' => [['email' => 'nope']]],
            ['attendees' => [['email' => 'a@b.co', 'role' => 'boss']]], ['attendees' => [['email' => 'a@b.co', 'response_status' => 'meh']]],
        ];
        foreach ($bad as $extra) {
            $this->expectInvalid(fn() => calCreateEvent(array_merge([
                'calendar_id' => $c['id'], 'title' => 'T', 'start_utc' => '2026-03-06T15:00:00Z', 'end_utc' => '2026-03-06T16:00:00Z',
            ], $extra), $this->alice, $this->db));
        }
        $this->expectDomain(fn() => $this->ev(9999), 'calendar.not_found', 404);
        $b = $this->cal(['name' => 'Gone']);
        calDeleteCalendar($b['id'], $this->db);
        $this->expectDomain(fn() => $this->ev($b['id']), 'calendar.archived', 409);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn(), 'failed creates leave nothing behind');
    }

    public function testOverrideChildValidation(): void
    {
        $c = $this->cal();
        $c2 = $this->cal(['name' => 'Other']);
        $plain = $this->ev($c['id']);
        $master = $this->ev($c['id'], ['rrule' => 'RRULE:FREQ=DAILY;COUNT=3']);
        $this->assertSame('FREQ=DAILY;COUNT=3', $master['rrule']);
        $child = fn(array $extra) => $this->ev($c['id'], array_merge(['recurrence_parent_id' => $master['id'], 'recurrence_original_start_utc' => '2026-03-07T15:00:00Z'], $extra));
        $this->expectInvalid(fn() => $this->ev($c['id'], ['recurrence_parent_id' => $plain['id'], 'recurrence_original_start_utc' => '2026-03-07T15:00:00Z']));
        $this->expectInvalid(fn() => $this->ev($c['id'], ['recurrence_parent_id' => 9999, 'recurrence_original_start_utc' => '2026-03-07T15:00:00Z']));
        $this->expectInvalid(fn() => $this->ev($c2['id'], ['recurrence_parent_id' => $master['id'], 'recurrence_original_start_utc' => '2026-03-07T15:00:00Z']));
        $this->expectInvalid(fn() => $child(['recurrence_original_start_utc' => null]));
        $this->expectInvalid(fn() => $child(['rrule' => 'FREQ=DAILY']));
        $ok = $child([]);
        $this->assertSame($master['id'], $ok['recurrence_parent_id']);
        $this->assertSame('2026-03-07T15:00:00Z', $ok['recurrence_original_start_utc']);
    }

    public function testUpdateEventBumpsVersionAndReplacesAttendees(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id'], ['attendees' => [['email' => 'a@example.com'], ['email' => 'b@example.com']]]);
        $u = calUpdateEvent($e['id'], [
            'title' => 'Renamed', 'expected_version' => 1, 'location' => null, 'status' => 'tentative',
            'start_utc' => '2026-03-06T16:00:00Z', 'end_utc' => '2026-03-06T17:00:00Z',
            'exdates' => ['2026-03-07T15:00:00Z'], 'source_ref_json' => ['k' => 'v'],
            'attendees' => [['email' => 'c@example.com', 'response_status' => 'accepted']],
        ], $this->bob, $this->db);
        $this->assertSame(2, $u['version']);
        $this->assertSame('Renamed', $u['title']);
        $this->assertSame('tentative', $u['status']);
        $this->assertSame(['2026-03-07T15:00:00Z'], $u['exdates']);
        $this->assertSame($this->bob['id'], $u['updated_by_user_id']);
        $this->assertSame($this->alice['id'], $u['created_by_user_id']);
        $this->assertSame(['c@example.com'], array_column($u['attendees'], 'email'));
        $this->assertSame($e['uid'], $u['uid']);
        $log = calListAuditLogs(['action' => 'event.update'], $this->db)[0];
        $this->assertSame(1, $log['details']['from_version']);
        $this->assertContains('attendees', $log['details']['fields']);

        // no attendees key -> untouched; `version` alias accepted; no version -> no lock
        $u2 = calUpdateEvent($e['id'], ['title' => 'Again', 'version' => 2], $this->alice, $this->db);
        $this->assertSame(3, $u2['version']);
        $this->assertCount(1, $u2['attendees']);
        $this->assertSame(4, calUpdateEvent($e['id'], ['description' => 'x'], $this->alice, $this->db)['version']);
        $this->assertSame([], calUpdateEvent($e['id'], ['attendees' => []], $this->alice, $this->db)['attendees']);
        // move to another calendar
        $c2 = $this->cal(['name' => 'Else']);
        $this->assertSame($c2['id'], calUpdateEvent($e['id'], ['calendar_id' => $c2['id']], $this->alice, $this->db)['calendar_id']);
    }

    public function testOptimisticLockingConflictCarriesCurrentEvent(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id']);
        calUpdateEvent($e['id'], ['title' => 'Winner', 'expected_version' => 1], $this->alice, $this->db);
        try {
            calUpdateEvent($e['id'], ['title' => 'Loser', 'expected_version' => 1], $this->bob, $this->db);
            $this->fail('expected conflict');
        } catch (CalVersionConflictException $x) {
            $this->assertSame(2, $x->currentEvent['version']);
            $this->assertSame('Winner', $x->currentEvent['title']);
            $this->assertSame(1, $x->expectedVersion);
            $this->assertArrayHasKey('attendees', $x->currentEvent);
        }
        $this->assertSame('Winner', calGetEvent($e['id'], false, $this->db)['title'], 'losing write must not apply');
        $this->assertSame(2, calGetEvent($e['id'], false, $this->db)['version']);
        $this->expectInvalid(fn() => calUpdateEvent($e['id'], ['expected_version' => 'abc'], $this->alice, $this->db));
        $this->expectInvalid(fn() => calUpdateEvent($e['id'], ['expected_version' => 0], $this->alice, $this->db));
    }

    public function testLostRaceBetweenReadAndWriteIsReportedAsConflict(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id']);
        // simulate a concurrent writer: the guarded UPDATE matches zero rows
        $this->db->exec('CREATE TRIGGER skip_upd BEFORE UPDATE ON events BEGIN SELECT RAISE(IGNORE); END');
        $this->expectException(CalVersionConflictException::class);
        try {
            calUpdateEvent($e['id'], ['title' => 'x', 'expected_version' => 1], $this->alice, $this->db);
        } finally {
            $this->assertSame(0, $this->db->inTransaction() ? 1 : 0, 'transaction rolled back');
        }
    }

    public function testUpdateEventErrors(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id']);
        $this->expectDomain(fn() => calUpdateEvent(9999, ['title' => 'x'], $this->alice, $this->db), 'event.not_found', 404);
        $this->expectInvalid(fn() => calUpdateEvent($e['id'], ['title' => ''], $this->alice, $this->db));
        $this->expectInvalid(fn() => calUpdateEvent($e['id'], ['end_utc' => '2026-03-06T10:00:00Z'], $this->alice, $this->db));
        $this->expectInvalid(fn() => calUpdateEvent($e['id'], ['attendees' => [['email' => 'bad']]], $this->alice, $this->db));
        $this->expectDomain(fn() => calUpdateEvent($e['id'], ['calendar_id' => 9999], $this->alice, $this->db), 'calendar.not_found', 404);
        // an override child cannot be turned into a recurring series
        $m = $this->ev($c['id'], ['rrule' => 'FREQ=DAILY']);
        $child = $this->ev($c['id'], ['recurrence_parent_id' => $m['id'], 'recurrence_original_start_utc' => '2026-03-07T15:00:00Z']);
        $this->expectInvalid(fn() => calUpdateEvent($child['id'], ['rrule' => 'FREQ=DAILY'], $this->alice, $this->db));
        // calendar archived under the event
        $c2 = $this->cal(['name' => 'Arch']);
        $e2 = $this->ev($c2['id']);
        calDeleteCalendar($c2['id'], $this->db);
        $this->assertSame('x', calUpdateEvent($e2['id'], ['title' => 'x'], $this->alice, $this->db)['title']);
        // rrule cleared with empty string
        $this->assertNull(calUpdateEvent($m['id'], ['rrule' => ''], $this->alice, $this->db)['rrule']);
    }

    public function testDeleteEventSoftAndHard(): void
    {
        $c = $this->cal();
        $e = $this->ev($c['id'], ['attendees' => [['email' => 'a@example.com']]]);
        $soft = calDeleteEvent($e['id'], $this->bob, false, $this->db);
        $this->assertSame('cancelled', $soft['status']);
        $this->assertSame(2, $soft['version']);
        $this->assertSame(1, calListAuditLogs(['action' => 'event.cancel'], $this->db)[0]['details']['hard'] === false ? 1 : 0);

        $this->assertNull(calDeleteEvent($e['id'], $this->bob, true, $this->db));
        $this->assertNull(calGetEvent($e['id'], true, $this->db));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM event_attendees')->fetchColumn(), 'attendees cascade');
        $this->assertSame(1, count(calListAuditLogs(['action' => 'event.delete'], $this->db)));
        $this->expectDomain(fn() => calDeleteEvent(9999, $this->bob, false, $this->db), 'event.not_found', 404);
    }

    // ---------------------------------------------------------------- range listing

    public function testRangeListingNonRecurringFiltersAndSorting(): void
    {
        $c = $this->cal();
        $b = $this->cal(['name' => 'Bobs'], $this->bob);
        $late = $this->ev($c['id'], ['title' => 'Late', 'start_utc' => '2026-03-10T10:00:00Z', 'end_utc' => '2026-03-10T11:00:00Z']);
        $early = $this->ev($c['id'], ['title' => 'Early', 'start_utc' => '2026-03-09T10:00:00Z', 'end_utc' => '2026-03-09T11:00:00Z', 'attendees' => [['email' => 'z@example.com']]]);
        $cancelled = $this->ev($c['id'], ['title' => 'Cx', 'start_utc' => '2026-03-09T12:00:00Z', 'end_utc' => '2026-03-09T13:00:00Z', 'status' => 'cancelled']);
        $outside = $this->ev($c['id'], ['title' => 'Out', 'start_utc' => '2026-04-09T12:00:00Z', 'end_utc' => '2026-04-09T13:00:00Z']);
        $bobEv = calCreateEvent(['calendar_id' => $b['id'], 'title' => 'Bob', 'start_utc' => '2026-03-09T09:00:00Z', 'end_utc' => '2026-03-09T09:30:00Z'], $this->bob, $this->db);
        $r = ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z'];

        $all = calListEventsInRange($r, $this->db);
        $this->assertSame(['Bob', 'Early', 'Late'], array_column($all, 'title'));
        $this->assertFalse($all[1]['is_recurring_instance']);
        $this->assertNull($all[1]['master_event_id']);
        $this->assertSame($all[1]['start_utc'], $all[1]['occurrence_start_utc']);
        $this->assertSame(1, $all[1]['version']);
        $this->assertSame(['z@example.com'], array_column($all[1]['attendees'], 'email'));

        $this->assertSame(['Early', 'Late'], array_column(calListEventsInRange($r + ['owner_user_id' => $this->alice['id']], $this->db), 'title'));
        $this->assertSame(['Bob'], array_column(calListEventsInRange($r + ['calendar_ids' => [$b['id']]], $this->db), 'title'));
        $this->assertSame(['Cx'], array_column(calListEventsInRange($r + ['status' => 'cancelled'], $this->db), 'title'));
        $this->assertSame(['Bob', 'Early', 'Cx', 'Late'], array_column(calListEventsInRange($r + ['include_cancelled' => 'true'], $this->db), 'title'));
        $this->assertSame(['Bob', 'Early', 'Late'], array_column(calListEventsInRange($r + ['status' => ''], $this->db), 'title'));
        // half-open range: an event ending exactly at range start is excluded
        $edge = calListEventsInRange(['start_utc' => '2026-03-09T11:00:00Z', 'end_utc' => '2026-03-09T12:00:00Z'], $this->db);
        $this->assertSame([], $edge);
        // archived calendars are hidden (bob needs a spare so his default can be archived)
        $this->cal(['name' => 'Spare'], $this->bob);
        calDeleteCalendar($b['id'], $this->db);
        $this->assertSame(['Early', 'Late'], array_column(calListEventsInRange($r, $this->db), 'title'));
        $this->assertNotNull([$late, $early, $cancelled, $outside, $bobEv]);
    }

    public function testRangeListingValidation(): void
    {
        foreach ([
            [], ['start_utc' => '2026-03-01T00:00:00Z'], ['start_utc' => 'bad', 'end_utc' => '2026-03-02T00:00:00Z'],
            ['start_utc' => '2026-03-02T00:00:00Z', 'end_utc' => '2026-03-01T00:00:00Z'],
            ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-02T00:00:00Z', 'status' => 'weird'],
        ] as $f) {
            $this->expectInvalid(fn() => calListEventsInRange($f, $this->db));
        }
    }

    public function testRangeListingExpandsRecurrenceWithExdatesAndOverrides(): void
    {
        $c = $this->cal();
        $master = $this->ev($c['id'], [
            'title' => 'Standup', 'timezone' => 'America/Chicago', 'rrule' => 'FREQ=DAILY;COUNT=6',
            'start_utc' => '2026-03-06T15:00:00Z', 'end_utc' => '2026-03-06T15:30:00Z',
            'exdates' => ['2026-03-07T15:00:00Z'], 'attendees' => [['email' => 'team@example.com']],
        ]);
        // override: 03-09 occurrence (14:00Z) moved to 03-09 18:00Z
        $ov = $this->ev($c['id'], [
            'title' => 'Standup (moved)', 'start_utc' => '2026-03-09T18:00:00Z', 'end_utc' => '2026-03-09T18:30:00Z',
            'recurrence_parent_id' => $master['id'], 'recurrence_original_start_utc' => '2026-03-09T14:00:00Z',
        ]);
        // override: 03-10 occurrence cancelled
        $this->ev($c['id'], [
            'title' => 'x', 'status' => 'cancelled', 'start_utc' => '2026-03-10T14:00:00Z', 'end_utc' => '2026-03-10T14:30:00Z',
            'recurrence_parent_id' => $master['id'], 'recurrence_original_start_utc' => '2026-03-10T14:00:00Z',
        ]);
        $list = calListEventsInRange(['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-04-01T00:00:00Z'], $this->db);
        $this->assertSame(
            ['2026-03-06T15:00:00Z', '2026-03-08T14:00:00Z', '2026-03-09T18:00:00Z', '2026-03-11T14:00:00Z'],
            array_column($list, 'start_utc')
        );
        $this->assertSame('Standup (moved)', $list[2]['title']);
        $this->assertSame([true, true, true, true], array_column($list, 'is_recurring_instance'));
        $this->assertSame([$master['id']], array_values(array_unique(array_column($list, 'master_event_id'))));
        $this->assertSame('2026-03-09T14:00:00Z', $list[2]['occurrence_start_utc']);
        $this->assertSame('2026-03-08T14:00:00Z', $list[1]['occurrence_start_utc']);
        $this->assertSame('2026-03-08T14:30:00Z', $list[1]['end_utc']);
        $this->assertSame(['team@example.com'], array_column($list[1]['attendees'], 'email'));
        $this->assertSame($master['version'], $list[0]['version']);
        $this->assertSame($ov['id'], $list[2]['id']);

        // window narrower than the series
        $narrow = calListEventsInRange(['start_utc' => '2026-03-08T00:00:00Z', 'end_utc' => '2026-03-09T00:00:00Z'], $this->db);
        $this->assertSame(['2026-03-08T14:00:00Z'], array_column($narrow, 'start_utc'));
        // master starts after the window -> nothing
        $this->assertSame([], calListEventsInRange(['start_utc' => '2026-01-01T00:00:00Z', 'end_utc' => '2026-02-01T00:00:00Z'], $this->db));

        // expand_recurrence=false returns the stored rows (master + override children) instead
        $raw = calListEventsInRange(['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-04-01T00:00:00Z', 'expand_recurrence' => false], $this->db);
        $this->assertSame([$master['id'], $ov['id']], array_column($raw, 'id'));
        $this->assertSame([false, true], array_column($raw, 'is_recurring_instance'));
        $this->assertSame([null, $master['id']], array_column($raw, 'master_event_id'));
    }

    // ---------------------------------------------------------------- search

    public function testSearchEvents(): void
    {
        $c = $this->cal();
        $bc = $this->cal(['name' => 'B'], $this->bob);
        $a = $this->ev($c['id'], ['title' => 'Budget review', 'start_utc' => '2026-03-01T10:00:00Z', 'end_utc' => '2026-03-01T11:00:00Z']);
        $b = $this->ev($c['id'], ['title' => 'Lunch', 'description' => 'with the BUDGET team', 'start_utc' => '2026-03-02T10:00:00Z', 'end_utc' => '2026-03-02T11:00:00Z']);
        $loc = $this->ev($c['id'], ['title' => 'Offsite', 'location' => 'Budget Hall', 'start_utc' => '2026-03-03T10:00:00Z', 'end_utc' => '2026-03-03T11:00:00Z']);
        $att = $this->ev($c['id'], ['title' => 'Call', 'attendees' => [['email' => 'budget.person@example.com']], 'start_utc' => '2026-03-04T10:00:00Z', 'end_utc' => '2026-03-04T11:00:00Z']);
        $this->ev($c['id'], ['title' => 'Budget cancelled', 'status' => 'cancelled']);
        $this->ev($c['id'], ['title' => '100% done_ok']);
        calCreateEvent(['calendar_id' => $bc['id'], 'title' => 'Budget bob', 'start_utc' => '2026-03-01T10:00:00Z', 'end_utc' => '2026-03-01T11:00:00Z'], $this->bob, $this->db);

        $res = calSearchEvents($this->alice['id'], ' budget ', 50, $this->db);
        $this->assertSame([$att['id'], $loc['id'], $b['id'], $a['id']], array_column($res, 'id'));
        $this->assertCount(2, calSearchEvents($this->alice['id'], 'budget', 2, $this->db));
        $this->assertCount(1, calSearchEvents($this->alice['id'], 'budget', 0, $this->db), 'limit clamps to >= 1');
        $this->assertCount(1, calSearchEvents($this->alice['id'], '100%', 50, $this->db));
        $this->assertCount(1, calSearchEvents($this->alice['id'], 'done_ok', 50, $this->db));
        $this->assertCount(0, calSearchEvents($this->alice['id'], '50%', 50, $this->db), 'wildcards are escaped');
        $this->assertSame(['budget.person@example.com'], array_column($res[0]['attendees'], 'email'));
        $this->assertSame(1, count(calSearchEvents($this->bob['id'], 'budget', 50, $this->db)));
        $this->cal(['name' => 'Spare'], $this->bob);
        calDeleteCalendar($bc['id'], $this->db);
        $this->assertCount(0, calSearchEvents($this->bob['id'], 'budget', 50, $this->db), 'archived calendars are not searched');
        $this->expectInvalid(fn() => calSearchEvents($this->alice['id'], '  ', 50, $this->db));
    }
}
