<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use PDO;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

final class ExternalFeedsApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $db = '';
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
        $this->db = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['CALENDAR_DB_PATH' => $this->db]);
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'],
            null,
            ['CALENDAR_DB_PATH' => $this->db, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key']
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

        $jar = new \GuzzleHttp\Cookie\CookieJar();
        $c = new Client(['base_uri' => $this->base, 'http_errors' => false, 'cookies' => $jar]);
        $csrf = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]))['data']['csrf_token'];
        $h = ['X-CSRF-Token' => $csrf];
        foreach (['alice', 'bob'] as $u) {
            $id = $this->j($c->post('/api/create-user.php', ['json' => ['username' => $u, 'email' => "$u@example.com", 'password' => 'correct-horse'], 'headers' => $h]))['data']['user']['id'];
            $key = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => $u, 'user_id' => $id], 'headers' => $h]))['data']['api_key']['api_key'];
            if ($u === 'alice') {
                $this->aliceKey = $key;
                $this->aliceId = (int)$id;
            } else {
                $this->bobKey = $key;
            }
        }
    }

    private function client(): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 30]);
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

    public function testSsrfRejectedOnCreateAndUpdate(): void
    {
        foreach (['http://127.0.0.1/a.ics', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/a.ics', 'file:///etc/passwd', 'http://localhost/a.ics', 'http://10.0.0.1/a.ics', 'http://[::ffff:127.0.0.1]/'] as $u) {
            [$s, $b] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => 'Evil', 'url' => $u]);
            $this->assertSame(422, $s, $u . ' ' . json_encode($b));
            $this->assertSame('feed.url_blocked', $b['error_object']['code']);
        }
        $this->assertCount(0, $this->api($this->aliceKey, 'GET', 'list-external-feeds.php')[1]['data']['feeds']);

        [, $b] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => 'Ok', 'url' => 'https://93.184.216.34/a.ics']);
        [$s] = $this->api($this->aliceKey, 'POST', 'update-external-feed.php', ['id' => $b['data']['feed']['id'], 'url' => 'http://192.168.1.1/x']);
        $this->assertSame(422, $s);
    }

    public function testCrudValidationAuthAndIsolation(): void
    {
        [$s, $b] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => 'Work', 'url' => 'https://93.184.216.34/secret-token.ics', 'poll_interval_minutes' => 30]);
        $this->assertSame(201, $s, json_encode($b));
        $feed = $b['data']['feed'];
        $this->assertSame('https://93.184.216.34/…', $feed['url_masked']);
        $this->assertStringNotContainsString('secret-token', json_encode($b));
        $id = $feed['id'];

        [$s] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => '', 'url' => 'https://93.184.216.34/a.ics']);
        $this->assertSame(400, $s);
        [$s] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => 'x', 'url' => 'https://93.184.216.34/', 'owner_user_id' => 1]);
        $this->assertSame(403, $s);

        [$s, $b] = $this->api($this->aliceKey, 'GET', 'list-external-feeds.php');
        $this->assertSame([200, 1], [$s, $b['meta']['count']]);
        [$s] = $this->api($this->aliceKey, 'GET', 'list-external-feeds.php', ['owner_user_id' => 1]);
        $this->assertSame(403, $s);
        $this->assertSame(0, $this->api($this->bobKey, 'GET', 'list-external-feeds.php')[1]['meta']['count']);

        [$s, $b] = $this->api($this->aliceKey, 'POST', 'update-external-feed.php', ['id' => $id, 'name' => 'Renamed', 'is_enabled' => false]);
        $this->assertSame([200, 'Renamed', false], [$s, $b['data']['feed']['name'], $b['data']['feed']['is_enabled']]);

        // bob cannot touch alice's feed
        foreach (['update-external-feed.php', 'sync-external-feed.php', 'delete-external-feed.php'] as $ep) {
            $this->assertSame(404, $this->api($this->bobKey, 'POST', $ep, ['id' => $id, 'name' => 'x'])[0], $ep);
        }
        $this->assertSame(404, $this->api($this->aliceKey, 'POST', 'update-external-feed.php', ['id' => 9999])[0]);
        $this->assertSame(401, $this->client()->get('/api/list-external-feeds.php', ['http_errors' => false])->getStatusCode());
        $this->assertSame(405, $this->api($this->aliceKey, 'GET', 'create-external-feed.php')[0]);

        [$s, $b] = $this->api($this->aliceKey, 'POST', 'delete-external-feed.php', ['id' => $id]);
        $this->assertSame([200, true], [$s, $b['data']['deleted']]);
        $this->assertSame(404, $this->api($this->aliceKey, 'POST', 'delete-external-feed.php', ['id' => $id])[0]);
    }

    public function testSyncNowRecordsErrorWhenBlockedAndBusyListing(): void
    {
        [, $b] = $this->api($this->aliceKey, 'POST', 'create-external-feed.php', ['name' => 'Work', 'url' => 'https://93.184.216.34/a.ics', 'include_in_freebusy' => false]);
        $id = $b['data']['feed']['id'];

        // Rewrite the stored URL to loopback (as DNS rebinding / a legacy row would): Sync Now must refuse it.
        putenv('CALENDAR_CRYPTO_KEY=integration-test-key');
        $pdo = new PDO('sqlite:' . $this->db);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../../../public/includes/config.php';
        $pdo->prepare('UPDATE external_feeds SET url_ciphertext = :c WHERE id = :i')->execute([':c' => calEncryptSecret($this->base . '/api/health.php'), ':i' => $id]);
        [$s, $b] = $this->api($this->aliceKey, 'POST', 'sync-external-feed.php', ['id' => $id]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('error', $b['data']['sync']['status']);
        $this->assertStringStartsWith('Blocked:', $b['data']['sync']['error']);
        $this->assertSame('error', $b['data']['feed']['last_status']);

        // busy blocks (seeded as the sync engine would store them)
        $t = '2030-01-01T00:00:00Z';
        $ins = $pdo->prepare("INSERT INTO external_busy_blocks (feed_id, event_uid, starts_at, ends_at, summary, transparency, synced_at) VALUES (?, 'h', ?, ?, 'Busy', 'opaque', '$t')");
        $ins->execute([$id, '2030-01-05T10:00:00Z', '2030-01-05T11:00:00Z']);
        $ins->execute([$id, '2030-03-05T10:00:00Z', '2030-03-05T11:00:00Z']);

        $q = ['start_utc' => '2030-01-01T00:00:00Z', 'end_utc' => '2030-02-01T00:00:00Z'];
        [$s, $b] = $this->api($this->aliceKey, 'GET', 'list-external-busy.php', $q);
        $this->assertSame([200, 1, 'Busy'], [$s, $b['meta']['count'], $b['data']['blocks'][0]['label']]);
        $this->assertArrayNotHasKey('summary', $b['data']['blocks'][0]);
        $this->assertSame(0, $this->api($this->aliceKey, 'GET', 'list-external-busy.php', $q + ['only_freebusy' => 'true'])[1]['meta']['count']);
        $this->assertSame(0, $this->api($this->bobKey, 'GET', 'list-external-busy.php', $q)[1]['meta']['count']);
        $this->assertSame(400, $this->api($this->aliceKey, 'GET', 'list-external-busy.php', ['start_utc' => 'x'])[0]);
        $this->assertSame(400, $this->api($this->aliceKey, 'GET', 'list-external-busy.php', ['start_utc' => $q['end_utc'], 'end_utc' => $q['start_utc']])[0]);

        // deleting the feed cascades the blocks
        $this->api($this->aliceKey, 'POST', 'delete-external-feed.php', ['id' => $id]);
        $this->assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM external_busy_blocks')->fetchColumn());
    }
}
