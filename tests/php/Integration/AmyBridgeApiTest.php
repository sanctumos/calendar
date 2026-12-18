<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Live `php -S` round-trip: browser send -> worker poll -> worker reply -> browser messages. */
final class AmyBridgeApiTest extends TestCase
{
    private const SECRET = 'worker-secret-xyz';

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $pw = 'admin-pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/amy.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=' . $this->pw], ['CALENDAR_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        $this->startServer(self::SECRET);
    }

    private function startServer(?string $secret): void
    {
        $this->server?->stop();
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $env = ['CALENDAR_DB_PATH' => $this->dbPath, 'CALENDAR_CRYPTO_KEY' => 'integration-test-key'];
        $env['CALENDAR_AMY_BRIDGE_POLL_SECRET'] = $secret ?? '';
        $this->server = new Process([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../../../public'], null, $env);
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

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    private function client(): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'cookies' => new CookieJar()]);
    }

    private function j(ResponseInterface $r): array
    {
        $d = json_decode((string)$r->getBody(), true);
        $this->assertIsArray($d, (string)$r->getBody());
        return $d;
    }

    /** @return array{0:Client,1:array<string,string>} */
    private function login(): array
    {
        $c = $this->client();
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => $this->pw]]);
        $this->assertSame(200, $res->getStatusCode());
        return [$c, ['X-CSRF-Token' => $this->j($res)['data']['csrf_token']]];
    }

    private function worker(string $secret = self::SECRET): array
    {
        return ['Authorization' => 'Bearer ' . $secret];
    }

    public function testFullRoundTrip(): void
    {
        [$c, $csrf] = $this->login();
        $ctx = ['page' => 'calendar', 'view' => 'week', 'range_start' => '2026-12-14', 'range_end' => '2026-12-20', 'selected_event_id' => 5];

        $res = $c->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => 'Move this to Friday', 'context' => $ctx]]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $sent = $this->j($res)['data'];
        $threadId = $sent['thread_id'];
        $msgId = $sent['message']['id'];
        $this->assertSame('pending', $sent['message']['status']);
        $this->assertStringNotContainsString('api_key', json_encode($sent));

        // Worker poll: wrong / missing secret rejected.
        $this->assertSame(401, $this->client()->get('/amy-bridge/poll.php')->getStatusCode());
        $this->assertSame(401, $this->client()->get('/amy-bridge/poll.php', ['headers' => $this->worker('wrong')])->getStatusCode());
        // A browser session alone is not a worker.
        $this->assertSame(401, $c->get('/amy-bridge/poll.php')->getStatusCode());

        $res = $this->client()->get('/amy-bridge/poll.php', ['headers' => $this->worker()]);
        $this->assertSame(200, $res->getStatusCode());
        $batch = $this->j($res)['data']['messages'];
        $this->assertCount(1, $batch);
        $m = $batch[0];
        $this->assertSame($msgId, $m['message_id']);
        $this->assertSame('admin', $m['username']);
        $this->assertSame('Move this to Friday', $m['body']);
        $this->assertSame('week', $m['page_context']['view']);
        $this->assertSame(5, $m['page_context']['selected_event_id']);
        $this->assertMatchesRegularExpression('/^cal_[0-9a-f]{48}$/', $m['api_key']);

        // The hidden key works against the Calendar API as the user.
        $me = $this->client()->get('/api/proposals-count.php', ['headers' => ['X-API-Key' => $m['api_key']]]);
        $this->assertSame(200, $me->getStatusCode(), (string)$me->getBody());

        // No double claim.
        $again = $this->client()->post('/amy-bridge/poll.php', ['headers' => $this->worker()]);
        $this->assertSame([], $this->j($again)['data']['messages']);

        // Browser sees the claimed message but never the key.
        $res = $c->get('/amy-bridge/messages.php?thread_id=' . $threadId);
        $body = (string)$res->getBody();
        $this->assertStringNotContainsString($m['api_key'], $body);
        $this->assertSame('claimed', $this->j($res)['data']['messages'][0]['status']);

        // Worker reply (X-Amy-Bridge-Secret header variant).
        $res = $this->client()->post('/amy-bridge/reply.php', [
            'headers' => ['X-Amy-Bridge-Secret' => self::SECRET],
            'json' => ['thread_id' => $threadId, 'in_reply_to_id' => $msgId, 'body' => '<b>Done</b>', 'meta' => ['proposal_id' => 9]],
        ]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());

        $res = $c->get('/amy-bridge/messages.php?thread_id=' . $threadId . '&after_id=' . $msgId);
        $data = $this->j($res)['data'];
        $this->assertTrue($data['enabled']);
        $this->assertCount(1, $data['messages']);
        $this->assertSame('out', $data['messages'][0]['direction']);
        $this->assertSame('<b>Done</b>', $data['messages'][0]['body'], 'stored verbatim; client renders with textContent');
        $this->assertSame(9, $data['messages'][0]['meta']['proposal_id']);

        // Clear.
        $this->assertSame(404, $c->post('/amy-bridge/clear.php', ['headers' => $csrf, 'json' => ['thread_id' => 'nope']])->getStatusCode());
        $this->assertSame(200, $c->post('/amy-bridge/clear.php', ['headers' => $csrf, 'json' => ['thread_id' => $threadId]])->getStatusCode());
        $this->assertSame([], $this->j($c->get('/amy-bridge/messages.php'))['data']['messages']);
    }

    public function testWorkerReportsErrorAndReplyValidation(): void
    {
        [$c, $csrf] = $this->login();
        $sent = $this->j($c->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => 'hi']]))['data'];
        $w = $this->client();
        $res = $w->post('/amy-bridge/reply.php', ['headers' => $this->worker(), 'json' => ['message_id' => $sent['message']['id'], 'error' => 'llm down']]);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('error', $this->j($c->get('/amy-bridge/messages.php'))['data']['messages'][0]['status']);

        $this->assertSame(404, $w->post('/amy-bridge/reply.php', ['headers' => $this->worker(), 'json' => ['thread_id' => 'zzz', 'body' => 'x']])->getStatusCode());
        $this->assertSame(400, $w->post('/amy-bridge/reply.php', ['headers' => $this->worker(), 'json' => ['thread_id' => $sent['thread_id'], 'body' => '']])->getStatusCode());
        $this->assertSame(401, $w->post('/amy-bridge/reply.php', ['json' => ['thread_id' => $sent['thread_id'], 'body' => 'x']])->getStatusCode());
        $this->assertSame(405, $w->get('/amy-bridge/reply.php', ['headers' => $this->worker()])->getStatusCode());
    }

    public function testBrowserEndpointsRequireSessionCsrfAndHuman(): void
    {
        $anon = $this->client();
        $this->assertSame(401, $anon->get('/amy-bridge/messages.php')->getStatusCode());
        $this->assertSame(401, $anon->post('/amy-bridge/send.php', ['json' => ['body' => 'x']])->getStatusCode());

        [$c] = $this->login();
        $this->assertSame(403, $c->post('/amy-bridge/send.php', ['json' => ['body' => 'x']])->getStatusCode(), 'CSRF required');
        $this->assertSame(403, $c->post('/amy-bridge/clear.php', ['json' => ['thread_id' => 'x']])->getStatusCode());
        $this->assertSame(405, $c->get('/amy-bridge/send.php')->getStatusCode());
        [$c2, $csrf] = $this->login();
        $this->assertSame(400, $c2->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => '  ']])->getStatusCode());
        $this->assertSame(404, $c2->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => 'x', 'thread_id' => 'foreign']])->getStatusCode());
        // context may arrive as a JSON string (data-amy-context attribute value).
        $res = $c2->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => 'x', 'context' => json_encode(['view' => 'day'])]]);
        $this->assertSame(201, $res->getStatusCode());
    }

    public function testUnconfiguredBridge(): void
    {
        $this->startServer(null);
        [$c, $csrf] = $this->login();
        $this->assertSame(503, $this->client()->get('/amy-bridge/poll.php', ['headers' => $this->worker()])->getStatusCode());
        $res = $c->post('/amy-bridge/send.php', ['headers' => $csrf, 'json' => ['body' => 'hello?']]);
        $this->assertSame(503, $res->getStatusCode());
        $this->assertFalse($this->j($c->get('/amy-bridge/messages.php'))['data']['enabled']);

        $html = (string)$c->get('/admin/companion.php')->getBody();
        $this->assertStringContainsString('data-amy-enabled="0"', $html);
    }

    public function testCompanionAndBubbleRender(): void
    {
        [$c] = $this->login();
        $res = $c->get('/admin/companion.php?ctx=' . rawurlencode(json_encode(['view' => 'week', 'page' => 'calendar'])));
        $this->assertSame(200, $res->getStatusCode());
        $html = (string)$res->getBody();
        $this->assertStringContainsString('id="amy-companion"', $html);
        $this->assertStringContainsString('data-amy-enabled="1"', $html);
        $this->assertStringContainsString('/assets/js/ask-amy.js', $html);
        $this->assertStringContainsString('Quick context', $html);
        $this->assertStringContainsString('0 pending', $html);
        $this->assertStringNotContainsString('cal-amy-bubble', $html, 'no bubble on the companion');
        $this->assertStringContainsString('&quot;view&quot;:&quot;week&quot;', $html);

        // Malformed ctx is ignored, not fatal.
        $this->assertSame(200, $c->get('/admin/companion.php?ctx=%7Bnot-json')->getStatusCode());

        // Bubble on a normal admin page (settings) and never on login.
        $settings = (string)$c->get('/admin/settings.php')->getBody();
        $this->assertStringContainsString('class="cal-amy-bubble"', $settings);
        $this->assertStringContainsString('aria-label="Ask Amy"', $settings);

        $this->assertSame(302, $this->client()->get('/admin/companion.php')->getStatusCode());
        $this->assertSame(200, $this->client()->get('/assets/js/ask-amy.js')->getStatusCode());
    }
}
