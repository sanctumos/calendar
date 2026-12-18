<?php
// Sanctum Calendar - zero-dependency, DST-safe RFC 5545 RRULE parser + expander.
//
// Expansion happens on the *wall clock* of the event's IANA timezone: a 09:00
// America/Chicago series stays at 09:00 local across DST transitions and each
// occurrence is converted to an exact UTC instant (ISO-8601 `Z`).
// A wall-clock time that does not exist (spring-forward gap) resolves using the
// offset in effect before the gap (RFC 5545 §3.3.5); an ambiguous one (fall-back
// overlap) resolves to its first occurrence.
//
// Supported: FREQ (DAILY|WEEKLY|MONTHLY|YEARLY), INTERVAL, BYDAY (with MONTHLY/YEARLY
// ordinals such as 1MO / -1FR), BYMONTHDAY (negative allowed), BYMONTH, COUNT, UNTIL, WKST.
// The DTSTART instant is only an occurrence when it matches the rule (dateutil semantics).

const CAL_RRULE_DAYS = ['SU' => 0, 'MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6];
const CAL_RRULE_MAX_PERIODS = 200000;

/**
 * Parse and validate an RRULE (with or without the "RRULE:" prefix).
 *
 * @return array{freq:string,interval:int,count:?int,until:?array,byday:list<array{0:?int,1:int}>,bymonthday:list<int>,bymonth:list<int>,wkst:int,normalized:string}
 * @throws InvalidArgumentException on anything malformed or unsupported
 */
function calRruleParse(string $rrule): array
{
    $s = trim($rrule);
    if (stripos($s, 'RRULE:') === 0) {
        $s = trim(substr($s, 6));
    }
    if ($s === '') {
        throw new InvalidArgumentException('RRULE is empty.');
    }
    $parts = [];
    foreach (explode(';', $s) as $seg) {
        if (trim($seg) === '') {
            continue;
        }
        $kv = explode('=', $seg, 2);
        if (count($kv) !== 2 || trim($kv[1]) === '') {
            throw new InvalidArgumentException("Malformed RRULE part '$seg'.");
        }
        $key = strtoupper(trim($kv[0]));
        if (!in_array($key, ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'BYMONTHDAY', 'BYMONTH', 'WKST'], true)) {
            throw new InvalidArgumentException("Unsupported RRULE part '$key'.");
        }
        if (isset($parts[$key])) {
            throw new InvalidArgumentException("Duplicate RRULE part '$key'.");
        }
        $parts[$key] = strtoupper(trim($kv[1]));
    }
    if (!isset($parts['FREQ'])) {
        throw new InvalidArgumentException('RRULE requires FREQ.');
    }
    $freq = $parts['FREQ'];
    if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)) {
        throw new InvalidArgumentException("Unsupported FREQ '$freq'.");
    }
    if (isset($parts['COUNT'], $parts['UNTIL'])) {
        throw new InvalidArgumentException('COUNT and UNTIL must not both be present.');
    }

    $interval = isset($parts['INTERVAL']) ? calRruleInt($parts['INTERVAL'], 1, 1000, 'INTERVAL') : 1;
    $count = isset($parts['COUNT']) ? calRruleInt($parts['COUNT'], 1, 100000, 'COUNT') : null;
    $until = isset($parts['UNTIL']) ? calRruleParseUntil($parts['UNTIL']) : null;

    $wkst = 1;
    if (isset($parts['WKST'])) {
        if (!isset(CAL_RRULE_DAYS[$parts['WKST']])) {
            throw new InvalidArgumentException("Invalid WKST '{$parts['WKST']}'.");
        }
        $wkst = CAL_RRULE_DAYS[$parts['WKST']];
    }

    $byday = [];
    if (isset($parts['BYDAY'])) {
        foreach (explode(',', $parts['BYDAY']) as $tok) {
            if (!preg_match('/^([+-]?\d{1,2})?(SU|MO|TU|WE|TH|FR|SA)$/', $tok, $m)) {
                throw new InvalidArgumentException("Invalid BYDAY value '$tok'.");
            }
            $ord = ($m[1] ?? '') === '' ? null : (int)$m[1];
            if ($ord !== null) {
                $max = $freq === 'MONTHLY' ? 5 : 53;
                if (!in_array($freq, ['MONTHLY', 'YEARLY'], true) || $ord === 0 || abs($ord) > $max) {
                    throw new InvalidArgumentException("BYDAY ordinal '$tok' is not valid for FREQ=$freq.");
                }
            }
            $byday[] = [$ord, CAL_RRULE_DAYS[$m[2]]];
        }
    }

    $bymonthday = [];
    if (isset($parts['BYMONTHDAY'])) {
        if ($freq === 'WEEKLY') {
            throw new InvalidArgumentException('BYMONTHDAY is not valid with FREQ=WEEKLY.');
        }
        foreach (explode(',', $parts['BYMONTHDAY']) as $tok) {
            $v = calRruleInt($tok, -31, 31, 'BYMONTHDAY');
            if ($v === 0) {
                throw new InvalidArgumentException('BYMONTHDAY must not be 0.');
            }
            $bymonthday[] = $v;
        }
    }

    $bymonth = [];
    if (isset($parts['BYMONTH'])) {
        foreach (explode(',', $parts['BYMONTH']) as $tok) {
            $bymonth[] = calRruleInt($tok, 1, 12, 'BYMONTH');
        }
    }

    return [
        'freq' => $freq,
        'interval' => $interval,
        'count' => $count,
        'until' => $until,
        'byday' => $byday,
        'bymonthday' => $bymonthday,
        'bymonth' => $bymonth,
        'wkst' => $wkst,
        'normalized' => implode(';', array_map(static fn(string $k, string $v): string => "$k=$v", array_keys($parts), $parts)),
    ];
}

/** Validate an RRULE and return its canonical (prefix-less, upper-case) form. */
function calRruleValidate(string $rrule): string
{
    return calRruleParse($rrule)['normalized'];
}

function calRruleInt(string $v, int $min, int $max, string $what): int
{
    if (!preg_match('/^[+-]?\d{1,9}$/', trim($v))) {
        throw new InvalidArgumentException("$what must be an integer.");
    }
    $n = (int)$v;
    if ($n < $min || $n > $max) {
        throw new InvalidArgumentException("$what out of range ($min..$max).");
    }
    return $n;
}

/** @return array{type:string,value:string} type date (Y-m-d) | instant (UTC ISO) | floating (Y-m-d H:i:s) */
function calRruleParseUntil(string $v): array
{
    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})$/', $v, $m)) {
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('Invalid UNTIL date.');
        }
        return ['type' => 'date', 'value' => "$m[1]-$m[2]-$m[3]"];
    }
    if (preg_match('/^(\d{4})-?(\d{2})-?(\d{2})T(\d{2}):?(\d{2}):?(\d{2})(Z)?$/', $v, $m)) {
        if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) {
            throw new InvalidArgumentException('Invalid UNTIL date-time.');
        }
        $local = "$m[1]-$m[2]-$m[3] $m[4]:$m[5]:$m[6]";
        return isset($m[7])
            ? ['type' => 'instant', 'value' => "$m[1]-$m[2]-{$m[3]}T$m[4]:$m[5]:{$m[6]}Z"]
            : ['type' => 'floating', 'value' => $local];
    }
    throw new InvalidArgumentException("Invalid UNTIL value '$v'.");
}

/** Normalise a timestamp to UTC `Y-m-d\TH:i:s\Z`; offset-less strings are read in $zone. Null if unparseable. */
function calRruleToUtc(string $value, DateTimeZone $zone): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($value, $zone);
    } catch (Exception $e) {
        return null;
    }
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

function calRruleZone(string $tz): DateTimeZone
{
    try {
        return new DateTimeZone($tz);
    } catch (Exception $e) {
        throw new InvalidArgumentException("Invalid timezone '$tz'.");
    }
}

/**
 * Weekday dates within [$from,$to] (UTC-midnight timestamps). $ord null = all, >0 = nth, <0 = nth from end.
 *
 * @return list<int>
 */
function calRruleWeekdayInRange(int $from, int $to, int $wd, ?int $ord): array
{
    $first = $from + ((($wd - (int)gmdate('w', $from)) + 7) % 7) * 86400;
    $list = [];
    for ($t = $first; $t <= $to; $t += 7 * 86400) {
        $list[] = $t;
    }
    if ($ord === null) {
        return $list;
    }
    $idx = $ord > 0 ? $ord - 1 : count($list) + $ord;
    return isset($list[$idx]) && $idx >= 0 ? [$list[$idx]] : [];
}

/** Matching dates (UTC-midnight timestamps) in a month for MONTHLY/YEARLY rules. @return list<int> */
function calRruleMonthDates(int $y, int $m, array $p, int $startDay): array
{
    $first = gmmktime(0, 0, 0, $m, 1, $y);
    $dim = (int)gmdate('t', $first);
    $last = $first + ($dim - 1) * 86400;
    $set = null;
    if ($p['bymonthday']) {
        $set = [];
        foreach ($p['bymonthday'] as $v) {
            $d = $v > 0 ? $v : $dim + $v + 1;
            if ($d >= 1 && $d <= $dim) {
                $set[$d] = true;
            }
        }
    }
    if ($p['byday']) {
        $days = [];
        foreach ($p['byday'] as [$ord, $wd]) {
            foreach (calRruleWeekdayInRange($first, $last, $wd, $ord) as $ts) {
                $days[(int)gmdate('j', $ts)] = true;
            }
        }
        $set = $set === null ? $days : array_intersect_key($set, $days);
    }
    if ($set === null) {
        $set = $startDay <= $dim ? [$startDay => true] : [];
    }
    ksort($set);
    $out = [];
    foreach (array_keys($set) as $d) {
        $out[] = $first + ($d - 1) * 86400;
    }
    return $out;
}

/**
 * Candidate dates (UTC-midnight timestamps, ascending) for period index $k, plus the period anchor.
 *
 * @return array{0:list<int>,1:int}|null null when the period is beyond year 9999
 */
function calRrulePeriod(array $p, int $startDate, int $k): ?array
{
    $iv = $p['interval'] * $k;
    $bymonth = $p['bymonth'];
    switch ($p['freq']) {
        case 'DAILY':
            $day = $startDate + $iv * 86400;
            $ok = (!$bymonth || in_array((int)gmdate('n', $day), $bymonth, true))
                && (!$p['bymonthday'] || calRruleMatchesMonthDay($day, $p['bymonthday']))
                && (!$p['byday'] || in_array((int)gmdate('w', $day), array_column($p['byday'], 1), true));
            return [$ok ? [$day] : [], $day];

        case 'WEEKLY':
            $weekStart = $startDate - ((((int)gmdate('w', $startDate)) - $p['wkst'] + 7) % 7) * 86400 + $iv * 7 * 86400;
            $wds = $p['byday'] ? array_unique(array_column($p['byday'], 1)) : [(int)gmdate('w', $startDate)];
            $dates = [];
            foreach ($wds as $wd) {
                $dates[] = $weekStart + ((($wd - $p['wkst']) + 7) % 7) * 86400;
            }
            sort($dates);
            if ($bymonth) {
                $dates = array_values(array_filter($dates, static fn(int $d): bool => in_array((int)gmdate('n', $d), $bymonth, true)));
            }
            return [$dates, $weekStart];

        case 'MONTHLY':
            $mi = (int)gmdate('Y', $startDate) * 12 + ((int)gmdate('n', $startDate) - 1) + $iv;
            $y = intdiv($mi, 12);
            $m = $mi % 12 + 1;
            if ($y > 9999) {
                return null;
            }
            $anchor = gmmktime(0, 0, 0, $m, 1, $y);
            if ($bymonth && !in_array($m, $bymonth, true)) {
                return [[], $anchor];
            }
            return [calRruleMonthDates($y, $m, $p, (int)gmdate('j', $startDate)), $anchor];

        default: // YEARLY
            $y = (int)gmdate('Y', $startDate) + $iv;
            if ($y > 9999) {
                return null;
            }
            $anchor = gmmktime(0, 0, 0, 1, 1, $y);
            if (!$bymonth && $p['byday'] && !$p['bymonthday']) {
                $dates = [];
                $last = gmmktime(0, 0, 0, 12, 31, $y);
                foreach ($p['byday'] as [$ord, $wd]) {
                    $dates = array_merge($dates, calRruleWeekdayInRange($anchor, $last, $wd, $ord));
                }
                $dates = array_values(array_unique($dates));
                sort($dates);
                return [$dates, $anchor];
            }
            $months = $bymonth ?: [(int)gmdate('n', $startDate)];
            sort($months);
            $dates = [];
            foreach (array_unique($months) as $m) {
                $dates = array_merge($dates, calRruleMonthDates($y, $m, $p, (int)gmdate('j', $startDate)));
            }
            return [$dates, $anchor];
    }
}

/** @param list<int> $list */
function calRruleMatchesMonthDay(int $day, array $list): bool
{
    $d = (int)gmdate('j', $day);
    $dim = (int)gmdate('t', $day);
    foreach ($list as $v) {
        if (($v > 0 ? $v : $dim + $v + 1) === $d) {
            return true;
        }
    }
    return false;
}

/**
 * Expand a recurrence into concrete occurrences overlapping [$rangeStartUtc, $rangeEndUtc).
 * COUNT is applied before $exdates are removed (RFC 5545). Results are ascending.
 *
 * @param list<string> $exdates UTC ISO strings (offset-less strings are read in $tz)
 * @return list<array{start_utc:string,end_utc:string}>
 * @throws InvalidArgumentException for a malformed rule, timezone, or timestamp
 */
function calRruleExpand(
    string $rrule,
    string $startUtc,
    string $endUtc,
    string $tz,
    string $rangeStartUtc,
    string $rangeEndUtc,
    array $exdates = [],
    bool $allDay = false,
    int $limit = 5000
): array {
    $p = calRruleParse($rrule);
    $zone = calRruleZone($tz);
    $utc = new DateTimeZone('UTC');
    try {
        $start = (new DateTimeImmutable($startUtc, $utc))->setTimezone($zone);
        $end = (new DateTimeImmutable($endUtc, $utc))->setTimezone($zone);
        $rs = (new DateTimeImmutable($rangeStartUtc, $utc))->getTimestamp();
        $re = (new DateTimeImmutable($rangeEndUtc, $utc))->getTimestamp();
    } catch (Exception $e) {
        throw new InvalidArgumentException('Invalid start/end/range timestamp.');
    }
    $startTs = $start->getTimestamp();
    $seconds = $end->getTimestamp() - $startTs;
    $wallSeconds = null;
    if ($allDay) {
        $wallSeconds = gmmktime((int)$end->format('H'), (int)$end->format('i'), (int)$end->format('s'), (int)$end->format('n'), (int)$end->format('j'), (int)$end->format('Y'))
            - gmmktime((int)$start->format('H'), (int)$start->format('i'), (int)$start->format('s'), (int)$start->format('n'), (int)$start->format('j'), (int)$start->format('Y'));
    }
    $time = $start->format('H:i:s');
    $timeSecs = (int)$start->format('G') * 3600 + (int)$start->format('i') * 60 + (int)$start->format('s');
    $startDate = gmmktime(0, 0, 0, (int)$start->format('n'), (int)$start->format('j'), (int)$start->format('Y'));

    $skip = [];
    foreach ($exdates as $ex) {
        $n = calRruleToUtc((string)$ex, $zone);
        if ($n === null) {
            throw new InvalidArgumentException("Invalid EXDATE '$ex'.");
        }
        $skip[$n] = true;
    }
    $until = $p['until'];
    $untilTs = $until !== null && $until['type'] === 'instant' ? (new DateTimeImmutable($until['value']))->getTimestamp() : null;

    $out = [];
    $emitted = 0;
    for ($k = 0; $k < CAL_RRULE_MAX_PERIODS; $k++) {
        $period = calRrulePeriod($p, $startDate, $k);
        if ($period === null || $period[1] > $re + 3 * 86400) {
            break;
        }
        foreach ($period[0] as $dayTs) {
            $ymd = gmdate('Y-m-d', $dayTs);
            $local = new DateTimeImmutable("$ymd $time", $zone);
            $ts = $local->getTimestamp();
            if ($ts < $startTs) {
                continue;
            }
            if ($until !== null) {
                $past = match ($until['type']) {
                    'date' => $ymd > $until['value'],
                    'instant' => $ts > $untilTs,
                    default => "$ymd $time" > $until['value'],
                };
                if ($past) {
                    break 2;
                }
            }
            if ($p['count'] !== null && ++$emitted > $p['count']) {
                break 2;
            }
            if ($ts >= $re) {
                break 2;
            }
            // all-day: keep the wall-clock duration (a 1-day event stays 1 calendar day across DST)
            $endTs = $wallSeconds !== null
                ? (new DateTimeImmutable(gmdate('Y-m-d H:i:s', $dayTs + $timeSecs + $wallSeconds), $zone))->getTimestamp()
                : $ts + $seconds;
            $startIso = gmdate('Y-m-d\TH:i:s\Z', $ts);
            if ($endTs > $rs && !isset($skip[$startIso])) {
                $out[] = ['start_utc' => $startIso, 'end_utc' => gmdate('Y-m-d\TH:i:s\Z', $endTs)];
                if (count($out) >= $limit) {
                    break 2;
                }
            }
        }
    }
    return $out;
}

/**
 * Expand a stored recurring event row/array into instances in range, honouring `exdates_json`
 * and override children (their `recurrence_original_start_utc` suppresses the generated instance;
 * the override rows themselves are listed separately by the caller).
 *
 * @param array<string,mixed> $event keys: start_utc|starts_at, end_utc|ends_at, timezone, rrule, exdates|exdates_json, all_day
 * @param list<array<string,mixed>> $overrides rows carrying recurrence_original_start_utc
 * @return list<array{start_utc:string,end_utc:string,occurrence_start_utc:string}>
 */
function calRruleExpandEvent(array $event, array $overrides, string $rangeStartUtc, string $rangeEndUtc, int $limit = 5000): array
{
    $ex = $event['exdates'] ?? json_decode((string)($event['exdates_json'] ?? '[]'), true);
    $ex = is_array($ex) ? $ex : [];
    foreach ($overrides as $o) {
        if (!empty($o['recurrence_original_start_utc'])) {
            $ex[] = (string)$o['recurrence_original_start_utc'];
        }
    }
    $occ = calRruleExpand(
        (string)$event['rrule'],
        (string)($event['start_utc'] ?? $event['starts_at']),
        (string)($event['end_utc'] ?? $event['ends_at']),
        (string)($event['timezone'] ?? 'UTC'),
        $rangeStartUtc,
        $rangeEndUtc,
        $ex,
        !empty($event['all_day']),
        $limit
    );
    foreach ($occ as &$o) {
        $o['occurrence_start_utc'] = $o['start_utc'];
    }
    return $occ;
}
