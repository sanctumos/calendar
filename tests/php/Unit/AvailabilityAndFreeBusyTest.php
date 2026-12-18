<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalDomainException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class AvailabilityAndFreeBusyTest extends TestCase
{
    private const NOW = '2026-01-01T00:00:00Z';

    private PDO $db;
    private array $alice;
    private array $bob;
    private int $cal;
    private array $seeded;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/availability.php';
        $GLOBALS['__cal_test_mode'] = true;
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->alice = calCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'correct-horse', 'timezone' => 'America/Chicago'], $this->db);
        $this->bob = calCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'correct-horse'], $this->db);
        $this->db->exec('DELETE FROM calendars');
        // calCreateUser seeds a 'Working hours' schedule; remember it, then start clean
        $this->seeded = calListAvailabilitySchedules($this->alice['id'], $this->db)[0];
        $this->db->exec('DELETE FROM availability_schedules');
        $this->cal = calCreateCalendar($this->alice['id'], ['name' => 'Work'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode']);
        parent::tearDown();
    }

    private function ev(string $start, string $end, array $extra = [], ?int $cal = null): array
    {
        return calCreateEvent(array_merge([
            'calendar_id' => $cal ?? $this->cal, 'title' => 'SECRET-TITLE', 'description' => 'SECRET-DESC',
            'start_utc' => $start, 'end_utc' => $end, 'attendees' => [['email' => 'leak@example.com']],
        ], $extra), $this->alice, $this->db);
    }

    private function feed(array $over = []): int
    {
        $f = array_merge(['include_in_freebusy' => 1, 'is_active' => 1, 'owner_user_id' => $this->alice['id']], $over);
        $this->db->prepare(
            "INSERT INTO external_feeds (owner_user_id, name, url_ciphertext, url_masked, include_in_freebusy, is_active, created_at, updated_at)
             VALUES (:o, 'Ext', 'x', 'x', :f, :a, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z')"
        )->execute([':o' => $f['owner_user_id'], ':f' => $f['include_in_freebusy'], ':a' => $f['is_active']]);
        return (int)$this->db->lastInsertId();
    }

    private function block(int $feed, string $s, string $e, string $transparency = 'opaque'): void
    {
        $this->db->prepare(
            "INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at)
             VALUES (:f, :u, :s, :e, 'EXT-SECRET', :t, '2026-01-01T00:00:00Z')"
        )->execute([':f' => $feed, ':u' => bin2hex(random_bytes(4)), ':s' => $s, ':e' => $e, ':t' => $transparency]);
    }

    private function save(array $data = [], ?int $uid = null): array
    {
        return calSaveAvailabilitySchedule($uid ?? $this->alice['id'], array_merge(['name' => 'Work hours', 'timezone' => 'UTC'], $data), $this->db);
    }

    /** @return list<string> */
    private function starts(array $slots): array
    {
        return array_column($slots, 'start_utc');
    }

    private function find(array $p = []): array
    {
        return calFindOpenSlots($this->alice['id'], array_merge(['now_utc' => self::NOW], $p), $this->db);
    }

    private function invalid(callable $fn): void
    {
        try {
            $fn();
            $this->fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    // ---- schedules CRUD ------------------------------------------------------------------

    public function testFallbackDefaultScheduleWhenNoneExists(): void
    {
        $d = calGetDefaultAvailabilitySchedule($this->alice['id'], $this->db);
        $this->assertNull($d['id']);
        $this->assertTrue($d['is_fallback']);
        $this->assertSame('America/Chicago', $d['timezone']);
        $this->assertCount(5, $d['rules']);
        $this->assertSame(['day' => 1, 'start' => '09:00', 'end' => '17:00'], $d['rules'][0]);

        $unknown = calGetDefaultAvailabilitySchedule(9999, $this->db);
        $this->assertSame('UTC', $unknown['timezone']);
    }

    public function testSeededUserScheduleIsReadable(): void
    {
        $this->assertSame('Working hours', $this->seeded['name']);
        $this->assertTrue($this->seeded['is_default']);
        $this->assertSame(['day' => 1, 'start' => '09:00', 'end' => '17:00'], $this->seeded['rules'][0]);
        $this->assertCount(5, $this->seeded['rules'], 'weekend keys with [] contribute no windows');
    }

    public function testSaveListGetUpdateDeleteAndDefaults(): void
    {
        $a = $this->save();
        $this->assertTrue($a['is_default'], 'first schedule becomes default');
        $this->assertCount(5, $a['rules'], 'new schedule defaults to Mon-Fri 9-5');
        $this->assertSame([], $a['overrides']);

        $b = $this->save(['name' => 'Evenings', 'rules' => [['day' => 'tue', 'start' => '18:00', 'end' => '24:00']], 'is_default' => true]);
        $this->assertTrue($b['is_default']);
        $this->assertFalse(calGetAvailabilitySchedule($a['id'], $this->db)['is_default']);
        $this->assertSame([['day' => 2, 'start' => '18:00', 'end' => '24:00']], $b['rules']);

        $list = calListAvailabilitySchedules($this->alice['id'], $this->db);
        $this->assertSame(['Evenings', 'Work hours'], array_column($list, 'name'));
        $this->assertSame($b['id'], calGetDefaultAvailabilitySchedule($this->alice['id'], $this->db)['id']);

        // partial update keeps rules/timezone, JSON-string inputs accepted
        $u = calSaveAvailabilitySchedule($this->alice['id'], [
            'id' => $b['id'], 'name' => 'Late',
            'rules_json' => '{"mon":[{"start":"10:00","end":"11:00"}],"3":[{"start":"08:00","end":"09:00"}]}',
            'overrides_json' => '{"2026-03-10":[]}',
        ], $this->db);
        $this->assertSame('Late', $u['name']);
        $this->assertSame([['day' => 1, 'start' => '10:00', 'end' => '11:00'], ['day' => 3, 'start' => '08:00', 'end' => '09:00']], $u['rules']);
        $this->assertSame(['2026-03-10' => []], $u['overrides']);
        $same = calSaveAvailabilitySchedule($this->alice['id'], ['id' => $b['id']], $this->db);
        $this->assertSame($u['rules'], $same['rules']);
        $this->assertSame('UTC', $same['timezone']);

        // can't unset the default directly
        try {
            calSaveAvailabilitySchedule($this->alice['id'], ['id' => $b['id'], 'is_default' => false], $this->db);
            $this->fail('expected conflict');
        } catch (CalDomainException $e) {
            $this->assertSame('availability.default_required', $e->errorCode);
        }

        // ownership
        try {
            calSaveAvailabilitySchedule($this->bob['id'], ['id' => $a['id'], 'name' => 'hijack'], $this->db);
            $this->fail('expected 404');
        } catch (CalDomainException $e) {
            $this->assertSame(404, $e->status);
        }
        try {
            calSaveAvailabilitySchedule(9999, ['name' => 'x'], $this->db);
            $this->fail('expected 404');
        } catch (CalDomainException $e) {
            $this->assertSame('user.not_found', $e->errorCode);
        }
        $this->assertFalse(calDeleteAvailabilitySchedule($a['id'], $this->bob['id'], $this->db));
        $this->assertFalse(calDeleteAvailabilitySchedule(9999, $this->alice['id'], $this->db));

        // deleting the default promotes the remaining schedule
        $this->assertTrue(calDeleteAvailabilitySchedule($b['id'], $this->alice['id'], $this->db));
        $this->assertTrue(calGetAvailabilitySchedule($a['id'], $this->db)['is_default']);
        $this->assertTrue(calDeleteAvailabilitySchedule($a['id'], $this->alice['id'], $this->db));
        $this->assertNull(calGetAvailabilitySchedule($a['id'], $this->db));
        $this->assertTrue(calGetDefaultAvailabilitySchedule($this->alice['id'], $this->db)['is_fallback']);

        $actions = array_column(calListAuditLogs(['entity_type' => 'availability_schedule', 'limit' => 50], $this->db), 'action');
        foreach (['availability.create', 'availability.update', 'availability.delete'] as $act) {
            $this->assertContains($act, $actions);
        }
    }

    public function testScheduleValidation(): void
    {
        $this->invalid(fn() => $this->save(['timezone' => 'Mars/Olympus']));
        $this->invalid(fn() => $this->save(['name' => '  ']));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 1, 'start' => '17:00', 'end' => '09:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 1, 'start' => '09:00', 'end' => '09:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 1, 'start' => '9:00', 'end' => '10:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 1, 'start' => '24:00', 'end' => '24:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 7, 'start' => '09:00', 'end' => '10:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 'xx', 'start' => '09:00', 'end' => '10:00']]]));
        $this->invalid(fn() => $this->save(['rules' => [['start' => '09:00', 'end' => '10:00']]]));
        $this->invalid(fn() => $this->save(['rules' => ['nope']]));
        $this->invalid(fn() => $this->save(['rules' => 'text']));
        $this->invalid(fn() => $this->save(['rules' => '{bad json']));
        $this->invalid(fn() => $this->save(['rules' => [['day' => 1]]]));
        $this->invalid(fn() => $this->save(['rules' => ['mon' => ['x']]]));
        $this->invalid(fn() => $this->save(['rules' => array_fill(0, 201, ['day' => 1, 'start' => '09:00', 'end' => '10:00'])]));
        $this->invalid(fn() => $this->save(['overrides' => [['2026-01-01' => []]]]));
        $this->invalid(fn() => $this->save(['overrides' => ['2026-02-30' => []]]));
        $this->invalid(fn() => $this->save(['overrides' => ['not-a-date' => []]]));
        $this->invalid(fn() => $this->save(['overrides' => ['2026-01-01' => 'closed']]));
        $this->invalid(fn() => $this->save(['overrides' => ['2026-01-01' => [['start' => '10:00', 'end' => '09:00']]]]));
        $this->invalid(fn() => $this->save(['overrides' => 'scalar']));
        $too = [];
        for ($i = 0; $i < 801; $i++) {
            $too[gmdate('Y-m-d', 1700000000 + $i * 86400)] = [];
        }
        $this->invalid(fn() => $this->save(['overrides' => $too]));
        $this->assertSame([], calAvailNormalizeRules(null));
    }

    public function testCorruptStoredJsonDegradesToEmpty(): void
    {
        $this->db->exec("INSERT INTO availability_schedules (owner_user_id, name, timezone, rules_json, overrides_json, is_default, created_at, updated_at)
            VALUES ({$this->alice['id']}, 'Bad', 'UTC', '[{\"day\":9}]', '{\"nope\":1}', 1, 'x', 'x')");
        $s = calGetDefaultAvailabilitySchedule($this->alice['id'], $this->db);
        $this->assertSame([], $s['rules']);
        $this->assertSame([], $s['overrides']);
        $this->assertSame([], $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z']));
        $this->assertEquals(new \stdClass(), calAvailabilityToApi($s)['overrides']);
    }

    public function testTargetUserAuthorization(): void
    {
        $admin = calCreateUser(['username' => 'root', 'email' => 'root@example.com', 'password' => 'correct-horse', 'role' => 'admin'], $this->db);
        $this->assertSame($this->alice['id'], calAvailabilityTargetUserId($this->alice, null));
        $this->assertSame($this->alice['id'], calAvailabilityTargetUserId($this->alice, (string)$this->alice['id']));
        $this->assertSame($this->alice['id'], calAvailabilityTargetUserId($admin, $this->alice['id']));
        foreach ([$this->bob['id'], 0, -3] as $bad) {
            try {
                calAvailabilityTargetUserId($this->alice, $bad);
                $this->fail('expected 403');
            } catch (CalDomainException $e) {
                $this->assertSame(403, $e->status);
            }
        }
    }

    // ---- slot finder: weekly rules, overrides, DST -----------------------------------------

    public function testWeeklyRulesProduceSlotsInScheduleTimezone(): void
    {
        $this->save(['timezone' => 'America/Chicago', 'rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '10:00']]]);
        // Mon 2026-03-09 is CDT (UTC-5)
        $slots = $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-11T00:00:00Z', 'duration_minutes' => 30, 'step_minutes' => 30]);
        $this->assertSame(['2026-03-09T14:00:00Z', '2026-03-09T14:30:00Z'], $this->starts($slots));
        $this->assertSame('2026-03-09T09:00:00-05:00', $slots[0]['local_start']);
        $this->assertSame('2026-03-09T09:30:00-05:00', $slots[0]['local_end']);
        $this->assertSame('America/Chicago', $slots[0]['timezone']);

        // default step is 15, default duration 30
        $this->assertCount(3, $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-11T00:00:00Z']));
        // range clipping: slot must fit entirely inside the requested range
        $this->assertSame(['2026-03-09T14:30:00Z'], $this->starts(
            $this->find(['start_utc' => '2026-03-09T14:20:00Z', 'end_utc' => '2026-03-09T15:00:00Z', 'step_minutes' => 30])
        ));
        $this->assertSame([], $this->find(['start_utc' => '2026-03-09T14:45:00Z', 'end_utc' => '2026-03-09T15:00:00Z', 'duration_minutes' => 30]));
        // max_slots
        $this->assertCount(1, $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-11T00:00:00Z', 'max_slots' => 1]));
    }

    public function testFallbackScheduleUsedWhenNoneSaved(): void
    {
        // alice is America/Chicago; Mon 2026-03-09 CDT -> 14:00Z..22:00Z, one 8h slot
        $slots = $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 480, 'step_minutes' => 480]);
        $this->assertSame(['2026-03-09T14:00:00Z'], $this->starts($slots));
    }

    public function testDstSpringForwardWindowExpansion(): void
    {
        $this->save(['timezone' => 'America/Chicago', 'rules' => [
            ['day' => 'fri', 'start' => '09:00', 'end' => '17:00'], ['day' => 'mon', 'start' => '09:00', 'end' => '17:00'],
        ]]);
        $slots = $this->find([
            'start_utc' => '2026-03-06T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z',
            'duration_minutes' => 480, 'step_minutes' => 480,
        ]);
        // Fri before the change is UTC-6, Mon after is UTC-5: same local 09:00 -> different UTC hour
        $this->assertSame(['2026-03-06T15:00:00Z', '2026-03-09T14:00:00Z'], $this->starts($slots));
        $this->assertSame('2026-03-06T09:00:00-06:00', $slots[0]['local_start']);
        $this->assertSame('2026-03-09T09:00:00-05:00', $slots[1]['local_start']);
    }

    public function testDstFallBackAndOvernightWindows(): void
    {
        // Sun 2026-11-01 DST ends in Chicago: a 00:00-24:00 window is 25 real hours
        $this->save(['timezone' => 'America/Chicago', 'rules' => [['day' => 0, 'start' => '00:00', 'end' => '24:00']]]);
        $slots = $this->find([
            'start_utc' => '2026-10-30T00:00:00Z', 'end_utc' => '2026-11-03T00:00:00Z',
            'duration_minutes' => 60, 'step_minutes' => 60, 'max_slots' => 1000,
        ]);
        $this->assertCount(25, $slots);
        $this->assertSame('2026-11-01T05:00:00Z', $slots[0]['start_utc']);
        $this->assertSame('2026-11-02T06:00:00Z', $slots[24]['end_utc']);
    }

    public function testDateOverridesDayOffAndCustomHours(): void
    {
        $this->save(['timezone' => 'UTC', 'rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '10:00'], ['day' => 'tue', 'start' => '09:00', 'end' => '10:00']],
            'overrides' => ['2026-03-09' => [], '2026-03-10' => [['start' => '13:00', 'end' => '14:00'], ['start' => '13:30', 'end' => '15:00']]]]);
        // Mon is a day off; Tue uses (merged) custom hours 13:00-15:00 instead of 09:00-10:00
        $this->assertSame(['2026-03-10T13:00:00Z', '2026-03-10T13:30:00Z', '2026-03-10T14:00:00Z', '2026-03-10T14:30:00Z'], $this->starts(
            $this->find(['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-11T00:00:00Z', 'step_minutes' => 30, 'duration_minutes' => 30])
        ));
    }

    public function testExplicitScheduleIdAndOwnership(): void
    {
        $a = $this->save(['rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '09:30']]]);
        $b = $this->save(['name' => 'Other', 'rules' => [['day' => 'mon', 'start' => '12:00', 'end' => '12:30']]]);
        $p = ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z'];
        $this->assertSame(['2026-03-09T09:00:00Z'], $this->starts($this->find($p + ['schedule_id' => $a['id']])));
        $this->assertSame(['2026-03-09T12:00:00Z'], $this->starts($this->find($p + ['schedule_id' => $b['id']])));
        $bobs = $this->save(['name' => 'bobs'], $this->bob['id']);
        $this->expectException(CalDomainException::class);
        $this->find($p + ['schedule_id' => $bobs['id']]);
    }

    // ---- busy sources ----------------------------------------------------------------------

    public function testMergesInternalAndExternalSourcesAndRespectsStatusAndTransparency(): void
    {
        $this->ev('2026-03-09T14:00:00Z', '2026-03-09T15:00:00Z');                                            // confirmed opaque
        $this->ev('2026-03-09T14:30:00Z', '2026-03-09T15:30:00Z', ['status' => 'tentative']);                  // overlaps -> merged
        $this->ev('2026-03-09T16:00:00Z', '2026-03-09T17:00:00Z', ['transparency' => 'transparent']);          // ignored
        $this->ev('2026-03-09T17:00:00Z', '2026-03-09T18:00:00Z', ['status' => 'cancelled']);                  // ignored
        $f = $this->feed();
        $this->block($f, '2026-03-09T15:30:00Z', '2026-03-09T16:00:00Z');                                      // touches -> merged
        $this->block($f, '2026-03-09T19:00:00Z', '2026-03-09T20:00:00Z');
        $this->block($f, '2026-03-09T21:00:00Z', '2026-03-09T22:00:00Z', 'transparent');                       // ignored
        $off = $this->feed(['is_active' => 0]);
        $this->block($off, '2026-03-09T10:00:00Z', '2026-03-09T11:00:00Z');                                    // feed disabled
        $hidden = $this->feed(['include_in_freebusy' => 0]);
        $this->block($hidden, '2026-03-09T11:00:00Z', '2026-03-09T12:00:00Z');                                 // not in freebusy
        $bobFeed = $this->feed(['owner_user_id' => $this->bob['id']]);
        $this->block($bobFeed, '2026-03-09T12:00:00Z', '2026-03-09T13:00:00Z');                                // someone else's

        $r = calComputeBusyBlocks($this->alice['id'], '2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z', [], $this->db);
        $this->assertSame([
            ['start_utc' => '2026-03-09T14:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z'],
            ['start_utc' => '2026-03-09T19:00:00Z', 'end_utc' => '2026-03-09T20:00:00Z'],
        ], $r['busy']);
        $this->assertArrayNotHasKey('sources', $r);

        // external blocks can be excluded; range clipping applies
        $r = calComputeBusyBlocks($this->alice['id'], '2026-03-09T14:30:00Z', '2026-03-09T19:30:00Z', ['include_external' => false], $this->db);
        $this->assertSame([['start_utc' => '2026-03-09T14:30:00Z', 'end_utc' => '2026-03-09T15:30:00Z']], $r['busy']);
    }

    public function testCalendarFlagsAndCalendarIds(): void
    {
        $hidden = calCreateCalendar($this->alice['id'], ['name' => 'Hidden', 'include_in_freebusy' => false], $this->db)['id'];
        $other = calCreateCalendar($this->alice['id'], ['name' => 'Other'], $this->db)['id'];
        $bobCal = calCreateCalendar($this->bob['id'], ['name' => 'Bobs'], $this->db)['id'];
        $this->ev('2026-03-09T09:00:00Z', '2026-03-09T10:00:00Z', [], $hidden);
        $this->ev('2026-03-09T11:00:00Z', '2026-03-09T12:00:00Z', [], $other);
        $this->ev('2026-03-09T13:00:00Z', '2026-03-09T14:00:00Z');
        calCreateEvent(['calendar_id' => $bobCal, 'title' => 'b', 'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z'], $this->bob, $this->db);

        $busy = fn(array $o) => array_column(calComputeBusyBlocks($this->alice['id'], '2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z', $o, $this->db)['busy'], 'start_utc');
        $this->assertSame(['2026-03-09T11:00:00Z', '2026-03-09T13:00:00Z'], $busy([]));
        $this->assertSame(['2026-03-09T11:00:00Z'], $busy(['calendar_ids' => [$other]]));
        $this->assertSame(['2026-03-09T09:00:00Z'], $busy(['calendar_ids' => [$hidden]]), 'explicit ids override the flag');
        $this->assertSame([], $busy(['calendar_ids' => [$bobCal]]), 'foreign calendars are ignored');
    }

    public function testRecurringEventsAreExpandedIntoBusy(): void
    {
        $this->ev('2026-03-02T15:00:00Z', '2026-03-02T16:00:00Z', ['rrule' => 'FREQ=WEEKLY;COUNT=4']);
        $r = calComputeBusyBlocks($this->alice['id'], '2026-03-08T00:00:00Z', '2026-03-17T00:00:00Z', [], $this->db);
        $this->assertSame(['2026-03-09T14:00:00Z', '2026-03-16T14:00:00Z'], array_column($r['busy'], 'start_utc'));
    }

    public function testExpiredTentativeHoldsAreIgnored(): void
    {
        $expired = $this->ev('2026-03-09T09:00:00Z', '2026-03-09T10:00:00Z', ['status' => 'tentative'])['id'];
        $live = $this->ev('2026-03-09T11:00:00Z', '2026-03-09T12:00:00Z', ['status' => 'tentative'])['id'];
        $approved = $this->ev('2026-03-09T13:00:00Z', '2026-03-09T14:00:00Z', ['status' => 'tentative'])['id'];
        $confirmed = $this->ev('2026-03-09T15:00:00Z', '2026-03-09T16:00:00Z')['id'];
        $ins = $this->db->prepare(
            "INSERT INTO proposals (calendar_id, proposed_by_user_id, action, hold_event_id, status, expires_at, created_at, updated_at)
             VALUES (:c, :u, 'create', :h, :s, :x, 'x', 'x')"
        );
        foreach ([[$expired, 'pending', '2026-02-01T00:00:00Z'], [$live, 'pending', '2026-12-01T00:00:00Z'],
            [$approved, 'approved', '2026-02-01T00:00:00Z'], [$confirmed, 'pending', '2026-02-01T00:00:00Z']] as [$h, $s, $x]) {
            $ins->execute([':c' => $this->cal, ':u' => $this->alice['id'], ':h' => $h, ':s' => $s, ':x' => $x]);
        }
        $range = ['2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z'];
        $starts = fn(array $o) => array_column(calComputeBusyBlocks($this->alice['id'], $range[0], $range[1], $o + ['now_utc' => '2026-03-01T00:00:00Z'], $this->db)['busy'], 'start_utc');
        $this->assertSame(['2026-03-09T11:00:00Z', '2026-03-09T13:00:00Z', '2026-03-09T15:00:00Z'], $starts([]));
        $this->assertSame(
            ['2026-03-09T09:00:00Z', '2026-03-09T11:00:00Z', '2026-03-09T13:00:00Z', '2026-03-09T15:00:00Z'],
            $starts(['ignore_expired_holds' => false])
        );
        // with an earlier "now" the hold has not expired yet
        $early = array_column(calComputeBusyBlocks($this->alice['id'], $range[0], $range[1], ['now_utc' => '2026-01-01T00:00:00Z'], $this->db)['busy'], 'start_utc');
        $this->assertContains('2026-03-09T09:00:00Z', $early);
    }

    public function testBuffersGrowBusyBlocks(): void
    {
        $this->ev('2026-03-09T12:00:00Z', '2026-03-09T13:00:00Z');
        // an event outside the window whose buffer reaches into it still counts
        $this->ev('2026-03-09T09:00:00Z', '2026-03-09T09:30:00Z');
        $r = calComputeBusyBlocks($this->alice['id'], '2026-03-09T09:30:00Z', '2026-03-09T12:00:00Z',
            ['buffer_before_min' => 15, 'buffer_after_min' => 30], $this->db);
        $this->assertSame([
            ['start_utc' => '2026-03-09T09:30:00Z', 'end_utc' => '2026-03-09T10:00:00Z'],
            ['start_utc' => '2026-03-09T11:45:00Z', 'end_utc' => '2026-03-09T12:00:00Z'],
        ], $r['busy']);
        $this->invalid(fn() => calComputeBusyBlocks($this->alice['id'], '2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z', ['buffer_after_min' => -5], $this->db));
    }

    public function testSourcesNeverLeakDetailsByDefault(): void
    {
        $this->ev('2026-03-09T09:00:00Z', '2026-03-09T10:00:00Z', ['location' => 'SECRET-LOC']);
        $this->block($this->feed(), '2026-03-09T11:00:00Z', '2026-03-09T12:00:00Z');
        $r = calComputeBusyBlocks($this->alice['id'], '2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z', ['include_sources' => true], $this->db);
        $this->assertCount(2, $r['sources']);
        $this->assertSame(['event', 'external'], array_column($r['sources'], 'source'));
        $json = json_encode($r);
        foreach (['SECRET', 'leak@example.com', 'title', 'description', 'attendees'] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }

        $d = calComputeBusyBlocks($this->alice['id'], '2026-03-09T00:00:00Z', '2026-03-10T00:00:00Z', ['include_sources' => true, 'detail_access' => true], $this->db);
        $this->assertSame('SECRET-TITLE', $d['sources'][0]['title']);
        $this->assertSame('EXT-SECRET', $d['sources'][1]['title']);
        $this->assertStringNotContainsString('SECRET-DESC', json_encode($d));
        $this->assertStringNotContainsString('leak@example.com', json_encode($d));
    }

    public function testRangeValidation(): void
    {
        $id = $this->alice['id'];
        $this->invalid(fn() => calComputeBusyBlocks($id, '2026-03-10T00:00:00Z', '2026-03-09T00:00:00Z', [], $this->db));
        $this->invalid(fn() => calComputeBusyBlocks($id, '', '2026-03-09T00:00:00Z', [], $this->db));
        $this->invalid(fn() => calComputeBusyBlocks($id, 'garbage', '2026-03-09T00:00:00Z', [], $this->db));
        $this->invalid(fn() => calComputeBusyBlocks($id, '2026-01-01T00:00:00Z', '2028-01-01T00:00:00Z', [], $this->db));
        $this->invalid(fn() => calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 4], $this->db));
        $this->invalid(fn() => calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 481], $this->db));
        $this->invalid(fn() => calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 'abc'], $this->db));
        $this->invalid(fn() => calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 30.5], $this->db));
        $this->invalid(fn() => calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'now_utc' => 'nope'], $this->db));
        // numeric strings (query-string input) are fine
        $this->assertNotEmpty(calFindOpenSlots($id, ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => '60', 'now_utc' => self::NOW], $this->db));
    }

    // ---- slot subtraction ------------------------------------------------------------------

    public function testSlotsSubtractBusyBlocksAndBuffers(): void
    {
        $this->save(['rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '12:00']]]);
        $this->ev('2026-03-09T10:00:00Z', '2026-03-09T10:30:00Z');
        $this->block($this->feed(), '2026-03-09T11:00:00Z', '2026-03-09T11:15:00Z');
        $p = ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 30, 'step_minutes' => 30];
        $this->assertSame(
            ['2026-03-09T09:00:00Z', '2026-03-09T09:30:00Z', '2026-03-09T10:30:00Z', '2026-03-09T11:30:00Z'],
            $this->starts($this->find($p))
        );
        // 30 min buffer on both sides: only 09:00 keeps both buffers clear
        $this->assertSame(['2026-03-09T09:00:00Z'], $this->starts($this->find($p + ['buffer_before_minutes' => 30, 'buffer_after_minutes' => 30])));
        // asymmetric: only a trailing buffer
        $this->assertSame(
            ['2026-03-09T09:00:00Z', '2026-03-09T11:30:00Z'],
            $this->starts($this->find($p + ['buffer_after_minutes' => 30]))
        );
        // only a leading buffer: 10:30 is blocked (needs 10:00-10:30 free), 09:30 is fine (free before it)
        $this->assertSame(
            ['2026-03-09T09:00:00Z', '2026-03-09T09:30:00Z'],
            $this->starts($this->find($p + ['buffer_before_minutes' => 30]))
        );
    }

    public function testMinNoticeAndGridAlignment(): void
    {
        $this->save(['rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '11:00']]]);
        $p = ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z', 'duration_minutes' => 30, 'step_minutes' => 30,
            'now_utc' => '2026-03-09T08:10:00Z'];
        $this->assertSame(['2026-03-09T09:00:00Z', '2026-03-09T09:30:00Z', '2026-03-09T10:00:00Z', '2026-03-09T10:30:00Z'],
            $this->starts(calFindOpenSlots($this->alice['id'], $p, $this->db)));
        // 60 min notice from 08:10 -> earliest 09:10 -> next grid point 09:30
        $this->assertSame(['2026-03-09T09:30:00Z', '2026-03-09T10:00:00Z', '2026-03-09T10:30:00Z'],
            $this->starts(calFindOpenSlots($this->alice['id'], $p + ['min_notice_minutes' => 60], $this->db)));
        $this->assertSame([], calFindOpenSlots($this->alice['id'], $p + ['min_notice_minutes' => 600], $this->db));
        // "now" defaults to the real clock: everything in 2026-03 is long gone relative to... (just ensure it runs)
        $this->assertIsArray(calFindOpenSlots($this->alice['id'], ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z'], $this->db));
    }

    // ---- calIsSlotAvailable ----------------------------------------------------------------

    public function testIsSlotAvailable(): void
    {
        $this->ev('2026-03-09T14:00:00Z', '2026-03-09T15:00:00Z');
        $id = $this->alice['id'];
        $ok = calIsSlotAvailable($id, '2026-03-09T15:00:00Z', '2026-03-09T16:00:00Z', [], $this->db);
        $this->assertSame(['available' => true, 'conflicts' => []], $ok);

        $bad = calIsSlotAvailable($id, '2026-03-09T14:30:00Z', '2026-03-09T15:30:00Z', [], $this->db);
        $this->assertFalse($bad['available']);
        $this->assertSame([['type' => 'busy', 'start_utc' => '2026-03-09T14:30:00Z', 'end_utc' => '2026-03-09T15:00:00Z']], $bad['conflicts']);
        $this->assertStringNotContainsString('SECRET', json_encode($bad));

        // buffers turn adjacency into a conflict
        $this->assertFalse(calIsSlotAvailable($id, '2026-03-09T15:00:00Z', '2026-03-09T16:00:00Z', ['buffer_before_minutes' => 10], $this->db)['available']);
        $this->assertFalse(calIsSlotAvailable($id, '2026-03-09T13:00:00Z', '2026-03-09T14:00:00Z', ['buffer_after_minutes' => 10], $this->db)['available']);
        $this->assertTrue(calIsSlotAvailable($id, '2026-03-09T15:00:00Z', '2026-03-09T16:00:00Z', ['buffer_after_minutes' => 10], $this->db)['available']);
        // calendar_ids scoping
        $this->assertTrue(calIsSlotAvailable($id, '2026-03-09T14:00:00Z', '2026-03-09T15:00:00Z', ['calendar_ids' => [99999]], $this->db)['available']);

        // min notice
        $n = calIsSlotAvailable($id, '2026-03-09T15:00:00Z', '2026-03-09T16:00:00Z', ['now_utc' => '2026-03-09T14:45:00Z', 'min_notice_minutes' => 60], $this->db);
        $this->assertFalse($n['available']);
        $this->assertSame('min_notice', $n['conflicts'][0]['type']);
        $this->assertSame('2026-03-09T15:45:00Z', $n['conflicts'][0]['earliest_start_utc']);

        // schedule enforcement (opt-in): fallback Mon-Fri 9-5 Chicago => 14:00Z-22:00Z on Mon 03-09
        $inside = calIsSlotAvailable($id, '2026-03-09T16:00:00Z', '2026-03-09T17:00:00Z', ['enforce_schedule' => true], $this->db);
        $this->assertTrue($inside['available']);
        $out = calIsSlotAvailable($id, '2026-03-09T22:00:00Z', '2026-03-09T23:00:00Z', ['enforce_schedule' => true], $this->db);
        $this->assertSame('outside_schedule', $out['conflicts'][0]['type']);
        $this->assertNull($out['conflicts'][0]['schedule_id']);
        $sch = $this->save(['rules' => [['day' => 'mon', 'start' => '22:00', 'end' => '23:30']]]);
        $this->assertTrue(calIsSlotAvailable($id, '2026-03-09T22:00:00Z', '2026-03-09T23:00:00Z', ['schedule_id' => $sch['id']], $this->db)['available']);
        $this->assertFalse(calIsSlotAvailable($id, '2026-03-09T23:00:00Z', '2026-03-09T23:45:00Z', ['schedule_id' => $sch['id']], $this->db)['available']);

        $this->invalid(fn() => calIsSlotAvailable($id, '2026-03-09T16:00:00Z', '2026-03-09T15:00:00Z', [], $this->db));
    }
}
