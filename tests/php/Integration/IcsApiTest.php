<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class IcsApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $aliceKey = '';
    private string $bobKey = '';
    private string $csrf = '';
    private CookieJar $jar;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['CALENDAR_DB_PATH' => $db]);
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['CALENDAR_DB_PATH' => $db, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key']
        );
        $this->server->start();
        $deadline = microtime(true) + 5;
        $up = false;
        while (!$up && microtime(true) < $deadline) {
            try {
                $this->client()->get('/api/health.php');
                $up = true;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->assertTrue($up, 'server did not start');

        $this->jar = new CookieJar();
        $c = $this->client($this->jar);
        $this->csrf = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]))['data']['csrf_token'];
        $h = ['X-CSRF-Token' => $this->csrf];
        foreach (['alice', 'bob'] as $u) {
            $id = $this->j($c->post('/api/create-user.php', ['json' => ['username' => $u, 'email' => "$u@example.com", 'password' => 'correct-horse'], 'headers' => $h]))['data']['user']['id'];
            $key = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => $u, 'user_id' => $id], 'headers' => $h]))['data']['api_key']['api_key'];
            $u === 'alice' ? $this->aliceKey = $key : $this->bobKey = $key;
        }
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 15, 'cookies' => $jar ?? false]);
    }

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body: ' . $res->getBody());
        return $d;
    }

    private function api(string $key, string $method, string $path, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        $opts[$method === 'GET' ? 'query' : 'json'] = $data;
        $res = $this->client()->request($method, '/api/' . $path, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function newCalendar(string $key = ''): array
    {
        [$s, $b] = $this->api($key ?: $this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'Work', 'timezone' => 'America/Chicago']);
        $this->assertSame(201, $s);
        return $b['data']['calendar'];
    }

    private const ICS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Other//EN\r\nBEGIN:VEVENT\r\nUID:ext-1@other\r\nSUMMARY:Imported\\, thing\r\n"
        . "DTSTART;TZID=America/Chicago:20260310T100000\r\nDTEND;TZID=America/Chicago:20260310T110000\r\nBEGIN:VALARM\r\nACTION:DISPLAY\r\nDESCRIPTION:x\r\nTRIGGER:-PT5M\r\nEND:VALARM\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";

    public function testImportJsonMultipartAndPermissions(): void
    {
        $cal = $this->newCalendar();
        [$s, $b] = $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id'], 'ics' => self::ICS]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(1, $b['data']['created']);
        $this->assertSame('Imported, thing', $this->api($this->aliceKey, 'GET', 'get-event.php', ['id' => $b['data']['events'][0]['id']])[1]['data']['event']['title']);

        // idempotent via multipart upload
        $res = $this->client()->post('/api/import-ics.php', [
            'headers' => ['X-API-Key' => $this->aliceKey],
            'multipart' => [['name' => 'calendar_id', 'contents' => (string)$cal['id']], ['name' => 'file', 'contents' => self::ICS, 'filename' => 'a.ics']],
        ]);
        $b = $this->j($res);
        $this->assertSame(200, $res->getStatusCode(), json_encode($b));
        $this->assertSame([0, 0, 1], [$b['data']['created'], $b['data']['updated'], $b['data']['skipped']]);

        // validation / auth
        $this->assertSame(400, $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id']])[0]);
        $this->assertSame(400, $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id'], 'ics' => 'nope'])[0]);
        $this->assertSame(404, $this->api($this->bobKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id'], 'ics' => self::ICS])[0]);
        $this->assertSame(404, $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => 99999, 'ics' => self::ICS])[0]);
        $this->assertSame(401, $this->client()->post('/api/import-ics.php', ['json' => []])->getStatusCode());
        $this->assertSame(405, $this->client()->get('/api/import-ics.php', ['headers' => ['X-API-Key' => $this->aliceKey]])->getStatusCode());
        $bad = $this->client()->post('/api/import-ics.php', ['headers' => ['X-API-Key' => $this->aliceKey], 'multipart' => [['name' => 'calendar_id', 'contents' => (string)$cal['id']]]]);
        $this->assertSame(400, $bad->getStatusCode());
    }

    public function testImportWithSessionRequiresCsrf(): void
    {
        $cal = $this->newCalendar();
        $c = $this->client($this->jar); // admin session
        $r = $c->post('/api/import-ics.php', ['json' => ['calendar_id' => $cal['id'], 'ics' => self::ICS]]);
        $this->assertSame(403, $r->getStatusCode());
        $r = $c->post('/api/import-ics.php', ['json' => ['calendar_id' => $cal['id'], 'ics' => self::ICS], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->assertSame(200, $r->getStatusCode(), (string)$r->getBody());
    }

    public function testExportEndpoint(): void
    {
        $cal = $this->newCalendar();
        $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id'], 'ics' => self::ICS]);
        $c = $this->client();
        $h = ['headers' => ['X-API-Key' => $this->aliceKey]];

        $res = $c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id']]]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('text/calendar; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="work.ics"', $res->getHeaderLine('Content-Disposition'));
        $body = (string)$res->getBody();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $body);
        $this->assertStringContainsString('SUMMARY:Imported\\, thing', $body);
        $this->assertStringContainsString('UID:ext-1@other', $body);

        $j = $this->j($c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id'], 'format' => 'json']]));
        $this->assertSame($body, $j['data']['ics']);

        $eid = $this->api($this->aliceKey, 'GET', 'list-events.php', ['calendar_id' => $cal['id'], 'start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-04-01T00:00:00Z'])[1]['data']['events'][0]['id'];
        $res = $c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id'], 'event_id' => $eid]]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('filename="event-' . $eid . '.ics"', $res->getHeaderLine('Content-Disposition'));

        $out = $c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id'], 'start_utc' => '2027-01-01T00:00:00Z', 'end_utc' => '2027-02-01T00:00:00Z']]);
        $this->assertStringNotContainsString('BEGIN:VEVENT', (string)$out->getBody());
        $this->assertSame(400, $c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id'], 'start_utc' => 'garbage']])->getStatusCode());
        $this->assertSame(404, $c->get('/api/export-ics.php', $h + ['query' => ['calendar_id' => $cal['id'], 'event_id' => 99999]])->getStatusCode());
        $this->assertSame(404, $c->get('/api/export-ics.php', ['headers' => ['X-API-Key' => $this->bobKey], 'query' => ['calendar_id' => $cal['id']]])->getStatusCode());
        $this->assertSame(401, $c->get('/api/export-ics.php', ['query' => ['calendar_id' => $cal['id']]])->getStatusCode());
        $this->assertSame(405, $c->post('/api/export-ics.php', $h)->getStatusCode());
    }

    public function testPrivateFeed(): void
    {
        $cal = $this->newCalendar();
        $this->api($this->aliceKey, 'POST', 'import-ics.php', ['calendar_id' => $cal['id'], 'ics' => self::ICS]);
        $this->api($this->aliceKey, 'POST', 'create-event.php', ['calendar_id' => $cal['id'], 'title' => 'Hold', 'status' => 'tentative',
            'start_utc' => '2026-03-11T15:00:00Z', 'end_utc' => '2026-03-11T16:00:00Z']);
        $token = $cal['feed_token'];
        $c = $this->client();

        $res = $c->get('/feed.php', ['query' => ['token' => $token]]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('text/calendar; charset=utf-8', $res->getHeaderLine('Content-Type'));
        $this->assertSame('inline; filename="work.ics"', $res->getHeaderLine('Content-Disposition'));
        $this->assertSame('private, max-age=300', $res->getHeaderLine('Cache-Control'));
        $body = (string)$res->getBody();
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\n", $body);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $body);
        $this->assertStringContainsString('STATUS:TENTATIVE', $body);
        $this->assertStringContainsString('SUMMARY:Imported', $body);
        $etag = $res->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);

        $nm = $c->get('/feed.php', ['query' => ['token' => $token], 'headers' => ['If-None-Match' => $etag]]);
        $this->assertSame(304, $nm->getStatusCode());
        $this->assertSame('', (string)$nm->getBody());
        $this->assertSame(200, $c->get('/feed.php', ['query' => ['token' => $token, 'confirmed_only' => 1], 'headers' => ['If-None-Match' => $etag]])->getStatusCode());

        foreach ([[], ['token' => 'deadbeef'], ['token' => str_repeat('0', 48)], ['token' => "../../etc/passwd"]] as $q) {
            $r = $c->get('/feed.php', ['query' => $q]);
            $this->assertSame(404, $r->getStatusCode());
            $this->assertStringNotContainsString('BEGIN:VCALENDAR', (string)$r->getBody());
        }
        $this->assertSame(405, $c->post('/feed.php', ['query' => ['token' => $token]])->getStatusCode());

        // rotate -> old token dead, new token live
        [$s, $b] = $this->api($this->aliceKey, 'POST', 'update-calendar.php', ['id' => $cal['id'], 'rotate_feed_token' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $new = $b['data']['calendar']['feed_token'];
        $this->assertNotSame($token, $new);
        $this->assertSame(404, $c->get('/feed.php', ['query' => ['token' => $token]])->getStatusCode());
        $this->assertSame(200, $c->get('/feed.php', ['query' => ['token' => $new]])->getStatusCode());

        // archived calendar -> 404
        $spare = $this->api($this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'Spare', 'is_default' => true]);
        $this->assertSame(201, $spare[0]);
        $this->assertSame(200, $this->api($this->aliceKey, 'POST', 'delete-calendar.php', ['id' => $cal['id']])[0]);
        $this->assertSame(404, $c->get('/feed.php', ['query' => ['token' => $new]])->getStatusCode());
    }
}
