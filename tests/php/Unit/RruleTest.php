<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RruleTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../public/includes/rrule.php';
    }

    private const CHI = 'America/Chicago';

    /** @return list<string> start instants */
    private function starts(string $rule, string $start, string $end, string $tz, string $rs, string $re, array $ex = [], bool $allDay = false, int $limit = 5000): array
    {
        return array_column(calRruleExpand($rule, $start, $end, $tz, $rs, $re, $ex, $allDay, $limit), 'start_utc');
    }

    public function testDailyAcrossSpringForwardKeepsNineAm(): void
    {
        // 2026-03-06 09:00 CST = 15:00Z ; DST starts 2026-03-08 -> 09:00 CDT = 14:00Z
        $occ = calRruleExpand('FREQ=DAILY;COUNT=5', '2026-03-06T15:00:00Z', '2026-03-06T16:00:00Z', self::CHI, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z');
        $this->assertSame([
            '2026-03-06T15:00:00Z', '2026-03-07T15:00:00Z', '2026-03-08T14:00:00Z', '2026-03-09T14:00:00Z', '2026-03-10T14:00:00Z',
        ], array_column($occ, 'start_utc'));
        $this->assertSame('2026-03-08T15:00:00Z', $occ[2]['end_utc']); // 1h duration preserved
    }

    public function testDailyAcrossFallBackKeepsNineAm(): void
    {
        // DST ends 2026-11-01: 09:00 CDT = 14:00Z before, 09:00 CST = 15:00Z after
        $s = $this->starts('FREQ=DAILY;COUNT=4', '2026-10-30T14:00:00Z', '2026-10-30T15:00:00Z', self::CHI, '2026-10-01T00:00:00Z', '2026-12-01T00:00:00Z');
        $this->assertSame(['2026-10-30T14:00:00Z', '2026-10-31T14:00:00Z', '2026-11-01T15:00:00Z', '2026-11-02T15:00:00Z'], $s);
    }

    public function testNonexistentSpringForwardTimeResolvesWithOffsetBeforeGap(): void
    {
        // 02:30 CST on 03-07 = 08:30Z; on 03-08 02:30 doesn't exist -> 02:30 CST (offset before gap) = 08:30Z
        $s = $this->starts('FREQ=DAILY;COUNT=3', '2026-03-07T08:30:00Z', '2026-03-07T09:00:00Z', self::CHI, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z');
        $this->assertSame(['2026-03-07T08:30:00Z', '2026-03-08T08:30:00Z', '2026-03-09T07:30:00Z'], $s);
    }

    public function testWeeklyDefaultsToStartWeekdayAndAcrossDst(): void
    {
        // Sunday 2026-03-01 09:00 CST weekly; 03-08 is the spring-forward Sunday
        $s = $this->starts('FREQ=WEEKLY;COUNT=3', '2026-03-01T15:00:00Z', '2026-03-01T16:00:00Z', self::CHI, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z');
        $this->assertSame(['2026-03-01T15:00:00Z', '2026-03-08T14:00:00Z', '2026-03-15T14:00:00Z'], $s);
    }

    public function testWeeklyByDayIntervalAndWkst(): void
    {
        // Mon 2026-01-05 10:00Z, every 2 weeks on MO,WE,FR
        $s = $this->starts('FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE,FR;COUNT=6', '2026-01-05T10:00:00Z', '2026-01-05T11:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z');
        $this->assertSame([
            '2026-01-05T10:00:00Z', '2026-01-07T10:00:00Z', '2026-01-09T10:00:00Z',
            '2026-01-19T10:00:00Z', '2026-01-21T10:00:00Z', '2026-01-23T10:00:00Z',
        ], $s);
        // WKST=SU puts Sunday at the start of the week: Sun 2026-01-04 + Sat 2026-01-10 in the same week
        $s = $this->starts('FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,SA;WKST=SU;COUNT=4', '2026-01-04T10:00:00Z', '2026-01-04T11:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z');
        $this->assertSame(['2026-01-04T10:00:00Z', '2026-01-10T10:00:00Z', '2026-01-18T10:00:00Z', '2026-01-24T10:00:00Z'], $s);
        // WKST=MO: Sunday belongs to the *end* of the week
        $s = $this->starts('FREQ=WEEKLY;INTERVAL=2;BYDAY=SU,SA;WKST=MO;COUNT=4', '2026-01-04T10:00:00Z', '2026-01-04T11:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z');
        $this->assertSame(['2026-01-04T10:00:00Z', '2026-01-17T10:00:00Z', '2026-01-18T10:00:00Z', '2026-01-31T10:00:00Z'], $s);
    }

    public function testWeeklyByMonthFilter(): void
    {
        $s = $this->starts('FREQ=WEEKLY;BYMONTH=2;BYDAY=MO', '2026-01-26T10:00:00Z', '2026-01-26T11:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-03-10T00:00:00Z');
        $this->assertSame(['2026-02-02T10:00:00Z', '2026-02-09T10:00:00Z', '2026-02-16T10:00:00Z', '2026-02-23T10:00:00Z'], $s);
    }

    public function testDailyFilters(): void
    {
        $s = $this->starts('FREQ=DAILY;BYDAY=MO,TU;BYMONTHDAY=1,-1;BYMONTH=3,6', '2026-03-01T10:00:00Z', '2026-03-01T11:00:00Z', 'UTC', '2026-03-01T00:00:00Z', '2026-07-01T00:00:00Z');
        // Mondays/Tuesdays that are the 1st or last day, in Mar/Jun: 03-31 (Tue), 06-01 (Mon), 06-30 (Tue)
        $this->assertSame(['2026-03-31T10:00:00Z', '2026-06-01T10:00:00Z', '2026-06-30T10:00:00Z'], $s);
    }

    public function testMonthlyFirstMondayAndLastFriday(): void
    {
        $s = $this->starts('FREQ=MONTHLY;BYDAY=1MO,-1FR', '2026-01-02T15:00:00Z', '2026-01-02T16:00:00Z', self::CHI, '2026-01-01T00:00:00Z', '2026-04-01T00:00:00Z');
        $this->assertSame([
            '2026-01-05T15:00:00Z', '2026-01-30T15:00:00Z', '2026-02-02T15:00:00Z', '2026-02-27T15:00:00Z',
            '2026-03-02T15:00:00Z', '2026-03-27T14:00:00Z', // CDT after 03-08
        ], $s);
    }

    public function testMonthlyByMonthDay31SkipsShortMonths(): void
    {
        $s = $this->starts('FREQ=MONTHLY;BYMONTHDAY=31', '2026-01-31T12:00:00Z', '2026-01-31T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-07-01T00:00:00Z');
        $this->assertSame(['2026-01-31T12:00:00Z', '2026-03-31T12:00:00Z', '2026-05-31T12:00:00Z'], $s); // Feb, Apr, Jun skipped
    }

    public function testMonthlyDefaultsToStartDayAndSkipsMissing(): void
    {
        $s = $this->starts('FREQ=MONTHLY', '2026-01-30T12:00:00Z', '2026-01-30T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-05-01T00:00:00Z');
        $this->assertSame(['2026-01-30T12:00:00Z', '2026-03-30T12:00:00Z', '2026-04-30T12:00:00Z'], $s);
    }

    public function testMonthlyNegativeMonthDayLastDay(): void
    {
        $s = $this->starts('FREQ=MONTHLY;BYMONTHDAY=-1;COUNT=3', '2026-01-31T12:00:00Z', '2026-01-31T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-01T00:00:00Z');
        $this->assertSame(['2026-01-31T12:00:00Z', '2026-02-28T12:00:00Z', '2026-03-31T12:00:00Z'], $s);
    }

    public function testMonthlyByDayWithoutOrdinalAndWithMonthDayIntersection(): void
    {
        $s = $this->starts('FREQ=MONTHLY;BYDAY=FR;COUNT=5', '2026-01-02T12:00:00Z', '2026-01-02T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-01T00:00:00Z');
        $this->assertSame(['2026-01-02T12:00:00Z', '2026-01-09T12:00:00Z', '2026-01-16T12:00:00Z', '2026-01-23T12:00:00Z', '2026-01-30T12:00:00Z'], $s);
        // Friday the 13th
        $s = $this->starts('FREQ=MONTHLY;BYDAY=FR;BYMONTHDAY=13', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertSame(['2026-02-13T12:00:00Z', '2026-03-13T12:00:00Z', '2026-11-13T12:00:00Z'], $s);
    }

    public function testMonthlyIntervalAndOutOfRangeOrdinalYieldsNothing(): void
    {
        $s = $this->starts('FREQ=MONTHLY;INTERVAL=3;COUNT=3', '2026-01-15T12:00:00Z', '2026-01-15T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2027-12-31T00:00:00Z');
        $this->assertSame(['2026-01-15T12:00:00Z', '2026-04-15T12:00:00Z', '2026-07-15T12:00:00Z'], $s);
        // a 5th Monday exists only in some months
        $s = $this->starts('FREQ=MONTHLY;BYDAY=5MO', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-07-01T00:00:00Z');
        $this->assertSame(['2026-03-30T12:00:00Z', '2026-06-29T12:00:00Z'], $s);
    }

    public function testYearlyDefaultAndByMonth(): void
    {
        $s = $this->starts('FREQ=YEARLY;COUNT=3', '2026-03-08T15:00:00Z', '2026-03-08T16:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2035-01-01T00:00:00Z');
        $this->assertSame(['2026-03-08T15:00:00Z', '2027-03-08T15:00:00Z', '2028-03-08T15:00:00Z'], $s);
        // Leap day only on leap years
        $s = $this->starts('FREQ=YEARLY', '2024-02-29T12:00:00Z', '2024-02-29T13:00:00Z', 'UTC', '2024-01-01T00:00:00Z', '2033-01-01T00:00:00Z');
        $this->assertSame(['2024-02-29T12:00:00Z', '2028-02-29T12:00:00Z', '2032-02-29T12:00:00Z'], $s);
        // Thanksgiving: 4th Thursday of November, in Chicago (CST = +6)
        $s = $this->starts('FREQ=YEARLY;BYMONTH=11;BYDAY=4TH;COUNT=2', '2026-11-26T15:00:00Z', '2026-11-26T16:00:00Z', self::CHI, '2026-01-01T00:00:00Z', '2030-01-01T00:00:00Z');
        $this->assertSame(['2026-11-26T15:00:00Z', '2027-11-25T15:00:00Z'], $s);
        // multiple months, interval 2
        $s = $this->starts('FREQ=YEARLY;INTERVAL=2;BYMONTH=6,1;BYMONTHDAY=1;COUNT=4', '2026-01-01T09:00:00Z', '2026-01-01T10:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2035-01-01T00:00:00Z');
        $this->assertSame(['2026-01-01T09:00:00Z', '2026-06-01T09:00:00Z', '2028-01-01T09:00:00Z', '2028-06-01T09:00:00Z'], $s);
    }

    public function testYearlyByDayWithoutMonthUsesYearOrdinals(): void
    {
        $s = $this->starts('FREQ=YEARLY;BYDAY=20MO', '2026-01-01T09:00:00Z', '2026-01-01T10:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2028-12-31T00:00:00Z');
        $this->assertSame(['2026-05-18T09:00:00Z', '2027-05-17T09:00:00Z', '2028-05-15T09:00:00Z'], $s);
        $s = $this->starts('FREQ=YEARLY;BYDAY=-1SU,1MO', '2026-01-01T09:00:00Z', '2026-01-01T10:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertSame(['2026-01-05T09:00:00Z', '2026-12-27T09:00:00Z'], $s);
    }

    public function testCountAndUntil(): void
    {
        $s = $this->starts('FREQ=DAILY;COUNT=3', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertCount(3, $s);
        // COUNT is consumed even by occurrences before the query window
        $s = $this->starts('FREQ=DAILY;COUNT=3', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-03T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertSame(['2026-01-03T12:00:00Z'], $s);
        // UNTIL as UTC instant is inclusive
        $s = $this->starts('FREQ=DAILY;UNTIL=20260103T120000Z', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertSame(['2026-01-01T12:00:00Z', '2026-01-02T12:00:00Z', '2026-01-03T12:00:00Z'], $s);
        // UNTIL date-only is inclusive of that local day
        $s = $this->starts('FREQ=DAILY;UNTIL=2026-01-02', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertCount(2, $s);
        // floating UNTIL is read in the event timezone
        $s = $this->starts('FREQ=DAILY;UNTIL=20260102T090000', '2026-01-01T15:00:00Z', '2026-01-01T16:00:00Z', self::CHI, '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertSame(['2026-01-01T15:00:00Z', '2026-01-02T15:00:00Z'], $s);
        // ISO-8601 extended UNTIL
        $s = $this->starts('FREQ=DAILY;UNTIL=2026-01-02T12:00:00Z', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z');
        $this->assertCount(2, $s);
    }

    public function testRangeIncludesOverlappingInstancesAndLimit(): void
    {
        // instance starting before the window but still running into it
        $s = $this->starts('FREQ=DAILY', '2026-01-01T22:00:00Z', '2026-01-02T02:00:00Z', 'UTC', '2026-01-02T01:00:00Z', '2026-01-03T00:00:00Z');
        $this->assertSame(['2026-01-01T22:00:00Z', '2026-01-02T22:00:00Z'], $s);
        $this->assertCount(2, $this->starts('FREQ=DAILY', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2026-12-31T00:00:00Z', [], false, 2));
        // sparse rule that never matches terminates
        $this->assertSame([], $this->starts('FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=30', '2026-01-01T12:00:00Z', '2026-01-01T13:00:00Z', 'UTC', '2026-01-01T00:00:00Z', '2030-01-01T00:00:00Z'));
    }

    public function testExdatesUtcAndLocalAreSkippedButStillCountTowardsCount(): void
    {
        $s = $this->starts(
            'FREQ=DAILY;COUNT=4',
            '2026-03-06T15:00:00Z',
            '2026-03-06T16:00:00Z',
            self::CHI,
            '2026-03-01T00:00:00Z',
            '2026-04-01T00:00:00Z',
            ['2026-03-07T15:00:00Z', '2026-03-09T09:00:00'] // second is local wall-clock (CDT) = 14:00Z
        );
        $this->assertSame(['2026-03-06T15:00:00Z', '2026-03-08T14:00:00Z'], $s);
    }

    public function testExpandEventHonoursExdatesJsonAndOverrides(): void
    {
        $event = [
            'starts_at' => '2026-03-06T15:00:00Z', 'ends_at' => '2026-03-06T16:00:00Z', 'timezone' => self::CHI,
            'rrule' => 'RRULE:FREQ=DAILY;COUNT=5', 'exdates_json' => '["2026-03-07T15:00:00Z"]', 'all_day' => 0,
        ];
        $overrides = [['recurrence_original_start_utc' => '2026-03-09T14:00:00Z'], ['recurrence_original_start_utc' => null]];
        $occ = calRruleExpandEvent($event, $overrides, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z');
        $this->assertSame(['2026-03-06T15:00:00Z', '2026-03-08T14:00:00Z', '2026-03-10T14:00:00Z'], array_column($occ, 'start_utc'));
        $this->assertSame(array_column($occ, 'start_utc'), array_column($occ, 'occurrence_start_utc'));

        // alternate key names + bad exdates_json falls back to none
        $occ = calRruleExpandEvent(['start_utc' => '2026-01-01T00:00:00Z', 'end_utc' => '2026-01-01T01:00:00Z', 'rrule' => 'FREQ=DAILY;COUNT=2', 'exdates_json' => 'nope'], [], '2026-01-01T00:00:00Z', '2026-02-01T00:00:00Z');
        $this->assertCount(2, $occ);
    }

    public function testAllDayKeepsCalendarDayDurationAcrossDst(): void
    {
        // all-day 2026-03-07 00:00 CST (06:00Z) .. 2026-03-08 00:00 CST (06:00Z): next day is 23h long in absolute terms
        $occ = calRruleExpand('FREQ=DAILY;COUNT=3', '2026-03-07T06:00:00Z', '2026-03-08T06:00:00Z', self::CHI, '2026-03-01T00:00:00Z', '2026-04-01T00:00:00Z', [], true);
        $this->assertSame('2026-03-08T06:00:00Z', $occ[0]['end_utc']);
        $this->assertSame('2026-03-08T06:00:00Z', $occ[1]['start_utc']);
        $this->assertSame('2026-03-09T05:00:00Z', $occ[1]['end_utc']); // midnight CDT
    }

    public function testParseReturnsStructure(): void
    {
        $p = calRruleParse('rrule:freq=monthly;interval=2;byday=1mo,-1fr;wkst=su;until=20261231T000000Z');
        $this->assertSame('MONTHLY', $p['freq']);
        $this->assertSame(2, $p['interval']);
        $this->assertSame([[1, 1], [-1, 5]], $p['byday']);
        $this->assertSame(0, $p['wkst']);
        $this->assertSame('instant', $p['until']['type']);
        $this->assertSame('FREQ=MONTHLY;INTERVAL=2;BYDAY=1MO,-1FR;WKST=SU;UNTIL=20261231T000000Z', calRruleValidate('RRULE:freq=monthly;interval=2;byday=1mo,-1fr;wkst=su;until=20261231T000000Z;'));
        $this->assertSame('floating', calRruleParse('FREQ=DAILY;UNTIL=20260101T010101')['until']['type']);
    }

    /** @return array<string,array{0:string}> */
    public static function malformed(): array
    {
        return [
            'empty' => [''],
            'prefix only' => ['RRULE:'],
            'no freq' => ['INTERVAL=2'],
            'bad freq' => ['FREQ=HOURLY'],
            'missing value' => ['FREQ=DAILY;COUNT='],
            'no equals' => ['FREQ=DAILY;COUNT'],
            'unknown part' => ['FREQ=DAILY;BYSETPOS=1'],
            'duplicate' => ['FREQ=DAILY;FREQ=DAILY'],
            'count and until' => ['FREQ=DAILY;COUNT=2;UNTIL=20260101'],
            'zero interval' => ['FREQ=DAILY;INTERVAL=0'],
            'non-numeric interval' => ['FREQ=DAILY;INTERVAL=x'],
            'zero count' => ['FREQ=DAILY;COUNT=0'],
            'bad wkst' => ['FREQ=WEEKLY;WKST=XX'],
            'bad byday' => ['FREQ=WEEKLY;BYDAY=XX'],
            'ordinal on weekly' => ['FREQ=WEEKLY;BYDAY=1MO'],
            'zero ordinal' => ['FREQ=MONTHLY;BYDAY=0MO'],
            'monthly ordinal too big' => ['FREQ=MONTHLY;BYDAY=6MO'],
            'yearly ordinal too big' => ['FREQ=YEARLY;BYDAY=54MO'],
            'bymonthday on weekly' => ['FREQ=WEEKLY;BYMONTHDAY=1'],
            'bymonthday zero' => ['FREQ=MONTHLY;BYMONTHDAY=0'],
            'bymonthday 32' => ['FREQ=MONTHLY;BYMONTHDAY=32'],
            'bymonth 13' => ['FREQ=YEARLY;BYMONTH=13'],
            'bad until' => ['FREQ=DAILY;UNTIL=tomorrow'],
            'bad until date' => ['FREQ=DAILY;UNTIL=20261301'],
            'bad until datetime' => ['FREQ=DAILY;UNTIL=20260101T250000Z'],
        ];
    }

    #[DataProvider('malformed')]
    public function testMalformedRulesAreRejected(string $rule): void
    {
        $this->expectException(InvalidArgumentException::class);
        calRruleParse($rule);
    }

    public function testExpandRejectsBadInputs(): void
    {
        $call = static fn(string $tz = 'UTC', string $start = '2026-01-01T00:00:00Z', array $ex = []) => calRruleExpand('FREQ=DAILY', $start, '2026-01-01T01:00:00Z', $tz, '2026-01-01T00:00:00Z', '2026-01-05T00:00:00Z', $ex);
        foreach ([
            fn() => $call('Mars/Olympus'),
            fn() => $call('UTC', 'garbage'),
            fn() => $call('UTC', '2026-01-01T00:00:00Z', ['not a date']),
            fn() => calRruleExpand('FREQ=NOPE', '2026-01-01T00:00:00Z', '2026-01-01T01:00:00Z', 'UTC', 'a', 'b'),
        ] as $fn) {
            try {
                $fn();
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testYearBeyondNineThousandStopsExpansion(): void
    {
        $s = $this->starts('FREQ=YEARLY', '9998-06-01T00:00:00Z', '9998-06-01T01:00:00Z', 'UTC', '9998-01-01T00:00:00Z', '9999-12-31T00:00:00Z');
        $this->assertSame(['9998-06-01T00:00:00Z', '9999-06-01T00:00:00Z'], $s);
        $s = $this->starts('FREQ=MONTHLY', '9999-11-01T00:00:00Z', '9999-11-01T01:00:00Z', 'UTC', '9999-01-01T00:00:00Z', '9999-12-31T23:00:00Z');
        $this->assertCount(2, $s);
    }
}
