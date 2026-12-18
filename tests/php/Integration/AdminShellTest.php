<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Live `php -S` tests for the admin shell: login, redirects, Settings across all skins, logout. */
final class AdminShellTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/shell.db';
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

    private function client(?CookieJar $jar = null): Client
    {
        return new Client([
            'base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10,
            'allow_redirects' => false, 'cookies' => $jar ?? new CookieJar(),
        ]);
    }

    private function body(ResponseInterface $r): string
    {
        return (string)$r->getBody();
    }

    private function csrfFrom(string $html): string
    {
        $this->assertMatchesRegularExpression('/name="csrf_token" value="([0-9a-f]{64})"/', $html);
        preg_match('/name="csrf_token" value="([0-9a-f]{64})"/', $html, $m);
        return $m[1];
    }

    private function assertRedirect(ResponseInterface $r, string $location, int $status = 302): void
    {
        $this->assertSame($status, $r->getStatusCode(), $this->body($r));
        $this->assertSame($location, $r->getHeaderLine('Location'));
    }

    /** @return array{0:Client,1:string} logged-in client + CSRF token */
    private function login(string $user = 'admin', ?string $pw = null): array
    {
        $c = $this->client();
        $token = $this->csrfFrom($this->body($c->get('/admin/login.php')));
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => $user, 'password' => $pw ?? $this->adminPw]]);
        $this->assertRedirect($res, '/admin/index.php');
        return [$c, $this->csrfFrom($this->body($c->get('/admin/settings.php')))];
    }

    private function skinOf(string $html): array
    {
        $this->assertMatchesRegularExpression('/<html lang="en" data-skin-comp="([a-z]+)" data-bs-theme="(light|dark)">/', $html);
        preg_match('/<html lang="en" data-skin-comp="([a-z]+)" data-bs-theme="(light|dark)">/', $html, $m);
        return [$m[1], $m[2]];
    }

    private function createUser(Client $admin, string $csrf, string $name, string $role = 'user'): void
    {
        $res = $admin->post('/api/create-user.php', [
            'json' => ['username' => $name, 'email' => "$name@example.com", 'password' => "$name-pass-123", 'role' => $role],
            'headers' => ['X-CSRF-Token' => $csrf],
        ]);
        $this->assertSame(201, $res->getStatusCode(), $this->body($res));
    }

    public function testUnauthenticatedRedirects(): void
    {
        $c = $this->client();
        $this->assertRedirect($c->get('/'), '/admin/login.php');
        $this->assertRedirect($c->get('/index.php'), '/admin/login.php');
        $this->assertRedirect($c->get('/admin/settings.php?tab=availability'), '/admin/login.php?next=' . rawurlencode('/admin/settings.php?tab=availability'));
        $this->assertRedirect($c->get('/admin/logout.php'), '/admin/login.php');
        $res = $c->get('/admin/settings.php');
        $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $this->assertSame('nosniff', $res->getHeaderLine('X-Content-Type-Options'));
    }

    public function testLoginFlow(): void
    {
        $c = $this->client();
        $page = $c->get('/admin/login.php?next=' . rawurlencode('/admin/settings.php?tab=availability'));
        $this->assertSame(200, $page->getStatusCode());
        $html = $this->body($page);
        $this->assertSame(['hey', 'light'], $this->skinOf($html));
        $this->assertStringContainsString('/assets/skins/hey.css', $html);
        $this->assertStringNotContainsString('cal-navbar', $html);
        $this->assertStringNotContainsString('id="cal-drawer"', $html);
        $this->assertStringContainsString('value="/admin/settings.php?tab=availability"', $html);
        $this->assertStringContainsString('HttpOnly', $page->getHeaderLine('Set-Cookie'));
        $token = $this->csrfFrom($html);

        // missing / wrong CSRF
        $res = $c->post('/admin/login.php', ['form_params' => ['username' => 'admin', 'password' => $this->adminPw]]);
        $this->assertSame(403, $res->getStatusCode());
        $this->assertStringContainsString('session expired', $this->body($res));
        // empty fields
        $this->assertSame(400, $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'admin']])->getStatusCode());
        // bad password: generic error, username retained, escaped
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'admin"<x>', 'password' => 'nope']]);
        $this->assertSame(401, $res->getStatusCode());
        $this->assertStringContainsString('Invalid username or password.', $this->body($res));
        $this->assertStringContainsString('value="admin&quot;&lt;x&gt;"', $this->body($res));

        // success honours a safe next
        $res = $c->post('/admin/login.php', ['form_params' => [
            'csrf_token' => $token, 'username' => 'admin@example.com', 'password' => $this->adminPw, 'next' => '/admin/settings.php?tab=availability',
        ]]);
        $this->assertRedirect($res, '/admin/settings.php?tab=availability');
        $this->assertSame(200, $c->get('/admin/settings.php?tab=availability')->getStatusCode());
        // already logged in: login page bounces; root goes to the calendar
        $this->assertRedirect($c->get('/admin/login.php?next=/admin/settings.php'), '/admin/settings.php');
        $this->assertRedirect($c->get('/'), '/admin/index.php');

        // open redirects are refused
        $c2 = $this->client();
        $t2 = $this->csrfFrom($this->body($c2->get('/admin/login.php')));
        $res = $c2->post('/admin/login.php', ['form_params' => ['csrf_token' => $t2, 'username' => 'admin', 'password' => $this->adminPw, 'next' => '//evil.example/x']]);
        $this->assertRedirect($res, '/admin/index.php');
    }

    public function testSettingsRendersAcrossAllFourSkins(): void
    {
        [$c] = $this->login();
        foreach (['hey' => 'light', 'ledger' => 'light', 'brutalist' => 'light', 'obsidian' => 'dark'] as $slug => $theme) {
            $res = $c->get('/admin/settings.php?preview_skin=' . $slug);
            $this->assertSame(200, $res->getStatusCode());
            $html = $this->body($res);
            $this->assertSame([$slug, $theme], $this->skinOf($html));
            $this->assertStringContainsString("/assets/skins/$slug.css", $html);
            $this->assertStringContainsString($slug === 'obsidian' ? 'navbar-dark' : 'navbar-light', $html);
            $this->assertStringContainsString('<main id="cal-main"', $html);
            preg_match("/data-amy-context='([^']*)'/", $html, $m);
            $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
            $this->assertSame('settings', $ctx['page']);
            $this->assertSame('America/Chicago', $ctx['tz']);
            foreach (['HEY Bold', 'Ledger &amp; Ink', 'Brutalist Signal', 'Obsidian Focus'] as $label) {
                $this->assertStringContainsString($label, $html);
            }
            $this->assertSame(4, substr_count($html, 'class="cal-skin-preview"'));
            $this->assertStringContainsString('data-status="tentative"', $html);
            $this->assertStringContainsString('class="cal-busy cal-busy--static">Busy', $html);
            $this->assertStringContainsString('Site default skin', $html);
            $this->assertStringContainsString('name="book_accent"', $html);
            $this->assertSame(1, substr_count($html, 'id="cal-drawer"'));
            $this->assertStringNotContainsString('data-skin-lab', $html);
        }
        // the preview was never persisted
        $this->assertSame(['hey', 'light'], $this->skinOf($this->body($c->get('/admin/settings.php'))));
        // static assets are served
        foreach (['/assets/css/calendar-base.css', '/assets/js/cal-shell.js', '/assets/skins/obsidian.css'] as $asset) {
            $this->assertSame(200, $c->get($asset)->getStatusCode(), $asset);
        }
    }

    public function testSaveUserSkinAndSiteDefault(): void
    {
        [$c, $csrf] = $this->login();
        // no CSRF: rejected with a flash, nothing saved
        $this->assertRedirect($c->post('/admin/settings.php', ['form_params' => ['action' => 'save_skin', 'skin_slug' => 'ledger']]), '/admin/settings.php?tab=appearance', 303);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertStringContainsString('session expired', $html);
        $this->assertSame('hey', $this->skinOf($html)[0]);

        $res = $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_skin', 'skin_slug' => 'obsidian']]);
        $this->assertRedirect($res, '/admin/settings.php?tab=appearance', 303);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertSame(['obsidian', 'dark'], $this->skinOf($html));
        $this->assertStringContainsString('Skin set to Obsidian Focus.', $html);
        $this->assertMatchesRegularExpression('/name="skin_slug" value="obsidian" checked/', $html);

        // unknown slug -> error, unchanged
        $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_skin', 'skin_slug' => 'neon']]);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertStringContainsString('Unknown skin.', $html);
        $this->assertSame('obsidian', $this->skinOf($html)[0]);

        // site default (admin) drives the login page and users without their own skin
        $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_default_skin', 'default_skin_slug' => 'brutalist']]);
        $this->assertStringContainsString('Site default skin set to Brutalist Signal.', $this->body($c->get('/admin/settings.php')));
        $this->assertSame('brutalist', $this->skinOf($this->body($this->client()->get('/admin/login.php')))[0]);
        $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_skin', 'skin_slug' => '']]);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertSame('brutalist', $this->skinOf($html)[0]);
        $this->assertStringContainsString('Using the site default skin.', $html);

        // non-admin: own skin works, cannot preview, cannot change site settings
        $this->createUser($c, $csrf, 'bob');
        [$b, $bcsrf] = $this->login('bob', 'bob-pass-123');
        $html = $this->body($b->get('/admin/settings.php?preview_skin=obsidian'));
        $this->assertSame('brutalist', $this->skinOf($html)[0]);
        $this->assertStringNotContainsString('Site default skin', $html);
        $this->assertStringNotContainsString('name="book_accent"', $html);
        $b->post('/admin/settings.php', ['form_params' => ['csrf_token' => $bcsrf, 'action' => 'save_default_skin', 'default_skin_slug' => 'hey']]);
        $this->assertStringContainsString('Only administrators', $this->body($b->get('/admin/settings.php')));
        $b->post('/admin/settings.php', ['form_params' => ['csrf_token' => $bcsrf, 'action' => 'save_book_accent', 'book_accent' => '#000000']]);
        $this->assertStringContainsString('Only administrators', $this->body($b->get('/admin/settings.php')));
        $b->post('/admin/settings.php', ['form_params' => ['csrf_token' => $bcsrf, 'action' => 'save_skin', 'skin_slug' => 'ledger']]);
        $this->assertSame('ledger', $this->skinOf($this->body($b->get('/admin/settings.php')))[0]);
        $this->assertSame('brutalist', $this->skinOf($this->body($this->client()->get('/admin/login.php')))[0]);
        $b->post('/admin/settings.php', ['form_params' => ['csrf_token' => $bcsrf, 'action' => 'bogus']]);
        $this->assertStringContainsString('Unknown action.', $this->body($b->get('/admin/settings.php')));
    }

    public function testBookAccentContrastValidation(): void
    {
        [$c, $csrf] = $this->login();
        $res = $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_book_accent', 'book_accent' => '#cccccc']]);
        $this->assertRedirect($res, '/admin/settings.php?tab=appearance', 303);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertStringContainsString('id="book_accent_error" role="alert"', $html);
        $this->assertStringContainsString('at least 4.5:1 is required', $html);
        $this->assertStringContainsString('is-invalid', $html);
        $this->assertStringContainsString('value="#cccccc"', $html);
        $this->assertStringContainsString('Current #0047ff · 6.28:1', $html);
        // the inline error is one-shot
        $this->assertStringNotContainsString('book_accent_error', $this->body($c->get('/admin/settings.php')));

        $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_book_accent', 'book_accent' => '#1A1814']]);
        $html = $this->body($c->get('/admin/settings.php'));
        $this->assertStringContainsString('Booking page accent saved.', $html);
        $this->assertStringContainsString('Current #1a1814', $html);
        $this->assertStringContainsString('value="#1a1814"', $html);
    }

    public function testTimezoneAndPasswordTab(): void
    {
        [$c, $csrf] = $this->login();
        $html = $this->body($c->get('/admin/settings.php?tab=account'));
        $this->assertStringContainsString('aria-current="page" data-tab="availability"', $html);
        $this->assertStringContainsString('<option value="America/Chicago" selected>', $html);
        $this->assertStringContainsString('name="current_password"', $html);

        $tz = fn(string $v) => $c->post('/admin/settings.php', ['form_params' => ['csrf_token' => $csrf, 'action' => 'save_timezone', 'timezone' => $v]]);
        $this->assertRedirect($tz('Europe/Paris'), '/admin/settings.php?tab=availability', 303);
        $html = $this->body($c->get('/admin/settings.php?tab=availability'));
        $this->assertStringContainsString('Timezone saved.', $html);
        $this->assertStringContainsString('<option value="Europe/Paris" selected>', $html);
        $this->assertStringContainsString('&quot;tz&quot;:&quot;Europe/Paris&quot;', $html);
        $tz('Mars/Olympus');
        $this->assertStringContainsString('Invalid timezone.', $this->body($c->get('/admin/settings.php?tab=availability')));

        $pw = fn(array $f) => $c->post('/admin/settings.php', ['form_params' => $f + ['csrf_token' => $csrf, 'action' => 'change_password']]);
        $pw(['current_password' => 'wrong', 'new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass']);
        $this->assertStringContainsString('current password is incorrect', $this->body($c->get('/admin/settings.php?tab=availability')));
        $pw(['current_password' => $this->adminPw, 'new_password' => 'brand-new-pass', 'confirm_password' => 'different']);
        $this->assertStringContainsString('do not match', $this->body($c->get('/admin/settings.php?tab=availability')));
        $pw(['current_password' => $this->adminPw, 'new_password' => 'short', 'confirm_password' => 'short']);
        $this->assertStringContainsString('at least 8 characters', $this->body($c->get('/admin/settings.php?tab=availability')));
        $pw(['current_password' => $this->adminPw, 'new_password' => 'brand-new-pass', 'confirm_password' => 'brand-new-pass']);
        $this->assertStringContainsString('Password changed.', $this->body($c->get('/admin/settings.php?tab=availability')));
        $this->login('admin', 'brand-new-pass');
    }

    public function testFeedsTab(): void
    {
        [$c] = $this->login();
        $res = $c->get('/admin/settings.php?tab=feeds');
        if (is_file(__DIR__ . '/../../../public/admin/feeds.php')) {
            $this->assertRedirect($res, '/admin/feeds.php');
            return;
        }
        $this->assertSame(200, $res->getStatusCode());
        $html = $this->body($res);
        $this->assertStringContainsString('aria-current="page" data-tab="feeds"', $html);
        $this->assertStringContainsString('Feeds &amp; Sync', $html);
        $this->assertStringContainsString('href="/admin/settings.php?tab=appearance"', $html);
        // unknown tab falls back to Appearance
        $this->assertStringContainsString('aria-current="page" data-tab="appearance"', $this->body($c->get('/admin/settings.php?tab=zzz')));
    }

    public function testLogout(): void
    {
        [$c, $csrf] = $this->login();
        // POST without CSRF does not log out
        $res = $c->post('/admin/logout.php');
        $this->assertSame(403, $res->getStatusCode());
        $this->assertStringContainsString('Sign out?', $this->body($res));
        $this->assertSame(200, $c->get('/admin/settings.php')->getStatusCode());
        // GET without a token shows a confirm form
        $res = $c->get('/admin/logout.php');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('action="/admin/logout.php"', $this->body($res));
        // POST with CSRF signs out
        $this->assertRedirect($c->post('/admin/logout.php', ['form_params' => ['csrf_token' => $csrf]]), '/admin/login.php?signed_out=1');
        $this->assertStringContainsString('You have been signed out.', $this->body($c->get('/admin/login.php?signed_out=1')));
        $this->assertRedirect($c->get('/admin/settings.php'), '/admin/login.php?next=' . rawurlencode('/admin/settings.php'));

        // GET with the session token also signs out
        [$c2, $csrf2] = $this->login();
        $this->assertRedirect($c2->get('/admin/logout.php?token=' . $csrf2), '/admin/login.php?signed_out=1');
        $this->assertSame(302, $c2->get('/admin/settings.php')->getStatusCode());
    }
}
