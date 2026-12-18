<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class EventsApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';
    private string $aliceKey = '';
    private string $bobKey = '';
    private int $aliceId = 0;

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['CALENDAR_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['CALENDAR_DB_PATH' => $this->dbPath, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key']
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

        $jar = new CookieJar();
        $c = $this->client($jar);
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $csrf = $this->j($res)['data']['csrf_token'];
        $h = ['X-CSRF-Token' => $csrf];
        $this->adminKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'a'], 'headers' => $h]))['data']['api_key']['api_key'];
        foreach (['alice', 'bob'] as $u) {
            $r = $this->j($c->post('/api/create-user.php', ['json' => ['username' => $u, 'email' => "$u@example.com", 'password' => 'correct-horse'], 'headers' => $h]));
            $id = $r['data']['user']['id'];
            $key = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => $u, 'user_id' => $id], 'headers' => $h]))['data']['api_key']['api_key'];
            if ($u === 'alice') {
                $this->aliceKey = $key;
                $this->aliceId = $id;
            } else {
                $this->bobKey = $key;
            }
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

    /** @return array{0:int,1:array} */
    private function call(string $key, string $method, string $path, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        if ($method === 'GET') {
            $opts['query'] = $data;
        } else {
            $opts['json'] = $data;
        }
        $res = $this->client()->request($method, '/api/' . $path, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function newCalendar(string $key, array $extra = []): array
    {
        [$s, $b] = $this->call($key, 'POST', 'create-calendar.php', array_merge(['name' => 'Work'], $extra));
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['calendar'];
    }

    private function newEvent(string $key, int $calId, array $extra = []): array
    {
        [$s, $b] = $this->call($key, 'POST', 'create-event.php', array_merge([
            'calendar_id' => $calId, 'title' => 'Sync', 'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z',
        ], $extra));
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['event'];
    }

    public function testAllEndpointsRequireAuthAndCorrectMethod(): void
    {
        $c = $this->client();
        foreach (['list-calendars', 'list-events', 'get-event', 'search-events'] as $ep) {
            $this->assertSame(401, $c->get("/api/$ep.php")->getStatusCode(), $ep);
        }
        foreach (['create-calendar', 'update-calendar', 'delete-calendar', 'create-event', 'update-event', 'delete-event'] as $ep) {
            $this->assertSame(401, $c->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
        }
        $this->assertSame(405, $c->post('/api/list-events.php', ['headers' => ['X-API-Key' => $this->aliceKey]])->getStatusCode());
        $this->assertSame(405, $c->get('/api/create-event.php', ['headers' => ['X-API-Key' => $this->aliceKey]])->getStatusCode());
    }

    public function testCalendarEndpointsLifecycleAndOwnership(): void
    {
        $cal = $this->newCalendar($this->aliceKey, ['name' => 'Projects', 'color' => '#112233']);
        $this->assertSame('projects', $cal['slug']);
        $this->assertSame(48, strlen($cal['feed_token']));
        $this->assertArrayNotHasKey('export_token_ciphertext', $cal);

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-calendars.php');
        $this->assertSame(200, $s);
        $names = array_column($b['data']['calendars'], 'name');
        $this->assertContains('Projects', $names);
        $this->assertContains('Personal', $names, 'seeded default calendar');

        // validation
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'x', 'color' => 'blue']);
        $this->assertSame([400, 'validation.invalid'], [$s, $b['error_object']['code']]);

        // update + rotation
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'update-calendar.php', ['id' => $cal['id'], 'name' => 'Proj 2', 'rotate_feed_token' => true, 'is_default' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertNotSame($cal['feed_token'], $b['data']['calendar']['feed_token']);
        $this->assertTrue($b['data']['calendar']['is_default']);

        // bob cannot see or touch alice's calendar
        foreach (['update-calendar.php', 'delete-calendar.php'] as $ep) {
            [$s, $b] = $this->call($this->bobKey, 'POST', $ep, ['id' => $cal['id'], 'name' => 'hijack']);
            $this->assertSame([404, 'calendar.not_found'], [$s, $b['error_object']['code']], $ep);
        }
        [, $b] = $this->call($this->bobKey, 'GET', 'list-calendars.php');
        $this->assertNotContains('Proj 2', array_column($b['data']['calendars'], 'name'));
        [$s] = $this->call($this->bobKey, 'GET', 'list-calendars.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [$s, $b] = $this->call($this->bobKey, 'POST', 'create-calendar.php', ['name' => 'x', 'owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);

        // admin can list alice's calendars and create on her behalf
        [$s, $b] = $this->call($this->adminKey, 'GET', 'list-calendars.php', ['owner_user_id' => $this->aliceId, 'include_archived' => '1']);
        $this->assertSame(200, $s);
        $this->assertContains('Proj 2', array_column($b['data']['calendars'], 'name'));
        [$s, $b] = $this->call($this->adminKey, 'POST', 'create-calendar.php', ['name' => 'By Admin', 'owner_user_id' => $this->aliceId]);
        $this->assertSame(201, $s);
        $this->assertSame($this->aliceId, $b['data']['calendar']['owner_user_id']);

        // delete: default refused until another default; non-default archives
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-calendar.php', ['id' => $b['data']['calendar']['id']]);
        $this->assertSame(200, $s);
        $this->assertNotNull($b['data']['calendar']['archived_at']);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-calendar.php', ['id' => 99999]);
        $this->assertSame(404, $s);
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-calendars.php');
        $this->assertNotContains('By Admin', array_column($b['data']['calendars'], 'name'));

        // audit trail written
        [, $a] = $this->call($this->adminKey, 'GET', 'list-audit-logs.php', ['entity_type' => 'calendar']);
        $actions = array_column($a['data']['audit_logs'] ?? $a['data']['logs'] ?? [], 'action');
        $this->assertContains('calendar.create', $actions);
        $this->assertContains('calendar.rotate_feed_token', $actions);
        $this->assertContains('calendar.archive', $actions);
    }

    public function testEventCrudSearchAndRangeListing(): void
    {
        $cal = $this->newCalendar($this->aliceKey);
        $e = $this->newEvent($this->aliceKey, $cal['id'], [
            'title' => 'Quarterly planning', 'location' => 'HQ', 'attendees' => [['email' => 'pat@example.com', 'name' => 'Pat']],
        ]);
        $this->assertSame(1, $e['version']);

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'get-event.php', ['id' => $e['id']]);
        $this->assertSame(200, $s);
        $this->assertSame('pat@example.com', $b['data']['event']['attendees'][0]['email']);
        [$s] = $this->call($this->bobKey, 'GET', 'get-event.php', ['id' => $e['id']]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->aliceKey, 'GET', 'get-event.php', ['id' => 99999]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->adminKey, 'GET', 'get-event.php', ['id' => $e['id']]);
        $this->assertSame(200, $s, 'admin may read any event');

        // validation + ownership on create
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-event.php', ['calendar_id' => $cal['id'], 'title' => 'x', 'start_utc' => '2026-03-09T16:00:00Z', 'end_utc' => '2026-03-09T15:00:00Z']);
        $this->assertSame([400, 'validation.invalid'], [$s, $b['error_object']['code']]);
        [$s] = $this->call($this->bobKey, 'POST', 'create-event.php', ['calendar_id' => $cal['id'], 'title' => 'x', 'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z']);
        $this->assertSame(404, $s);

        // update
        [$s, $b] = $this->call($this->aliceKey, 'PATCH', 'update-event.php', ['id' => $e['id'], 'title' => 'Planning v2', 'expected_version' => 1]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(2, $b['data']['event']['version']);
        [$s] = $this->call($this->bobKey, 'POST', 'update-event.php', ['id' => $e['id'], 'title' => 'nope']);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => 99999, 'title' => 'nope']);
        $this->assertSame(404, $s);
        $other = $this->newCalendar($this->bobKey, ['name' => 'Bobs']);
        [$s] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => $e['id'], 'calendar_id' => $other['id']]);
        $this->assertSame(404, $s, 'cannot move into a calendar you cannot write');

        // range list (GET params, csv calendar_ids)
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-events.php', [
            'start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z', 'calendar_ids' => (string)$cal['id'],
        ]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(['Planning v2'], array_column($b['data']['events'], 'title'));
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z']);
        $this->assertSame(400, $s);
        [, $b] = $this->call($this->bobKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z']);
        $this->assertSame([], $b['data']['events'], 'bob only sees his own');
        [$s] = $this->call($this->bobKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z', 'owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [, $b] = $this->call($this->adminKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z', 'owner_user_id' => $this->aliceId]);
        $this->assertCount(1, $b['data']['events']);
        [, $b] = $this->call($this->adminKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-03-31T00:00:00Z', 'all' => '1']);
        $this->assertCount(1, $b['data']['events']);

        // search
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'search-events.php', ['q' => 'pat@example']);
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['events']);
        [, $b] = $this->call($this->bobKey, 'GET', 'search-events.php', ['q' => 'planning']);
        $this->assertCount(0, $b['data']['events']);
        [$s] = $this->call($this->bobKey, 'GET', 'search-events.php', ['q' => 'planning', 'owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [, $b] = $this->call($this->adminKey, 'GET', 'search-events.php', ['q' => 'planning', 'owner_user_id' => $this->aliceId]);
        $this->assertCount(1, $b['data']['events']);
        [$s] = $this->call($this->aliceKey, 'GET', 'search-events.php', ['q' => '']);
        $this->assertSame(400, $s);

        // delete: soft then hard
        [$s] = $this->call($this->bobKey, 'POST', 'delete-event.php', ['id' => $e['id']]);
        $this->assertSame(404, $s);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-event.php', ['id' => $e['id']]);
        $this->assertSame(200, $s);
        $this->assertSame('cancelled', $b['data']['event']['status']);
        $this->assertFalse($b['data']['deleted']);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-event.php', ['id' => $e['id'], 'hard_delete' => true]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['deleted']);
        [$s] = $this->call($this->aliceKey, 'GET', 'get-event.php', ['id' => $e['id']]);
        $this->assertSame(404, $s);
    }

    public function testVersionConflictReturns409WithCurrentEvent(): void
    {
        $cal = $this->newCalendar($this->aliceKey);
        $e = $this->newEvent($this->aliceKey, $cal['id']);
        [$s] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => $e['id'], 'title' => 'First writer', 'expected_version' => 1]);
        $this->assertSame(200, $s);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => $e['id'], 'title' => 'Stale writer', 'expected_version' => 1]);
        $this->assertSame(409, $s);
        $this->assertFalse($b['success']);
        $this->assertSame('event.version_conflict', $b['error_object']['code']);
        $this->assertSame('First writer', $b['current_event']['title']);
        $this->assertSame(2, $b['current_event']['version']);
        $this->assertSame(2, $b['error_object']['details']['current_version']);

        // `version` alias also locks; retry with the fresh version succeeds
        [$s] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => $e['id'], 'title' => 'x', 'version' => 1]);
        $this->assertSame(409, $s);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'update-event.php', ['id' => $e['id'], 'title' => 'Merged', 'version' => 2]);
        $this->assertSame(200, $s);
        $this->assertSame(3, $b['data']['event']['version']);
    }

    public function testRecurringExpansionOverHttpWithDst(): void
    {
        $cal = $this->newCalendar($this->aliceKey, ['timezone' => 'America/Chicago']);
        $m = $this->newEvent($this->aliceKey, $cal['id'], [
            'title' => 'Daily', 'timezone' => 'America/Chicago', 'rrule' => 'FREQ=DAILY;COUNT=4',
            'start_utc' => '2026-03-06T15:00:00Z', 'end_utc' => '2026-03-06T16:00:00Z',
        ]);
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-events.php', ['start_utc' => '2026-03-01T00:00:00Z', 'end_utc' => '2026-04-01T00:00:00Z']);
        $this->assertSame(200, $s);
        $this->assertSame(
            ['2026-03-06T15:00:00Z', '2026-03-07T15:00:00Z', '2026-03-08T14:00:00Z', '2026-03-09T14:00:00Z'],
            array_column($b['data']['events'], 'start_utc')
        );
        $this->assertTrue($b['data']['events'][0]['is_recurring_instance']);
        $this->assertSame($m['id'], $b['data']['events'][2]['master_event_id']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-event.php', [
            'calendar_id' => $cal['id'], 'title' => 'Daily', 'rrule' => 'FREQ=BOGUS',
            'start_utc' => '2026-03-06T15:00:00Z', 'end_utc' => '2026-03-06T16:00:00Z',
        ]);
        $this->assertSame(400, $s);
    }

    public function testMalformedBodyAndSessionCsrf(): void
    {
        $res = $this->client()->post('/api/create-event.php', ['headers' => ['X-API-Key' => $this->aliceKey, 'Content-Type' => 'application/json'], 'body' => '{nope']);
        $this->assertSame(400, $res->getStatusCode());
        $this->assertSame('request.invalid_json', $this->j($res)['error_object']['code']);

        // session writes require CSRF; with a token they work
        $c = $this->client(new CookieJar());
        $csrf = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'alice', 'password' => 'correct-horse']]))['data']['csrf_token'];
        $this->assertSame(403, $c->post('/api/create-calendar.php', ['json' => ['name' => 'S']])->getStatusCode());
        $res = $c->post('/api/create-calendar.php', ['json' => ['name' => 'S'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
    }
}
