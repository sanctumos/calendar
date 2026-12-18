<?php
// Sanctum Calendar - SSRF-guarded, read-only external .ics busy overlay.
//
// Storage privacy: only opaque busy intervals are kept (external_busy_blocks: hashed UID, start, end, label 'Busy').
// External descriptions, locations, attendees and titles are never stored.
// Schema note (001_initial.sql is frozen): feed "enabled" maps to is_active; the HTTP outcome is recorded in
// last_status ('ok' | 'not_modified' | 'error' | 'never') with the HTTP code embedded in last_error on failure.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/calendars.php';
require_once __DIR__ . '/rrule.php';
require_once __DIR__ . '/ics.php';

const CAL_FEED_MAX_BYTES = 5 * 1024 * 1024;
const CAL_FEED_MAX_REDIRECTS = 3;
const CAL_FEED_CONNECT_TIMEOUT = 5;
const CAL_FEED_TOTAL_TIMEOUT = 15;
const CAL_FEED_PAST_DAYS = 30;
const CAL_FEED_FUTURE_DAYS = 180;
const CAL_FEED_MAX_BLOCKS = 20000;

// ---------------------------------------------------------------------------------------------
// SSRF guard
// ---------------------------------------------------------------------------------------------

/** True when the IPv4/IPv6 literal is NOT a public, globally routable unicast address. */
function calIsBlockedIp(string $ip): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return true;
    }
    if (strlen($bin) === 4) {
        $n = unpack('N', $bin)[1];
        foreach ([
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
            ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15],
            ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ] as [$base, $bits]) {
            $mask = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            if (($n & $mask) === (ip2long($base) & $mask)) {
                return true;
            }
        }
        return false;
    }
    // IPv6: unwrap embedded IPv4 (mapped ::ffff:0:0/96, NAT64 64:ff9b::/96, 6to4 2002::/16) and judge that.
    if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        return calIsBlockedIp(inet_ntop(substr($bin, 12, 4)));
    }
    if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
        return calIsBlockedIp(inet_ntop(substr($bin, 12, 4)));
    }
    if (substr($bin, 0, 2) === "\x20\x02") {
        return calIsBlockedIp(inet_ntop(substr($bin, 2, 4)));
    }
    // Only global unicast 2000::/3 is allowed; carve out Teredo and documentation space.
    if ((ord($bin[0]) & 0xE0) !== 0x20) {
        return true; // ::, ::1, fc00::/7, fe80::/10, ff00::/8, everything else
    }
    return substr($bin, 0, 4) === "\x20\x01\x00\x00" || substr($bin, 0, 4) === "\x20\x01\x0d\xb8";
}

/** Default resolver: A + AAAA records, falling back to gethostbynamel. @return list<string> */
function calDefaultDnsResolver(string $host): array
{
    $ips = [];
    foreach ((array)@dns_get_record($host, DNS_A | DNS_AAAA) as $r) {
        if (!empty($r['ip'])) {
            $ips[] = $r['ip'];
        } elseif (!empty($r['ipv6'])) {
            $ips[] = $r['ipv6'];
        }
    }
    if ($ips === []) {
        $ips = (array)(@gethostbynamel($host) ?: []);
    }
    return array_values(array_unique($ips));
}

/**
 * Validate a feed URL. Never fetches. Every resolved address must be public.
 *
 * @param (callable(string):array)|null $dnsResolver host => list of IP strings
 * @return array{ok:bool,error:?string,url:string,scheme:string,host:string,port:int,ips:list<string>,literal:bool}
 */
function calValidateExternalFeedUrl(string $url, ?callable $dnsResolver = null): array
{
    $res = ['ok' => false, 'error' => null, 'url' => $url, 'scheme' => '', 'host' => '', 'port' => 0, 'ips' => [], 'literal' => false];
    $fail = static function (string $msg) use ($res): array {
        $res['error'] = $msg;
        return $res;
    };
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        return $fail('Feed URL is empty, too long, or contains control characters.');
    }
    $p = parse_url($url);
    if ($p === false || !isset($p['scheme'], $p['host'])) {
        return $fail('Feed URL is malformed.');
    }
    $scheme = strtolower($p['scheme']);
    if ($scheme !== 'http' && $scheme !== 'https') {
        return $fail('Only http:// and https:// feed URLs are allowed.');
    }
    if (isset($p['user']) || isset($p['pass'])) {
        return $fail('Credentials in feed URLs are not allowed.');
    }
    $host = strtolower(trim($p['host'], '[]'));
    $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($host === '' || $port < 1 || $port > 65535) {
        return $fail('Feed URL host or port is invalid.');
    }
    $res = array_merge($res, ['url' => $url, 'scheme' => $scheme, 'host' => $host, 'port' => $port]);

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips = [$host];
        $res['literal'] = true;
    } elseif (preg_match('/^(0x[0-9a-f]+|[0-9]+)(\.(0x[0-9a-f]+|[0-9]+))*$/i', $host) === 1) {
        return $fail('Ambiguous numeric host names are not allowed.');
    } else {
        $ips = array_values(array_filter(array_map('strval', ($dnsResolver ?? 'calDefaultDnsResolver')($host)), static fn($i) => $i !== ''));
        if ($ips === []) {
            return $fail('Feed host could not be resolved.');
        }
    }
    foreach ($ips as $ip) {
        if (calIsBlockedIp($ip)) {
            return $fail('Feed URL resolves to a private, loopback, link-local or reserved address.');
        }
    }
    $res['ips'] = $ips;
    $res['ok'] = true;
    return $res;
}

/** Resolve a Location header against the current URL. */
function calFeedResolveRedirect(string $base, string $location): ?string
{
    $location = trim($location);
    if ($location === '') {
        return null;
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
        return $location; // absolute (scheme validated by the guard)
    }
    $b = parse_url($base);
    $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
    if (str_starts_with($location, '//')) {
        return $b['scheme'] . ':' . $location;
    }
    if ($location[0] === '/') {
        return $origin . $location;
    }
    $dir = preg_replace('#[^/]*$#', '', $b['path'] ?? '/');
    return $origin . ($dir === '' ? '/' : $dir) . $location;
}

/**
 * Single-hop HTTP GET via cURL (never follows redirects), pinned to an already-validated IP.
 *
 * @param array<string,string> $headers
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function calFeedCurlFetch(string $url, array $headers, ?string $pinnedIp, array $opts = []): array
{
    $p = parse_url($url);
    $max = (int)($opts['max_bytes'] ?? CAL_FEED_MAX_BYTES);
    $ch = curl_init($url);
    $hdrs = [];
    foreach ($headers as $k => $v) {
        $hdrs[] = $k . ': ' . $v;
    }
    $body = '';
    $respHeaders = [];
    $tooBig = false;
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => (int)($opts['connect_timeout'] ?? CAL_FEED_CONNECT_TIMEOUT),
        CURLOPT_TIMEOUT => (int)($opts['timeout'] ?? CAL_FEED_TOTAL_TIMEOUT),
        CURLOPT_HTTPHEADER => $hdrs,
        CURLOPT_USERAGENT => 'SanctumCalendar-FeedPoller/1.0',
        CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$body, &$tooBig, $max): int {
            if (strlen($body) + strlen($chunk) > $max) {
                $tooBig = true;
                return -1;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if ($pinnedIp !== null && filter_var(trim($p['host'], '[]'), FILTER_VALIDATE_IP) === false) {
        $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
        curl_setopt($ch, CURLOPT_RESOLVE, [$p['host'] . ':' . $port . ':' . (str_contains($pinnedIp, ':') ? '[' . $pinnedIp . ']' : $pinnedIp)]);
    }
    $ok = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($tooBig) {
        throw new RuntimeException('Feed exceeds the ' . $max . ' byte size limit.');
    }
    if ($ok === false) {
        throw new RuntimeException('Fetch failed: ' . ($err !== '' ? $err : 'unknown error'));
    }
    return ['status' => $status, 'headers' => $respHeaders, 'body' => $body];
}

/**
 * Fetch with per-hop SSRF validation (manual redirect loop).
 *
 * @param array<string,string> $reqHeaders
 * @return array{status:int,headers:array<string,string>,body:string,final_url:string}
 * @throws RuntimeException on blocked hop, too many redirects, oversize or transport failure
 */
function calFeedFetch(string $url, array $reqHeaders, ?callable $httpFetcher, ?callable $dnsResolver): array
{
    $httpFetcher = $httpFetcher ?? 'calFeedCurlFetch';
    for ($hop = 0; $hop <= CAL_FEED_MAX_REDIRECTS; $hop++) {
        $v = calValidateExternalFeedUrl($url, $dnsResolver);
        if (!$v['ok']) {
            throw new RuntimeException('Blocked: ' . $v['error']);
        }
        $r = $httpFetcher($url, $reqHeaders, $v['literal'] ? null : $v['ips'][0]);
        $status = (int)$r['status'];
        $headers = array_change_key_case((array)($r['headers'] ?? []), CASE_LOWER);
        $body = (string)($r['body'] ?? '');
        if (strlen($body) > CAL_FEED_MAX_BYTES) {
            throw new RuntimeException('Feed exceeds the ' . CAL_FEED_MAX_BYTES . ' byte size limit.');
        }
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $next = calFeedResolveRedirect($url, (string)($headers['location'] ?? ''));
            if ($next === null) {
                throw new RuntimeException('Redirect without a Location header.');
            }
            $url = $next;
            $reqHeaders = array_diff_key($reqHeaders, ['If-None-Match' => 1, 'If-Modified-Since' => 1]);
            continue;
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'final_url' => $url];
    }
    throw new RuntimeException('Too many redirects (max ' . CAL_FEED_MAX_REDIRECTS . ').');
}

// ---------------------------------------------------------------------------------------------
// CRUD
// ---------------------------------------------------------------------------------------------

function calMaskFeedUrl(string $url): string
{
    $p = parse_url($url);
    $host = $p['host'] ?? '';
    return ($p['scheme'] ?? 'https') . '://' . $host . (isset($p['port']) ? ':' . $p['port'] : '') . '/…';
}

/** @return array<string,mixed> API shape (no ciphertext). */
function calFormatExternalFeed(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'owner_user_id' => (int)$r['owner_user_id'],
        'name' => $r['name'],
        'url_masked' => $r['url_masked'],
        'is_enabled' => (bool)$r['is_active'],
        'include_in_freebusy' => (bool)$r['include_in_freebusy'],
        'poll_interval_minutes' => (int)$r['poll_interval_minutes'],
        'last_synced_at' => $r['last_synced_at'],
        'last_status' => $r['last_status'],
        'last_error' => $r['last_error'],
        'etag' => $r['etag'],
        'last_modified' => $r['last_modified'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

function calListExternalFeeds(int $userId, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $s = $db->prepare('SELECT * FROM external_feeds WHERE owner_user_id = :u ORDER BY name COLLATE NOCASE, id');
    $s->execute([':u' => $userId]);
    return array_map('calFormatExternalFeed', $s->fetchAll(PDO::FETCH_ASSOC));
}

function calGetExternalFeed(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? calGetDb();
    $s = $db->prepare('SELECT * FROM external_feeds WHERE id = :i');
    $s->execute([':i' => $id]);
    $r = $s->fetch(PDO::FETCH_ASSOC);
    return $r ? calFormatExternalFeed($r) : null;
}

function calCanAccessExternalFeed(array $user, array $feed): bool
{
    return calCanAccessCalendar($user, $feed);
}

function calValidateFeedName(mixed $name): string
{
    $n = trim((string)$name);
    if ($n === '' || mb_strlen($n) > 120) {
        throw new CalDomainException('validation.invalid', 'Feed name is required (max 120 characters).', 400);
    }
    return $n;
}

function calValidateFeedInterval(mixed $v): int
{
    if (!is_numeric($v) || (int)$v < 5 || (int)$v > 1440) {
        throw new CalDomainException('validation.invalid', 'poll_interval_minutes must be between 5 and 1440.', 400);
    }
    return (int)$v;
}

function calValidateFeedUrlOrThrow(mixed $url, ?callable $dnsResolver = null): string
{
    $v = calValidateExternalFeedUrl(is_string($url) ? $url : '', $dnsResolver);
    if (!$v['ok']) {
        throw new CalDomainException('feed.url_blocked', (string)$v['error'], 422);
    }
    return $v['url'];
}

function calCreateExternalFeed(int $userId, array $data, ?PDO $db = null, ?callable $dnsResolver = null): array
{
    $db = $db ?? calGetDb();
    if (calGetUserById($userId, $db) === null) {
        throw new CalDomainException('user.not_found', 'Owner user not found.', 404);
    }
    $name = calValidateFeedName($data['name'] ?? '');
    $url = calValidateFeedUrlOrThrow($data['url'] ?? null, $dnsResolver);
    $interval = array_key_exists('poll_interval_minutes', $data) ? calValidateFeedInterval($data['poll_interval_minutes']) : 15;
    $now = calUtcNow();
    $db->prepare(
        'INSERT INTO external_feeds (owner_user_id, name, url_ciphertext, url_masked, include_in_freebusy, show_titles_to_owner,
            poll_interval_minutes, is_active, created_at, updated_at)
         VALUES (:o, :n, :c, :m, :f, 0, :p, :a, :t, :t)'
    )->execute([
        ':o' => $userId, ':n' => $name, ':c' => calEncryptSecret($url, $db), ':m' => calMaskFeedUrl($url),
        ':f' => array_key_exists('include_in_freebusy', $data) ? ((bool)$data['include_in_freebusy'] ? 1 : 0) : 1,
        ':p' => $interval, ':a' => array_key_exists('is_enabled', $data) ? ((bool)$data['is_enabled'] ? 1 : 0) : 1, ':t' => $now,
    ]);
    $id = (int)$db->lastInsertId();
    calRecordAudit($userId, 'external_feed.create', 'external_feed', (string)$id, ['name' => $name, 'url' => calMaskFeedUrl($url)], null, $db);
    return calGetExternalFeed($id, $db);
}

function calUpdateExternalFeed(int $id, array $data, ?PDO $db = null, ?callable $dnsResolver = null): array
{
    $db = $db ?? calGetDb();
    $feed = calGetExternalFeed($id, $db);
    if ($feed === null) {
        throw new CalDomainException('feed.not_found', 'External feed not found.', 404);
    }
    $set = [];
    $params = [':i' => $id, ':t' => calUtcNow()];
    if (array_key_exists('name', $data)) {
        $set[] = 'name = :name';
        $params[':name'] = calValidateFeedName($data['name']);
    }
    if (array_key_exists('url', $data)) {
        $url = calValidateFeedUrlOrThrow($data['url'], $dnsResolver);
        $set[] = 'url_ciphertext = :uc, url_masked = :um, etag = NULL, last_modified = NULL, last_status = \'never\'';
        $params[':uc'] = calEncryptSecret($url, $db);
        $params[':um'] = calMaskFeedUrl($url);
    }
    if (array_key_exists('is_enabled', $data)) {
        $set[] = 'is_active = :a';
        $params[':a'] = (bool)$data['is_enabled'] ? 1 : 0;
    }
    if (array_key_exists('include_in_freebusy', $data)) {
        $set[] = 'include_in_freebusy = :f';
        $params[':f'] = (bool)$data['include_in_freebusy'] ? 1 : 0;
    }
    if (array_key_exists('poll_interval_minutes', $data)) {
        $set[] = 'poll_interval_minutes = :p';
        $params[':p'] = calValidateFeedInterval($data['poll_interval_minutes']);
    }
    if ($set !== []) {
        $set[] = 'updated_at = :t';
        $db->prepare('UPDATE external_feeds SET ' . implode(', ', $set) . ' WHERE id = :i')->execute($params);
        calRecordAudit((int)$feed['owner_user_id'], 'external_feed.update', 'external_feed', (string)$id, ['fields' => array_values(array_intersect(['name', 'url', 'is_enabled', 'include_in_freebusy', 'poll_interval_minutes'], array_keys($data)))], null, $db);
    }
    return calGetExternalFeed($id, $db);
}

function calDeleteExternalFeed(int $id, int $actorUserId, ?PDO $db = null): bool
{
    $db = $db ?? calGetDb();
    $feed = calGetExternalFeed($id, $db);
    if ($feed === null) {
        return false;
    }
    $db->prepare('DELETE FROM external_busy_blocks WHERE feed_id = :i')->execute([':i' => $id]);
    $db->prepare('DELETE FROM external_feeds WHERE id = :i')->execute([':i' => $id]);
    calRecordAudit($actorUserId, 'external_feed.delete', 'external_feed', (string)$id, ['name' => $feed['name']], null, $db);
    return true;
}

/** Opaque busy intervals overlapping [startUtc, endUtc) across the user's active feeds. */
function calListExternalBusyBlocks(int $userId, string $startUtc, string $endUtc, bool $onlyFreebusy = false, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $s = $db->prepare(
        'SELECT b.id, b.feed_id, f.name AS feed_name, b.starts_at, b.ends_at
         FROM external_busy_blocks b JOIN external_feeds f ON f.id = b.feed_id
         WHERE f.owner_user_id = :u AND f.is_active = 1' . ($onlyFreebusy ? ' AND f.include_in_freebusy = 1' : '') . '
           AND b.starts_at < :e AND b.ends_at > :s
         ORDER BY b.starts_at, b.id'
    );
    $s->execute([':u' => $userId, ':s' => $startUtc, ':e' => $endUtc]);
    return array_map(static fn(array $r) => [
        'id' => (int)$r['id'], 'feed_id' => (int)$r['feed_id'], 'feed_name' => $r['feed_name'],
        'starts_at' => $r['starts_at'], 'ends_at' => $r['ends_at'], 'label' => 'Busy',
    ], $s->fetchAll(PDO::FETCH_ASSOC));
}

// ---------------------------------------------------------------------------------------------
// Sync
// ---------------------------------------------------------------------------------------------

/**
 * Expand an ICS body to opaque busy intervals within the rolling horizon.
 *
 * @return list<array{uid:string,start:string,end:string}>
 */
function calFeedExtractBusy(string $body, DateTimeImmutable $now): array
{
    $from = $now->modify('-' . CAL_FEED_PAST_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
    $to = $now->modify('+' . CAL_FEED_FUTURE_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
    $events = calParseIcsFull($body, 'UTC')['events'];
    $overrides = [];
    foreach ($events as $e) {
        if ($e['recurrence_id'] !== null && $e['uid'] !== null) {
            $overrides[$e['uid']][] = ['recurrence_original_start_utc' => $e['recurrence_id']];
        }
    }
    $out = [];
    foreach ($events as $e) {
        if ($e['status'] === 'cancelled' || $e['transparency'] === 'transparent') {
            continue;
        }
        $uidHash = substr(hash('sha256', (string)($e['uid'] ?? $e['start_utc'])), 0, 32);
        if ($e['rrule'] !== null && $e['recurrence_id'] === null) {
            try {
                $occ = calRruleExpandEvent($e, $overrides[$e['uid'] ?? ''] ?? [], $from, $to);
            } catch (Throwable) {
                continue; // unsupported/invalid rule: skip this event rather than fail the feed
            }
            foreach ($occ as $o) {
                $out[] = ['uid' => $uidHash, 'start' => $o['start_utc'], 'end' => $o['end_utc']];
            }
        } elseif ($e['start_utc'] < $to && $e['end_utc'] > $from) {
            $out[] = ['uid' => $uidHash, 'start' => $e['start_utc'], 'end' => $e['end_utc']];
        }
        if (count($out) > CAL_FEED_MAX_BLOCKS) {
            $out = array_slice($out, 0, CAL_FEED_MAX_BLOCKS);
            break;
        }
    }
    return $out;
}

/**
 * Sync one feed. Never throws for fetch/parse problems: the outcome is recorded on the feed row.
 *
 * @param (callable(string,array,?string):array)|null $httpFetcher ($url, $reqHeaders, $pinnedIp) => [status, headers, body]; single hop
 * @return array{feed_id:int,status:string,http_status:?int,blocks:int,error:?string}
 */
function calSyncExternalFeed(int $feedId, ?PDO $db = null, ?callable $httpFetcher = null, ?callable $dnsResolver = null): array
{
    $db = $db ?? calGetDb();
    $q = $db->prepare('SELECT * FROM external_feeds WHERE id = :i');
    $q->execute([':i' => $feedId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new CalDomainException('feed.not_found', 'External feed not found.', 404);
    }
    $now = calUtcNow();
    $result = ['feed_id' => $feedId, 'status' => 'error', 'http_status' => null, 'blocks' => 0, 'error' => null];
    $record = static function (string $status, ?string $error, array $extra = []) use ($db, $feedId, $now): void {
        $sets = ['last_status = :s', 'last_error = :e', 'updated_at = :t'];
        $p = [':s' => $status, ':e' => $error, ':t' => $now, ':i' => $feedId];
        if ($status !== 'error') {
            $sets[] = 'last_synced_at = :t';
        }
        foreach ($extra as $col => $val) {
            $sets[] = "$col = :x_$col";
            $p[":x_$col"] = $val;
        }
        $db->prepare('UPDATE external_feeds SET ' . implode(', ', $sets) . ' WHERE id = :i')->execute($p);
    };
    try {
        $url = calDecryptSecret((string)$row['url_ciphertext'], $db);
        if ($url === null) {
            throw new RuntimeException('Stored feed URL could not be decrypted.');
        }
        $req = ['Accept' => 'text/calendar, text/plain, */*;q=0.5'];
        if (in_array($row['last_status'], ['ok', 'not_modified'], true)) {
            if ($row['etag'] !== null && $row['etag'] !== '') {
                $req['If-None-Match'] = $row['etag'];
            }
            if ($row['last_modified'] !== null && $row['last_modified'] !== '') {
                $req['If-Modified-Since'] = $row['last_modified'];
            }
        }
        $r = calFeedFetch($url, $req, $httpFetcher, $dnsResolver);
        $result['http_status'] = $r['status'];
        if ($r['status'] === 304) {
            $record('not_modified', null);
            $result['status'] = 'not_modified';
            return $result;
        }
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new RuntimeException('HTTP ' . $r['status']);
        }
        $busy = calFeedExtractBusy($r['body'], new DateTimeImmutable('now', new DateTimeZone('UTC')));
    } catch (Throwable $e) {
        $result['error'] = mb_substr($e->getMessage(), 0, 300);
        $record('error', $result['error']);
        return $result;
    }

    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM external_busy_blocks WHERE feed_id = :i')->execute([':i' => $feedId]);
        $ins = $db->prepare(
            'INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at)
             VALUES (:f, :u, :s, :e, \'Busy\', \'opaque\', :t)'
        );
        foreach ($busy as $b) {
            $ins->execute([':f' => $feedId, ':u' => $b['uid'], ':s' => $b['start'], ':e' => $b['end'], ':t' => $now]);
        }
        $record('ok', null, ['etag' => $r['headers']['etag'] ?? null, 'last_modified' => $r['headers']['last-modified'] ?? null]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        $result['error'] = mb_substr($e->getMessage(), 0, 300);
        $record('error', $result['error']);
        return $result;
    }
    $result['status'] = 'ok';
    $result['blocks'] = count($busy);
    return $result;
}

/**
 * Sync every active feed that is due (or all active feeds when $force).
 *
 * @return array{checked:int,synced:int,not_modified:int,errors:int,results:list<array<string,mixed>>}
 */
function calPollDueExternalFeeds(?PDO $db = null, bool $force = false, ?callable $httpFetcher = null, ?callable $dnsResolver = null, ?int $onlyFeedId = null): array
{
    $db = $db ?? calGetDb();
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $rows = $db->query('SELECT id, poll_interval_minutes, last_synced_at, last_status, updated_at FROM external_feeds WHERE is_active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $sum = ['checked' => 0, 'synced' => 0, 'not_modified' => 0, 'errors' => 0, 'results' => []];
    foreach ($rows as $r) {
        if ($onlyFeedId !== null && (int)$r['id'] !== $onlyFeedId) {
            continue;
        }
        if (!$force) {
            // Failed feeds back off from the last attempt (updated_at); healthy ones from the last sync.
            $ref = $r['last_status'] === 'error' || $r['last_synced_at'] === null ? $r['updated_at'] : $r['last_synced_at'];
            $due = $r['last_status'] === 'never' ? true : $now >= (new DateTimeImmutable($ref))->modify('+' . (int)$r['poll_interval_minutes'] . ' minutes');
            if (!$due) {
                continue;
            }
        }
        $sum['checked']++;
        $res = calSyncExternalFeed((int)$r['id'], $db, $httpFetcher, $dnsResolver);
        $sum['results'][] = $res;
        if ($res['status'] === 'ok') {
            $sum['synced']++;
        } elseif ($res['status'] === 'not_modified') {
            $sum['not_modified']++;
        } else {
            $sum['errors']++;
        }
    }
    return $sum;
}
