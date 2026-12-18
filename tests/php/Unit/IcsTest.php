<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalDomainException;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class IcsTest extends TestCase
{
    private PDO $db;
    private array $alice;
    private array $cal;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/ics.php';
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->alice = calCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'correct-horse'], $this->db);
        $this->db->exec('DELETE FROM calendars');
        $this->cal = calCreateCalendar($this->alice['id'], ['name' => 'Work', 'timezone' => 'America/Chicago'], $this->db);
    }

    private function wrap(string $body, string $head = ''): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n$head" . $body . "END:VCALENDAR\r\n";
    }

    private function ev(string $lines): string
    {
        return $this->wrap("BEGIN:VEVENT\r\n" . $lines . "END:VEVENT\r\n");
    }

    public function testUnfoldingAndUnescaping(): void
    {
        $raw = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a1\nDTSTART:20260309T150000Z\nDTEND:20260309T160000Z\n"
            . "SUMMARY:Hello\\, wor\r\n ld\; a\\\\b\n\tx\nDESCRIPTION:l1\\nl2\\Nl3\nEND:VEVENT\nEND:VCALENDAR\n";
        $e = calParseIcs($raw)[0];
        $this->assertSame('Hello, world; a\\bx', $e['title']);
        $this->assertSame("l1\nl2\nl3", $e['description']);
        $this->assertSame(['a1'], array_column(calParseIcs($raw), 'uid'));
    }

    public function testEscapeRoundTrip(): void
    {
        $s = "a\\b,c;d\ne\r\nf";
        $this->assertSame('a\\\\b\\,c\;d\\ne\\nf', calIcsEscape($s));
        $this->assertSame("a\\b,c;d\ne\nf", calIcsUnescape(calIcsEscape($s)));
    }

    public function testFoldingIs75OctetsAndUtf8Safe(): void
    {
        $title = str_repeat('é', 100) . str_repeat('日本', 40) . '🙂' . str_repeat('a', 70);
        $ics = calRenderIcs([[
            'uid' => 'u1', 'title' => $title, 'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z',
            'timezone' => 'UTC',
        ]], ['name' => 'N']);
        $this->assertStringContainsString("\r\n", $ics);
        $this->assertStringEndsWith("\r\n", $ics);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $ics);
        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'), 'split codepoint');
        }
        $this->assertSame($title, calParseIcs($ics)[0]['title']);
        $this->assertSame('short', calIcsFoldLine('short'));
    }

    public function testRenderHeadersAndFields(): void
    {
        $ics = calRenderSingleEventIcs([
            'uid' => 'u1', 'title' => 'T, 1', 'description' => "d\nx", 'location' => 'Rm; 5', 'meeting_url' => 'https://x.test/m',
            'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z', 'timezone' => 'UTC',
            'status' => 'tentative', 'transparency' => 'transparent', 'version' => 3,
            'updated_at' => '2026-01-01T00:00:00Z', 'created_at' => '2025-12-01T00:00:00Z',
            'attendees' => [
                ['name' => 'Bob "B"', 'email' => 'bob@example.com', 'role' => 'optional', 'response_status' => 'accepted'],
                ['name' => null, 'email' => 'boss@example.com', 'role' => 'organizer', 'response_status' => 'needs_action'],
                ['name' => 'Cy', 'email' => 'cy@example.com', 'role' => 'required', 'response_status' => 'declined'],
            ],
        ], ['name' => 'My Cal', 'timezone' => 'America/Chicago']);
        $unfolded = str_replace("\r\n ", '', $ics);
        foreach (['VERSION:2.0', 'PRODID:-//Sanctum Calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:My Cal',
            'X-WR-TIMEZONE:America/Chicago', 'UID:u1', 'DTSTAMP:20260101T000000Z', 'DTSTART:20260309T150000Z', 'DTEND:20260309T160000Z',
            'SUMMARY:T\\, 1', 'DESCRIPTION:d\\nx', 'LOCATION:Rm\; 5', 'URL:https://x.test/m', 'STATUS:TENTATIVE', 'TRANSP:TRANSPARENT',
            'SEQUENCE:2', 'LAST-MODIFIED:20260101T000000Z', 'CREATED:20251201T000000Z',
            'ATTENDEE;CN="Bob B";PARTSTAT=ACCEPTED;ROLE=OPT-PARTICIPANT:mailto:bob@example.com',
            'ORGANIZER:mailto:boss@example.com',
            'ATTENDEE;CN="Cy";PARTSTAT=DECLINED;ROLE=REQ-PARTICIPANT:mailto:cy@example.com'] as $needle) {
            $this->assertStringContainsString($needle . "\r\n", $unfolded);
        }
        // and it parses back
        $e = calParseIcs($ics)[0];
        $this->assertSame('tentative', $e['status']);
        $this->assertSame('transparent', $e['transparency']);
        $this->assertSame('https://x.test/m', $e['meeting_url']);
        $this->assertSame(['optional', 'organizer', 'required'], array_column($e['attendees'], 'role'));
        $this->assertSame(['accepted', 'needs_action', 'declined'], array_column($e['attendees'], 'response_status'));
    }

    public function testDateForms(): void
    {
        $ics = $this->wrap(
            "BEGIN:VEVENT\r\nUID:utc\r\nDTSTART:20260309T150000Z\r\nDTEND:20260309T160000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:tzid\r\nDTSTART;TZID=America/New_York:20260115T090000\r\nDURATION:PT1H30M\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:float\r\nDTSTART:20260115T090000\r\nDTEND:20260115T100000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:allday\r\nDTSTART;VALUE=DATE:20260310\r\nDTEND;VALUE=DATE:20260312\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:allday1\r\nDTSTART;VALUE=DATE:20260310\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:dur\r\nDTSTART;VALUE=DATE:20260310\r\nDURATION:P1W\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:noend\r\nDTSTART:20260309T150000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:negdur\r\nDTSTART:20260309T150000Z\r\nDURATION:-PT1H\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:winTz\r\nDTSTART;TZID=/mozilla.org/20050126_1/Europe/Paris:20260115T090000\r\nDTEND;TZID=Eastern Standard Time:20260115T100000\r\nEND:VEVENT\r\n"
        );
        $full = calParseIcsFull($ics, 'America/Chicago');
        $by = array_column($full['events'], null, 'uid');
        $this->assertSame('2026-03-09T15:00:00Z', $by['utc']['start_utc']);
        $this->assertSame('America/Chicago', $by['utc']['timezone']);
        $this->assertSame('2026-01-15T14:00:00Z', $by['tzid']['start_utc']);
        $this->assertSame('2026-01-15T15:30:00Z', $by['tzid']['end_utc']);
        $this->assertSame('America/New_York', $by['tzid']['timezone']);
        $this->assertSame('2026-01-15T15:00:00Z', $by['float']['start_utc']);
        $this->assertTrue($by['allday']['all_day']);
        $this->assertSame('2026-03-10T05:00:00Z', $by['allday']['start_utc']);
        $this->assertSame('2026-03-12T05:00:00Z', $by['allday']['end_utc']);
        $this->assertSame('2026-03-11T05:00:00Z', $by['allday1']['end_utc']);
        $this->assertSame('2026-03-17T05:00:00Z', $by['dur']['end_utc']);
        $this->assertSame('2026-03-09T16:00:00Z', $by['noend']['end_utc']);
        $this->assertArrayNotHasKey('negdur', $by);
        $this->assertSame('negdur', $full['errors'][0]['uid']);
        $this->assertSame('Europe/Paris', $by['winTz']['timezone']);
        $this->assertSame('2026-01-15T09:00:00Z', $by['winTz']['end_utc']); // unknown zone name falls back to DTSTART's zone (Paris 10:00)
    }

    public function testDstDurationUsesWallClock(): void
    {
        // 2026-03-08 is spring-forward in Chicago: P1D from 12:00 CST (Mar 7) is 12:00 CDT (23h later)
        $this->assertSame('2026-03-08T17:00:00Z', calIcsApplyDuration('2026-03-07T18:00:00Z', 'P1D', 'America/Chicago'));
    }

    public function testBadInputs(): void
    {
        $bad = $this->wrap(
            "BEGIN:VEVENT\r\nUID:1\r\nSUMMARY:no start\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:2\r\nDTSTART:garbage\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:3\r\nDTSTART:20261301T000000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:4\r\nDTSTART:20260101T256100Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:5\r\nDTSTART:20260102T100000Z\r\nDTEND:20260101T100000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:6\r\nDTSTART:20260102T100000Z\r\nDURATION:xx\r\nEND:VEVENT\r\n"
            . "no colon line\r\n"
        );
        $full = calParseIcsFull($bad);
        $this->assertSame([], $full['events']);
        $this->assertCount(6, $full['errors']);
        $this->expectException(InvalidArgumentException::class);
        calParseIcs('hello world');
    }

    public function testNestedAlarmAndTimezoneBlocksAreIgnored(): void
    {
        $ics = $this->wrap(
            "BEGIN:VTIMEZONE\r\nTZID:X\r\nBEGIN:STANDARD\r\nDTSTART:19700101T000000\r\nTZOFFSETFROM:+0000\r\nTZOFFSETTO:+0000\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n"
            . "BEGIN:VEVENT\r\nUID:al\r\nSUMMARY:Real\r\nDESCRIPTION:Real desc\r\nDTSTART:20260309T150000Z\r\nDTEND:20260309T160000Z\r\n"
            . "BEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:ALARM\r\nSUMMARY:Alarm sum\r\nTRIGGER:-PT15M\r\nEND:VALARM\r\n"
            . "LOCATION:Here\r\nEND:VEVENT\r\n",
            "X-WR-CALNAME:Imported\r\nX-WR-TIMEZONE:Europe/Berlin\r\n"
        );
        $full = calParseIcsFull($ics);
        $this->assertCount(1, $full['events']);
        $e = $full['events'][0];
        $this->assertSame('Real', $e['title']);
        $this->assertSame('Real desc', $e['description']);
        $this->assertSame('Here', $e['location']);
        $this->assertSame('Imported', $full['calendar']['name']);
        $this->assertSame('Europe/Berlin', $full['calendar']['timezone']);
        $this->assertSame('Europe/Berlin', $e['timezone']); // UTC fallback replaced by X-WR-TIMEZONE
    }

    public function testRruleExdateAttendeeParsing(): void
    {
        $ics = $this->ev(
            "UID:rec\r\nSUMMARY:Standup\r\nDTSTART;TZID=America/Chicago:20260302T090000\r\nDTEND;TZID=America/Chicago:20260302T093000\r\n"
            . "RRULE:FREQ=WEEKLY;BYDAY=MO\r\nEXDATE;TZID=America/Chicago:20260309T090000,20260316T090000\r\nEXDATE;TZID=America/Chicago:20260323T090000\r\n"
            . "STATUS:CANCELLED\r\nTRANSP:TRANSPARENT\r\nSEQUENCE:4\r\nLAST-MODIFIED:20260101T000000Z\r\nURL:ftp://nope\r\n"
            . "ATTENDEE;CN=\"Bob, Jr.\";PARTSTAT=TENTATIVE;ROLE=CHAIR:mailto:BOB@example.com\r\n"
            . "ATTENDEE;PARTSTAT=DELEGATED;ROLE=NON-PARTICIPANT:mailto:eve@example.com\r\nATTENDEE:mailto:not-an-email\r\n"
            . "ORGANIZER;CN=Boss:mailto:boss@example.com\r\nATTENDEE:mailto:eve@example.com\r\n"
        );
        $e = calParseIcs($ics)[0];
        $this->assertSame('FREQ=WEEKLY;BYDAY=MO', $e['rrule']);
        // Chicago: Mar 9 is CDT (UTC-5), Mar 16 / 23 too
        $this->assertSame(['2026-03-09T14:00:00Z', '2026-03-16T14:00:00Z', '2026-03-23T14:00:00Z'], $e['exdates']);
        $this->assertSame('cancelled', $e['status']);
        $this->assertSame('transparent', $e['transparency']);
        $this->assertSame(4, $e['sequence']);
        $this->assertSame('2026-01-01T00:00:00Z', $e['last_modified']);
        $this->assertNull($e['meeting_url']);
        $this->assertCount(3, $e['attendees']);
        $this->assertSame(['name' => 'Bob, Jr.', 'email' => 'bob@example.com', 'role' => 'organizer', 'response_status' => 'tentative'], $e['attendees'][0]);
        $this->assertSame('required', $e['attendees'][1]['role']); // duplicate address: the last line wins
        $this->assertSame('boss@example.com', $e['attendees'][2]['email']);
    }

    public function testRecurringTzidEventRendersVtimezoneAndSurvivesRoundTrip(): void
    {
        $ev = [
            'uid' => 'rec', 'title' => 'Standup', 'start_utc' => '2026-03-02T15:00:00Z', 'end_utc' => '2026-03-02T15:30:00Z',
            'timezone' => 'America/Chicago', 'rrule' => 'FREQ=WEEKLY;BYDAY=MO', 'exdates' => ['2026-03-09T14:00:00Z'],
            'updated_at' => '2026-01-01T00:00:00Z',
        ];
        $ics = calRenderIcs([$ev, $ev + ['x' => 1], ['uid' => 'z', 'title' => 'Berlin', 'start_utc' => '2026-03-02T08:00:00Z',
            'end_utc' => '2026-03-02T09:00:00Z', 'timezone' => 'Europe/Berlin', 'rrule' => 'FREQ=DAILY']]);
        $this->assertStringContainsString("TZID:America/Chicago\r\n", $ics);
        $this->assertSame(1, substr_count($ics, 'TZID:America/Chicago'));
        $this->assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=2SU', $ics);
        $this->assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=11;BYDAY=1SU', $ics);
        $this->assertStringContainsString('RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU', $ics);
        $this->assertStringContainsString("DTSTART;TZID=America/Chicago:20260302T090000\r\n", $ics);
        $this->assertStringContainsString("EXDATE;TZID=America/Chicago:20260309T090000\r\n", $ics);
        $e = calParseIcs($ics)[0];
        $this->assertSame('2026-03-02T15:00:00Z', $e['start_utc']);
        $this->assertSame(['2026-03-09T14:00:00Z'], $e['exdates']);
        $this->assertSame('America/Chicago', $e['timezone']);
    }

    public function testVtimezoneWithoutDst(): void
    {
        $lines = calIcsVtimezone('Asia/Kolkata', 2026);
        $this->assertContains('TZOFFSETTO:+0530', $lines);
        $this->assertContains('TZOFFSETTO:-0500', calIcsVtimezone('America/Chicago', 2026));
        $this->assertContains('TZOFFSETTO:-0330', calIcsVtimezone('America/St_Johns', 2026)); // fractional offsets
    }

    public function testAllDayRenderingAndTolerance(): void
    {
        $ics = calRenderIcs([
            ['uid' => 'a', 'title' => 'Off', 'all_day' => true, 'timezone' => 'America/Chicago', 'start_utc' => '2026-03-10T05:00:00Z', 'end_utc' => '2026-03-12T05:00:00Z', 'exdates' => ['2026-03-11T05:00:00Z']],
            ['uid' => 'b', 'title' => 'UTC style', 'all_day' => true, 'timezone' => 'America/Chicago', 'start_utc' => '2026-03-10T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z'],
        ]);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20260310\r\n", $ics);
        $this->assertStringContainsString("DTEND;VALUE=DATE:20260312\r\n", $ics);
        $this->assertStringContainsString("EXDATE;VALUE=DATE:20260311\r\n", $ics);
        $this->assertStringContainsString("DTEND;VALUE=DATE:20260311\r\n", $ics);
        $parsed = calParseIcs($ics, 'America/Chicago');
        $this->assertSame('2026-03-10T05:00:00Z', $parsed[0]['start_utc']);
        $this->assertSame('2026-03-12T05:00:00Z', $parsed[0]['end_utc']);
    }

    private function importIcs(string $ics): array
    {
        return calImportIcsIntoCalendar($this->cal['id'], $ics, $this->alice, $this->db);
    }

    public function testImportIsIdempotentByUid(): void
    {
        $ics = $this->ev(
            "UID:imp-1\r\nSUMMARY:Planning\r\nDTSTART;TZID=America/Chicago:20260310T100000\r\nDTEND;TZID=America/Chicago:20260310T110000\r\n"
            . "ATTENDEE;CN=Bob:mailto:bob@example.com\r\nSEQUENCE:1\r\n"
        );
        $r = $this->importIcs($ics);
        $this->assertSame([1, 0, 0], [$r['created'], $r['updated'], $r['skipped']]);
        $this->assertSame([], $r['errors']);
        $this->assertSame('created', $r['events'][0]['action']);
        $id = $r['events'][0]['id'];

        $r = $this->importIcs($ics);
        $this->assertSame([0, 0, 1], [$r['created'], $r['updated'], $r['skipped']]);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn());
        $this->assertSame(1, calGetEvent($id, false, $this->db)['version']);

        // changed
        $r = $this->importIcs(str_replace(['Planning', 'SEQUENCE:1'], ['Planning v2', 'SEQUENCE:2'], $ics));
        $this->assertSame([0, 1, 0], [$r['created'], $r['updated'], $r['skipped']]);
        $e = calGetEvent($id, true, $this->db);
        $this->assertSame('Planning v2', $e['title']);
        $this->assertSame(2, $e['version']);
        $this->assertSame('ics_import', $e['source_type']);
        $this->assertSame('bob@example.com', $e['attendees'][0]['email']);

        // stale (older SEQUENCE) is skipped, not applied
        $r = $this->importIcs($ics);
        $this->assertSame([0, 0, 1], [$r['created'], $r['updated'], $r['skipped']]);
        $this->assertSame('Planning v2', calGetEvent($id, false, $this->db)['title']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM events')->fetchColumn());

        $audit = calListAuditLogs(['action' => 'calendar.import_ics'], $this->db);
        $this->assertCount(4, $audit);
    }

    public function testImportWithoutUidIsStillIdempotentAndTitleDefaults(): void
    {
        $ics = $this->ev("DTSTART:20260310T100000Z\r\nDTEND:20260310T110000Z\r\n");
        $this->assertSame(1, $this->importIcs($ics)['created']);
        $this->assertSame(1, $this->importIcs($ics)['skipped']);
        $this->assertSame('(No title)', $this->db->query('SELECT title FROM events')->fetchColumn());
    }

    public function testImportRecurringWithOverrideExdateAndErrors(): void
    {
        $ics = $this->wrap(
            "BEGIN:VEVENT\r\nUID:ov\r\nRECURRENCE-ID;TZID=America/Chicago:20260316T090000\r\nSUMMARY:Moved\r\nDTSTART;TZID=America/Chicago:20260316T130000\r\nDTEND;TZID=America/Chicago:20260316T140000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:ov\r\nSUMMARY:Series\r\nDTSTART;TZID=America/Chicago:20260302T090000\r\nDTEND;TZID=America/Chicago:20260302T100000\r\nRRULE:FREQ=WEEKLY;BYDAY=MO;COUNT=4\r\nEXDATE;TZID=America/Chicago:20260309T090000\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:orphan\r\nRECURRENCE-ID:20260316T150000Z\r\nDTSTART:20260316T150000Z\r\nDTEND:20260316T160000Z\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nUID:badrule\r\nDTSTART:20260316T150000Z\r\nDTEND:20260316T160000Z\r\nRRULE:FREQ=SECONDLY\r\nEND:VEVENT\r\n"
            . "BEGIN:VEVENT\r\nDTSTART:garbage\r\nEND:VEVENT\r\n"
        );
        $r = $this->importIcs($ics);
        $this->assertSame([2, 0, 0], [$r['created'], $r['updated'], $r['skipped']]);
        $this->assertCount(3, $r['errors']);
        $master = $this->db->query("SELECT * FROM events WHERE uid = 'ov'")->fetch();
        $child = $this->db->query("SELECT * FROM events WHERE recurrence_parent_id IS NOT NULL")->fetch();
        $this->assertSame((int)$master['id'], (int)$child['recurrence_parent_id']);
        $this->assertSame('2026-03-16T14:00:00Z', $child['recurrence_original_start_utc']);
        $this->assertSame('["2026-03-09T14:00:00Z"]', $master['exdates_json']);
        $this->assertSame(2, $this->importIcs($ics)['skipped']);

        // exporting yields the override with RECURRENCE-ID and the master's UID
        $out = calIcsExportCalendar($this->db, $this->cal);
        $this->assertStringContainsString("RECURRENCE-ID;TZID=America/Chicago:20260316T090000\r\n", $out);
        $this->assertSame(2, substr_count($out, 'UID:ov'));
        $this->assertSame(1, substr_count($out, 'RRULE:FREQ=WEEKLY'));
        $again = calParseIcsFull($out);
        $this->assertSame([], $again['errors']);
        $this->assertCount(2, $again['events']);
        // single event export includes its overrides; override-only export carries parent uid
        $single = calIcsExportCalendar($this->db, $this->cal, ['event_id' => (int)$master['id']]);
        $this->assertSame(2, substr_count($single, 'BEGIN:VEVENT'));
        $this->assertSame(1, substr_count(calIcsExportCalendar($this->db, $this->cal, ['event_id' => (int)$child['id']]), 'BEGIN:VEVENT'));
    }

    public function testImportErrorsAndGuards(): void
    {
        $ics = $this->ev("UID:dup\r\nSUMMARY:X\r\nDTSTART:20260310T100000Z\r\nDTEND:20260310T110000Z\r\n");
        $other = calCreateCalendar($this->alice['id'], ['name' => 'Other'], $this->db);
        $this->assertSame(1, calImportIcsIntoCalendar($other['id'], $ics, $this->alice, $this->db)['created']);
        $r = $this->importIcs($ics); // uid is globally unique -> conflict, reported not thrown
        $this->assertSame(0, $r['created']);
        $this->assertStringContainsString('another calendar', $r['errors'][0]['message']);

        $long = $this->ev("UID:long\r\nSUMMARY:" . str_repeat('t', 400) . "\r\nLOCATION:" . str_repeat('l', 600) . "\r\nDTSTART:20260310T100000Z\r\nDTEND:20260310T110000Z\r\n");
        $this->assertSame(1, $this->importIcs($long)['created']);
        $this->assertSame(300, mb_strlen((string)$this->db->query("SELECT title FROM events WHERE uid='long'")->fetchColumn()));

        try {
            calImportIcsIntoCalendar(9999, $ics, $this->alice, $this->db);
            $this->fail('expected not found');
        } catch (CalDomainException $e) {
            $this->assertSame(404, $e->status);
        }
        calDeleteCalendar($other['id'], $this->db);
        $this->expectException(CalDomainException::class);
        calImportIcsIntoCalendar($other['id'], $ics, $this->alice, $this->db);
    }

    public function testImportSizeLimits(): void
    {
        try {
            $this->importIcs(str_repeat('x', CAL_ICS_MAX_BYTES + 1));
            $this->fail('expected size error');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('too large', $e->getMessage());
        }
        $one = "BEGIN:VEVENT\r\nDTSTART:20260310T100000Z\r\nEND:VEVENT\r\n";
        $this->expectException(InvalidArgumentException::class);
        $this->importIcs($this->wrap(str_repeat($one, CAL_ICS_MAX_EVENTS + 1)));
    }

    public function testRoundTripThroughDatabase(): void
    {
        $e = calCreateEvent([
            'calendar_id' => $this->cal['id'], 'title' => 'Lunch, "fancy"; ok', 'description' => "line1\nline2", 'location' => 'Café ☕',
            'start_utc' => '2026-03-10T17:00:00Z', 'end_utc' => '2026-03-10T18:00:00Z',
            'attendees' => [['email' => 'bob@example.com', 'name' => 'Bob', 'role' => 'optional']],
        ], $this->alice, $this->db);
        $ics = calIcsExportCalendar($this->db, $this->cal);
        $db2 = $this->memDb();
        $GLOBALS['__cal_db'] = $db2;
        $u = calCreateUser(['username' => 'zed', 'email' => 'zed@example.com', 'password' => 'correct-horse'], $db2);
        $c = calGetDefaultCalendarForTest($db2, $u['id']);
        $r = calImportIcsIntoCalendar($c, $ics, $u, $db2);
        $this->assertSame(1, $r['created']);
        $copy = calGetEvent($r['events'][0]['id'], true, $db2);
        $this->assertSame($e['uid'], $copy['uid']);
        foreach (['title', 'description', 'location', 'start_utc', 'end_utc'] as $k) {
            $this->assertSame($e[$k], $copy[$k], $k);
        }
        $this->assertSame('bob@example.com', $copy['attendees'][0]['email']);
        $this->assertSame('optional', $copy['attendees'][0]['role']);
    }

    private function seedFeedCalendar(string $mode = 'full'): array
    {
        $cal = calUpdateCalendar($this->cal['id'], ['export_mode' => $mode], $this->db);
        $mk = fn(string $title, array $x = []) => calCreateEvent([
            'calendar_id' => $cal['id'], 'title' => $title, 'start_utc' => '2026-03-10T17:00:00Z', 'end_utc' => '2026-03-10T18:00:00Z',
            'description' => 'secret', 'location' => 'Vault', 'attendees' => [['email' => 'bob@example.com']],
        ] + $x, $this->alice, $this->db);
        $mk('Confirmed');
        $mk('Hold', ['status' => 'tentative']);
        $mk('Gone', ['status' => 'cancelled']);
        $series = $mk('Series', ['rrule' => 'FREQ=DAILY;COUNT=3']);
        $mk('Gone2', ['status' => 'cancelled']);
        return [$cal, $series];
    }

    public function testFeedFiltersTokensEtagsAndRotation(): void
    {
        [$cal] = $this->seedFeedCalendar();
        $token = $cal['feed_token'];
        $r = calIcsFeedResponse('GET', ['token' => $token], null, $this->db);
        $this->assertSame(200, $r['status']);
        $this->assertSame('text/calendar; charset=utf-8', $r['headers']['Content-Type']);
        $this->assertSame('inline; filename="work.ics"', $r['headers']['Content-Disposition']);
        $this->assertSame('private, max-age=300', $r['headers']['Cache-Control']);
        $this->assertStringContainsString('STATUS:TENTATIVE', $r['body']);
        $this->assertStringNotContainsString('SUMMARY:Gone', $r['body']);
        $this->assertStringContainsString('SUMMARY:Series', $r['body']);

        $this->assertSame(200, calIcsFeedResponse('HEAD', ['token' => $token], null, $this->db)['status']);
        $this->assertSame('', calIcsFeedResponse('HEAD', ['token' => $token], null, $this->db)['body']);
        $this->assertSame(405, calIcsFeedResponse('POST', ['token' => $token], null, $this->db)['status']);

        $this->assertStringContainsString('SUMMARY:Gone', calIcsFeedResponse('GET', ['token' => $token, 'include_cancelled' => '1'], null, $this->db)['body']);
        $co = calIcsFeedResponse('GET', ['token' => $token, 'confirmed_only' => '1'], null, $this->db)['body'];
        $this->assertStringNotContainsString('TENTATIVE', $co);
        $this->assertStringContainsString('SUMMARY:Confirmed', $co);

        $etag = $r['headers']['ETag'];
        $this->assertSame($etag, calIcsFeedResponse('GET', ['token' => $token], null, $this->db)['headers']['ETag']);
        foreach ([$etag, "W/$etag", "\"nope\", $etag", '*'] as $inm) {
            $nm = calIcsFeedResponse('GET', ['token' => $token], $inm, $this->db);
            $this->assertSame(304, $nm['status']);
            $this->assertSame('', $nm['body']);
            $this->assertSame($etag, $nm['headers']['ETag']);
        }
        $this->assertSame(200, calIcsFeedResponse('GET', ['token' => $token], '"other"', $this->db)['status']);
        $this->assertSame(200, calIcsFeedResponse('GET', ['token' => $token], '  ', $this->db)['status']);

        foreach ([[], ['token' => ''], ['token' => 'zz'], ['token' => ['a']], ['token' => str_repeat('a', 48)]] as $q) {
            $this->assertSame(404, calIcsFeedResponse('GET', $q, null, $this->db)['status']);
        }

        calUpdateCalendar($cal['id'], ['rotate_feed_token' => true], $this->db);
        $this->assertSame(404, calIcsFeedResponse('GET', ['token' => $token], null, $this->db)['status']);
        $new = calGetCalendar($cal['id'], $this->db)['feed_token'];
        $this->assertSame(200, calIcsFeedResponse('GET', ['token' => $new], null, $this->db)['status']);
    }

    public function testFeedArchivedCalendarIs404AndBusyOnlyMasks(): void
    {
        [$cal] = $this->seedFeedCalendar('busy_only');
        $body = calIcsFeedResponse('GET', ['token' => $cal['feed_token']], null, $this->db)['body'];
        $this->assertStringContainsString('SUMMARY:Busy', $body);
        foreach (['secret', 'Vault', 'bob@example.com', 'SUMMARY:Confirmed'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
        $spare = calCreateCalendar($this->alice['id'], ['name' => 'Spare'], $this->db);
        $this->assertNotNull($spare);
        calUpdateCalendar($spare['id'], ['is_default' => true], $this->db);
        calDeleteCalendar($cal['id'], $this->db);
        $this->assertSame(404, calIcsFeedResponse('GET', ['token' => $cal['feed_token']], null, $this->db)['status']);
    }

    public function testExportRangeFilter(): void
    {
        [$cal, $series] = $this->seedFeedCalendar();
        $mk = fn(string $t, string $s, string $e) => calCreateEvent(['calendar_id' => $cal['id'], 'title' => $t, 'start_utc' => $s, 'end_utc' => $e], $this->alice, $this->db);
        $mk('Early', '2026-01-01T10:00:00Z', '2026-01-01T11:00:00Z');
        $mk('Late', '2026-09-01T10:00:00Z', '2026-09-01T11:00:00Z');
        $out = calIcsExportCalendar($this->db, $cal, ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-04-01T00:00:00Z']);
        $this->assertStringContainsString('SUMMARY:Confirmed', $out);
        $this->assertStringContainsString('SUMMARY:Series', $out);
        $this->assertStringNotContainsString('SUMMARY:Early', $out);
        $this->assertStringNotContainsString('SUMMARY:Late', $out);
        $this->assertSame(1, substr_count($out, 'SUMMARY:Series'));
    }

    public function testEtagMatcherHelper(): void
    {
        $this->assertFalse(calIcsEtagMatches(null, '"a"'));
        $this->assertTrue(calIcsEtagMatches('W/"a"', '"a"'));
    }
}

function calGetDefaultCalendarForTest(PDO $db, int $userId): int
{
    return calListCalendars($userId, false, $db)[0]['id'];
}
