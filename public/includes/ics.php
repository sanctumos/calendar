<?php
// Sanctum Calendar - zero-dependency RFC 5545 iCalendar parser, generator, import helper and feed builder.
//
// Conventions
//  - Event arrays use the same keys as calFormatEvent() (title, start_utc, end_utc, all_day, timezone, rrule,
//    exdates, status, transparency, attendees[], ...). The parser additionally yields `sequence`,
//    `last_modified` and `recurrence_id`; the generator additionally reads `parent_uid` for override instances.
//  - All-day events are stored as the UTC instant of local midnight in the event's timezone, end exclusive.
//  - Recurring timed events in a non-UTC zone are emitted with DTSTART;TZID + an RRULE-based VTIMEZONE so
//    subscribers keep the wall-clock time across DST. Everything else is emitted in UTC ("Z").

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/rrule.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/events.php';

const CAL_ICS_MAX_EVENTS = 5000;
const CAL_ICS_MAX_BYTES = 5242880;
const CAL_ICS_DEFAULT_DURATION = '+1 hour';

// ---------------------------------------------------------------------------------------------
// Parser
// ---------------------------------------------------------------------------------------------

/** RFC 5545 unfolding (CRLF / LF / CR + space or tab) into logical lines. @return list<string> */
function calIcsUnfold(string $raw): array
{
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $raw = preg_replace('/\n[ \t]/', '', $raw) ?? $raw;
    return array_values(array_filter(explode("\n", $raw), static fn(string $l): bool => trim($l) !== ''));
}

/** Undo TEXT escaping (\\ \, \; \n \N). */
function calIcsUnescape(string $s): string
{
    return preg_replace_callback('/\\\\(.)/s', static fn(array $m): string => ($m[1] === 'n' || $m[1] === 'N') ? "\n" : $m[1], $s) ?? $s;
}

/** Apply TEXT escaping. */
function calIcsEscape(string $s): string
{
    $s = str_replace(['\\', ';', ','], ['\\\\', '\\;', '\\,'], $s);
    return str_replace(["\r\n", "\r", "\n"], '\\n', $s);
}

/**
 * Split a content line into [NAME, params, value]; quote-aware. Null when there is no colon.
 *
 * @return array{0:string,1:array<string,string>,2:string}|null
 */
function calIcsParseLine(string $line): ?array
{
    $len = strlen($line);
    $inQuote = false;
    $parts = [];
    $cur = '';
    $colon = null;
    for ($i = 0; $i < $len; $i++) {
        $c = $line[$i];
        if ($c === '"') {
            $inQuote = !$inQuote;
            $cur .= $c;
        } elseif (!$inQuote && $c === ';') {
            $parts[] = $cur;
            $cur = '';
        } elseif (!$inQuote && $c === ':') {
            $colon = $i;
            break;
        } else {
            $cur .= $c;
        }
    }
    if ($colon === null) {
        return null;
    }
    $parts[] = $cur;
    $name = strtoupper(trim((string)array_shift($parts)));
    $params = [];
    foreach ($parts as $p) {
        $eq = strpos($p, '=');
        if ($eq === false) {
            continue;
        }
        $params[strtoupper(trim(substr($p, 0, $eq)))] = trim(substr($p, $eq + 1), " \t\"");
    }
    return [$name, $params, substr($line, $colon + 1)];
}

/** Resolve a TZID parameter (IANA, or an IANA name embedded in a path) to a valid zone name, else the fallback. */
function calIcsResolveTz(?string $tzid, string $fallback): string
{
    if ($tzid !== null && $tzid !== '') {
        if (calIsValidTimezone($tzid)) {
            return $tzid;
        }
        if (preg_match('#([A-Za-z_]+/[A-Za-z0-9_+\-]+(?:/[A-Za-z0-9_+\-]+)?)$#', $tzid, $m) && calIsValidTimezone($m[1])) {
            return $m[1];
        }
    }
    return $fallback;
}

/**
 * Parse a DATE / DATE-TIME value.
 *
 * @param array<string,string> $params
 * @return array{utc:string,all_day:bool,tz:string,utc_zone:bool}
 * @throws InvalidArgumentException
 */
function calIcsParseDateValue(string $value, array $params, string $fallbackTz): array
{
    $value = trim($value);
    $tz = calIcsResolveTz($params['TZID'] ?? null, $fallbackTz);
    if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $value, $m)) {
        $allDay = true;
        $time = [0, 0, 0];
        $utcZone = false;
    } elseif (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/i', $value, $m)) {
        $allDay = false;
        $time = [(int)$m[4], (int)$m[5], (int)$m[6]];
        $utcZone = strtoupper($m[7]) === 'Z';
        if ($time[0] > 23 || $time[1] > 59 || $time[2] > 60) {
            throw new InvalidArgumentException("Invalid time in '$value'.");
        }
        $time[2] = min($time[2], 59);
    } else {
        throw new InvalidArgumentException("Unsupported date value '$value'.");
    }
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        throw new InvalidArgumentException("Invalid date '$value'.");
    }
    $zone = new DateTimeZone($utcZone ? 'UTC' : $tz);
    $dt = (new DateTimeImmutable('now', $zone))->setDate((int)$m[1], (int)$m[2], (int)$m[3])->setTime(...$time);
    return [
        'utc' => $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        'all_day' => $allDay,
        'tz' => $utcZone ? 'UTC' : $tz,
        'utc_zone' => $utcZone,
    ];
}

/** Apply an RFC 5545 DURATION ([+-]P[nW][nD][T[nH][nM][nS]]) on the wall clock of $tz; returns UTC ISO. */
function calIcsApplyDuration(string $startUtc, string $duration, string $tz): string
{
    if (!preg_match('/^([+-]?)P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/i', trim($duration), $m) || trim($duration) === '') {
        throw new InvalidArgumentException("Invalid DURATION '$duration'.");
    }
    $sign = $m[1] === '-' ? '-' : '+';
    $days = (int)($m[2] ?? 0) * 7 + (int)($m[3] ?? 0);
    $zone = new DateTimeZone($tz);
    $dt = (new DateTimeImmutable($startUtc))->setTimezone($zone);
    $dt = $dt->modify("$sign$days days")->modify($sign . (int)($m[4] ?? 0) . ' hours')
        ->modify($sign . (int)($m[5] ?? 0) . ' minutes')->modify($sign . (int)($m[6] ?? 0) . ' seconds');
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** @return list<string> UTC ISO instants from one EXDATE / RECURRENCE-ID style value (comma separated) */
function calIcsParseDateList(string $value, array $params, string $fallbackTz): array
{
    $out = [];
    foreach (explode(',', $value) as $v) {
        if (trim($v) !== '') {
            $out[] = calIcsParseDateValue($v, $params, $fallbackTz)['utc'];
        }
    }
    return $out;
}

/** @return array{name:?string,email:string,role:string,response_status:string}|null */
function calIcsParseAttendee(string $name, array $params, string $value): ?array
{
    $email = strtolower(trim((string)preg_replace('/^mailto:/i', '', trim($value))));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    $role = match (strtoupper($params['ROLE'] ?? '')) {
        'CHAIR' => 'organizer',
        'OPT-PARTICIPANT', 'NON-PARTICIPANT' => 'optional',
        default => 'required',
    };
    if ($name === 'ORGANIZER') {
        $role = 'organizer';
    }
    $resp = match (strtoupper($params['PARTSTAT'] ?? '')) {
        'ACCEPTED' => 'accepted',
        'DECLINED' => 'declined',
        'TENTATIVE' => 'tentative',
        default => 'needs_action',
    };
    $cn = trim($params['CN'] ?? '');
    return ['name' => $cn === '' ? null : $cn, 'email' => $email, 'role' => $role, 'response_status' => $resp];
}

/**
 * Turn the collected properties of one VEVENT into a normalized event.
 *
 * @param list<array{0:string,1:array<string,string>,2:string}> $props
 * @return array<string,mixed>
 * @throws InvalidArgumentException
 */
function calIcsBuildEvent(array $props, string $fallbackTz): array
{
    $first = [];
    $multi = ['EXDATE' => [], 'ATTENDEE' => []];
    foreach ($props as [$n, $p, $v]) {
        if (isset($multi[$n]) || $n === 'ORGANIZER') {
            $multi[$n === 'ORGANIZER' ? 'ATTENDEE' : $n][] = [$n, $p, $v];
        } elseif (!isset($first[$n])) {
            $first[$n] = [$p, $v];
        }
    }
    if (!isset($first['DTSTART'])) {
        throw new InvalidArgumentException('VEVENT has no DTSTART.');
    }
    [$sp, $sv] = $first['DTSTART'];
    $start = calIcsParseDateValue($sv, $sp, $fallbackTz);
    $tz = $start['tz'];

    if (isset($first['DTEND'])) {
        $end = calIcsParseDateValue($first['DTEND'][1], $first['DTEND'][0], $tz === 'UTC' ? $fallbackTz : $tz)['utc'];
    } elseif (isset($first['DURATION'])) {
        $end = calIcsApplyDuration($start['utc'], $first['DURATION'][1], $tz);
    } elseif ($start['all_day']) {
        $end = calIcsApplyDuration($start['utc'], 'P1D', $tz);
    } else {
        $end = (new DateTimeImmutable($start['utc']))->modify(CAL_ICS_DEFAULT_DURATION)->format('Y-m-d\TH:i:s\Z');
    }
    if ($end <= $start['utc']) {
        throw new InvalidArgumentException('Event end is not after its start.');
    }

    $rrule = isset($first['RRULE']) ? trim($first['RRULE'][1]) : null;
    if ($start['utc_zone'] && $rrule === null) {
        $tz = $fallbackTz; // one-off UTC instants display in the calendar's zone
    }

    $exdates = [];
    foreach ($multi['EXDATE'] as [, $p, $v]) {
        foreach (calIcsParseDateList($v, $p, $tz) as $x) {
            $exdates[$x] = true;
        }
    }

    $attendees = [];
    foreach ($multi['ATTENDEE'] as [$n, $p, $v]) {
        $a = calIcsParseAttendee($n, $p, $v);
        if ($a !== null) {
            $attendees[$a['email']] = $a;
        }
    }

    $status = match (strtoupper(trim($first['STATUS'][1] ?? ''))) {
        'TENTATIVE' => 'tentative',
        'CANCELLED' => 'cancelled',
        default => 'confirmed',
    };
    $transp = strtoupper(trim($first['TRANSP'][1] ?? '')) === 'TRANSPARENT' ? 'transparent' : 'opaque';
    $text = static fn(string $k): ?string => isset($first[$k]) && trim($first[$k][1]) !== '' ? calIcsUnescape($first[$k][1]) : null;
    $lastMod = null;
    if (isset($first['LAST-MODIFIED'])) {
        try {
            $lastMod = calIcsParseDateValue($first['LAST-MODIFIED'][1], $first['LAST-MODIFIED'][0], 'UTC')['utc'];
        } catch (InvalidArgumentException) {
            $lastMod = null;
        }
    }
    $recId = null;
    if (isset($first['RECURRENCE-ID'])) {
        $recId = calIcsParseDateValue($first['RECURRENCE-ID'][1], $first['RECURRENCE-ID'][0], $tz)['utc'];
    }
    $url = $text('URL');

    return [
        'uid' => ($uid = trim((string)$text('UID'))) === '' ? null : $uid,
        'title' => $text('SUMMARY') ?? '',
        'description' => $text('DESCRIPTION'),
        'location' => $text('LOCATION'),
        'meeting_url' => $url !== null && preg_match('#^https?://#i', $url) ? $url : null,
        'start_utc' => $start['utc'],
        'end_utc' => $end,
        'all_day' => $start['all_day'],
        'timezone' => $tz,
        'rrule' => $rrule === '' ? null : $rrule,
        'exdates' => array_keys($exdates),
        'status' => $status,
        'transparency' => $transp,
        'attendees' => array_values($attendees),
        'sequence' => (int)trim($first['SEQUENCE'][1] ?? '0'),
        'last_modified' => $lastMod,
        'recurrence_id' => $recId,
    ];
}

/**
 * Parse an iCalendar document.
 *
 * @return array{events:list<array<string,mixed>>,errors:list<array{uid:?string,message:string}>,calendar:array{name:?string,timezone:?string}}
 * @throws InvalidArgumentException when the input is not an iCalendar document
 */
function calParseIcsFull(string $raw, string $fallbackTz = 'UTC'): array
{
    if (stripos($raw, 'BEGIN:VCALENDAR') === false) {
        throw new InvalidArgumentException('Input is not an iCalendar (VCALENDAR) document.');
    }
    $fallbackTz = calIsValidTimezone($fallbackTz) ? $fallbackTz : 'UTC';
    $stack = [];
    $props = [];
    $meta = ['name' => null, 'timezone' => null];
    $blocks = [];
    foreach (calIcsUnfold($raw) as $line) {
        $p = calIcsParseLine($line);
        if ($p === null) {
            continue;
        }
        [$name, $params, $value] = $p;
        if ($name === 'BEGIN') {
            $stack[] = strtoupper(trim($value));
            if (end($stack) === 'VEVENT') {
                $props = [];
            }
            continue;
        }
        if ($name === 'END') {
            $closed = array_pop($stack);
            if ($closed === 'VEVENT') {
                $blocks[] = $props;
                $props = [];
            }
            continue;
        }
        $top = end($stack);
        if ($top === 'VEVENT') {
            $props[] = [$name, $params, $value]; // nested VALARM etc. have a different $top and never land here
        } elseif ($top === 'VCALENDAR') {
            if ($name === 'X-WR-CALNAME') {
                $meta['name'] = calIcsUnescape($value);
            } elseif ($name === 'X-WR-TIMEZONE' && calIsValidTimezone(trim($value))) {
                $meta['timezone'] = trim($value);
            }
        }
    }
    $tzDefault = $meta['timezone'] !== null && $fallbackTz === 'UTC' ? $meta['timezone'] : $fallbackTz;
    $events = [];
    $errors = [];
    foreach ($blocks as $b) {
        try {
            $events[] = calIcsBuildEvent($b, $tzDefault);
        } catch (InvalidArgumentException $e) {
            $uid = null;
            foreach ($b as [$n, , $v]) {
                if ($n === 'UID') {
                    $uid = calIcsUnescape($v);
                    break;
                }
            }
            $errors[] = ['uid' => $uid, 'message' => $e->getMessage()];
        }
    }
    return ['events' => $events, 'errors' => $errors, 'calendar' => $meta];
}

/**
 * Parse VEVENTs from an ICS document into normalized events (malformed events are dropped; use
 * calParseIcsFull() to see why). Floating times use $fallbackTz.
 *
 * @return list<array<string,mixed>>
 */
function calParseIcs(string $raw, string $fallbackTz = 'UTC'): array
{
    return calParseIcsFull($raw, $fallbackTz)['events'];
}

// ---------------------------------------------------------------------------------------------
// Generator
// ---------------------------------------------------------------------------------------------

/** Fold a content line at 75 octets (continuations start with one space). Never splits a UTF-8 codepoint. */
function calIcsFoldLine(string $line): string
{
    if (strlen($line) <= 75) {
        return $line;
    }
    $out = [];
    $limit = 75;
    while (strlen($line) > $limit) {
        $cut = $limit;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }
        $out[] = substr($line, 0, $cut);
        $line = substr($line, $cut);
        $limit = 74;
    }
    $out[] = $line;
    return implode("\r\n ", $out);
}

function calIcsFormatUtc(string $iso): string
{
    return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
}

/** Local calendar date (Ymd) of an all-day boundary stored as UTC; tolerates UTC-midnight style values. */
function calIcsAllDayDate(string $iso, string $tz): string
{
    $utc = new DateTimeImmutable($iso);
    $local = $utc->setTimezone(new DateTimeZone($tz));
    return $local->format('His') === '000000' ? $local->format('Ymd') : $utc->setTimezone(new DateTimeZone('UTC'))->format('Ymd');
}

/** RRULE-based VTIMEZONE block for an IANA zone (rules sampled from DTSTART's year, min 2008). @return list<string> */
function calIcsVtimezone(string $tz, int $year): array
{
    $zone = new DateTimeZone($tz);
    $year = max($year, 2008);
    $trans = $zone->getTransitions(gmmktime(0, 0, 0, 1, 1, $year), gmmktime(23, 59, 59, 12, 31, $year));
    $fmtOff = static fn(int $s): string => ($s < 0 ? '-' : '+') . sprintf('%02d%02d', intdiv(abs($s), 3600), intdiv(abs($s) % 3600, 60));
    $lines = ['BEGIN:VTIMEZONE', 'TZID:' . $tz];
    if (count($trans) < 2) {
        $off = $fmtOff($trans[0]['offset']);
        array_push($lines, 'BEGIN:STANDARD', 'DTSTART:19700101T000000', "TZOFFSETFROM:$off", "TZOFFSETTO:$off", 'END:STANDARD');
    } else {
        for ($i = 1; $i < count($trans); $i++) {
            $from = $trans[$i - 1]['offset'];
            $to = $trans[$i]['offset'];
            $local = (new DateTimeImmutable('@' . ($trans[$i]['ts'] + $from)))->setTimezone(new DateTimeZone('UTC'));
            $day = (int)$local->format('j');
            $n = $day + 7 > (int)$local->format('t') ? -1 : intdiv($day - 1, 7) + 1;
            $kind = $trans[$i]['isdst'] ? 'DAYLIGHT' : 'STANDARD';
            array_push(
                $lines,
                "BEGIN:$kind",
                'DTSTART:' . $local->format('Ymd\THis'),
                "TZOFFSETFROM:" . $fmtOff($from),
                "TZOFFSETTO:" . $fmtOff($to),
                'RRULE:FREQ=YEARLY;BYMONTH=' . $local->format('n') . ';BYDAY=' . $n . strtoupper(substr($local->format('D'), 0, 2)),
                "END:$kind"
            );
        }
    }
    $lines[] = 'END:VTIMEZONE';
    return $lines;
}

/**
 * Render VEVENT lines for one event.
 *
 * @param array<string,mixed> $e
 * @param array<string,int> $vtzYears collects TZIDs that need a VTIMEZONE (tz => DTSTART year)
 * @return list<string>
 */
function calIcsEventLines(array $e, array &$vtzYears): array
{
    $tz = (string)($e['timezone'] ?? 'UTC');
    $tz = calIsValidTimezone($tz) ? $tz : 'UTC';
    $allDay = !empty($e['all_day']);
    $recurring = !empty($e['rrule']) || !empty($e['parent_uid']);
    $mode = $allDay ? 'date' : (($recurring && $tz !== 'UTC') ? 'tzid' : 'utc');
    if ($mode === 'tzid') {
        $vtzYears[$tz] = min($vtzYears[$tz] ?? PHP_INT_MAX, (int)substr((string)$e['start_utc'], 0, 4));
    }
    $dt = static function (string $iso) use ($mode, $tz): array {
        return match ($mode) {
            'date' => [';VALUE=DATE', calIcsAllDayDate($iso, $tz)],
            'tzid' => [';TZID=' . $tz, (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone($tz))->format('Ymd\THis')],
            default => ['', calIcsFormatUtc($iso)],
        };
    };
    $startUtc = (string)$e['start_utc'];
    $endUtc = (string)$e['end_utc'];
    if ($allDay && calIcsAllDayDate($endUtc, $tz) <= calIcsAllDayDate($startUtc, $tz)) {
        $endUtc = (new DateTimeImmutable($startUtc))->modify('+1 day')->format('Y-m-d\TH:i:s\Z');
    }
    $uid = (string)($e['parent_uid'] ?? $e['uid'] ?? '');
    $lines = ['BEGIN:VEVENT', 'UID:' . calIcsEscape($uid)];
    $stamp = (string)($e['updated_at'] ?? '');
    $lines[] = 'DTSTAMP:' . calIcsFormatUtc($stamp !== '' ? $stamp : calUtcNow());
    [$p, $v] = $dt($startUtc);
    $lines[] = "DTSTART$p:$v";
    [$p, $v] = $dt($endUtc);
    $lines[] = "DTEND$p:$v";
    if (!empty($e['parent_uid']) && !empty($e['recurrence_original_start_utc'])) {
        [$p, $v] = $dt((string)$e['recurrence_original_start_utc']);
        $lines[] = "RECURRENCE-ID$p:$v";
    }
    $lines[] = 'SUMMARY:' . calIcsEscape((string)($e['title'] ?? ''));
    foreach (['description' => 'DESCRIPTION', 'location' => 'LOCATION'] as $k => $prop) {
        if (isset($e[$k]) && $e[$k] !== '') {
            $lines[] = "$prop:" . calIcsEscape((string)$e[$k]);
        }
    }
    if (!empty($e['meeting_url'])) {
        $lines[] = 'URL:' . str_replace(["\r", "\n"], '', (string)$e['meeting_url']);
    }
    $lines[] = 'STATUS:' . strtoupper((string)($e['status'] ?? 'confirmed'));
    $lines[] = 'TRANSP:' . strtoupper((string)($e['transparency'] ?? 'opaque'));
    if (!empty($e['rrule']) && empty($e['parent_uid'])) {
        $lines[] = 'RRULE:' . $e['rrule'];
    }
    $ex = [];
    foreach ((array)($e['exdates'] ?? []) as $x) {
        $ex[] = $dt((string)$x)[1];
    }
    if ($ex) {
        [$p] = $dt($startUtc);
        $lines[] = "EXDATE$p:" . implode(',', array_values(array_unique($ex)));
    }
    $partstat = ['accepted' => 'ACCEPTED', 'declined' => 'DECLINED', 'tentative' => 'TENTATIVE', 'needs_action' => 'NEEDS-ACTION'];
    foreach ((array)($e['attendees'] ?? []) as $a) {
        $cn = trim(str_replace('"', '', (string)($a['name'] ?? '')));
        $cnParam = $cn === '' ? '' : ';CN="' . $cn . '"';
        $ps = $partstat[$a['response_status'] ?? 'needs_action'] ?? 'NEEDS-ACTION';
        if (($a['role'] ?? '') === 'organizer') {
            $lines[] = "ORGANIZER$cnParam:mailto:" . $a['email'];
            continue;
        }
        $role = ($a['role'] ?? '') === 'optional' ? 'OPT-PARTICIPANT' : 'REQ-PARTICIPANT';
        $lines[] = "ATTENDEE$cnParam;PARTSTAT=$ps;ROLE=$role:mailto:" . $a['email'];
    }
    $lines[] = 'SEQUENCE:' . max(0, (int)($e['version'] ?? 1) - 1);
    foreach (['created_at' => 'CREATED', 'updated_at' => 'LAST-MODIFIED'] as $k => $prop) {
        if (!empty($e[$k])) {
            $lines[] = "$prop:" . calIcsFormatUtc((string)$e[$k]);
        }
    }
    $lines[] = 'END:VEVENT';
    return $lines;
}

/**
 * Render events as a VCALENDAR (CRLF, 75-octet folded). $calendarMeta: name, timezone.
 *
 * @param list<array<string,mixed>> $events
 * @param array<string,mixed> $calendarMeta
 */
function calRenderIcs(array $events, array $calendarMeta = []): string
{
    $head = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Sanctum Calendar//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
    if (!empty($calendarMeta['name'])) {
        $head[] = 'X-WR-CALNAME:' . calIcsEscape((string)$calendarMeta['name']);
    }
    if (!empty($calendarMeta['timezone']) && calIsValidTimezone((string)$calendarMeta['timezone'])) {
        $head[] = 'X-WR-TIMEZONE:' . $calendarMeta['timezone'];
    }
    $vtz = [];
    $body = [];
    foreach ($events as $e) {
        array_push($body, ...calIcsEventLines($e, $vtz));
    }
    $zones = [];
    foreach ($vtz as $tz => $year) {
        array_push($zones, ...calIcsVtimezone($tz, $year));
    }
    $all = array_merge($head, $zones, $body, ['END:VCALENDAR']);
    return implode("\r\n", array_map('calIcsFoldLine', $all)) . "\r\n";
}

/** One-event VCALENDAR (also used by public booking .ics downloads). */
function calRenderSingleEventIcs(array $event, array $calendarMeta = []): string
{
    return calRenderIcs([$event], $calendarMeta);
}

// ---------------------------------------------------------------------------------------------
// Loading events for export / feed
// ---------------------------------------------------------------------------------------------

/**
 * Events of one calendar, formatted for calRenderIcs() (override children carry `parent_uid`).
 * Options: include_cancelled, confirmed_only, event_id (that event + its overrides), start_utc, end_utc
 * (masters that may reach into the range; recurring masters are never expanded).
 *
 * @param array<string,mixed> $opts
 * @return list<array<string,mixed>>
 */
function calIcsLoadEvents(PDO $db, int $calendarId, array $opts = []): array
{
    calEnsureEventSchema($db);
    $where = ['e.calendar_id = :c'];
    $params = [':c' => $calendarId];
    $eventId = (int)($opts['event_id'] ?? 0);
    if ($eventId > 0) {
        $where[] = '(e.id = :id OR e.recurrence_parent_id = :id)';
        $params[':id'] = $eventId;
    } else {
        if (empty($opts['include_cancelled'])) {
            $where[] = "e.status != 'cancelled'";
        }
        if (!empty($opts['confirmed_only'])) {
            $where[] = "e.status = 'confirmed'";
        }
    }
    $stmt = $db->prepare('SELECT e.* FROM events e WHERE ' . implode(' AND ', $where) . ' ORDER BY e.starts_at ASC, e.id ASC');
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $rs = !empty($opts['start_utc']) ? calNormalizeIsoUtc((string)$opts['start_utc']) : null;
    $re = !empty($opts['end_utc']) ? calNormalizeIsoUtc((string)$opts['end_utc']) : null;
    $kept = [];
    foreach ($rows as $r) {
        if ($eventId === 0) {
            $inRange = ($re === null || $r['starts_at'] < $re) && ($rs === null || $r['rrule'] !== null || $r['ends_at'] > $rs);
            if ($r['recurrence_parent_id'] === null && !$inRange) {
                continue;
            }
        }
        $kept[(int)$r['id']] = $r;
    }
    if ($eventId === 0) {
        // overrides follow their master; overrides of excluded masters are dropped
        $kept = array_filter($kept, static fn(array $r): bool => $r['recurrence_parent_id'] === null || isset($kept[(int)$r['recurrence_parent_id']]));
    }
    $uids = [];
    $parents = array_values(array_unique(array_filter(array_map(static fn(array $r) => $r['recurrence_parent_id'], $kept))));
    if ($parents) {
        $in = implode(',', array_map('intval', $parents));
        foreach ($db->query("SELECT id, uid FROM events WHERE id IN ($in)")->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $uids[(int)$p['id']] = $p['uid'];
        }
    }
    $att = calLoadAttendees($db, array_keys($kept));
    $out = [];
    foreach ($kept as $id => $r) {
        $e = calFormatEvent($r, $att[$id] ?? []);
        $e['parent_uid'] = $r['recurrence_parent_id'] === null ? null : ($uids[(int)$r['recurrence_parent_id']] ?? null);
        $out[] = $e;
    }
    return $out;
}

/** Strip details for `busy_only` exports. */
function calIcsMaskBusy(array $e): array
{
    $e['title'] = 'Busy';
    $e['description'] = null;
    $e['location'] = null;
    $e['meeting_url'] = null;
    $e['attendees'] = [];
    return $e;
}

/**
 * Render a calendar (or one event + its overrides) to ICS text. `$honorBusyOnly` applies the calendar's export_mode.
 *
 * @param array<string,mixed> $calendar
 * @param array<string,mixed> $opts see calIcsLoadEvents()
 */
function calIcsExportCalendar(PDO $db, array $calendar, array $opts = [], bool $honorBusyOnly = false): string
{
    $events = calIcsLoadEvents($db, (int)$calendar['id'], $opts);
    if ($honorBusyOnly && ($calendar['export_mode'] ?? 'full') === 'busy_only') {
        $events = array_map('calIcsMaskBusy', $events);
    }
    return calRenderIcs($events, ['name' => $calendar['name'], 'timezone' => $calendar['timezone']]);
}

// ---------------------------------------------------------------------------------------------
// Private feed
// ---------------------------------------------------------------------------------------------

/** Whether an If-None-Match header value matches $etag (weak comparison, list and `*` aware). */
function calIcsEtagMatches(?string $header, string $etag): bool
{
    if ($header === null || trim($header) === '') {
        return false;
    }
    foreach (explode(',', $header) as $candidate) {
        $candidate = trim($candidate);
        if ($candidate === '*' || preg_replace('#^W/#', '', $candidate) === $etag) {
            return true;
        }
    }
    return false;
}

/**
 * Build the response for GET /feed.php?token=... Any unknown / malformed / rotated / archived token is a 404.
 *
 * @param array<string,mixed> $query $_GET
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function calIcsFeedResponse(string $method, array $query, ?string $ifNoneMatch = null, ?PDO $db = null): array
{
    $notFound = ['status' => 404, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8'], 'body' => "Not found\n"];
    $method = strtoupper($method);
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return ['status' => 405, 'headers' => ['Allow' => 'GET, HEAD', 'Content-Type' => 'text/plain; charset=utf-8'], 'body' => "Method not allowed\n"];
    }
    $token = $query['token'] ?? '';
    if (!is_string($token) || !preg_match('/^[0-9a-f]{32,128}$/', $token)) {
        return $notFound;
    }
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $hash = hash('sha256', $token);
    $stmt = $db->prepare('SELECT * FROM calendars WHERE export_token_hash = :h AND archived_at IS NULL LIMIT 1');
    $stmt->execute([':h' => $hash]);
    $cal = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($cal === false || !hash_equals((string)$cal['export_token_hash'], $hash)) {
        return $notFound;
    }
    $flag = static fn(string $k): bool => filter_var($query[$k] ?? false, FILTER_VALIDATE_BOOLEAN);
    $body = calIcsExportCalendar($db, $cal, [
        'include_cancelled' => $flag('include_cancelled'),
        'confirmed_only' => $flag('confirmed_only'),
    ], true);
    $etag = '"' . substr(hash('sha256', $body), 0, 32) . '"';
    $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower((string)$cal['slug'])) ?: 'calendar';
    $headers = [
        'ETag' => $etag,
        'Cache-Control' => 'private, max-age=300',
        'X-Robots-Tag' => 'noindex',
    ];
    if (calIcsEtagMatches($ifNoneMatch, $etag)) {
        return ['status' => 304, 'headers' => $headers, 'body' => ''];
    }
    $headers += [
        'Content-Type' => 'text/calendar; charset=utf-8',
        'Content-Disposition' => 'inline; filename="' . $slug . '.ics"',
    ];
    return ['status' => 200, 'headers' => $headers, 'body' => $method === 'HEAD' ? '' : $body];
}

// ---------------------------------------------------------------------------------------------
// Import
// ---------------------------------------------------------------------------------------------

/** @return array<string,mixed> comparable projection of normalized event fields */
function calIcsComparable(array $f, array $attendees, array $exdates): array
{
    $att = array_map(static fn(array $a): array => [$a['email'], $a['role'], $a['response_status'], $a['name'] ?? null], $attendees);
    sort($att);
    sort($exdates);
    return [
        $f['title'], $f['description'], $f['location'], $f['meeting_url'], $f['starts_at'], $f['ends_at'], (int)$f['all_day'],
        $f['timezone'], $f['rrule'], $exdates, $f['status'], $f['transparency'], $att,
    ];
}

/**
 * Upsert one parsed event. Returns the action and event id.
 *
 * @param array<string,mixed> $cal
 * @param array<string,mixed> $ev
 * @return array{0:string,1:int,2:string} action (created|updated|skipped), event id, uid
 */
function calIcsUpsertOne(PDO $db, array $cal, array $ev, array $actor): array
{
    $calendarId = (int)$cal['id'];
    $uid = $ev['uid'] ?? ('ics-' . substr(sha1($ev['title'] . '|' . $ev['start_utc'] . '|' . $ev['end_utc'] . '|' . $calendarId), 0, 32) . '@sanctum');
    $isOverride = $ev['recurrence_id'] !== null;
    $dbUid = $uid;
    $parentId = null;
    if ($isOverride) {
        $stmt = $db->prepare('SELECT id, rrule FROM events WHERE uid = :u AND calendar_id = :c');
        $stmt->execute([':u' => $uid, ':c' => $calendarId]);
        $parent = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($parent === false || $parent['rrule'] === null) {
            throw new InvalidArgumentException('Override instance has no recurring master in this calendar.');
        }
        $parentId = (int)$parent['id'];
        $dbUid = $uid . '#' . $ev['recurrence_id'];
    }
    $stmt = $db->prepare('SELECT id, calendar_id FROM events WHERE uid = :u');
    $stmt->execute([':u' => $dbUid]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($existing !== false && (int)$existing['calendar_id'] !== $calendarId) {
        throw new CalDomainException('event.uid_conflict', 'UID already belongs to an event in another calendar.', 409);
    }

    $data = [
        'title' => mb_substr(trim($ev['title']) === '' ? '(No title)' : trim($ev['title']), 0, 300),
        'description' => $ev['description'],
        'location' => $ev['location'] === null ? null : mb_substr($ev['location'], 0, 500),
        'meeting_url' => $ev['meeting_url'],
        'start_utc' => $ev['start_utc'],
        'end_utc' => $ev['end_utc'],
        'all_day' => $ev['all_day'],
        'timezone' => $ev['timezone'],
        'rrule' => $isOverride ? null : $ev['rrule'],
        'exdates' => $isOverride ? [] : $ev['exdates'],
        'status' => $ev['status'],
        'transparency' => $ev['transparency'],
    ];
    $ref = ['ics_uid' => $uid, 'sequence' => $ev['sequence']];
    $attendees = calNormalizeAttendees($ev['attendees']);

    if ($existing === false) {
        $f = calValidateEventFields($data + ['source_type' => 'ics_import', 'source_ref_json' => $ref], $cal);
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
                ':uid' => $dbUid, ':cal' => $calendarId, ':u' => (int)$actor['id'], ':t' => $now,
                ':pid' => $parentId, ':orig' => $isOverride ? $ev['recurrence_id'] : null,
                ':title' => $f['title'], ':description' => $f['description'], ':location' => $f['location'],
                ':meeting_url' => $f['meeting_url'], ':starts_at' => $f['starts_at'], ':ends_at' => $f['ends_at'],
                ':all_day' => $f['all_day'], ':timezone' => $f['timezone'], ':rrule' => $f['rrule'],
                ':exdates_json' => $f['exdates_json'], ':status' => $f['status'], ':transparency' => $f['transparency'],
                ':source_type' => $f['source_type'], ':source_ref' => $f['source_ref'], ':source_url' => null,
            ]);
            $id = (int)$db->lastInsertId();
            calStoreAttendees($db, $id, $attendees);
            $db->commit();
        } catch (Throwable $t) {
            $db->rollBack();
            throw $t;
        }
        return ['created', $id, $dbUid];
    }

    $id = (int)$existing['id'];
    $current = calGetEvent($id, true, $db);
    $curSeq = $current['source_type'] === 'ics_import' ? ($current['source_ref_json']['sequence'] ?? null) : null;
    if ($curSeq !== null && $ev['sequence'] < (int)$curSeq) {
        return ['skipped', $id, $dbUid]; // stale copy of the event
    }
    $f = calValidateEventFields(array_merge($current, $data), $cal);
    $curCmp = calIcsComparable(
        [
            'title' => $current['title'], 'description' => $current['description'], 'location' => $current['location'],
            'meeting_url' => $current['meeting_url'], 'starts_at' => $current['start_utc'], 'ends_at' => $current['end_utc'],
            'all_day' => $current['all_day'], 'timezone' => $current['timezone'], 'rrule' => $current['rrule'],
            'status' => $current['status'], 'transparency' => $current['transparency'],
        ],
        $current['attendees'],
        $current['exdates']
    );
    if ($curCmp === calIcsComparable($f, $attendees, json_decode($f['exdates_json'], true))) {
        return ['skipped', $id, $dbUid];
    }
    $update = $data + ['attendees' => $attendees];
    if ($current['source_type'] === 'ics_import') {
        $update['source_ref_json'] = $ref;
    }
    calUpdateEvent($id, $update, $actor, $db);
    return ['updated', $id, $dbUid];
}

/**
 * Idempotent import of an ICS document into a calendar, keyed by (calendar_id, UID).
 * Unchanged events are skipped (no version bump); override instances (RECURRENCE-ID) attach to their master.
 *
 * @return array{created:int,updated:int,skipped:int,errors:list<array{uid:?string,message:string}>,events:list<array<string,mixed>>}
 */
function calImportIcsIntoCalendar(int $calendarId, string $icsRaw, array $actorUser, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    calEnsureEventSchema($db);
    $cal = calActiveCalendarOrFail($calendarId, $db);
    if (strlen($icsRaw) > CAL_ICS_MAX_BYTES) {
        throw new InvalidArgumentException('ICS file is too large (max 5 MB).');
    }
    $parsed = calParseIcsFull($icsRaw, $cal['timezone']);
    if (count($parsed['events']) > CAL_ICS_MAX_EVENTS) {
        throw new InvalidArgumentException('ICS file has too many events (max ' . CAL_ICS_MAX_EVENTS . ').');
    }
    $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => $parsed['errors'], 'events' => []];
    // masters before their overrides
    $events = $parsed['events'];
    usort($events, static fn(array $a, array $b): int => ($a['recurrence_id'] !== null) <=> ($b['recurrence_id'] !== null));
    foreach ($events as $ev) {
        try {
            [$action, $id, $uid] = calIcsUpsertOne($db, $cal, $ev, $actorUser);
        } catch (InvalidArgumentException | CalDomainException | CalVersionConflictException $e) {
            $result['errors'][] = ['uid' => $ev['uid'], 'message' => $e->getMessage()];
            continue;
        }
        $result[$action]++;
        if ($action !== 'skipped') {
            $result['events'][] = ['id' => $id, 'uid' => $uid, 'title' => $ev['title'], 'start_utc' => $ev['start_utc'], 'end_utc' => $ev['end_utc'], 'action' => $action];
        }
    }
    calRecordAudit((int)$actorUser['id'], 'calendar.import_ics', 'calendar', (string)$calendarId, [
        'created' => $result['created'], 'updated' => $result['updated'], 'skipped' => $result['skipped'],
        'errors' => count($result['errors']), 'bytes' => strlen($icsRaw),
    ], null, $db);
    return $result;
}
