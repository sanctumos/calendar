<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalApiResponse;
use CalDetailedException;
use CalDomainException;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use SanctumCalendar\Tests\TestCase;

final class BookingAndRateLimitTest extends TestCase
{
    private const NOW = '2026-03-02T00:00:00Z'; // Monday; Chicago = CST (UTC-6), 09:00-17:00 local = 15:00-23:00Z

    private PDO $db;
    private array $alice;
    private array $bob;
    private int $cal;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/api_auth.php';
        require_once __DIR__ . '/../../../public/includes/booking.php';
        $GLOBALS['__cal_test_mode'] = true;
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->alice = calCreateUser(['username' => 'alice', 'email' => 'alice-secret@example.com', 'password' => 'correct-horse', 'timezone' => 'America/Chicago'], $this->db);
        $this->bob = calCreateUser(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'correct-horse'], $this->db);
        $this->db->exec('DELETE FROM calendars');
        $this->cal = calCreateCalendar($this->alice['id'], ['name' => 'Work'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode']);
        parent::tearDown();
    }

    private function bt(array $over = []): array
    {
        return calCreateBookingType($this->alice['id'], array_merge([
            'slug' => 'intro-call', 'title' => 'Intro call', 'calendar_id' => $this->cal, 'duration_minutes' => 30,
            'min_notice_minutes' => 60, 'max_advance_days' => 14, 'location_type' => 'video', 'location_value' => 'https://meet.example.com/x',
        ], $over), $this->alice, $this->db);
    }

    private function book(array $over = [], string $ip = '203.0.113.5', string $slug = 'intro-call'): array
    {
        return calSubmitPublicBooking($slug, array_merge([
            'start_utc' => '2026-03-03T16:00:00Z', 'guest_name' => 'Gina Guest', 'guest_email' => 'gina@example.com',
            'guest_timezone' => 'Europe/Berlin',
        ], $over), $ip, $this->db, self::NOW);
    }

    private function expectDomain(string $code, int $status, callable $fn): CalDomainException
    {
        try {
            $fn();
        } catch (CalDomainException $e) {
            $this->assertSame($code, $e->errorCode);
            $this->assertSame($status, $e->status);
            return $e;
        }
        $this->fail("Expected $code");
    }

    // ---------------------------------------------------------------- rate limiter

    public function testRateLimitWindowExpiryAndRetryAfter(): void
    {
        $t = 1_000_000;
        $r = calCheckRateLimit('k', 2, 60, $this->db, $t);
        $this->assertTrue($r['allowed']);
        $this->assertSame(1, $r['remaining']);
        $this->assertSame($t + 60, $r['reset_at']);
        $this->assertTrue(calCheckRateLimit('k', 2, 60, $this->db, $t + 10)['allowed']);
        $d = calCheckRateLimit('k', 2, 60, $this->db, $t + 20);
        $this->assertFalse($d['allowed']);
        $this->assertSame(0, $d['remaining']);
        $this->assertSame(40, $d['retry_after']);
        // denied hits are not counted
        $this->assertSame(2, (int)$this->db->query("SELECT count FROM rate_limits WHERE bucket_key='k'")->fetchColumn());
        // other buckets are independent
        $this->assertTrue(calCheckRateLimit('other', 2, 60, $this->db, $t + 20)['allowed']);
        // window expires
        $n = calCheckRateLimit('k', 2, 60, $this->db, $t + 60);
        $this->assertTrue($n['allowed']);
        $this->assertSame(1, $n['remaining']);
    }

    public function testRateLimitCleansExpiredBucketsAndValidates(): void
    {
        calCheckRateLimit('old', 5, 60, $this->db, 1000);
        calCheckRateLimit('new', 5, 60, $this->db, 1000 + 86401);
        $this->assertSame(['new'], $this->db->query('SELECT bucket_key FROM rate_limits')->fetchAll(PDO::FETCH_COLUMN));
        $this->expectException(InvalidArgumentException::class);
        calCheckRateLimit('', 5, 60, $this->db);
    }

    public function testRateLimitRollsBackOnFailureAndHonoursOuterTransaction(): void
    {
        $this->db->beginTransaction();
        $this->assertTrue(calCheckRateLimit('tx', 1, 60, $this->db, 5000)['allowed']);
        $this->db->rollBack();
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn());

        $this->db->exec('DROP TABLE rate_limits');
        try {
            calCheckRateLimit('x', 1, 60, $this->db, 5000);
            $this->fail('expected failure');
        } catch (\PDOException) {
            $this->assertFalse($this->db->inTransaction());
        }
    }

    public function testAssertRateLimitThrows429WithRetryAfter(): void
    {
        calAssertRateLimit('a', 1, 120, $this->db, 9000);
        try {
            calAssertRateLimit('a', 1, 120, $this->db, 9030);
            $this->fail('expected 429');
        } catch (CalDetailedException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame('rate_limit.exceeded', $e->errorCode);
            $this->assertSame(90, $e->details['retry_after']);
            $this->assertSame('90', $e->headers['Retry-After']);
        }
    }

    // ---------------------------------------------------------------- CRUD

    public function testCrudAndSlugUniqueness(): void
    {
        $bt = $this->bt(['description' => 'Hello', 'questions_json' => [['id' => 'topic', 'label' => 'Topic?', 'required' => true]]]);
        $this->assertSame('intro-call', $bt['slug']);
        $this->assertTrue($bt['is_active']);
        $this->assertFalse($bt['requires_approval']);
        $this->assertSame('topic', $bt['questions_json'][0]['id']);
        $this->assertSame($bt['id'], calGetBookingType($bt['id'], $this->db)['id']);
        $this->assertNull(calGetBookingType(999, $this->db));
        $this->assertSame($bt['id'], calGetBookingTypeBySlug('intro-call', true, $this->db)['id']);

        $this->expectDomain('booking.slug_taken', 409, fn() => $this->bt());

        $up = calUpdateBookingType($bt['id'], ['title' => 'Renamed', 'is_active' => false, 'requires_approval' => true, 'slug' => 'renamed-1'], $this->alice, $this->db);
        $this->assertSame('Renamed', $up['title']);
        $this->assertFalse($up['is_active']);
        $this->assertTrue($up['requires_approval']);
        $this->assertSame(30, $up['duration_minutes']);
        $this->assertNull(calGetBookingTypeBySlug('renamed-1', true, $this->db));
        $this->assertNotNull(calGetBookingTypeBySlug('renamed-1', false, $this->db));
        $this->assertCount(1, calListBookingTypes($this->alice['id'], true, $this->db));
        $this->assertCount(0, calListBookingTypes($this->alice['id'], false, $this->db));
        // updating own slug to itself is fine
        calUpdateBookingType($bt['id'], ['slug' => 'renamed-1'], $this->alice, $this->db);

        $this->assertTrue(calDeleteBookingType($bt['id'], $this->alice, $this->db));
        $this->assertNull(calGetBookingType($bt['id'], $this->db));
        $this->assertSame(['booking_type.create', 'booking_type.update', 'booking_type.update', 'booking_type.delete'],
            array_reverse(array_column(calListAuditLogs(['entity_type' => 'booking_type'], $this->db), 'action')));
    }

    #[DataProvider('badInputs')]
    public function testValidation(array $over): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->bt($over);
    }

    public static function badInputs(): array
    {
        return [
            'slug upper' => [['slug' => 'Bad Slug']],
            'slug short' => [['slug' => 'a']],
            'missing title' => [['title' => '']],
            'title type' => [['title' => ['x']]],
            'duration low' => [['duration_minutes' => 4]],
            'duration high' => [['duration_minutes' => 481]],
            'duration text' => [['duration_minutes' => 'abc']],
            'location type' => [['location_type' => 'teleport']],
            'long title' => [['title' => str_repeat('x', 121)]],
            'bad calendar' => [['calendar_id' => 99999]],
            'bad schedule' => [['availability_schedule_id' => 99999]],
            'questions not list' => [['questions_json' => 'nope']],
            'questions string not array' => [['questions_json' => '{"a":1}']],
            'question not object' => [['questions_json' => ['x']]],
            'question bad id' => [['questions_json' => [['id' => 'Bad Id', 'label' => 'x']]]],
            'question dup id' => [['questions_json' => [['id' => 'a', 'label' => 'x'], ['id' => 'a', 'label' => 'y']]]],
            'question no label' => [['questions_json' => [['id' => 'a']]]],
            'question bad type' => [['questions_json' => [['id' => 'a', 'label' => 'x', 'type' => 'file']]]],
            'select no options' => [['questions_json' => [['id' => 'a', 'label' => 'x', 'type' => 'select']]]],
            'select bad option' => [['questions_json' => [['id' => 'a', 'label' => 'x', 'type' => 'select', 'options' => ['']]]]],
            'too many questions' => [['questions_json' => array_fill(0, 11, ['label' => 'x'])]],
        ];
    }

    public function testForeignCalendarAndScheduleRejectedAndScheduleAccepted(): void
    {
        $bobCal = calCreateCalendar($this->bob['id'], ['name' => 'Bob'], $this->db)['id'];
        try {
            $this->bt(['calendar_id' => $bobCal]);
            $this->fail('foreign calendar accepted');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $bobSched = calSaveAvailabilitySchedule($this->bob['id'], ['name' => 'B', 'timezone' => 'UTC', 'rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '10:00']]], $this->db);
        try {
            $this->bt(['availability_schedule_id' => $bobSched['id']]);
            $this->fail('foreign schedule accepted');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        $mine = calSaveAvailabilitySchedule($this->alice['id'], ['name' => 'A', 'timezone' => 'UTC', 'rules' => [['day' => 'tue', 'start' => '09:00', 'end' => '10:00']]], $this->db);
        $bt = $this->bt(['availability_schedule_id' => (string)$mine['id'], 'questions_json' => json_encode([['id' => 'q', 'label' => 'Q', 'type' => 'select', 'options' => ['a', 'b']]])]);
        $this->assertSame($mine['id'], $bt['availability_schedule_id']);
        $this->assertSame(['a', 'b'], $bt['questions_json'][0]['options']);
        $cleared = calUpdateBookingType($bt['id'], ['availability_schedule_id' => null, 'questions' => []], $this->alice, $this->db);
        $this->assertNull($cleared['availability_schedule_id']);
        $this->assertSame([], $cleared['questions_json']);
    }

    public function testAuthorization(): void
    {
        $bt = $this->bt();
        $agent = calCreateUser(['username' => 'agent1', 'email' => 'ag@example.com', 'password' => 'correct-horse', 'account_type' => 'agent'], $this->db);
        $this->expectDomain('auth.human_required', 403, fn() => calCreateBookingType($agent['id'], [], $agent, $this->db));
        $this->expectDomain('auth.forbidden', 403, fn() => calUpdateBookingType($bt['id'], ['title' => 'x'], $this->bob, $this->db));
        $this->expectDomain('auth.forbidden', 403, fn() => calDeleteBookingType($bt['id'], $this->bob, $this->db));
        $this->expectDomain('booking.type_not_found', 404, fn() => calUpdateBookingType(999, [], $this->alice, $this->db));
        $this->expectDomain('booking.type_not_found', 404, fn() => calDeleteBookingType(999, $this->alice, $this->db));
        $this->expectDomain('user.not_found', 404, fn() => calCreateBookingType(9999, [], ['id' => 9999, 'account_type' => 'human', 'role' => 'admin'], $this->db));
        $admin = calCreateUser(['username' => 'root1', 'email' => 'root@example.com', 'password' => 'correct-horse', 'role' => 'admin'], $this->db);
        $this->assertSame('x', calUpdateBookingType($bt['id'], ['title' => 'x'], $admin, $this->db)['title']);
    }

    // ---------------------------------------------------------------- public metadata

    public function testPublicMetadataIsRedacted(): void
    {
        $this->bt(['description' => 'Chat', 'questions_json' => [['id' => 'topic', 'label' => 'Topic', 'required' => true]]]);
        $m = calPublicBookingMetadata('intro-call', $this->db);
        $this->assertSame('Intro call', $m['title']);
        $this->assertSame('alice', $m['host']['username']);
        $this->assertSame('America/Chicago', $m['host_timezone']);
        $this->assertSame(14, $m['max_advance_days']);
        $this->assertSame(30, $m['duration_minutes']);
        $this->assertSame('video', $m['location_type']);
        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $m['book_accent']);
        $json = json_encode($m);
        foreach (['alice-secret', 'owner_user_id', 'calendar_id', 'password', 'api_key', 'meet.example.com'] as $leak) {
            $this->assertStringNotContainsString($leak, $json);
        }
        $this->expectDomain('booking.not_found', 404, fn() => calPublicBookingMetadata('nope-nope', $this->db));
    }

    public function testInactiveOrDisabledHostIsNotFound(): void
    {
        $bt = $this->bt();
        calUpdateBookingType($bt['id'], ['is_active' => false], $this->alice, $this->db);
        $this->expectDomain('booking.not_found', 404, fn() => calPublicBookingMetadata('intro-call', $this->db));
    }

    public function testDisabledHostIsNotFound(): void
    {
        $this->bt();
        $this->db->exec('UPDATE users SET is_active = 0 WHERE id = ' . $this->alice['id']);
        $this->expectDomain('booking.not_found', 404, fn() => calPublicBookingMetadata('intro-call', $this->db));
        $this->expectDomain('booking.not_found', 404, fn() => calPublicBookingMetadata('BAD SLUG', $this->db));
    }

    // ---------------------------------------------------------------- slots

    public function testSlotListingHonoursNoticeBuffersAndAdvance(): void
    {
        $this->bt(['min_notice_minutes' => 0, 'buffer_before_minutes' => 15, 'buffer_after_minutes' => 15, 'duration_minutes' => 60]);
        $now = '2026-03-03T15:00:00Z'; // Tue 09:00 local
        // Existing meeting 17:00-18:00Z blocks 16:00-19:00-ish given 15m buffers each side
        calCreateEvent(['calendar_id' => $this->cal, 'title' => 'x', 'start_utc' => '2026-03-03T17:00:00Z', 'end_utc' => '2026-03-03T18:00:00Z'], $this->alice, $this->db);
        $r = calPublicBookingSlots('intro-call', '2026-03-03T00:00:00Z', '2026-03-04T00:00:00Z', 'Europe/Berlin', $this->db, $now);
        $starts = array_column($r['slots'], 'start_utc');
        $this->assertSame('Europe/Berlin', $r['visitor_timezone']);
        $this->assertSame('America/Chicago', $r['host_timezone']);
        $this->assertContains('2026-03-03T15:00:00Z', $starts);
        $this->assertContains('2026-03-03T15:45:00Z', $starts);
        $this->assertNotContains('2026-03-03T16:00:00Z', $starts); // would end 17:00, within 15m of busy
        $this->assertNotContains('2026-03-03T17:30:00Z', $starts);
        $this->assertNotContains('2026-03-03T18:00:00Z', $starts); // within after-buffer of busy
        $this->assertContains('2026-03-03T18:15:00Z', $starts);
        $first = $r['slots'][0];
        $this->assertSame('2026-03-03T16:00:00+01:00', $first['guest_start']);
        $this->assertSame('2026-03-03T09:00:00-06:00', $first['host_start']);

        // min notice pushes the first slot out
        $this->db->exec('UPDATE booking_types SET min_notice_minutes = 120');
        $r = calPublicBookingSlots('intro-call', '2026-03-03T00:00:00Z', '2026-03-04T00:00:00Z', null, $this->db, $now);
        $this->assertSame('2026-03-03T18:15:00Z', $r['slots'][0]['start_utc']); // 17:00 notice floor is inside the busy block + buffer
        $this->assertSame('America/Chicago', $r['visitor_timezone']);

        // max advance ceiling: 14 days
        $r = calPublicBookingSlots('intro-call', '2026-03-03T00:00:00Z', '2026-06-01T00:00:00Z', null, $this->db, $now);
        $last = end($r['slots']);
        $this->assertLessThanOrEqual(strtotime($now) + 14 * 86400, strtotime($last['start_utc']));
        $this->assertLessThanOrEqual(strtotime($now) + 31 * 86400, strtotime($r['range']['end_utc']));
        // entirely beyond the ceiling -> empty
        $r = calPublicBookingSlots('intro-call', '2026-05-01T00:00:00Z', '2026-05-05T00:00:00Z', null, $this->db, $now);
        $this->assertSame([], $r['slots']);
    }

    public function testSlotListingValidation(): void
    {
        $this->bt();
        $this->expectDomain('booking.invalid_range', 400, fn() => calPublicBookingSlots('intro-call', 'garbage', '2026-03-04T00:00:00Z', null, $this->db, self::NOW));
        $this->expectDomain('booking.invalid_range', 400, fn() => calPublicBookingSlots('intro-call', '2026-03-05T00:00:00Z', '2026-03-04T00:00:00Z', null, $this->db, self::NOW));
        $this->expectDomain('booking.invalid_timezone', 400, fn() => calPublicBookingSlots('intro-call', '2026-03-03T00:00:00Z', '2026-03-04T00:00:00Z', 'Mars/Base', $this->db, self::NOW));
        $this->expectDomain('booking.not_found', 404, fn() => calPublicBookingSlots('missing-x', '2026-03-03T00:00:00Z', '2026-03-04T00:00:00Z', null, $this->db, self::NOW));
    }

    // ---------------------------------------------------------------- booking

    public function testConfirmedBookingCreatesEventAttendeeOutboxAuditAndIcs(): void
    {
        $this->bt(['location_value' => 'https://meet.example.com/x', 'questions_json' => [
            ['id' => 'topic', 'label' => 'Topic', 'required' => true],
            ['id' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['S', 'L']],
        ]]);
        $r = $this->book(['notes' => 'Looking forward', 'answers' => ['topic' => 'Pricing', 'size' => 'L']]);
        $this->assertSame('confirmed', $r['booking']['status']);
        $this->assertNull($r['proposal']);
        $this->assertSame('2026-03-03T16:30:00Z', $r['event']['end_utc']);
        $this->assertSame('2026-03-03T10:00:00-06:00', $r['booking']['host_time']['start']);
        $this->assertSame('2026-03-03T17:00:00+01:00', $r['booking']['guest_time']['start']);
        $this->assertSame('Europe/Berlin', $r['booking']['guest_time']['timezone']);
        $this->assertSame('booking-intro-call-20260303T160000Z.ics', $r['ics_filename']);
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $r['ics']);
        $this->assertStringContainsString('STATUS:CONFIRMED', $r['ics']);
        $this->assertStringContainsString('mailto:gina@example.com', str_replace("\r\n ", '', $r['ics']));
        $this->assertStringContainsString('URL:https://meet.example.com/x', $r['ics']);
        $this->assertStringNotContainsString('alice-secret', $r['ics']);

        $ev = calGetEvent($r['event']['id'], true, $this->db);
        $this->assertSame('confirmed', $ev['status']);
        $this->assertSame('booking_link', $ev['source_type']);
        $this->assertSame('gina@example.com', $ev['attendees'][0]['email']);
        $this->assertStringContainsString('Pricing', $ev['description']);
        $this->assertStringContainsString('Looking forward', $ev['description']);
        $ob = $this->db->query('SELECT * FROM outbox_events')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $ob);
        $this->assertSame('event.booked', $ob[0]['event_type']);
        $this->assertSame('pending', $ob[0]['status']);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM proposals')->fetchColumn());
        $audit = calListAuditLogs(['action' => 'booking.create'], $this->db);
        $this->assertCount(1, $audit);
        $this->assertSame('203.0.113.5', $audit[0]['ip_address']);
        $this->assertNull($audit[0]['actor_user_id']);
    }

    public function testRequiresApprovalCreatesTentativeEventAndProposal(): void
    {
        $this->bt(['requires_approval' => true, 'location_value' => 'Room 5']);
        $r = $this->book(); // min(now+24h, start-2h) = now+24h
        $this->assertSame('pending_approval', $r['booking']['status']);
        $this->assertSame('tentative', $r['event']['status']);
        $this->assertSame('2026-03-03T00:00:00Z', $r['proposal']['expires_at']);
        $this->assertStringContainsString('STATUS:TENTATIVE', $r['ics']);
        $p = $this->db->query('SELECT * FROM proposals')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('pending', $p['status']);
        $this->assertSame('create', $p['action']);
        $this->assertSame($r['event']['id'], (int)$p['hold_event_id']);
        $this->assertSame('booking_link', $p['source_type']);
        $this->assertSame('proposal.created', $this->db->query('SELECT event_type FROM outbox_events')->fetchColumn());
        $this->assertSame('Room 5', calGetEvent($r['event']['id'], false, $this->db)['location']);
        // the hold blocks the slot
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book([], '198.51.100.1'));
    }

    public function testApprovalExpiryCapsAt24hAndImminentGuard(): void
    {
        $this->bt(['requires_approval' => true, 'max_advance_days' => 30, 'min_notice_minutes' => 0]);
        // 4 days out: capped at now + 24h
        $r = $this->book(['start_utc' => '2026-03-06T16:00:00Z']);
        $this->assertSame('2026-03-03T00:00:00Z', $r['proposal']['expires_at']);
        // start - 2h earlier than now + 24h: start - 2h wins
        $r3 = calSubmitPublicBooking('intro-call', ['start_utc' => '2026-03-03T20:00:00Z', 'guest_name' => 'G', 'guest_email' => 'g@example.com'], '192.0.2.8', $this->db, '2026-03-03T15:00:00Z');
        $this->assertSame('2026-03-03T18:00:00Z', $r3['proposal']['expires_at']);
        // slot 90 min away (start - 2h <= now): no expiry
        $nowImminent = '2026-03-04T14:30:00Z';
        $r2 = calSubmitPublicBooking('intro-call', ['start_utc' => '2026-03-04T16:00:00Z', 'guest_name' => 'G', 'guest_email' => 'g@example.com'], '192.0.2.9', $this->db, $nowImminent);
        $this->assertNull($r2['proposal']['expires_at']);
        $this->assertNull($this->db->query('SELECT expires_at FROM proposals WHERE id = ' . $r2['proposal']['id'])->fetchColumn());
        $this->assertSame('America/Chicago', $r2['booking']['guest_time']['timezone']);
    }

    public function testDoubleBookingRaceReturns409WithNearestSlots(): void
    {
        $this->bt(['buffer_after_minutes' => 0]);
        $this->book();
        try {
            $this->book(['guest_email' => 'other@example.com'], '198.51.100.2');
            $this->fail('expected 409');
        } catch (CalDetailedException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame('booking.slot_taken', $e->errorCode);
            $near = $e->details['nearest_slots'];
            $this->assertGreaterThan(0, count($near));
            $this->assertLessThanOrEqual(5, count($near));
            $this->assertNotContains('2026-03-03T16:00:00Z', array_column($near, 'start_utc'));
            $this->assertArrayHasKey('host_start', $near[0]);
        }
        $this->assertFalse($this->db->inTransaction());
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn());
        // adjacent slot is still bookable
        $this->assertSame('confirmed', $this->book(['start_utc' => '2026-03-03T16:30:00Z'], '198.51.100.3')['booking']['status']);
    }

    public function testBookingRespectsScheduleNoticeAdvanceAndExternalBusy(): void
    {
        $this->bt(['min_notice_minutes' => 120, 'max_advance_days' => 5]);
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book(['start_utc' => '2026-03-03T03:00:00Z'])); // 21:00 local: outside schedule
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book(['start_utc' => '2026-03-02T00:00:00Z'])); // not enough notice / past
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book(['start_utc' => '2026-03-01T16:00:00Z'])); // past
        $this->expectDomain('booking.too_far_ahead', 400, fn() => $this->book(['start_utc' => '2026-03-20T16:00:00Z']));
        $this->db->prepare("INSERT INTO external_feeds (owner_user_id, name, url_ciphertext, url_masked, created_at, updated_at) VALUES (?, 'e', 'x', 'x', 't', 't')")->execute([$this->alice['id']]);
        $fid = (int)$this->db->lastInsertId();
        $this->db->prepare("INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, synced_at) VALUES (?, 'u', '2026-03-03T16:00:00Z', '2026-03-03T17:00:00Z', 't')")->execute([$fid]);
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book(['start_utc' => '2026-03-03T16:15:00Z'], '198.51.100.7'));
    }

    public function testBookingUsesExplicitSchedule(): void
    {
        $s = calSaveAvailabilitySchedule($this->alice['id'], ['name' => 'Tue UTC', 'timezone' => 'UTC', 'rules' => [['day' => 'tue', 'start' => '09:00', 'end' => '10:00']]], $this->db);
        $this->bt(['availability_schedule_id' => $s['id']]);
        $this->expectDomain('booking.slot_taken', 409, fn() => $this->book(['start_utc' => '2026-03-03T16:00:00Z']));
        $this->assertSame('confirmed', $this->book(['start_utc' => '2026-03-03T09:30:00Z'], '198.51.100.8')['booking']['status']);
    }

    public function testHoneypotRejectedAndNotRateLimitedOrStored(): void
    {
        $this->bt();
        foreach (['website' => 'http://spam', 'hp_token' => 'x'] as $k => $v) {
            $this->expectDomain('booking.spam_rejected', 400, fn() => $this->book([$k => $v]));
        }
        $this->expectDomain('booking.spam_rejected', 400, fn() => $this->book(['website' => ['a']]));
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn());
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM rate_limits')->fetchColumn());
        // empty honeypots are fine
        $this->assertSame('confirmed', $this->book(['website' => '', 'hp_token' => ''])['booking']['status']);
    }

    public function testBookingRateLimitedPerIp(): void
    {
        $this->bt();
        for ($i = 0; $i < 10; $i++) {
            try {
                $this->book(['guest_email' => 'bad'], '203.0.113.99');
            } catch (CalDomainException $e) {
                $this->assertSame('booking.invalid_guest', $e->errorCode);
            }
        }
        try {
            $this->book([], '203.0.113.99');
            $this->fail('expected 429');
        } catch (CalDetailedException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame('rate_limit.exceeded', $e->errorCode);
            $this->assertGreaterThan(0, (int)$e->headers['Retry-After']);
            $this->assertLessThanOrEqual(900, (int)$e->headers['Retry-After']);
        }
        // another IP unaffected
        $this->assertSame('confirmed', $this->book([], '203.0.113.100')['booking']['status']);
    }

    #[DataProvider('badBookings')]
    public function testBookingValidation(array $over, string $code): void
    {
        $this->bt(['questions_json' => [
            ['id' => 'topic', 'label' => 'Topic', 'required' => true],
            ['id' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['S', 'L']],
        ]]);
        $over += ['answers' => ['topic' => 'x']];
        $this->expectDomain($code, 400, fn() => $this->book($over));
    }

    public static function badBookings(): array
    {
        return [
            'no name' => [['guest_name' => ' '], 'booking.invalid_guest'],
            'long name' => [['guest_name' => str_repeat('n', 121)], 'booking.invalid_guest'],
            'bad email' => [['guest_email' => 'nope'], 'booking.invalid_guest'],
            'non-string email' => [['guest_email' => ['a']], 'booking.invalid_guest'],
            'bad tz' => [['guest_timezone' => 'Nowhere/Land'], 'booking.invalid_timezone'],
            'bad start' => [['start_utc' => 'soon'], 'booking.invalid_start'],
            'missing start' => [['start_utc' => null], 'booking.invalid_start'],
            'unaligned start' => [['start_utc' => '2026-03-03T16:01:00Z'], 'booking.invalid_start'],
            'notes type' => [['notes' => ['x']], 'booking.invalid_notes'],
            'notes long' => [['notes' => str_repeat('n', 2001)], 'booking.invalid_notes'],
            'answers type' => [['answers' => 'x'], 'booking.invalid_answers'],
            'answer missing required' => [['answers' => ['topic' => '']], 'booking.invalid_answers'],
            'answer array' => [['answers' => ['topic' => ['x']]], 'booking.invalid_answers'],
            'answer bad option' => [['answers' => ['topic' => 'x', 'size' => 'XL']], 'booking.invalid_answers'],
            'answer too long' => [['answers' => ['topic' => str_repeat('a', 2001)]], 'booking.invalid_answers'],
        ];
    }

    public function testBookingUnknownSlugAndNullAnswers(): void
    {
        $this->expectDomain('booking.not_found', 404, fn() => $this->book([], '203.0.113.5', 'ghost-slug'));
    }

    public function testNullAnswersAndOptionalNotes(): void
    {
        $this->bt(['questions_json' => [['id' => 'opt', 'label' => 'Optional']]]);
        $r = $this->book(['answers' => null, 'notes' => '  ']);
        $this->assertSame('confirmed', $r['booking']['status']);
        $this->assertStringNotContainsString('Notes:', calGetEvent($r['event']['id'], false, $this->db)['description']);
    }

    public function testApiPlumbing(): void
    {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.44';
        $this->assertSame('198.51.100.44', calBookingClientIp());
        $_SERVER['REMOTE_ADDR'] = 'garbage';
        $this->assertSame('unknown', calBookingClientIp());
        unset($_SERVER['REMOTE_ADDR']);
        calBookingPublicHeaders();

        try {
            calBookingApiHandleException(new CalDetailedException('booking.slot_taken', 'taken', 409, ['nearest_slots' => [['start_utc' => 'x']]]));
        } catch (CalApiResponse $r) {
            $this->assertSame(409, $r->status);
            $this->assertSame([['start_utc' => 'x']], $r->body['nearest_slots']);
        }
        try {
            calBookingApiHandleException(new CalDetailedException('rate_limit.exceeded', 'slow', 429, ['retry_after' => 5], ['Retry-After' => '5']));
        } catch (CalApiResponse $r) {
            $this->assertSame('5', $r->extraHeaders['Retry-After']);
            $this->assertArrayNotHasKey('nearest_slots', $r->body);
        }
        try {
            calBookingApiHandleException(new CalDomainException('booking.not_found', 'nf', 404));
        } catch (CalApiResponse $r) {
            $this->assertSame(404, $r->status);
        }
    }
}
