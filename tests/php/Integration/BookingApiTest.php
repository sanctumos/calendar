<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class BookingApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $aliceKey = '';
    private string $bobKey = '';
    private string $agentKey = '';
    private int $calId = 0;
    private string $slotStart = '';

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['CALENDAR_DB_PATH' => $dbPath]);
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['CALENDAR_DB_PATH' => $dbPath, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key']
        );
        $this->server->start();
        $probe = new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 5]);
        $deadline = microtime(true) + 5;
        $up = false;
        while (!$up && microtime(true) < $deadline) {
            try {
                $probe->get('/api/health.php');
                $up = true;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->assertTrue($up, 'server did not start');

        $c = $this->client(new CookieJar());
        $csrf = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]))['data']['csrf_token'];
        $h = ['X-CSRF-Token' => $csrf];
        foreach (['alice' => 'human', 'bob' => 'human', 'agent' => 'agent'] as $u => $type) {
            $r = $this->j($c->post('/api/create-user.php', ['json' => [
                'username' => $u, 'email' => "$u-private@example.com", 'password' => 'correct-horse', 'account_type' => $type, 'timezone' => 'America/Chicago',
            ], 'headers' => $h]));
            $key = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => $u, 'user_id' => $r['data']['user']['id']], 'headers' => $h]))['data']['api_key']['api_key'];
            match ($u) {
                'alice' => $this->aliceKey = $key,
                'bob' => $this->bobKey = $key,
                default => $this->agentKey = $key,
            };
        }
        [, $b] = $this->call($this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'Work']);
        $this->calId = $b['data']['calendar']['id'];
        // next Tuesday, at least 3 days out, 16:00Z (10:00/11:00 Chicago)
        $d = new \DateTimeImmutable('+3 days', new \DateTimeZone('UTC'));
        while ($d->format('N') !== '2') {
            $d = $d->modify('+1 day');
        }
        $this->slotStart = $d->format('Y-m-d') . 'T16:00:00Z';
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

    /** @return array{0:int,1:array} */
    private function call(string $key, string $method, string $path, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        $opts[$method === 'GET' ? 'query' : 'json'] = $data;
        $res = $this->client()->request($method, '/api/' . $path, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function mkType(array $extra = []): array
    {
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-booking-type.php', array_merge([
            'slug' => 'intro', 'title' => 'Intro', 'calendar_id' => $this->calId, 'duration_minutes' => 30,
            'min_notice_minutes' => 0, 'max_advance_days' => 30,
        ], $extra));
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['booking_type'];
    }

    private function bookBody(array $extra = []): array
    {
        return array_merge(['slug' => 'intro', 'start_utc' => $this->slotStart, 'guest_name' => 'Gina', 'guest_email' => 'gina@example.com', 'guest_timezone' => 'Europe/Berlin'], $extra);
    }

    public function testAuthenticatedCrud(): void
    {
        $res = $this->client()->get('/api/list-booking-types.php');
        $this->assertSame(401, $res->getStatusCode());

        $bt = $this->mkType(['description' => 'hi', 'questions_json' => [['id' => 'topic', 'label' => 'Topic']]]);
        $this->assertSame('intro', $bt['slug']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-booking-type.php', ['slug' => 'intro', 'title' => 'Dup', 'calendar_id' => $this->calId]);
        $this->assertSame(409, $s);
        $this->assertSame('booking.slug_taken', $b['error_object']['code']);
        [$s] = $this->call($this->aliceKey, 'POST', 'create-booking-type.php', ['slug' => 'X', 'title' => 'Bad', 'calendar_id' => $this->calId]);
        $this->assertSame(400, $s);

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-booking-types.php');
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['booking_types']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'update-booking-type.php', ['id' => $bt['id'], 'title' => 'Intro 2', 'requires_approval' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('Intro 2', $b['data']['booking_type']['title']);
        $this->assertTrue($b['data']['booking_type']['requires_approval']);

        // other user and agent are locked out
        [$s] = $this->call($this->bobKey, 'POST', 'update-booking-type.php', ['id' => $bt['id'], 'title' => 'pwn']);
        $this->assertSame(403, $s);
        [$s] = $this->call($this->bobKey, 'GET', 'list-booking-types.php', ['owner_user_id' => 1]);
        $this->assertSame(403, $s);
        [$s] = $this->call($this->agentKey, 'GET', 'list-booking-types.php');
        $this->assertSame(403, $s);
        [$s] = $this->call($this->bobKey, 'POST', 'delete-booking-type.php', ['id' => $bt['id']]);
        $this->assertSame(403, $s);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-booking-type.php', ['id' => $bt['id']]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['deleted']);
        [$s] = $this->call($this->aliceKey, 'POST', 'delete-booking-type.php', ['id' => $bt['id']]);
        $this->assertSame(404, $s);
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-booking-types.php', ['include_inactive' => 'false']);
        $this->assertSame([], $b['data']['booking_types']);
    }

    public function testPublicInfoAndSlotsNeedNoAuthAndLeakNothing(): void
    {
        $this->mkType(['description' => 'Public desc']);
        $c = $this->client();
        $res = $c->get('/api/public-booking-info.php', ['query' => ['slug' => 'intro']]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('', $res->getHeaderLine('Access-Control-Allow-Origin'));
        $body = (string)$res->getBody();
        $this->assertStringNotContainsString('private@example.com', $body);
        $this->assertStringNotContainsString('owner_user_id', $body);
        $info = json_decode($body, true)['data']['booking'];
        $this->assertSame('Intro', $info['title']);
        $this->assertSame('alice', $info['host']['username']);

        $this->assertSame(404, $c->get('/api/public-booking-info.php', ['query' => ['slug' => 'nope-nope']])->getStatusCode());
        $this->assertSame(405, $c->post('/api/public-booking-info.php', ['query' => ['slug' => 'intro']])->getStatusCode());

        $day = substr($this->slotStart, 0, 10);
        $res = $c->get('/api/public-booking-slots.php', ['query' => [
            'slug' => 'intro', 'start_utc' => $day . 'T00:00:00Z', 'end_utc' => $day . 'T23:59:59Z', 'timezone' => 'Asia/Tokyo',
        ]]);
        $this->assertSame(200, $res->getStatusCode());
        $d = json_decode((string)$res->getBody(), true)['data'];
        $this->assertSame('Asia/Tokyo', $d['visitor_timezone']);
        $this->assertContains($this->slotStart, array_column($d['slots'], 'start_utc'));
        $this->assertStringEndsWith('+09:00', $d['slots'][0]['guest_start']);

        $bad = $c->get('/api/public-booking-slots.php', ['query' => ['slug' => 'intro', 'start_utc' => 'garbage', 'end_utc' => 'trash']]);
        $this->assertSame(400, $bad->getStatusCode());
    }

    public function testPublicBookThenDoubleBookReturns409WithNearestSlots(): void
    {
        $this->mkType();
        $c = $this->client();
        $res = $c->post('/api/public-book.php', ['json' => $this->bookBody()]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $d = json_decode((string)$res->getBody(), true)['data'];
        $this->assertSame('confirmed', $d['booking']['status']);
        $this->assertNull($d['proposal']);
        $this->assertStringStartsWith('BEGIN:VCALENDAR', $d['ics']);
        $this->assertStringContainsString('END:VCALENDAR', $d['ics']);
        $this->assertStringEndsWith('.ics', $d['ics_filename']);
        $this->assertStringNotContainsString('private@example.com', (string)$res->getBody());

        $res = $c->post('/api/public-book.php', ['json' => $this->bookBody(['guest_email' => 'second@example.com'])]);
        $this->assertSame(409, $res->getStatusCode());
        $e = json_decode((string)$res->getBody(), true);
        $this->assertSame('booking.slot_taken', $e['error_object']['code']);
        $this->assertNotEmpty($e['nearest_slots']);
        $this->assertLessThanOrEqual(5, count($e['nearest_slots']));
        $this->assertNotContains($this->slotStart, array_column($e['nearest_slots'], 'start_utc'));
    }

    public function testApprovalBookingAndHoneypot(): void
    {
        $this->mkType(['requires_approval' => true]);
        $c = $this->client();
        $res = $c->post('/api/public-book.php', ['json' => $this->bookBody(['website' => 'http://spam.example'])]);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('booking.spam_rejected', json_decode((string)$res->getBody(), true)['error_object']['code']);

        $res = $c->post('/api/public-book.php', ['json' => $this->bookBody()]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $d = json_decode((string)$res->getBody(), true)['data'];
        $this->assertSame('pending_approval', $d['booking']['status']);
        $this->assertSame('pending', $d['proposal']['status']);
        $this->assertStringContainsString('STATUS:TENTATIVE', $d['ics']);

        $this->assertSame(400, $c->post('/api/public-book.php', ['body' => '{bad', 'headers' => ['Content-Type' => 'application/json']])->getStatusCode());
        $this->assertSame(405, $c->get('/api/public-book.php')->getStatusCode());
    }

    public function testRapidBurstGets429WithRetryAfter(): void
    {
        $this->mkType();
        $c = $this->client();
        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $c->post('/api/public-book.php', ['json' => $this->bookBody(['guest_email' => 'invalid'])]);
            if ($i < 10) {
                $this->assertSame(400, $last->getStatusCode());
            }
        }
        $this->assertSame(429, $last->getStatusCode());
        $this->assertGreaterThan(0, (int)$last->getHeaderLine('Retry-After'));
        $this->assertSame('rate_limit.exceeded', json_decode((string)$last->getBody(), true)['error_object']['code']);
    }
}
