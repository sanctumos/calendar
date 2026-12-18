<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class AuthApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach (glob($this->tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        [$code] = $this->runCliWithDb();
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
        while (microtime(true) < $deadline) {
            try {
                $probe->get('/api/health.php');
                return;
            } catch (\Throwable) {
                usleep(100000);
            }
        }
        $this->fail('server did not start');
    }

    private function runCliWithDb(): array
    {
        return $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['CALENDAR_DB_PATH' => $this->dbPath]
        );
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar ?? false]);
    }

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body');
        return $d;
    }

    /** @return array{0:Client,1:string} logged-in client + csrf token */
    private function login(string $user = 'admin', ?string $pw = null): array
    {
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pw ?? $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode(), (string)$res->getBody());
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    private function adminKey(): string
    {
        [$c, $csrf] = $this->login();
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'admin-key'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        return $this->j($res)['data']['api_key']['api_key'];
    }

    private function k(string $key): array
    {
        return ['headers' => ['X-API-Key' => $key]];
    }

    private function assertNoLeak(string $body): void
    {
        foreach (['password_hash', 'key_hash', 'key_ciphertext'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
        $this->assertStringNotContainsString('$2y$', $body);
        $this->assertStringNotContainsString('v1:', $body);
    }

    public function testSessionLoginMeLogoutFlow(): void
    {
        $c = $this->client(new CookieJar());
        $res = $c->get('/api/session-me.php');
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('auth.required', $this->j($res)['error_object']['code']);

        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('HttpOnly', $res->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('SameSite=Lax', $res->getHeaderLine('Set-Cookie'));
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $body = $this->j($res);
        $this->assertSame('admin', $body['data']['user']['username']);
        $this->assertSame(64, strlen($body['data']['csrf_token']));
        $this->assertNoLeak((string)$res->getBody());

        $me = $c->get('/api/session-me.php');
        $this->assertSame(200, $me->getStatusCode());
        $this->assertSame($body['data']['csrf_token'], $this->j($me)['data']['csrf_token']);
        $this->assertSame('admin@example.com', $this->j($me)['user']['email']);

        // logout needs CSRF
        $this->assertSame(403, $c->post('/api/session-logout.php')->getStatusCode());
        $out = $c->post('/api/session-logout.php', ['headers' => ['X-CSRF-Token' => $body['data']['csrf_token']]]);
        $this->assertSame(200, $out->getStatusCode());
        $this->assertSame(401, $c->get('/api/session-me.php')->getStatusCode());
        $this->assertSame(401, $c->post('/api/session-logout.php')->getStatusCode());
    }

    public function testLoginFailuresAndMethods(): void
    {
        $c = $this->client();
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'nope']]);
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('auth.invalid_credentials', $this->j($res)['error_object']['code']);
        $this->assertSame(401, $c->post('/api/session-login.php', ['json' => ['username' => 'ghost', 'password' => 'x']])->getStatusCode());
        $this->assertSame(400, $c->post('/api/session-login.php', ['json' => ['username' => 'admin']])->getStatusCode());
        $this->assertSame(400, $c->post('/api/session-login.php', ['body' => '{bad', 'headers' => ['Content-Type' => 'application/json']])->getStatusCode());
        $this->assertSame(405, $c->get('/api/session-login.php')->getStatusCode());
        // form-encoded login with email
        $res = $c->post('/api/session-login.php', ['form_params' => ['email' => 'admin@example.com', 'password' => $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode());
    }

    public function testAgentCannotLoginWithSession(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $res = $c->post('/api/create-user.php', ['json' => ['username' => 'amy', 'email' => 'amy@example.com', 'account_type' => 'agent', 'password' => 'agent-pass-123'], 'headers' => ['X-API-Key' => $key]]);
        $this->assertSame(201, $res->getStatusCode());
        $this->assertSame(401, $c->post('/api/session-login.php', ['json' => ['username' => 'amy', 'password' => 'agent-pass-123']])->getStatusCode());
    }

    public function testCsrfEnforcedOnSessionWritesOnly(): void
    {
        [$c, $csrf] = $this->login();
        $payload = ['json' => ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']];
        $res = $c->post('/api/create-user.php', $payload);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('auth.csrf_invalid', $this->j($res)['error_object']['code']);
        $this->assertSame(403, $c->post('/api/create-user.php', $payload + ['headers' => ['X-CSRF-Token' => 'wrong']])->getStatusCode());
        $this->assertSame(201, $c->post('/api/create-user.php', $payload + ['headers' => ['X-CSRF-Token' => $csrf]])->getStatusCode());
        // POST form field csrf_token also accepted
        $res = $c->post('/api/create-user.php', ['form_params' => ['username' => 'carl', 'email' => 'carl@example.com', 'password' => 'carl-pass-123', 'csrf_token' => $csrf]]);
        $this->assertSame(201, $res->getStatusCode());
        // GET reads need no CSRF
        $this->assertSame(200, $c->get('/api/list-users.php')->getStatusCode());
    }

    public function testBearerAndXApiKeyAuthAndQueryKeyRejected(): void
    {
        $key = $this->adminKey();
        $c = $this->client();
        $this->assertSame(200, $c->get('/api/list-users.php', ['headers' => ['Authorization' => 'Bearer ' . $key]])->getStatusCode());
        $this->assertSame(200, $c->get('/api/list-users.php', $this->k($key))->getStatusCode());
        $this->assertSame(401, $c->get('/api/list-users.php')->getStatusCode());
        $bad = $c->get('/api/list-users.php', $this->k('cal_' . str_repeat('a', 48)));
        $this->assertSame(401, $bad->getStatusCode());
        $this->assertSame('auth.invalid_api_key', $this->j($bad)['error_object']['code']);
        $q = $c->get('/api/list-users.php?api_key=' . $key);
        $this->assertSame(400, $q->getStatusCode());
        $this->assertSame('auth.query_key_rejected', $this->j($q)['error_object']['code']);
        // no CSRF needed for key writes
        $res = $c->post('/api/create-user.php', ['json' => ['username' => 'dan', 'email' => 'dan@example.com', 'password' => 'dan-pass-123'], 'headers' => ['Authorization' => 'Bearer ' . $key]]);
        $this->assertSame(201, $res->getStatusCode());
    }

    public function testUserEndpointsAdminGuardsAndValidation(): void
    {
        $adminKey = $this->adminKey();
        $c = $this->client();
        $create = fn(array $d, ?string $key = null) => $c->post('/api/create-user.php', ['json' => $d, 'headers' => ['X-API-Key' => $key ?? $adminKey]]);

        $res = $create(['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123', 'timezone' => 'Europe/Paris']);
        $this->assertSame(201, $res->getStatusCode());
        $bob = $this->j($res)['data']['user'];
        $this->assertSame('Europe/Paris', $bob['timezone']);
        $this->assertNoLeak((string)$res->getBody());
        $this->assertSame(409, $create(['username' => 'bob', 'email' => 'x@example.com', 'password' => 'bob-pass-123'])->getStatusCode());
        $this->assertSame(400, $create(['username' => 'zed', 'email' => 'bad', 'password' => 'bob-pass-123'])->getStatusCode());
        $this->assertSame(400, $create(['username' => 'zed', 'email' => 'z@example.com', 'password' => 'bob-pass-123', 'account_type' => 'alien'])->getStatusCode());
        $agent = $create(['username' => 'amy', 'email' => 'amy@example.com', 'account_type' => 'agent']);
        $this->assertSame(201, $agent->getStatusCode());

        // bob (non-admin human) key
        [$bc, $bcsrf] = $this->login('bob', 'bob-pass-123');
        $bk = $this->j($bc->post('/api/create-api-key.php', ['json' => ['name' => 'bobkey'], 'headers' => ['X-CSRF-Token' => $bcsrf]]))['data']['api_key']['api_key'];
        foreach (['/api/list-users.php', '/api/list-audit-logs.php'] as $p) {
            $r = $c->get($p, $this->k($bk));
            $this->assertSame(403, $r->getStatusCode());
            $this->assertSame('auth.forbidden', $this->j($r)['error_object']['code']);
        }
        $this->assertSame(403, $create(['username' => 'x1', 'email' => 'x1@example.com', 'password' => 'xxxxxxxx'], $bk)->getStatusCode());
        $this->assertSame(401, $c->post('/api/create-user.php', ['json' => []])->getStatusCode());

        // list filters
        $all = $this->j($c->get('/api/list-users.php', $this->k($adminKey)));
        $this->assertSame(3, $all['meta']['count']);
        $this->assertNoLeak(json_encode($all));
        $agents = $this->j($c->get('/api/list-users.php?account_type=agent', $this->k($adminKey)));
        $this->assertSame(['amy'], array_column($agents['data']['users'], 'username'));
        $this->assertSame(400, $c->get('/api/list-users.php?account_type=zzz', $this->k($adminKey))->getStatusCode());
        $this->assertSame(405, $c->post('/api/list-users.php', $this->k($adminKey))->getStatusCode());
    }

    public function testUpdateUserSelfAndAdmin(): void
    {
        $adminKey = $this->adminKey();
        $c = $this->client();
        $adm = ['headers' => ['X-API-Key' => $adminKey]];
        $bob = $this->j($c->post('/api/create-user.php', ['json' => ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']] + $adm))['data']['user'];
        $this->j($c->post('/api/create-user.php', ['json' => ['username' => 'eve', 'email' => 'eve@example.com', 'password' => 'eve-pass-123']] + $adm));

        [$bc, $csrf] = $this->login('bob', 'bob-pass-123');
        $h = ['X-CSRF-Token' => $csrf];
        $res = $bc->post('/api/update-user.php', ['json' => ['timezone' => 'UTC', 'skin_slug' => 'dark'], 'headers' => $h]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('UTC', $this->j($res)['data']['user']['timezone']);
        $this->assertSame(403, $bc->post('/api/update-user.php', ['json' => ['role' => 'admin'], 'headers' => $h])->getStatusCode());
        $this->assertSame(403, $bc->post('/api/update-user.php', ['json' => ['user_id' => 1, 'timezone' => 'UTC'], 'headers' => $h])->getStatusCode());
        $this->assertSame(400, $bc->post('/api/update-user.php', ['json' => [], 'headers' => $h])->getStatusCode());
        $this->assertSame(400, $bc->post('/api/update-user.php', ['json' => ['timezone' => 'Nope/Zone'], 'headers' => $h])->getStatusCode());
        $this->assertSame(403, $bc->post('/api/update-user.php', ['json' => ['timezone' => 'UTC']])->getStatusCode()); // no CSRF

        // admin updates others
        $res = $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'role' => 'admin', 'email' => 'bob2@example.com']] + $adm);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('admin', $this->j($res)['data']['user']['role']);
        $this->assertSame(409, $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'email' => 'eve@example.com']] + $adm)->getStatusCode());
        $this->assertSame(404, $c->post('/api/update-user.php', ['json' => ['user_id' => 9999, 'timezone' => 'UTC']] + $adm)->getStatusCode());
        // self lockout guard (admin key belongs to user 1)
        $this->assertSame(400, $c->post('/api/update-user.php', ['json' => ['role' => 'user']] + $adm)->getStatusCode());
        $this->assertSame(400, $c->post('/api/update-user.php', ['json' => ['is_active' => false]] + $adm)->getStatusCode());
        // deactivated user's key stops working and sessions drop
        $this->assertSame(200, $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'is_active' => false]] + $adm)->getStatusCode());
        $this->assertSame(401, $bc->get('/api/session-me.php')->getStatusCode());
    }

    public function testApiKeyLifecycleEndpoints(): void
    {
        $adminKey = $this->adminKey();
        $c = $this->client();
        $adm = ['headers' => ['X-API-Key' => $adminKey]];
        $bob = $this->j($c->post('/api/create-user.php', ['json' => ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']] + $adm))['data']['user'];
        $agent = $this->j($c->post('/api/create-user.php', ['json' => ['username' => 'amy', 'email' => 'amy@example.com', 'account_type' => 'agent']] + $adm))['data']['user'];

        // hidden bridge key exists for admin but is never listed
        require_once __DIR__ . '/../../../public/includes/auth.php';
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        putenv('CALENDAR_CRYPTO_KEY=integration-test-key');
        $bridgePlain = calGetOrCreateAmyBridgeApiKeyPlaintext(1, $pdo);
        putenv('CALENDAR_CRYPTO_KEY');

        $list = $c->get('/api/list-api-keys.php', $adm);
        $this->assertSame(200, $list->getStatusCode());
        $keys = $this->j($list)['data']['api_keys'];
        $this->assertSame(['admin-key'], array_column($keys, 'name'));
        $this->assertNoLeak((string)$list->getBody());
        $this->assertStringNotContainsString($bridgePlain, (string)$list->getBody());
        $this->assertStringNotContainsString($adminKey, (string)$list->getBody());
        $this->assertSame(200, $c->get('/api/list-api-keys.php?all=1', $adm)->getStatusCode());
        // bridge key does authenticate server-side, but cannot be revoked through the API
        $this->assertSame(200, $c->get('/api/list-users.php', $this->k($bridgePlain))->getStatusCode());
        $bridgeId = (int)$pdo->query("SELECT id FROM api_keys WHERE key_kind='amy_bridge'")->fetchColumn();
        $this->assertSame(404, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $bridgeId]] + $adm)->getStatusCode());

        // admin creates for bob; one-time plaintext
        $res = $c->post('/api/create-api-key.php', ['json' => ['user_id' => $bob['id'], 'name' => 'for-bob', 'scopes' => ['events:read'], 'expires_at' => '2999-01-01T00:00:00Z']] + $adm);
        $this->assertSame(201, $res->getStatusCode());
        $created = $this->j($res)['data']['api_key'];
        $this->assertMatchesRegularExpression('/^cal_[0-9a-f]{48}$/', $created['api_key']);
        $this->assertSame(['events:read'], $created['scopes']);
        $this->assertNoLeak((string)$res->getBody());
        $bobKey = $created['api_key'];
        $afterList = (string)$c->get('/api/list-api-keys.php?user_id=' . $bob['id'], $adm)->getBody();
        $this->assertStringNotContainsString($bobKey, $afterList);
        $this->assertStringContainsString($created['key_prefix'], $afterList);

        // validation
        foreach ([
            ['name' => ''], ['name' => 'x', 'scopes' => 'nope'], ['name' => 'x', 'expires_at' => '2001-01-01T00:00:00Z'],
            ['name' => 'x', 'expires_at' => 'garbage'],
        ] as $bad) {
            $this->assertSame(400, $c->post('/api/create-api-key.php', ['json' => $bad] + $adm)->getStatusCode(), json_encode($bad));
        }
        $this->assertSame(404, $c->post('/api/create-api-key.php', ['json' => ['name' => 'x', 'user_id' => 9999]] + $adm)->getStatusCode());

        // bob: sees only own, cannot see others, cannot create for others; can create own
        $bobH = $this->k($bobKey);
        $own = $this->j($c->get('/api/list-api-keys.php', $bobH))['data']['api_keys'];
        $this->assertSame(['for-bob'], array_column($own, 'name'));
        $this->assertSame(200, $c->get('/api/list-api-keys.php?user_id=' . $bob['id'], $bobH)->getStatusCode());
        $this->assertSame(403, $c->get('/api/list-api-keys.php?user_id=1', $bobH)->getStatusCode());
        $this->assertSame(403, $c->post('/api/create-api-key.php', ['json' => ['name' => 'x', 'user_id' => 1]] + $bobH)->getStatusCode());
        $self = $c->post('/api/create-api-key.php', ['json' => ['name' => 'bob-second']] + $bobH);
        $this->assertSame(201, $self->getStatusCode());
        $secondId = $this->j($self)['data']['api_key']['id'];

        // agents cannot mint keys for themselves; admin can mint for agent
        $agentKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['user_id' => $agent['id'], 'name' => 'agent-key']] + $adm))['data']['api_key']['api_key'];
        $r = $c->post('/api/create-api-key.php', ['json' => ['name' => 'x']] + $this->k($agentKey));
        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('auth.human_required', $this->j($r)['error_object']['code']);
        $this->assertSame(200, $c->get('/api/list-api-keys.php', $this->k($agentKey))->getStatusCode());

        // revoke: stranger denied, owner ok, repeat conflicts, admin ok, missing 404
        $this->assertSame(403, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => 1]] + $bobH)->getStatusCode());
        $this->assertSame(200, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $secondId]] + $bobH)->getStatusCode());
        $this->assertSame(409, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $secondId]] + $bobH)->getStatusCode());
        $this->assertSame(404, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => 99999]] + $adm)->getStatusCode());
        $this->assertSame(404, $c->post('/api/revoke-api-key.php', ['json' => []] + $adm)->getStatusCode());
        $this->assertSame(200, $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $created['id']]] + $adm)->getStatusCode());
        $this->assertSame(401, $c->get('/api/list-api-keys.php', $bobH)->getStatusCode());
    }

    public function testAuditLogEndpointAndCoverageOfActions(): void
    {
        $adminKey = $this->adminKey();
        $c = $this->client();
        $adm = ['headers' => ['X-API-Key' => $adminKey]];
        $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'bad']]);
        $bob = $this->j($c->post('/api/create-user.php', ['json' => ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']] + $adm))['data']['user'];
        $c->post('/api/update-user.php', ['json' => ['user_id' => $bob['id'], 'timezone' => 'UTC', 'password' => 'new-secret-pass']] + $adm);
        $kid = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'k']] + $adm))['data']['api_key']['id'];
        $c->post('/api/revoke-api-key.php', ['json' => ['key_id' => $kid]] + $adm);

        $res = $c->get('/api/list-audit-logs.php', $adm);
        $this->assertSame(200, $res->getStatusCode());
        $raw = (string)$res->getBody();
        $this->assertNoLeak($raw);
        $this->assertStringNotContainsString('new-secret-pass', $raw);
        $this->assertStringNotContainsString($adminKey, $raw);
        $actions = array_column($this->j($res)['data']['audit_logs'], 'action');
        foreach (['auth.login', 'auth.login_failed', 'user.create', 'user.update', 'api_key.create', 'api_key.revoke'] as $a) {
            $this->assertContains($a, $actions);
        }
        $one = $this->j($c->get('/api/list-audit-logs.php?action=user.create&limit=1', $adm))['data']['audit_logs'];
        $this->assertCount(1, $one);
        $this->assertSame('user.create', $one[0]['action']);
        $this->assertSame(1, $one[0]['actor_user_id']);
        $byType = $this->j($c->get('/api/list-audit-logs.php?entity_type=api_key&actor_user_id=1', $adm))['data']['audit_logs'];
        $this->assertNotEmpty($byType);
        foreach ($byType as $row) {
            $this->assertSame('api_key', $row['entity_type']);
        }
        $this->assertSame(405, $c->post('/api/list-audit-logs.php', $adm)->getStatusCode());
    }
}
