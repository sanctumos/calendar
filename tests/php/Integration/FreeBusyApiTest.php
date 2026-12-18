<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class FreeBusyApiTest extends TestCase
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

    private function raw(string $key, string $method, string $path, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        $opts[$method === 'GET' ? 'query' : 'json'] = $data;
        $res = $this->client()->request($method, '/api/' . $path, $opts);
        return [$res->getStatusCode(), (string)$res->getBody()];
    }

    private function rawListBody(): string
    {
        return $this->raw($this->aliceKey, 'GET', 'list-availability.php')[1];
    }

    public function testAuthAndMethods(): void
    {
        $c = $this->client();
        foreach (['list-availability', 'freebusy', 'find-slots'] as $ep) {
            $this->assertSame(401, $c->get("/api/$ep.php")->getStatusCode(), $ep);
        }
        foreach (['save-availability', 'delete-availability'] as $ep) {
            $this->assertSame(401, $c->post("/api/$ep.php", ['json' => []])->getStatusCode(), $ep);
        }
        $h = ['headers' => ['X-API-Key' => $this->aliceKey]];
        $this->assertSame(405, $c->post('/api/list-availability.php', $h)->getStatusCode());
        $this->assertSame(405, $c->get('/api/save-availability.php', $h)->getStatusCode());
        $this->assertSame(405, $c->put('/api/freebusy.php', $h)->getStatusCode());
        $this->assertSame(405, $c->put('/api/find-slots.php', $h)->getStatusCode());
    }

    public function testScheduleLifecycle(): void
    {
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-availability.php');
        $this->assertSame(200, $s);
        $this->assertSame('Working hours', $b['data']['schedules'][0]['name'], 'seeded schedule');
        $this->assertSame(1, $b['meta']['count']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'save-availability.php', [
            'name' => 'Mornings', 'timezone' => 'Europe/Berlin', 'is_default' => true,
            'rules' => [['day' => 'mon', 'start' => '08:00', 'end' => '12:00']],
        ]);
        $this->assertSame(201, $s, json_encode($b));
        $sch = $b['data']['schedule'];
        $this->assertTrue($sch['is_default']);
        $this->assertSame(1, $sch['rules'][0]['day']);
        $this->assertSame([], $sch['overrides'], 'empty overrides serialise as {}');
        $this->assertStringContainsString('"overrides":{}', $this->rawListBody());

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'save-availability.php', [
            'id' => $sch['id'], 'overrides' => ['2026-03-09' => []],
        ]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(['2026-03-09' => []], $b['data']['schedule']['overrides']);

        foreach ([
            ['name' => 'x', 'timezone' => 'Nope/Zone'],
            ['name' => 'x', 'rules' => [['day' => 1, 'start' => '10:00', 'end' => '09:00']]],
        ] as $bad) {
            [$s, $b] = $this->call($this->aliceKey, 'POST', 'save-availability.php', $bad);
            $this->assertSame(400, $s);
            $this->assertSame('validation.invalid', $b['error_object']['code']);
        }

        // bob cannot touch / see alice's schedule
        [$s] = $this->call($this->bobKey, 'POST', 'save-availability.php', ['id' => $sch['id'], 'name' => 'hijack']);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->bobKey, 'POST', 'delete-availability.php', ['id' => $sch['id']]);
        $this->assertSame(403, $s);
        [$s] = $this->call($this->bobKey, 'GET', 'list-availability.php', ['user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        // admin may
        [$s, $b] = $this->call($this->adminKey, 'GET', 'list-availability.php', ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s);
        $this->assertSame('Mornings', $b['data']['default_schedule']['name']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-availability.php', ['id' => $sch['id']]);
        $this->assertSame(200, $s);
        $this->assertTrue($b['data']['deleted']);
        [$s] = $this->call($this->aliceKey, 'POST', 'delete-availability.php', ['id' => $sch['id']]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->aliceKey, 'POST', 'delete-availability.php', []);
        $this->assertSame(404, $s);
    }

    public function testFreeBusyMergesSourcesWithoutLeakingTitles(): void
    {
        $cal = $this->newCalendar($this->aliceKey);
        $this->newEvent($this->aliceKey, $cal['id'], ['title' => 'TOP-SECRET', 'description' => 'hush', 'start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:00:00Z',
            'attendees' => [['email' => 'spy@example.com']]]);
        $this->newEvent($this->aliceKey, $cal['id'], ['title' => 'Free', 'transparency' => 'transparent', 'start_utc' => '2026-03-09T17:00:00Z', 'end_utc' => '2026-03-09T18:00:00Z']);
        $this->externalBlock('2026-03-09T15:30:00Z', '2026-03-09T16:30:00Z', 'EXT-SECRET');
        $q = ['start_utc' => '2026-03-09T00:00:00Z', 'end_utc' => '2026-03-10T00:00:00Z'];

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'freebusy.php', $q);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame([['start_utc' => '2026-03-09T15:00:00Z', 'end_utc' => '2026-03-09T16:30:00Z']], $b['data']['busy']);
        $this->assertArrayNotHasKey('sources', $b['data']);

        [$s, $raw] = $this->raw($this->aliceKey, 'GET', 'freebusy.php', $q + ['include_sources' => 'true', 'calendar_ids' => $cal['id'] . ',999999']);
        $this->assertSame(200, $s);
        $d = json_decode($raw, true);
        $this->assertSame(['event', 'external'], array_column($d['data']['sources'], 'source'));
        foreach (['TOP-SECRET', 'EXT-SECRET', 'hush', 'spy@example.com', 'title', 'description', 'attendees'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw);
        }

        // buffers + POST body
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'freebusy.php', $q + ['buffer_before_min' => 15, 'buffer_after_min' => 30]);
        $this->assertSame(200, $s);
        $this->assertSame([['start_utc' => '2026-03-09T14:45:00Z', 'end_utc' => '2026-03-09T17:00:00Z']], $b['data']['busy']);

        // the owner may explicitly ask for details on their own data; nobody else ever gets them
        [, $raw] = $this->raw($this->aliceKey, 'GET', 'freebusy.php', $q + ['include_sources' => '1', 'include_details' => '1']);
        $this->assertStringContainsString('TOP-SECRET', $raw);
        [$s] = $this->call($this->bobKey, 'GET', 'freebusy.php', $q + ['user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [$s, $raw] = $this->raw($this->adminKey, 'GET', 'freebusy.php', $q + ['user_id' => $this->aliceId, 'include_sources' => '1', 'include_details' => '1']);
        $this->assertSame(200, $s);
        $this->assertStringNotContainsString('TOP-SECRET', $raw);
        $this->assertStringNotContainsString('EXT-SECRET', $raw);

        // validation
        foreach ([[], ['start_utc' => 'bogus', 'end_utc' => '2026-03-10T00:00:00Z'], ['start_utc' => '2026-03-10T00:00:00Z', 'end_utc' => '2026-03-09T00:00:00Z']] as $bad) {
            [$s, $b] = $this->call($this->aliceKey, 'GET', 'freebusy.php', $bad);
            $this->assertSame(400, $s);
            $this->assertSame('validation.invalid', $b['error_object']['code']);
        }
    }

    public function testFindSlotsEndpoint(): void
    {
        $mon = (new \DateTimeImmutable('monday next week', new \DateTimeZone('UTC')))->modify('+7 days')->format('Y-m-d');
        $next = (new \DateTimeImmutable($mon))->modify('+1 day')->format('Y-m-d');
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'save-availability.php', [
            'name' => 'UTC mornings', 'timezone' => 'UTC', 'is_default' => true,
            'rules' => [['day' => 'mon', 'start' => '09:00', 'end' => '12:00']],
        ]);
        $this->assertSame(201, $s, json_encode($b));
        $sid = $b['data']['schedule']['id'];
        $cal = $this->newCalendar($this->aliceKey);
        $this->newEvent($this->aliceKey, $cal['id'], ['start_utc' => $mon . 'T10:00:00Z', 'end_utc' => $mon . 'T10:30:00Z']);

        $p = ['start_utc' => $mon . 'T00:00:00Z', 'end_utc' => $next . 'T00:00:00Z', 'duration_minutes' => 30, 'step_minutes' => 30];
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'find-slots.php', $p);
        $this->assertSame(200, $s, json_encode($b));
        $starts = array_column($b['data']['slots'], 'start_utc');
        $this->assertSame(["{$mon}T09:00:00Z", "{$mon}T09:30:00Z", "{$mon}T10:30:00Z", "{$mon}T11:00:00Z", "{$mon}T11:30:00Z"], $starts);
        $this->assertSame('UTC', $b['data']['slots'][0]['timezone']);
        $this->assertSame(5, $b['meta']['count']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'find-slots.php', $p + [
            'schedule_id' => $sid, 'buffer_before_minutes' => 30, 'max_slots' => 2, 'calendar_ids' => (string)$cal['id'], 'now_utc' => '2000-01-01T00:00:00Z',
        ]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame(["{$mon}T09:00:00Z", "{$mon}T09:30:00Z"], array_column($b['data']['slots'], 'start_utc'));

        // huge min notice → nothing; clients cannot inject now_utc to dodge it
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'find-slots.php', $p + ['min_notice_minutes' => 525600, 'now_utc' => '2000-01-01T00:00:00Z']);
        $this->assertSame(200, $s);
        $this->assertSame([], $b['data']['slots']);

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'find-slots.php', array_merge($p, ['duration_minutes' => 2]));
        $this->assertSame(400, $s);
        [$s] = $this->call($this->aliceKey, 'GET', 'find-slots.php', $p + ['schedule_id' => 999999]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->bobKey, 'GET', 'find-slots.php', $p + ['schedule_id' => $sid]);
        $this->assertSame(404, $s, 'schedules are owner-scoped');
        [$s] = $this->call($this->bobKey, 'GET', 'find-slots.php', $p + ['user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [$s, $b] = $this->call($this->adminKey, 'GET', 'find-slots.php', $p + ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s);
        $this->assertCount(5, $b['data']['slots']);
    }

    private function externalBlock(string $s, string $e, string $summary): void
    {
        $db = new \PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->exec("INSERT INTO external_feeds (owner_user_id, name, url_ciphertext, url_masked, created_at, updated_at) VALUES ({$this->aliceId}, 'F', 'x', 'x', 'n', 'n')");
        $fid = (int)$db->lastInsertId();
        $st = $db->prepare("INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at) VALUES (:f, 'u', :s, :e, :m, 'opaque', 'n')");
        $st->execute([':f' => $fid, ':s' => $s, ':e' => $e, ':m' => $summary]);
    }
}
