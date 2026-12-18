<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Live `php -S` tests for the public booking page /book.php (VISUAL-SPEC §9, Athena locked #3). */
final class PublicBookingPageTest extends TestCase
{
    private const OWNER_EMAIL = 'alice-private-owner@example.com';

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $aliceKey = '';
    private string $adminCsrf = '';
    private ?CookieJar $adminJar = null;
    private int $aliceId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/book.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['CALENDAR_DB_PATH' => $this->dbPath]);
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

        $this->adminJar = new CookieJar();
        $c = $this->client($this->adminJar);
        $this->adminCsrf = $this->j($c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]))['data']['csrf_token'];
        $h = ['X-CSRF-Token' => $this->adminCsrf];
        $u = $this->j($c->post('/api/create-user.php', ['json' => [
            'username' => 'alice', 'email' => self::OWNER_EMAIL, 'password' => 'correct-horse', 'account_type' => 'human', 'timezone' => 'America/Chicago',
        ], 'headers' => $h]));
        $this->aliceId = (int)$u['data']['user']['id'];
        $this->aliceKey = $this->j($c->post('/api/create-api-key.php', ['json' => ['name' => 'alice', 'user_id' => $this->aliceId], 'headers' => $h]))['data']['api_key']['api_key'];
        $cal = $this->api('POST', 'create-calendar.php', ['name' => 'Work']);
        $calId = $cal['data']['calendar']['id'];

        $this->mkType([
            'slug' => 'intro-call', 'title' => 'Intro <Call> & "Chat"', 'calendar_id' => $calId, 'duration_minutes' => 30,
            'description' => "Let's talk.\n<script>alert('xss')</script>",
            'location_type' => 'video', 'location_value' => 'https://meet.example.com/secret-room',
            'min_notice_minutes' => 0, 'max_advance_days' => 30,
            'questions_json' => [['id' => 'topic', 'label' => 'Topic', 'type' => 'text', 'required' => true]],
        ]);
        $this->mkType(['slug' => 'paused', 'title' => 'Paused Type', 'calendar_id' => $calId, 'is_active' => false]);
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        parent::tearDown();
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 15, 'cookies' => $jar ?? false, 'allow_redirects' => false]);
    }

    private function j(ResponseInterface $res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, 'non-JSON body: ' . $res->getBody());
        return $d;
    }

    private function api(string $method, string $path, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $this->aliceKey]];
        $opts[$method === 'GET' ? 'query' : 'json'] = $data;
        return $this->j($this->client()->request($method, '/api/' . $path, $opts));
    }

    private function mkType(array $data): void
    {
        $b = $this->api('POST', 'create-booking-type.php', $data);
        $this->assertTrue($b['success'] ?? false, json_encode($b));
    }

    /** @return array{0:int,1:string,2:ResponseInterface} */
    private function page(string $query): array
    {
        $res = $this->client()->get('/book.php' . $query);
        return [$res->getStatusCode(), (string)$res->getBody(), $res];
    }

    private function setAppSetting(string $key, string $value): void
    {
        $db = new \PDO('sqlite:' . $this->dbPath);
        $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $db->prepare(
            'INSERT INTO app_settings (key, value, updated_at) VALUES (:k, :v, :t)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
        )->execute([':k' => $key, ':v' => $value, ':t' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    private function assertNoAdminChrome(string $html): void
    {
        foreach (['data-skin-comp', '/assets/skins/', 'fonts.googleapis', 'fonts.gstatic', 'cal-amy-bubble', 'Ask Amy', 'data-amy-context',
                     'navbar', 'calendar-base.css', 'cal-shell.js', 'bootstrap', 'Fraunces', 'Barlow', 'Teko', 'Crimson'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $html, "admin chrome leaked: $needle");
        }
    }

    private function assertNoLeaks(string $html): void
    {
        foreach ([self::OWNER_EMAIL, 'admin@example.com', 'meet.example.com', 'secret-room', 'owner_user_id', 'calendar_id',
                     'Stack trace', 'Fatal error', 'Warning:', 'Notice:', 'Deprecated:', '.php on line', 'PDOException', '/root/', 'CalDomainException'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, "leaked: $needle");
        }
    }

    public function testActiveSlugRendersNeutralStandalonePage(): void
    {
        [$status, $html, $res] = $this->page('?slug=intro-call');
        $this->assertSame(200, $status);
        $this->assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
        $csp = $res->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);

        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--book-accent:#0047ff">', $html);
        $this->assertNoAdminChrome($html);
        $this->assertNoLeaks($html);

        // Exactly one stylesheet and one script: book.css + book.js.
        $this->assertSame(1, preg_match_all('/<link\b[^>]*rel="stylesheet"/i', $html));
        $this->assertStringContainsString('href="/assets/css/book.css', $html);
        $this->assertSame(1, preg_match_all('/<script\b/i', $html));
        $this->assertMatchesRegularExpression('#<script type="module" src="/assets/js/book\.js[^"]*"></script>#', $html);

        // Escaping: title and description never emit raw markup.
        $this->assertStringNotContainsString("<script>alert('xss')</script>", $html);
        $this->assertStringNotContainsString('Intro <Call>', $html);
        $this->assertStringContainsString('Intro &lt;Call&gt; &amp; &quot;Chat&quot;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;xss&#039;)&lt;/script&gt;', $html);

        // Server-rendered context for instant first paint.
        $this->assertStringContainsString('30 min', $html);
        $this->assertStringContainsString('Video call', $html);
        $this->assertStringContainsString('class="book-avatar" aria-hidden="true">A</span>', $html);
        $this->assertMatchesRegularExpression('#<option value="America/Chicago" selected>#', $html);
        $this->assertStringContainsString('<optgroup label="Europe">', $html);
        $this->assertStringContainsString('data-clock="12"', $html);
        $this->assertStringContainsString('data-clock="24"', $html);

        // Honeypot + form fields.
        $this->assertMatchesRegularExpression('#<input id="book-website" name="website" type="text" tabindex="-1" autocomplete="off">#', $html);
        foreach (['name="guest_name"', 'name="guest_email"', 'name="notes"', 'Confirm Booking', '← Back', 'Download .ics', 'Add to Google Calendar'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        // data-book-meta: attribute-escaped JSON with safe public fields only.
        $this->assertSame(1, preg_match('/data-book-meta="([^"]*)"/', $html, $m));
        $meta = json_decode(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        $this->assertIsArray($meta);
        $this->assertSame('intro-call', $meta['slug']);
        $this->assertSame('Intro <Call> & "Chat"', $meta['title']);
        $this->assertSame(30, $meta['duration_minutes']);
        $this->assertSame('America/Chicago', $meta['host_timezone']);
        $this->assertSame('alice', $meta['host']['display_name']);
        $this->assertSame('topic', $meta['questions'][0]['id']);
        $this->assertSame('#0047ff', $meta['book_accent']);
        $flat = json_encode($meta);
        $this->assertStringNotContainsString('email', strtolower(str_replace('guest_email', '', $flat)));
        $this->assertArrayNotHasKey('location_value', $meta);
        $this->assertArrayNotHasKey('owner_user_id', $meta);
    }

    public function testConfiguredAccentIsEmittedAndUnsafeAccentFallsBack(): void
    {
        $this->setAppSetting('book_accent', '#0B5D3B');
        [$status, $html] = $this->page('?slug=intro-call');
        $this->assertSame(200, $status);
        $this->assertStringContainsString('style="--book-accent:#0b5d3b"', $html);

        // Low contrast (and injection attempts) stored behind the validator's back never reach the page.
        foreach (['#ffff00', 'red;background:url(x)', '"><script>alert(1)</script>'] as $bad) {
            $this->setAppSetting('book_accent', $bad);
            [$status, $html] = $this->page('?slug=intro-call');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('style="--book-accent:#0047ff"', $html, $bad);
            $this->assertStringNotContainsString('url(x)', $html);
            $this->assertStringNotContainsString('<script>alert(1)', $html);
        }
    }

    public function testMissingUnknownInactiveAndMalformedSlugsGetClean404(): void
    {
        foreach (['', '?slug=', '?slug=nope-not-here', '?slug=paused', '?slug=..%2F..%2Fetc%2Fpasswd', '?slug[]=intro-call', '?slug=%27%20OR%201%3D1--', '?slug=INTRO-CALL'] as $q) {
            [$status, $html, $res] = $this->page($q);
            $this->assertSame(404, $status, $q);
            $this->assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
            $this->assertStringContainsString("This booking page isn't available", $html, $q);
            $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
            $this->assertStringContainsString('--book-accent:#0047ff', $html);
            $this->assertStringContainsString('/assets/css/book.css', $html);
            $this->assertStringNotContainsString('book.js', $html, 'no booking app on 404');
            $this->assertStringNotContainsString('data-book-meta', $html);
            $this->assertStringNotContainsString('Paused Type', $html, 'inactive type title leaked');
            $this->assertNoAdminChrome($html);
            $this->assertNoLeaks($html);
        }
    }

    public function testDeactivatedHostGets404(): void
    {
        [$status] = $this->page('?slug=intro-call');
        $this->assertSame(200, $status);
        $r = $this->j($this->client($this->adminJar)->post('/api/update-user.php', [
            'json' => ['user_id' => $this->aliceId, 'is_active' => false], 'headers' => ['X-CSRF-Token' => $this->adminCsrf],
        ]));
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        [$status, $html] = $this->page('?slug=intro-call');
        $this->assertSame(404, $status);
        $this->assertNoLeaks($html);
        $this->assertStringNotContainsString('Intro &lt;Call&gt;', $html);
    }

    public function testStandaloneAssetsAreServedWithoutSkinDependencies(): void
    {
        $css = $this->client()->get('/assets/css/book.css');
        $this->assertSame(200, $css->getStatusCode());
        $body = (string)$css->getBody();
        $this->assertStringContainsString('--book-accent', $body);
        $this->assertStringContainsString('-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif', $body);
        $this->assertStringContainsString('280px minmax(0, 1fr) 260px', $body);
        $this->assertStringContainsString('max-width: 1060px', $body);
        $this->assertStringNotContainsString('@import', $body);
        $this->assertStringNotContainsString('--cal-', $body);
        $this->assertNoAdminChrome($body);

        $js = $this->client()->get('/assets/js/book.js');
        $this->assertSame(200, $js->getStatusCode());
        $src = (string)$js->getBody();
        foreach (['/api/public-booking-slots.php', '/api/public-book.php', 'nearest_slots', 'resolvedOptions().timeZone',
                     'localStorage', 'URL.createObjectURL', 'calendar.google.com', 'That time was just taken. Pick one of these nearest open times:',
                     'Request sent — pending host approval'] as $needle) {
            $this->assertStringContainsString($needle, $src);
        }
        $this->assertStringNotContainsString('innerHTML', $src);
        $this->assertStringNotContainsString('fonts.googleapis', $src);
    }

    public function testPageApisDriveTheFlow(): void
    {
        // The page's JS contract: slots come back as UTC instants; booking returns ics + both timezones.
        $start = gmdate('Y-m-d\TH:i:s\Z');
        $end = gmdate('Y-m-d\TH:i:s\Z', time() + 14 * 86400);
        $slots = $this->j($this->client()->get('/api/public-booking-slots.php', ['query' => ['slug' => 'intro-call', 'start_utc' => $start, 'end_utc' => $end]]));
        $this->assertTrue($slots['success']);
        $this->assertNotEmpty($slots['data']['slots']);
        $slot = $slots['data']['slots'][0];

        $body = ['slug' => 'intro-call', 'start_utc' => $slot['start_utc'], 'guest_name' => 'Gina', 'guest_email' => 'gina@example.com',
            'guest_timezone' => 'Europe/Berlin', 'answers' => ['topic' => 'Hello'], 'website' => ''];
        $res = $this->client()->post('/api/public-book.php', ['json' => $body]);
        $this->assertSame(201, $res->getStatusCode(), (string)$res->getBody());
        $ok = $this->j($res)['data'];
        $this->assertStringContainsString('BEGIN:VCALENDAR', $ok['ics']);
        $this->assertStringEndsWith('.ics', $ok['ics_filename']);
        $this->assertSame('Europe/Berlin', $ok['booking']['guest_time']['timezone']);
        $this->assertSame('America/Chicago', $ok['booking']['host_time']['timezone']);

        $race = $this->client()->post('/api/public-book.php', ['json' => array_merge($body, ['guest_email' => 'late@example.com'])]);
        $this->assertSame(409, $race->getStatusCode());
        $rb = $this->j($race);
        $this->assertSame('booking.slot_taken', $rb['error_object']['code']);
        $this->assertIsArray($rb['nearest_slots']);
        $this->assertNotContains($slot['start_utc'], array_column($rb['nearest_slots'], 'start_utc'));

        // The page still renders after bookings exist and leaks no guest data.
        [$status, $html] = $this->page('?slug=intro-call');
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('gina@example.com', $html);
    }
}
