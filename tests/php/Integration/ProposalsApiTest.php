<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ProposalsApiTest extends TestCase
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

    private function setLevel(string $level, array $extra = []): void
    {
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'upsert-agent-policy.php', array_merge(['agent_user_id' => $this->agentId, 'permission_level' => $level], $extra));
        $this->assertContains($s, [200, 201], json_encode($b));
    }

    private function slot(string $when = '+5 days 16:00', int $minutes = 30): array
    {
        $s = new \DateTimeImmutable($when . ' UTC');
        return ['start_utc' => $s->format('Y-m-d\TH:i:s\Z'), 'end_utc' => $s->modify("+$minutes minutes")->format('Y-m-d\TH:i:s\Z')];
    }

    private function propose(array $extra = [], ?string $key = null): array
    {
        return $this->call($key ?? $this->agentKey, 'POST', 'propose-event.php', array_merge([
            'calendar_id' => $this->cal, 'title' => 'Renewal check-in', 'rationale' => 'Jordan asked', 'source_type' => 'crm',
        ], $this->slot(), $extra));
    }

    private function busy(): array
    {
        $r = $this->call($this->aliceKey, 'GET', 'freebusy.php', ['start_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'end_utc' => gmdate('Y-m-d\TH:i:s\Z', time() + 10 * 86400)]);
        return $r[1]['data']['busy'];
    }

    public function testFullLifecycleProposeListApproveRejectPoll(): void
    {
        $this->setLevel('propose_hold');

        // unauthenticated / wrong method
        $this->assertSame(401, $this->client()->post('/api/propose-event.php', ['json' => []])->getStatusCode());
        $this->assertSame(405, $this->client()->get('/api/propose-event.php', ['headers' => ['X-API-Key' => $this->agentKey]])->getStatusCode());

        [$s, $b] = $this->propose();
        $this->assertSame(201, $s, json_encode($b));
        $p = $b['data']['proposal'];
        $this->assertSame('pending', $p['status']);
        $this->assertSame('tentative', $p['event']['status']);
        $this->assertFalse($p['is_imminent']);
        $this->assertNotNull($p['expires_at']);
        $this->assertCount(1, $this->busy());

        // human list / count / get
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-proposals.php');
        $this->assertSame([$p['id']], array_column($b['data']['proposals'], 'id'));
        $this->assertSame(1, $b['meta']['count']);
        $this->assertSame(1, $this->call($this->aliceKey, 'GET', 'proposals-count.php')[1]['data']['count']);
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'get-proposal.php', ['id' => $p['id']]);
        $this->assertSame('Renewal check-in', $b['data']['proposal']['title']);

        // visibility: agent sees its own (no titles in conflicts); bob sees nothing; agents cannot count
        [$s, $b] = $this->call($this->agentKey, 'GET', 'list-proposals.php', ['owner_user_id' => $this->aliceId]);
        $this->assertSame(200, $s);
        $this->assertCount(1, $b['data']['proposals']);
        $this->assertSame(400, $this->call($this->agentKey, 'GET', 'list-proposals.php')[0]);
        $this->assertSame(403, $this->call($this->agent2Key, 'GET', 'list-proposals.php', ['owner_user_id' => $this->aliceId])[0]);
        $this->assertSame(403, $this->call($this->agentKey, 'GET', 'proposals-count.php')[0]);
        $this->assertSame(0, $this->call($this->bobKey, 'GET', 'proposals-count.php')[1]['data']['count']);
        $this->assertSame(404, $this->call($this->bobKey, 'GET', 'get-proposal.php', ['id' => $p['id']])[0]);
        $this->assertSame(404, $this->call($this->aliceKey, 'GET', 'get-proposal.php', ['id' => 99999])[0]);
        $this->assertSame(200, $this->call($this->agentKey, 'GET', 'get-proposal.php', ['id' => $p['id']])[0]);
        $this->assertSame(403, $this->call($this->bobKey, 'GET', 'list-proposals.php', ['owner_user_id' => $this->aliceId])[0]);

        // agents can never decide
        foreach (['approve-proposal.php', 'reject-proposal.php'] as $ep) {
            [$s, $b] = $this->call($this->agentKey, 'POST', $ep, ['id' => $p['id']]);
            $this->assertSame(403, $s);
            $this->assertSame('auth.human_required', $b['error_object']['code']);
        }
        $this->assertSame(403, $this->call($this->bobKey, 'POST', 'approve-proposal.php', ['id' => $p['id']])[0]);

        // a new conflict -> 409 with conflicts[], then force
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-event.php', ['calendar_id' => $this->cal, 'title' => 'Dentist'] + $this->slot('+5 days 16:10', 30));
        $this->assertSame(201, $s, json_encode($b));
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'approve-proposal.php', ['id' => $p['id']]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.conflict_detected', $b['error_object']['code']);
        $this->assertNotEmpty($b['conflicts']);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'approve-proposal.php', ['id' => $p['id'], 'force_conflicts' => true, 'decision_note' => 'fine', 'edits' => ['title' => 'Renewal (final)']]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('approved', $b['data']['proposal']['status']);
        $this->assertSame('confirmed', $b['data']['proposal']['event']['status']);
        $this->assertSame('Renewal (final)', $b['data']['proposal']['event']['title']);
        $this->assertSame(409, $this->call($this->aliceKey, 'POST', 'approve-proposal.php', ['id' => $p['id']])[0]);
        $this->assertSame(0, $this->call($this->aliceKey, 'GET', 'proposals-count.php')[1]['data']['count']);

        // reject frees the slot
        [, $b] = $this->propose($this->slot('+6 days 10:00'));
        $q = $b['data']['proposal'];
        $before = count($this->busy());
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'reject-proposal.php', ['id' => $q['id'], 'reason' => 'No thanks']);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('rejected', $b['data']['proposal']['status']);
        $this->assertSame('No thanks', $b['data']['proposal']['decision_note']);
        $this->assertCount($before - 1, $this->busy());

        // outbox polling for the human and for the agent (cursor + filter)
        [$s, $b] = $this->call($this->aliceKey, 'GET', 'poll-outbox.php');
        $this->assertSame(200, $s);
        $types = array_column($b['data']['events'], 'event_type');
        $this->assertSame(['proposal.created', 'proposal.approved', 'event.created', 'proposal.created', 'proposal.rejected'], $types);
        $first = $b['data']['events'][1]['id'];
        [, $b2] = $this->call($this->aliceKey, 'GET', 'poll-outbox.php', ['after_id' => $first, 'limit' => 2]);
        $this->assertCount(2, $b2['data']['events']);
        $this->assertSame($b2['data']['events'][1]['id'], $b2['data']['next_after_id']);
        [, $b3] = $this->call($this->aliceKey, 'GET', 'poll-outbox.php', ['event_type' => 'proposal.rejected']);
        $this->assertCount(1, $b3['data']['events']);
        $this->assertSame(200, $this->call($this->agentKey, 'GET', 'poll-outbox.php', ['owner_user_id' => $this->aliceId])[0]);
        $this->assertSame(400, $this->call($this->agentKey, 'GET', 'poll-outbox.php')[0]);
        $this->assertSame(403, $this->call($this->agent2Key, 'GET', 'poll-outbox.php', ['owner_user_id' => $this->aliceId])[0]);
        $this->assertSame([], $this->call($this->bobKey, 'GET', 'poll-outbox.php')[1]['data']['events']);
    }

    public function testImminentAndPastSlots(): void
    {
        $this->setLevel('propose_hold');
        [$s, $b] = $this->propose($this->slot('+30 minutes'));
        $this->assertSame(201, $s, json_encode($b));
        $imminent = $b['data']['proposal'];
        $this->assertNull($imminent['expires_at']);
        $this->assertTrue($imminent['urgent']);
        [, $b] = $this->propose($this->slot('+3 days 10:00'));
        $normal = $b['data']['proposal'];
        [, $b] = $this->call($this->aliceKey, 'GET', 'list-proposals.php');
        $this->assertSame([$imminent['id'], $normal['id']], array_column($b['data']['proposals'], 'id'));

        [$s, $b] = $this->propose($this->slot('-1 hour'));
        $this->assertSame(422, $s);
        $this->assertSame('proposal.past_slot', $b['error_object']['code']);
        $this->assertSame(400, $this->propose(['title' => ''])[0]);
    }

    public function testPolicyGatesProposeEndpoint(): void
    {
        $this->setLevel('read_details');
        $this->assertSame(403, $this->propose()[0]);
        $this->assertSame(403, $this->propose([], $this->agent2Key)[0]);
        $this->assertSame(403, $this->propose([], $this->bobKey)[0]);
        $this->assertSame(201, $this->propose([], $this->aliceKey)[0]);
    }

    public function testWebhookEndpoints(): void
    {
        $this->assertSame(400, $this->call($this->aliceKey, 'POST', 'create-webhook.php', ['url' => 'http://127.0.0.1/hook'])[0]);
        $this->assertSame(400, $this->call($this->aliceKey, 'POST', 'create-webhook.php', ['url' => 'http://169.254.169.254/'])[0]);
        $this->assertSame(403, $this->call($this->agentKey, 'POST', 'create-webhook.php', ['url' => 'https://93.184.216.34/h'])[0]);
        [$s, $b] = $this->call($this->aliceKey, 'POST', 'create-webhook.php', ['url' => 'https://93.184.216.34/h?t=1', 'name' => 'Broca', 'event_types' => ['proposal.approved']]);
        $this->assertSame(201, $s, json_encode($b));
        $w = $b['data']['webhook'];
        $this->assertStringStartsWith('whsec_', $w['signing_secret']);

        [$s, $b] = $this->call($this->aliceKey, 'GET', 'list-webhooks.php');
        $this->assertSame(1, $b['meta']['count']);
        $this->assertStringNotContainsString($w['signing_secret'], json_encode($b));
        $this->assertSame(403, $this->call($this->agentKey, 'GET', 'list-webhooks.php')[0]);
        $this->assertSame([], $this->call($this->bobKey, 'GET', 'list-webhooks.php')[1]['data']['webhooks']);

        [$s, $b] = $this->call($this->aliceKey, 'POST', 'update-webhook.php', ['id' => $w['id'], 'is_active' => false, 'rotate_secret' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertFalse($b['data']['webhook']['is_active']);
        $this->assertNotSame($w['signing_secret'], $b['data']['webhook']['signing_secret']);
        $this->assertSame(400, $this->call($this->aliceKey, 'POST', 'update-webhook.php', ['id' => $w['id'], 'url' => 'http://10.0.0.1/x'])[0]);
        $this->assertSame(403, $this->call($this->bobKey, 'POST', 'update-webhook.php', ['id' => $w['id'], 'name' => 'x'])[0]);
        $this->assertSame(403, $this->call($this->bobKey, 'POST', 'delete-webhook.php', ['id' => $w['id']])[0]);
        $this->assertSame(200, $this->call($this->aliceKey, 'POST', 'delete-webhook.php', ['id' => $w['id']])[0]);
        $this->assertSame(404, $this->call($this->aliceKey, 'POST', 'delete-webhook.php', ['id' => $w['id']])[0]);
    }

    public function testCliRunners(): void
    {
        $this->setLevel('propose_hold');
        $this->propose($this->slot('+30 minutes'));
        foreach (['expire-holds.php', 'dispatch-outbox.php'] as $tool) {
            $p = new Process([PHP_BINARY, __DIR__ . '/../../../tools/' . $tool], null, ['CALENDAR_DB_PATH' => $this->dbPath, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key']);
            $p->run();
            $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput());
            $out = json_decode(trim($p->getOutput()), true);
            $this->assertTrue($out['ok']);
        }
        $this->assertSame(1, $out["skipped"], json_encode($out)); // dispatch: nothing subscribed, event stays pollable
        $bad = new Process([PHP_BINARY, __DIR__ . '/../../../tools/expire-holds.php'], null, ['CALENDAR_DB_PATH' => '/proc/nope/y.db']);
        $bad->run();
        $this->assertSame(1, $bad->getExitCode());
    }
}
