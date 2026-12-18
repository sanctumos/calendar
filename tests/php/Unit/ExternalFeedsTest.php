<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use PDO;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ExternalFeedsTest extends TestCase
{
    private PDO $db;
    private int $uid;
    private ?Process $srv = null;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/external_feeds.php';
        putenv('CALENDAR_CRYPTO_KEY=unit-test-key');
        $this->db = $this->memDb();
        $this->uid = (int)calCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'correct-horse'], $this->db)['id'];
    }

    protected function tearDown(): void
    {
        $this->srv?->stop();
        parent::tearDown();
    }

    private function pubDns(): callable
    {
        return static fn(string $h): array => ['93.184.216.34'];
    }

    private function feed(string $url = 'https://cal.example.org/feed.ics', array $extra = []): array
    {
        return calCreateExternalFeed($this->uid, ['name' => 'Ext'] + $extra + ['url' => $url], $this->db, $this->pubDns());
    }

    private static function ics(string $events): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//X//EN\r\n$events\r\nEND:VCALENDAR\r\n";
    }

    private static function vevent(string $uid, string $start, string $end, string $extra = ''): string
    {
        return "BEGIN:VEVENT\r\nUID:$uid\r\nSUMMARY:Secret meeting\r\nDESCRIPTION:Top secret\r\nLOCATION:Vault\r\n"
            . "ATTENDEE;CN=Bob:mailto:bob@example.com\r\nDTSTART:$start\r\nDTEND:$end\r\n$extra\r\nEND:VEVENT";
    }

    private static function fetcher(array &$calls, array|\Throwable ...$responses): callable
    {
        return static function (string $url, array $h, ?string $ip) use (&$calls, &$responses): array {
            $calls[] = ['url' => $url, 'headers' => $h, 'ip' => $ip];
            $r = array_shift($responses);
            if ($r instanceof \Throwable) {
                throw $r;
            }
            return $r + ['headers' => [], 'body' => ''];
        };
    }

    /** @return iterable<string,array{string}> */
    public static function blockedUrls(): iterable
    {
        foreach ([
            'file:///etc/passwd', 'gopher://example.com/', 'ftp://example.com/a.ics', 'data:text/calendar,BEGIN',
            'http://127.0.0.1/a.ics', 'http://127.1.2.3/', 'http://10.0.0.1/', 'http://172.16.0.1/', 'http://172.31.255.255/',
            'http://192.168.1.1/', 'http://169.254.169.254/latest/meta-data', 'http://100.64.0.1/', 'http://0.0.0.0/',
            'http://224.0.0.1/', 'http://240.0.0.1/', 'http://255.255.255.255/',
            'http://[::1]/', 'http://[::]/', 'http://[fe80::1]/', 'http://[fc00::1]/', 'http://[fd12:3456::1]/', 'http://[ff02::1]/',
            'http://[::ffff:127.0.0.1]/', 'http://[::ffff:169.254.169.254]/', 'http://[::ffff:10.0.0.1]/',
            'http://[64:ff9b::7f00:1]/', 'http://[2002:7f00:1::1]/', 'http://[2001:db8::1]/', 'http://[2001:0:1::1]/',
            'http://2130706433/', 'http://0x7f000001/', 'http://0177.0.0.1/', 'http://127.1/',
            'http://user:pw@example.com/a.ics', '', 'not a url', 'http:///x', "http://exa mple.com/",
            'http://example.com:99999/',
        ] as $u) {
            yield $u => [$u];
        }
    }

    /** @dataProvider blockedUrls */
    #[\PHPUnit\Framework\Attributes\DataProvider('blockedUrls')]
    public function testBlockedUrls(string $url): void
    {
        $r = calValidateExternalFeedUrl($url, $this->pubDns());
        $this->assertFalse($r['ok'], $url);
        $this->assertNotEmpty($r['error']);
    }

    public function testAllowedUrls(): void
    {
        foreach (['https://cal.example.org/a.ics', 'http://cal.example.org:8080/a.ics?x=1', 'http://93.184.216.34/a.ics', 'http://[2606:2800:220:1::1]/a.ics'] as $u) {
            $r = calValidateExternalFeedUrl($u, $this->pubDns());
            $this->assertTrue($r['ok'], $u . ' ' . $r['error']);
        }
        $this->assertTrue(calValidateExternalFeedUrl('http://93.184.216.34/')['literal']);
        $this->assertSame(8080, calValidateExternalFeedUrl('http://cal.example.org:8080/', $this->pubDns())['port']);
    }

    public function testDnsResolvingToPrivateOrMixedIsBlocked(): void
    {
        $this->assertFalse(calValidateExternalFeedUrl('http://evil.example/', static fn() => ['127.0.0.1'])['ok']);
        $this->assertFalse(calValidateExternalFeedUrl('http://evil.example/', static fn() => ['93.184.216.34', '169.254.169.254'])['ok']);
        $this->assertFalse(calValidateExternalFeedUrl('http://evil.example/', static fn() => ['::ffff:10.0.0.1'])['ok']);
        $this->assertStringContainsString('resolved', calValidateExternalFeedUrl('http://nx.example/', static fn() => [])['error']);
    }

    public function testDefaultResolverBlocksLocalhost(): void
    {
        $this->assertFalse(calValidateExternalFeedUrl('http://localhost/a.ics')['ok']);
        $this->assertContains('127.0.0.1', calDefaultDnsResolver('localhost'));
    }

    public function testIsBlockedIpGarbage(): void
    {
        $this->assertTrue(calIsBlockedIp('nonsense'));
        $this->assertFalse(calIsBlockedIp('8.8.8.8'));
        $this->assertFalse(calIsBlockedIp('2606:4700::1111'));
    }

    public function testRedirectResolve(): void
    {
        $b = 'https://h.example/dir/feed.ics';
        $this->assertSame('https://o.example/x', calFeedResolveRedirect($b, 'https://o.example/x'));
        $this->assertSame('https://o.example/x', calFeedResolveRedirect($b, '//o.example/x'));
        $this->assertSame('https://h.example/abs', calFeedResolveRedirect($b, '/abs'));
        $this->assertSame('https://h.example/dir/rel.ics', calFeedResolveRedirect($b, 'rel.ics'));
        $this->assertSame('http://[2606:4700::1]:81/rel', calFeedResolveRedirect('http://[2606:4700::1]:81', 'rel'));
        $this->assertNull(calFeedResolveRedirect($b, ' '));
    }

    public function testCrudAndPrivacyOfStoredUrl(): void
    {
        $f = $this->feed('https://cal.example.org/private/token123.ics', ['poll_interval_minutes' => 30, 'include_in_freebusy' => false]);
        $this->assertSame('https://cal.example.org/…', $f['url_masked']);
        $this->assertSame(30, $f['poll_interval_minutes']);
        $this->assertFalse($f['include_in_freebusy']);
        $this->assertTrue($f['is_enabled']);
        $this->assertArrayNotHasKey('url_ciphertext', $f);
        $raw = $this->db->query('SELECT url_ciphertext FROM external_feeds')->fetchColumn();
        $this->assertStringNotContainsString('token123', (string)$raw);
        $this->assertSame('https://cal.example.org/private/token123.ics', calDecryptSecret($raw, $this->db));

        $u = calUpdateExternalFeed($f['id'], ['name' => 'Renamed', 'is_enabled' => false, 'include_in_freebusy' => true, 'poll_interval_minutes' => 60, 'url' => 'https://other.example.org/x.ics'], $this->db, $this->pubDns());
        $this->assertSame(['Renamed', false, true, 60, 'never'], [$u['name'], $u['is_enabled'], $u['include_in_freebusy'], $u['poll_interval_minutes'], $u['last_status']]);
        $this->assertSame($u, calUpdateExternalFeed($f['id'], [], $this->db));
        $this->assertCount(1, calListExternalFeeds($this->uid, $this->db));
        $this->assertCount(0, calListExternalFeeds($this->uid + 99, $this->db));
        $this->assertNull(calGetExternalFeed(999, $this->db));

        $actions = array_column(calListAuditLogs([], $this->db), 'action');
        $this->assertContains('external_feed.create', $actions);
        $this->assertContains('external_feed.update', $actions);

        $this->assertTrue(calDeleteExternalFeed($f['id'], $this->uid, $this->db));
        $this->assertFalse(calDeleteExternalFeed($f['id'], $this->uid, $this->db));
        $this->assertContains('external_feed.delete', array_column(calListAuditLogs([], $this->db), 'action'));
    }

    public function testCrudValidation(): void
    {
        $cases = [
            fn() => calCreateExternalFeed(999, ['name' => 'x', 'url' => 'https://a.example/'], $this->db, $this->pubDns()),
            fn() => calCreateExternalFeed($this->uid, ['name' => '', 'url' => 'https://a.example/'], $this->db, $this->pubDns()),
            fn() => calCreateExternalFeed($this->uid, ['name' => 'x', 'url' => 'https://a.example/', 'poll_interval_minutes' => 1], $this->db, $this->pubDns()),
            fn() => calCreateExternalFeed($this->uid, ['name' => 'x', 'url' => 'http://127.0.0.1/'], $this->db),
            fn() => calCreateExternalFeed($this->uid, ['name' => 'x'], $this->db),
            fn() => calUpdateExternalFeed(999, ['name' => 'x'], $this->db),
        ];
        $codes = [];
        foreach ($cases as $c) {
            try {
                $c();
                $this->fail('expected exception');
            } catch (\CalDomainException $e) {
                $codes[] = $e->status;
            }
        }
        $this->assertSame([404, 400, 400, 422, 422, 404], $codes);
        $f = $this->feed();
        try {
            calUpdateExternalFeed($f['id'], ['url' => 'file:///etc/passwd'], $this->db);
            $this->fail('expected');
        } catch (\CalDomainException $e) {
            $this->assertSame('feed.url_blocked', $e->errorCode);
        }
    }

    public function testSyncBusyOnlyPrivacyAndExpansion(): void
    {
        $f = $this->feed();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $fmt = static fn(string $m): string => $now->modify($m)->format('Ymd\THis\Z');
        $body = self::ics(implode("\r\n", [
            self::vevent('one@x', $fmt('+2 days'), $fmt('+2 days +1 hour')),
            self::vevent('transp@x', $fmt('+3 days'), $fmt('+3 days +1 hour'), 'TRANSP:TRANSPARENT'),
            self::vevent('cancel@x', $fmt('+4 days'), $fmt('+4 days +1 hour'), 'STATUS:CANCELLED'),
            self::vevent('old@x', $fmt('-90 days'), $fmt('-90 days +1 hour')),
            self::vevent('far@x', $fmt('+400 days'), $fmt('+400 days +1 hour')),
            self::vevent('daily@x', $fmt('+1 day'), $fmt('+1 day +30 minutes'), 'RRULE:FREQ=DAILY;COUNT=5'),
            self::vevent('daily@x', $fmt('+3 days +5 minutes'), $fmt('+3 days +65 minutes'), 'RECURRENCE-ID:' . $fmt('+3 days')),
            "BEGIN:VEVENT\r\nUID:bad@x\r\nSUMMARY:no start\r\nEND:VEVENT",
        ]));
        $calls = [];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 200, 'body' => $body, 'headers' => ['ETag' => '"v1"', 'Last-Modified' => 'Wed, 01 Jan 2025 00:00:00 GMT']]), $this->pubDns());
        $this->assertSame('ok', $r['status'], json_encode($r));
        // one + daily (5 occurrences; the 3rd day-occurrence is replaced by the override) + override = 1 + 4 + 1
        $this->assertSame(6, $r['blocks']);
        $this->assertSame('93.184.216.34', $calls[0]['ip']);

        $rows = $this->db->query('SELECT * FROM external_busy_blocks')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(6, $rows);
        $dump = json_encode($rows);
        foreach (['Secret', 'Top secret', 'Vault', 'bob@example.com', 'one@x'] as $leak) {
            $this->assertStringNotContainsString($leak, $dump);
        }
        $this->assertSame(['Busy'], array_values(array_unique(array_column($rows, 'summary'))));
        $feed = calGetExternalFeed($f['id'], $this->db);
        $this->assertSame(['ok', null, '"v1"'], [$feed['last_status'], $feed['last_error'], $feed['etag']]);
        $this->assertNotNull($feed['last_synced_at']);

        // overlap query + freebusy filter + other user isolation
        $this->assertCount(6, calListExternalBusyBlocks($this->uid, $now->format('Y-m-d\TH:i:s\Z'), $now->modify('+10 days')->format('Y-m-d\TH:i:s\Z'), false, $this->db));
        $this->assertCount(0, calListExternalBusyBlocks($this->uid, $now->modify('+20 days')->format('Y-m-d\TH:i:s\Z'), $now->modify('+30 days')->format('Y-m-d\TH:i:s\Z'), false, $this->db));
        $this->assertCount(0, calListExternalBusyBlocks($this->uid + 1, $now->format('Y-m-d\TH:i:s\Z'), $now->modify('+10 days')->format('Y-m-d\TH:i:s\Z'), false, $this->db));
        calUpdateExternalFeed($f['id'], ['include_in_freebusy' => false], $this->db);
        $this->assertCount(0, calListExternalBusyBlocks($this->uid, '2000-01-01T00:00:00Z', '2100-01-01T00:00:00Z', true, $this->db));
        $this->assertGreaterThan(0, count(calListExternalBusyBlocks($this->uid, '2000-01-01T00:00:00Z', '2100-01-01T00:00:00Z', false, $this->db)));
        calUpdateExternalFeed($f['id'], ['is_enabled' => false], $this->db);
        $this->assertCount(0, calListExternalBusyBlocks($this->uid, '2000-01-01T00:00:00Z', '2100-01-01T00:00:00Z', false, $this->db));
        calUpdateExternalFeed($f['id'], ['is_enabled' => true], $this->db);

        // replace is atomic/complete: a smaller feed leaves only its own rows
        $body2 = self::ics(self::vevent('only@x', $fmt('+5 days'), $fmt('+5 days +1 hour')));
        $this->assertSame(1, calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 200, 'body' => $body2]), $this->pubDns())['blocks']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM external_busy_blocks')->fetchColumn());
        $this->assertNull(calGetExternalFeed($f['id'], $this->db)['etag']);

        // cascade on delete
        calDeleteExternalFeed($f['id'], $this->uid, $this->db);
        $this->assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM external_busy_blocks')->fetchColumn());
    }

    public function testBadRruleSkipsEventNotFeed(): void
    {
        $f = $this->feed();
        $body = self::ics(self::vevent('r@x', '20300101T100000Z', '20300101T110000Z', 'RRULE:FREQ=BOGUS')
            . "\r\n" . self::vevent('ok@x', gmdate('Ymd\THis\Z', time() + 86400), gmdate('Ymd\THis\Z', time() + 90000)));
        $calls = [];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 200, 'body' => $body]), $this->pubDns());
        $this->assertSame([ 'ok', 1], [$r['status'], $r['blocks']]);
    }

    public function testBlockCapTruncates(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $e = self::vevent('m@x', $now->modify('+1 day')->format('Ymd\THis\Z'), $now->modify('+1 day +1 minute')->format('Ymd\THis\Z'), 'RRULE:FREQ=DAILY');
        $evs = [];
        for ($i = 0; $i < 130; $i++) {
            $evs[] = str_replace('m@x', "m$i@x", $e);
        }
        $busy = calFeedExtractBusy(self::ics(implode("\r\n", $evs)), $now);
        $this->assertLessThanOrEqual(CAL_FEED_MAX_BLOCKS, count($busy));
        $this->assertSame(CAL_FEED_MAX_BLOCKS, count($busy));
    }

    public function testConditional304AndErrors(): void
    {
        $f = $this->feed();
        $calls = [];
        $body = self::ics(self::vevent('a@x', gmdate('Ymd\THis\Z', time() + 86400), gmdate('Ymd\THis\Z', time() + 90000)));
        $fx = self::fetcher(
            $calls,
            ['status' => 200, 'body' => $body, 'headers' => ['ETag' => '"abc"', 'Last-Modified' => 'Mon, 01 Jan 2024 00:00:00 GMT']],
            ['status' => 304],
            ['status' => 500],
            ['status' => 200, 'body' => 'not calendar data'],
            new \RuntimeException('connection reset'),
        );
        $this->assertSame('ok', calSyncExternalFeed($f['id'], $this->db, $fx, $this->pubDns())['status']);
        $before = calGetExternalFeed($f['id'], $this->db);

        sleep(1);
        $r = calSyncExternalFeed($f['id'], $this->db, $fx, $this->pubDns());
        $this->assertSame(['not_modified', 304, 0], [$r['status'], $r['http_status'], $r['blocks']]);
        $this->assertSame('"abc"', $calls[1]['headers']['If-None-Match']);
        $this->assertSame('Mon, 01 Jan 2024 00:00:00 GMT', $calls[1]['headers']['If-Modified-Since']);
        $after = calGetExternalFeed($f['id'], $this->db);
        $this->assertGreaterThan($before['last_synced_at'], $after['last_synced_at']);
        $this->assertSame('"abc"', $after['etag']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM external_busy_blocks')->fetchColumn(), '304 must not touch blocks');

        $r = calSyncExternalFeed($f['id'], $this->db, $fx, $this->pubDns());
        $this->assertSame(['error', 500, 'HTTP 500'], [$r['status'], $r['http_status'], $r['error']]);
        $err = calGetExternalFeed($f['id'], $this->db);
        $this->assertSame(['error', 'HTTP 500'], [$err['last_status'], $err['last_error']]);
        $this->assertSame($after['last_synced_at'], $err['last_synced_at']);
        $this->assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM external_busy_blocks')->fetchColumn(), 'errors keep the previous blocks');

        $this->assertStringContainsString('iCalendar', calSyncExternalFeed($f['id'], $this->db, $fx, $this->pubDns())['error']);
        $this->assertSame('connection reset', calSyncExternalFeed($f['id'], $this->db, $fx, $this->pubDns())['error']);
        $this->assertSame('error', calGetExternalFeed($f['id'], $this->db)['last_status']);
        $this->assertArrayNotHasKey('If-None-Match', $calls[4]['headers'], 'no validators after a failed sync');

        $this->expectException(\CalDomainException::class);
        calSyncExternalFeed(999, $this->db);
    }

    public function testUndecryptableUrlRecordsError(): void
    {
        $f = $this->feed();
        $this->db->exec("UPDATE external_feeds SET url_ciphertext = 'garbage'");
        $calls = [];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls), $this->pubDns());
        $this->assertSame('error', $r['status']);
        $this->assertSame([], $calls);
    }

    public function testSsrfBlockedAtSyncAndOnEveryRedirectHop(): void
    {
        $f = $this->feed();
        $calls = [];
        // DNS rebinding after create: host now resolves privately -> never fetched
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls), static fn() => ['10.0.0.5']);
        $this->assertSame('error', $r['status']);
        $this->assertStringStartsWith('Blocked:', $r['error']);
        $this->assertSame([], $calls);

        foreach (['http://127.0.0.1/x.ics', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/x', 'file:///etc/passwd', 'gopher://x/'] as $target) {
            $calls = [];
            $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 302, 'headers' => ['Location' => $target]]), $this->pubDns());
            $this->assertSame('error', $r['status'], $target);
            $this->assertStringStartsWith('Blocked:', (string)$r['error'], $target);
            $this->assertCount(1, $calls, 'only the first, public hop may be fetched: ' . $target);
        }
        // redirect whose host is public by name but resolves privately on the 2nd hop
        $calls = [];
        $dns = static fn(string $h): array => $h === 'cal.example.org' ? ['93.184.216.34'] : ['192.168.0.9'];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 301, 'headers' => ['Location' => 'http://rebind.example/a.ics']]), $dns);
        $this->assertStringStartsWith('Blocked:', (string)$r['error']);
    }

    public function testRedirectFollowedWithinLimitAndLimitEnforced(): void
    {
        $f = $this->feed();
        $now = gmdate('Ymd\THis\Z', time() + 86400);
        $body = self::ics(self::vevent('a@x', $now, gmdate('Ymd\THis\Z', time() + 90000)));
        $calls = [];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher(
            $calls,
            ['status' => 302, 'headers' => ['Location' => '/b.ics']],
            ['status' => 307, 'headers' => ['Location' => 'https://cdn.example.org/c.ics']],
            ['status' => 308, 'headers' => ['Location' => 'https://cdn.example.org/d.ics']],
            ['status' => 200, 'body' => $body],
        ), $this->pubDns());
        $this->assertSame('ok', $r['status'], json_encode($r));
        $this->assertSame('https://cal.example.org/b.ics', $calls[1]['url']);
        $this->assertSame('https://cdn.example.org/d.ics', $calls[3]['url']);

        $calls = [];
        $loop = ['status' => 302, 'headers' => ['Location' => '/again']];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, $loop, $loop, $loop, $loop, $loop), $this->pubDns());
        $this->assertStringContainsString('Too many redirects', (string)$r['error']);
        $this->assertCount(4, $calls);

        $calls = [];
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 302]), $this->pubDns());
        $this->assertStringContainsString('Location', (string)$r['error']);
    }

    public function testOversizeBodyRejected(): void
    {
        $f = $this->feed();
        $calls = [];
        $big = self::ics(str_repeat('X-PAD:' . str_repeat('a', 60) . "\r\n", 1)) . str_repeat('a', CAL_FEED_MAX_BYTES);
        $r = calSyncExternalFeed($f['id'], $this->db, self::fetcher($calls, ['status' => 200, 'body' => $big]), $this->pubDns());
        $this->assertSame('error', $r['status']);
        $this->assertStringContainsString('size limit', (string)$r['error']);
        $this->assertSame(5242880, CAL_FEED_MAX_BYTES);
    }

    public function testPollDue(): void
    {
        $a = $this->feed('https://a.example.org/a.ics', ['poll_interval_minutes' => 15]);
        $b = $this->feed('https://b.example.org/b.ics');
        $c = $this->feed('https://c.example.org/c.ics', ['is_enabled' => false]);
        $body = self::ics(self::vevent('a@x', gmdate('Ymd\THis\Z', time() + 86400), gmdate('Ymd\THis\Z', time() + 90000)));
        $calls = [];
        $mk = fn(array ...$r) => self::fetcher($calls, ...$r);

        $s = calPollDueExternalFeeds($this->db, false, $mk(['status' => 200, 'body' => $body], ['status' => 500]), $this->pubDns());
        $this->assertSame([2, 1, 0, 1], [$s['checked'], $s['synced'], $s['not_modified'], $s['errors']]);

        // nothing due right after (healthy feed within interval; failed feed backing off)
        $s = calPollDueExternalFeeds($this->db, false, $mk(), $this->pubDns());
        $this->assertSame(0, $s['checked']);

        // force bypasses schedule but not is_active; 304 path counted
        $s = calPollDueExternalFeeds($this->db, true, $mk(['status' => 304], ['status' => 304]), $this->pubDns());
        $this->assertSame([2, 0, 2, 0], [$s['checked'], $s['synced'], $s['not_modified'], $s['errors']]);

        // age the feeds past their interval
        $old = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
        $this->db->exec("UPDATE external_feeds SET last_synced_at = '$old', updated_at = '$old'");
        $s = calPollDueExternalFeeds($this->db, false, $mk(['status' => 304], ['status' => 304]), $this->pubDns());
        $this->assertSame(2, $s['checked']);

        // --feed-id filter
        $s = calPollDueExternalFeeds($this->db, true, $mk(['status' => 304]), $this->pubDns(), $b['id']);
        $this->assertSame(1, $s['checked']);
        $this->assertSame($b['id'], $s['results'][0]['feed_id']);
        $this->assertSame('never', calGetExternalFeed($c['id'], $this->db)['last_status']);
        $this->assertNotNull($a);
    }

    // ---- real cURL fetcher against a local php -S (the fetcher itself is hop-only; the guard lives above it) ----

    private function startServer(): string
    {
        $router = $this->tmpDir . '/router.php';
        file_put_contents($router, <<<'PHP'
<?php
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($p === '/ok.ics') { header('ETag: "e1"'); header('Content-Type: text/calendar'); echo "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n"; return; }
if ($p === '/nm.ics') { if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === '"e1"') { http_response_code(304); return; } echo 'x'; return; }
if ($p === '/redir') { header('Location: http://127.0.0.1:1/', true, 302); return; }
if ($p === '/big') { for ($i = 0; $i < 7; $i++) { echo str_repeat('a', 1024 * 1024); } return; }
if ($p === '/host') { echo $_SERVER['HTTP_HOST']; return; }
http_response_code(404);
PHP);
        $port = random_int(40001, 60000);
        $this->srv = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", $router]);
        $this->srv->start();
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $s = @fsockopen('127.0.0.1', $port);
            if ($s) {
                fclose($s);
                return (string)$port;
            }
            usleep(100000);
        }
        $this->fail('server did not start');
    }

    public function testCurlFetcherHopSemantics(): void
    {
        $port = $this->startServer();
        $r = calFeedCurlFetch("http://127.0.0.1:$port/ok.ics", ['Accept' => 'text/calendar'], null);
        $this->assertSame([200, '"e1"'], [$r['status'], $r['headers']['etag']]);
        $this->assertStringContainsString('BEGIN:VCALENDAR', $r['body']);

        $this->assertSame(304, calFeedCurlFetch("http://127.0.0.1:$port/nm.ics", ['If-None-Match' => '"e1"'], null)['status']);
        $this->assertSame(404, calFeedCurlFetch("http://127.0.0.1:$port/nope", [], null)['status']);

        // redirects are surfaced, never followed by cURL
        $r = calFeedCurlFetch("http://127.0.0.1:$port/redir", [], null);
        $this->assertSame([302, 'http://127.0.0.1:1/'], [$r['status'], $r['headers']['location']]);

        // pinned IP: name never resolved through DNS
        $r = calFeedCurlFetch("http://pinned.invalid:$port/host", [], '127.0.0.1');
        $this->assertSame("pinned.invalid:$port", $r['body']);

        try {
            calFeedCurlFetch("http://127.0.0.1:$port/big", [], null);
            $this->fail('expected oversize');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('size limit', $e->getMessage());
        }
        try {
            calFeedCurlFetch('http://127.0.0.1:1/', [], null, ['connect_timeout' => 1]);
            $this->fail('expected failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Fetch failed', $e->getMessage());
        }
    }

    public function testRealSsrfBlocksThroughDefaultFetchPath(): void
    {
        $port = $this->startServer();
        $f = $this->feed();
        // Default fetcher + default resolver, but the stored URL is rewritten to loopback (rebinding / legacy row):
        foreach (["http://127.0.0.1:$port/ok.ics", 'http://169.254.169.254/', 'http://[::1]/', 'file:///etc/passwd'] as $u) {
            $this->db->prepare('UPDATE external_feeds SET url_ciphertext = :c')->execute([':c' => calEncryptSecret($u, $this->db)]);
            $r = calSyncExternalFeed($f['id'], $this->db);
            $this->assertSame('error', $r['status'], $u);
            $this->assertStringStartsWith('Blocked:', (string)$r['error'], $u);
        }
        // redirect from an allowed hop into loopback is caught by the manual loop (hop 1 validated)
        $calls = [];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Blocked');
        calFeedFetch('https://cal.example.org/', [], self::fetcher($calls, ['status' => 302, 'headers' => ['Location' => "http://127.0.0.1:$port/ok.ics"]]), $this->pubDns());
    }

    public function testCliPoller(): void
    {
        $db = $this->tmpDir . '/cli-poll.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['CALENDAR_DB_PATH' => $db]);
        $this->assertSame(0, $code);
        $run = function (array $args) use ($db): array {
            $p = new Process([PHP_BINARY, __DIR__ . '/../../../tools/poll-feeds.php', ...$args], null, ['CALENDAR_DB_PATH' => $db, 'CALENDAR_CRYPTO_KEY' => 'k']);
            $p->run();
            return [$p->getExitCode(), json_decode(trim($p->getOutput()), true)];
        };
        [$c, $j] = $run([]);
        $this->assertSame(0, $c);
        $this->assertSame([0, true], [$j['checked'], $j['ok']]);
        [$c, $j] = $run(['--force', '--feed-id=5']);
        $this->assertSame([0, 0], [$c, $j['checked']]);
    }
}
