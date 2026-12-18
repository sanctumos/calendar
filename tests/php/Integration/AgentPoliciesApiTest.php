<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AgentPoliciesApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $adminKey = '';
    private string $aliceKey = '';
    private string $bobKey = '';
    private int $aliceId = 0;
    private int $agentId = 0;
    private string $agentKey = '';
    private string $agent2Key = '';
    private int $cal = 0;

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
        foreach (['alice', 'bob', 'amy', 'zed'] as $u) {
            $type = in_array($u, ['amy', 'zed'], true) ? 'agent' : 'human';
            $r = $this->j($c->post('/api/create-user.php', ['json' => ['username' => $u, 'email' => "$u@example.com", 'password' => 'correct-horse', 'account_type' => $type], 'headers' => $h]));
            $id = $r['data']['user']['id'];
            $key = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => $u, 'user_id' => $id], 'headers' => $h]))['data']['api_key']['api_key'];
            match ($u) {
                'alice' => [$this->aliceKey, $this->aliceId] = [$key, $id],
                'bob' => $this->bobKey = $key,
                'amy' => [$this->agentKey, $this->agentId] = [$key, $id],
                'zed' => $this->agent2Key = $key,
            };
        }
        [, $b] = $this->call($this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'Work']);
        $this->cal = $b['data']['calendar']['id'];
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

    private function setLevel(string $level, array $extra = []): array
    {
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'upsert-agent-policy.php', array_merge(['agent_user_id' => $this->agentId, 'permission_level' => $level], $extra));
        $this->assertContains($s, [200, 201], json_encode($b));
        return $b['data']['policy'];
    }

    private function slot(string $day = 'next tuesday', string $time = '16:00', int $minutes = 30): array
    {
        $s = new \DateTimeImmutable("$day $time UTC");
        return ['start_utc' => $s->format('Y-m-d\TH:i:s\Z'), 'end_utc' => $s->modify("+$minutes minutes")->format('Y-m-d\TH:i:s\Z')];
    }

    private function create(array $extra = []): array
    {
        return $this->call($this->agentKey, 'POST', 'create-event.php', array_merge(['calendar_id' => $this->cal, 'title' => 'Agent meeting'], $this->slot(), $extra));
    }

    private function aliceEvent(): int
    {
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-event.php', array_merge(['calendar_id' => $this->cal, 'title' => 'Private dentist'], $this->slot('next wednesday')));
        $this->assertSame(201, $s, json_encode($b));
        return $b['data']['event']['id'];
    }

    private function range(): array
    {
        return ['start_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'end_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 14 * 86400)];
    }

    public function testNoPolicyDeniesEverything(): void
    {
        $evId = $this->aliceEvent();
        foreach ([
            ['GET', 'freebusy.php', $this->range() + ['user_id' => $this->aliceId]],
            ['GET', 'find-slots.php', $this->range() + ['user_id' => $this->aliceId]],
            ['GET', 'list-events.php', $this->range() + ['owner_user_id' => $this->aliceId]],
            ['GET', 'get-event.php', ['id' => $evId]],
            ['POST', 'create-event.php', ['calendar_id' => $this->cal, 'title' => 'x'] + $this->slot()],
            ['POST', 'update-event.php', ['id' => $evId, 'title' => 'hax']],
            ['POST', 'delete-event.php', ['id' => $evId]],
        ] as [$m, $p, $d]) {
            [$s, $b] = $this->call($this->agentKey, $m, $p, $d);
            $this->assertSame(403, $s, "$p " . json_encode($b));
            $this->assertSame('policy.no_policy', $b['error_object']['code'], $p);
        }
    }

    public function testFreeBusyOnly(): void
    {
        $evId = $this->aliceEvent();
        $this->setLevel('freebusy_only');
        [$s, $b] = $this->call($this->agentKey, 'GET', 'freebusy.php', $this->range() + ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertNotEmpty($b['data']['busy']);
        $this->assertStringNotContainsString('dentist', json_encode($b));
        [$s, $b] = $this->call($this->agentKey, 'GET', 'find-slots.php', $this->range() + ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s, json_encode($b));
        foreach ([
            ['GET', 'list-events.php', $this->range() + ['owner_user_id' => $this->aliceId]],
            ['GET', 'get-event.php', ['id' => $evId]],
            ['GET', 'search-events.php', ['q' => 'dentist', 'owner_user_id' => $this->aliceId]],
            ['GET', 'list-calendars.php', ['owner_user_id' => $this->aliceId]],
            ['GET', 'list-availability.php', ['user_id' => $this->aliceId]],
            ['POST', 'create-event.php', ['calendar_id' => $this->cal, 'title' => 'x'] + $this->slot()],
            ['POST', 'update-event.php', ['id' => $evId, 'title' => 'hax']],
            ['POST', 'delete-event.php', ['id' => $evId]],
            ['POST', 'save-availability.php', ['user_id' => $this->aliceId, 'name' => 'hax']],
        ] as [$m, $p, $d]) {
            [$s, $b] = $this->call($this->agentKey, $m, $p, $d);
            $this->assertSame(403, $s, "$p " . json_encode($b));
            $this->assertSame('policy.insufficient_permission', $b['error_object']['code'], $p);
        }
    }

    public function testReadDetails(): void
    {
        $evId = $this->aliceEvent();
        $this->setLevel('read_details');
        [$s, $b] = $this->call($this->agentKey, 'GET', 'list-events.php', $this->range() + ['owner_user_id' => $this->aliceId]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('Private dentist', $b['data']['events'][0]['title']);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'get-event.php', ['id' => $evId]);
        $this->assertSame(200, $s);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'search-events.php', ['q' => 'dentist', 'owner_user_id' => $this->aliceId]);
        $this->assertSame([200, 1], [$s, count($b['data']['events'])]);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'list-calendars.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame([200, 2], [$s, count($b['data']['calendars'])]); // seeded default + Work
        [$s] = $this->call($this->agentKey, 'GET', 'list-availability.php', ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s);
        [$s, $b] = $this->create();
        $this->assertSame([403, 'policy.insufficient_permission'], [$s, $b['error_object']['code']]);
        [$s, $b] = $this->call($this->agentKey, 'POST', 'delete-event.php', ['id' => $evId]);
        $this->assertSame([403, 'policy.insufficient_permission'], [$s, $b['error_object']['code']]);
    }

    public function testProposeHoldRequiresApproval(): void
    {
        $evId = $this->aliceEvent();
        $p = $this->setLevel('propose_hold');
        $this->assertSame(1440, $p['hold_ttl_minutes']);
        foreach ([
            ['create-event.php', ['calendar_id' => $this->cal, 'title' => 'x'] + $this->slot()],
            ['update-event.php', ['id' => $evId, 'title' => 'hax']],
            ['delete-event.php', ['id' => $evId]],
        ] as [$ep, $d]) {
            [$s, $b] = $this->call($this->agentKey, 'POST', $ep, $d);
            $this->assertSame(403, $s, $ep);
            $this->assertSame('policy.approval_required', $b['error_object']['code'], $ep);
            $this->assertSame('propose_hold', $b['fallback_action']);
        }
        [$s] = $this->call($this->agentKey, 'GET', 'get-event.php', ['id' => $evId]);
        $this->assertSame(200, $s);
        $this->assertSame('Private dentist', $this->call($this->aliceKey, 'GET', 'get-event.php', ['id' => $evId])[1]['data']['event']['title']);
    }

    public function testBookWithinRulesGuardrails(): void
    {
        $evId = $this->aliceEvent();
        $this->setLevel('book_within_rules', ['max_duration_minutes' => 60, 'min_notice_minutes' => 60, 'max_advance_days' => 30, 'auto_confirm_max_attendees' => 2]);
        [$s, $b] = $this->create(['attendees' => [['email' => 'a@example.com']]]);
        $this->assertSame(201, $s, json_encode($b));
        $this->assertSame('agent', $b['data']['event']['source_type']);
        $this->assertSame($this->agentId, $b['data']['event']['created_by_user_id'] ?? $this->agentId);
        $newId = $b['data']['event']['id'];

        // same slot again => double booking
        [$s, $b] = $this->create();
        $this->assertSame([403, 'policy.guardrail_exceeded'], [$s, $b['error_object']['code']], json_encode($b));
        $this->assertSame('propose_hold', $b['fallback_action']);
        $this->assertSame('allow_double_book', $b['violations'][0]['rule']);
        $this->assertSame('propose_hold', $b['error_object']['details']['fallback_action']);
        // too long
        [$s, $b] = $this->create($this->slot('next thursday', '16:00', 120));
        $this->assertSame('max_duration_minutes', $b['violations'][0]['rule'], json_encode($b));
        // too many attendees
        [$s, $b] = $this->create($this->slot('next thursday') + ['attendees' => [['email' => 'a@x.com'], ['email' => 'b@x.com'], ['email' => 'c@x.com']]]);
        $this->assertSame('auto_confirm_max_attendees', $b['violations'][0]['rule'], json_encode($b));
        // too soon / too far
        [$s, $b] = $this->create(['start_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'end_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 1800)]);
        $this->assertContains('min_notice_minutes', array_column($b['violations'], 'rule'));
        [$s, $b] = $this->create($this->slot('+60 days'));
        $this->assertContains('max_advance_days', array_column($b['violations'], 'rule'));
        // outside working hours, once a schedule is attached
        [, $sb] = $this->call($this->aliceKey, 'GET', 'list-availability.php');
        $this->setLevel('book_within_rules', ['allowed_schedule_id' => $sb['data']['schedules'][0]['id']]);
        [$s, $b] = $this->create($this->slot('next saturday'));
        $this->assertContains('allowed_schedule_id', array_column($b['violations'], 'rule'), json_encode($b));
        [$s] = $this->create($this->slot('next friday'));
        $this->assertSame(201, $s);
        // confirmed events are not editable/deletable without full_manage
        foreach ([['update-event.php', ['id' => $newId, 'title' => 'x']], ['delete-event.php', ['id' => $newId]], ['update-event.php', ['id' => $evId, 'title' => 'x']]] as [$ep, $d]) {
            [$s, $b] = $this->call($this->agentKey, 'POST', $ep, $d);
            $this->assertSame([403, 'policy.approval_required'], [$s, $b['error_object']['code']], $ep);
        }
    }

    public function testFullManage(): void
    {
        $evId = $this->aliceEvent();
        $this->setLevel('full_manage');
        [$s, $b] = $this->create(['title' => 'Long', 'end_utc' => $this->slot('next monday', '10:00', 600)['end_utc'], 'start_utc' => $this->slot('next monday', '10:00')['start_utc']]);
        $this->assertSame(201, $s, json_encode($b));
        $id = $b['data']['event']['id'];
        [$s, $b] = $this->call($this->agentKey, 'POST', 'update-event.php', ['id' => $id, 'title' => 'Renamed']);
        $this->assertSame([200, 'Renamed'], [$s, $b['data']['event']['title']]);
        [$s] = $this->call($this->agentKey, 'POST', 'update-event.php', ['id' => $evId, 'title' => 'Moved']);
        $this->assertSame(200, $s);
        [$s, $b] = $this->call($this->agentKey, 'POST', 'delete-event.php', ['id' => $id]);
        $this->assertSame([200, 'cancelled'], [$s, $b['data']['event']['status']]);
        [$s, $b] = $this->call($this->adminKey, 'GET', 'list-audit-logs.php', ['entity_type' => 'event']);
        $this->assertContains('event.cancel', array_column($b['data']['logs'] ?? $b['data']['audit_logs'] ?? [], 'action'));
        // a different agent with no policy is still locked out, and so is a human stranger
        [$s, $b] = $this->call($this->agent2Key, 'POST', 'delete-event.php', ['id' => $evId]);
        $this->assertSame('policy.no_policy', $b['error_object']['code']);
        [$s] = $this->call($this->bobKey, 'POST', 'delete-event.php', ['id' => $evId]);
        $this->assertSame(404, $s);
    }

    public function testCalendarScopePinning(): void
    {
        [, $b] = $this->call($this->aliceKey, 'POST', 'create-calendar.php', ['name' => 'Personal']);
        $other = $b['data']['calendar']['id'];
        $this->setLevel('full_manage', ['calendar_id' => $this->cal]);
        [$s, $b] = $this->create();
        $this->assertSame(201, $s, json_encode($b));
        [$s, $b] = $this->create(['calendar_id' => $other]);
        $this->assertSame([403, 'policy.no_policy'], [$s, $b['error_object']['code']]);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'list-calendars.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame([$this->cal], array_column($b['data']['calendars'], 'id'));
        // moving an event into an unscoped calendar is refused too
        $id = $this->call($this->agentKey, 'GET', 'list-events.php', $this->range() + ['owner_user_id' => $this->aliceId])[1]['data']['events'][0]['id'];
        [$s, $b] = $this->call($this->agentKey, 'POST', 'update-event.php', ['id' => $id, 'calendar_id' => $other]);
        $this->assertSame([403, 'policy.no_policy'], [$s, $b['error_object']['code']]);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'freebusy.php', $this->range() + ['user_id' => $this->aliceId]);
        $this->assertSame(200, $s);
    }

    public function testPolicyCrudEndpoints(): void
    {
        $p = $this->setLevel('propose_hold');
        // agents cannot change policy (even their own)
        foreach ([['upsert-agent-policy.php', ['agent_user_id' => $this->agentId, 'permission_level' => 'full_manage']], ['delete-agent-policy.php', ['id' => $p['id']]]] as [$ep, $d]) {
            [$s, $b] = $this->call($this->agentKey, 'POST', $ep, $d);
            $this->assertSame([403, 'auth.human_required'], [$s, $b['error_object']['code']], $ep);
        }
        // humans: validation + ownership
        [$s] = $this->call($this->aliceKey, 'POST', 'upsert-agent-policy.php', ['agent_user_id' => $this->agentId, 'permission_level' => 'bogus']);
        $this->assertSame(400, $s);
        [$s] = $this->call($this->aliceKey, 'POST', 'upsert-agent-policy.php', ['agent_user_id' => $this->aliceId]);
        $this->assertSame(400, $s);
        [$s] = $this->call($this->bobKey, 'POST', 'upsert-agent-policy.php', ['agent_user_id' => $this->agentId, 'owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        [$s] = $this->call($this->bobKey, 'POST', 'delete-agent-policy.php', ['id' => $p['id']]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->bobKey, 'GET', 'list-agent-policies.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame(403, $s);
        // lists
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-agent-policies.php', ['agent_user_id' => $this->agentId]);
        $this->assertSame([200, 1], [$s, $b['meta']['count']]);
        $this->assertSame(0, $this->call($this->bobKey, 'GET', 'list-agent-policies.php')[1]['meta']['count']);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'list-agent-policies.php');
        $this->assertSame([200, 'propose_hold'], [$s, $b['data']['policies'][0]['permission_level']]);
        $this->assertSame(0, $this->call($this->agent2Key, 'GET', 'list-agent-policies.php')[1]['meta']['count']);
        [$s, $b] = $this->call($this->adminKey, 'GET', 'list-agent-policies.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame(1, $b['meta']['count']);
        // admin upsert on behalf of alice; inactive => deny
        [$s, $b] = $this->call($this->adminKey, 'POST', 'upsert-agent-policy.php', ['owner_user_id' => $this->aliceId, 'id' => $p['id'], 'is_active' => false]);
        $this->assertSame([200, false], [$s, $b['data']['policy']['is_active']]);
        [$s, $b] = $this->call($this->agentKey, 'GET', 'freebusy.php', $this->range() + ['user_id' => $this->aliceId]);
        $this->assertSame([403, 'policy.no_policy'], [$s, $b['error_object']['code']]);
        $this->assertSame(0, $this->call($this->agentKey, 'GET', 'list-agent-policies.php')[1]['meta']['count']);
        // delete
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'delete-agent-policy.php', ['id' => $p['id']]);
        $this->assertSame([200, true], [$s, $b['data']['deleted']]);
        [$s] = $this->call($this->aliceKey, 'POST', 'delete-agent-policy.php', ['id' => $p['id']]);
        $this->assertSame(404, $s);
        [$s] = $this->call($this->aliceKey, 'GET', 'upsert-agent-policy.php');
        $this->assertSame(405, $s);
        $this->assertSame(401, $this->client()->get('/api/list-agent-policies.php')->getStatusCode());
        [, $b] = $this->call($this->adminKey, 'GET', 'list-audit-logs.php', ['entity_type' => 'agent_policy']);
        $this->assertGreaterThanOrEqual(3, count($b['data']['logs'] ?? $b['data']['audit_logs'] ?? []));
    }

    public function testCheckAgentPolicyDryRun(): void
    {
        $this->setLevel('book_within_rules', ['max_duration_minutes' => 30]);
        $before = $this->call($this->aliceKey, 'GET', 'list-events.php', $this->range())[1]['meta']['count'];
        // agent checks itself
        [$s, $b] = $this->call($this->agentKey, 'POST', 'check-agent-policy.php', ['owner_user_id' => $this->aliceId, 'action' => 'create_event', 'calendar_id' => $this->cal] + $this->slot());
        $this->assertSame([200, true], [$s, $b['data']['decision']['allowed']], json_encode($b));
        [$s, $b] = $this->call($this->agentKey, 'POST', 'check-agent-policy.php', ['owner_user_id' => $this->aliceId, 'action' => 'create_event', 'calendar_id' => $this->cal, 'now_utc' => '2000-01-01T00:00:00Z', 'precheck' => true] + $this->slot('next tuesday', '16:00', 90));
        $this->assertFalse($b['data']['decision']['allowed']);
        $this->assertSame('policy.guardrail_exceeded', $b['data']['decision']['code']);
        [$s, $b] = $this->call($this->agentKey, 'POST', 'check-agent-policy.php', ['action' => 'freebusy']);
        $this->assertSame(400, $s);
        [$s, $b] = $this->call($this->agentKey, 'POST', 'check-agent-policy.php', ['owner_user_id' => $this->aliceId, 'action' => 'delete_event']);
        $this->assertSame('policy.approval_required', $b['data']['decision']['code']);
        // owner simulates the agent
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'check-agent-policy.php', ['agent_user_id' => $this->agentId, 'action' => 'read_events']);
        $this->assertSame([200, true], [$s, $b['data']['decision']['allowed']]);
        [$s] = $this->call($this->aliceKey, 'POST', 'check-agent-policy.php', ['agent_user_id' => $this->aliceId, 'action' => 'read_events']);
        $this->assertSame(400, $s);
        [$s] = $this->call($this->bobKey, 'POST', 'check-agent-policy.php', ['owner_user_id' => $this->aliceId, 'agent_user_id' => $this->agentId, 'action' => 'read_events']);
        $this->assertSame(403, $s);
        [$s, $b] = $this->call($this->adminKey, 'POST', 'check-agent-policy.php', ['owner_user_id' => $this->aliceId, 'agent_user_id' => $this->agentId, 'action' => 'read_events']);
        $this->assertSame([200, true], [$s, $b['data']['decision']['allowed']]);
        // nothing was created
        $this->assertSame($before, $this->call($this->aliceKey, 'GET', 'list-events.php', $this->range())[1]['meta']['count']);
        $this->assertSame(405, $this->call($this->aliceKey, 'GET', 'check-agent-policy.php')[0]);
    }
}
