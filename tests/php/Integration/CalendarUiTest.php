<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

/** Live `php -S` tests for the Calendar workspace (/admin/index.php) and its assets (P5-2). */
final class CalendarUiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';
    private string $publicDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->publicDir = realpath(__DIR__ . '/../../../public') ?: '';
        $this->dbPath = $this->tmpDir . '/calui.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['CALENDAR_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $this->publicDir],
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

    private function client(): Client
    {
        return new Client([
            'base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10,
            'allow_redirects' => false, 'cookies' => new CookieJar(),
        ]);
    }

    private function body(ResponseInterface $r): string
    {
        return (string)$r->getBody();
    }

    private function csrfFrom(string $html): string
    {
        $this->assertMatchesRegularExpression('/name="csrf-token" content="([0-9a-f]{64})"/', $html);
        preg_match('/name="csrf-token" content="([0-9a-f]{64})"/', $html, $m);
        return $m[1];
    }

    /** @return array{0:Client,1:string} logged-in client + CSRF token */
    private function login(): array
    {
        $c = $this->client();
        $token = $this->csrfFrom($this->body($c->get('/admin/login.php')));
        $res = $c->post('/admin/login.php', ['form_params' => ['csrf_token' => $token, 'username' => 'admin', 'password' => $this->adminPw]]);
        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame('/admin/index.php', $res->getHeaderLine('Location'));
        return [$c, $this->csrfFrom($this->body($c->get('/admin/index.php')))];
    }

    /** @return array<string,mixed> */
    private function amyContext(string $html): array
    {
        $this->assertMatchesRegularExpression("/<main id=\"cal-main\" class=\"cal-main\" data-amy-context='([^']*)'>/", $html);
        preg_match("/data-amy-context='([^']*)'/", $html, $m);
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        $this->assertSame(['page', 'view', 'range_start', 'range_end', 'tz', 'selected_event_id', 'focused_proposal_id'], array_keys($ctx));
        return $ctx;
    }

    /** @return array<string,mixed> */
    private function api(Client $c, string $csrf, string $path, array $json): array
    {
        $res = $c->post($path, ['json' => $json, 'headers' => ['X-CSRF-Token' => $csrf]]);
        $data = json_decode($this->body($res), true);
        return ['status' => $res->getStatusCode(), 'data' => $data];
    }

    private static function stripCssComments(string $css): string
    {
        return (string)preg_replace('#/\*.*?\*/#s', '', $css);
    }

    private static function stripJsComments(string $js): string
    {
        $js = (string)preg_replace('#/\*.*?\*/#s', '', $js);
        return (string)preg_replace('#(^|[^:\'"])//[^\n]*#', '$1', $js);
    }

    // ------------------------------------------------------------------ auth

    public function testUnauthenticatedUsersAreRedirectedToLogin(): void
    {
        $c = $this->client();
        foreach (['/admin/index.php', '/admin/index.php?view=month&date=2026-12-01'] as $path) {
            $res = $c->get($path);
            $this->assertSame(302, $res->getStatusCode(), $path);
            $this->assertSame('/admin/login.php?next=' . rawurlencode($path), $res->getHeaderLine('Location'));
            $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'));
            $this->assertStringNotContainsString('cal-app', $this->body($res));
        }
    }

    // ------------------------------------------------------------------ page shell across skins

    public function testCalendarRendersAcrossAllFourSkins(): void
    {
        [$c] = $this->login();
        foreach (['hey' => 'light', 'ledger' => 'light', 'brutalist' => 'light', 'obsidian' => 'dark'] as $slug => $theme) {
            $res = $c->get('/admin/index.php?view=week&date=2026-12-18&preview_skin=' . $slug);
            $this->assertSame(200, $res->getStatusCode(), $slug);
            $this->assertStringStartsWith('text/html', $res->getHeaderLine('Content-Type'));
            $html = $this->body($res);

            // <html> skin attributes + skin stylesheet
            $this->assertStringContainsString('<html lang="en" data-skin-comp="' . $slug . '" data-bs-theme="' . $theme . '">', $html);
            $this->assertStringContainsString("/assets/skins/$slug.css", $html);
            $this->assertStringContainsString($slug === 'obsidian' ? 'navbar-dark' : 'navbar-light', $html);
            $this->assertStringContainsString('<title>Calendar · Sanctum Calendar</title>', $html);
            $this->assertMatchesRegularExpression('/<a class="nav-link active" href="\/admin\/index.php" aria-current="page" data-nav="calendar">Calendar<\/a>/', $html);

            // Amy context: exactly the §2.3 keys, Monday-start week
            $ctx = $this->amyContext($html);
            $this->assertSame('calendar', $ctx['page']);
            $this->assertSame('week', $ctx['view']);
            $this->assertSame('2026-12-14', $ctx['range_start']);
            $this->assertSame('2026-12-20', $ctx['range_end']);
            $this->assertSame('America/Chicago', $ctx['tz']);
            $this->assertNull($ctx['selected_event_id']);
            $this->assertNull($ctx['focused_proposal_id']);

            // workspace root carries the client state the module needs
            $this->assertStringContainsString('id="cal-app"', $html);
            $this->assertStringContainsString('data-tz="America/Chicago"', $html);
            $this->assertStringContainsString('data-view="week"', $html);
            $this->assertStringContainsString('data-date="2026-12-18"', $html);

            // toolbar: [Today] ‹ › title · Day Week Month Agenda · [+ New]
            $this->assertStringContainsString('class="cal-toolbar"', $html);
            foreach (['today', 'prev', 'next'] as $action) {
                $this->assertStringContainsString('data-nav-action="' . $action . '"', $html);
            }
            $this->assertStringContainsString('id="cal-range-title" aria-live="polite">Dec 14 – 20, 2026</h1>', $html);
            preg_match_all('/data-view-link="([a-z]+)"/', $html, $m);
            $this->assertSame(['day', 'week', 'month', 'agenda'], $m[1]);
            $this->assertMatchesRegularExpression('/cal-viewswitch__btn active"\s+href="\?view=week&amp;date=2026-12-18"\s+data-view-link="week" aria-current="page"/', $html);
            $this->assertStringContainsString('id="cal-new-btn"', $html);
            $this->assertStringContainsString('+ New</button>', $html);
            $this->assertStringContainsString('id="cal-filter-btn"', $html);

            // filter rail: toggle, mini-month host, calendar checkbox with palette swatch, Busy (external)
            $this->assertStringContainsString('<aside class="cal-rail" id="cal-rail" aria-label="Filters">', $html);
            $this->assertStringContainsString('id="cal-rail-toggle"', $html);
            $this->assertStringContainsString('title="Toggle filters ([)"', $html);
            $this->assertStringContainsString('id="cal-minimonth"', $html);
            $this->assertMatchesRegularExpression('/<input type="checkbox" class="form-check-input" checked\s+data-calendar-id="\d+"\s+data-ev="1"/', $html);
            $this->assertStringContainsString('<span class="cal-swatch" data-ev="1" aria-hidden="true"></span>', $html);
            $this->assertStringContainsString('id="cal-busy-toggle" checked', $html);
            $this->assertStringContainsString('Busy (external)', $html);

            // stage + single shared drawer + assets
            $this->assertStringContainsString('id="cal-stage"', $html);
            $this->assertSame(1, substr_count($html, 'id="cal-drawer"'));
            $this->assertStringContainsString('class="offcanvas offcanvas-end cal-drawer"', $html);
            $this->assertStringContainsString('data-drawer-mode="event"', $html);
            $this->assertStringContainsString('<link rel="stylesheet" href="/assets/css/cal-views.css?v=1">', $html);
            $this->assertStringContainsString('<script type="module" src="/assets/js/cal-views.js?v=1"></script>', $html);
            $this->assertLessThan(strpos($html, 'cal-views.js'), strpos($html, 'cal-shell.js'));
            $this->assertStringContainsString('id="cal-toasts"', $html);
            $this->assertStringContainsString('id="cal-shortcuts"', $html);

            // grid never carries server-rendered "Hold · " text or provenance chips
            $this->assertStringNotContainsString('Hold · ', $html);
            $this->assertStringNotContainsString('class="cal-prov"', $html);
        }
        // preview was not persisted
        $this->assertStringContainsString('data-skin-comp="hey"', $this->body($c->get('/admin/index.php')));
    }

    public function testViewAndDateParametersDriveRangeAndContext(): void
    {
        [$c] = $this->login();
        $cases = [
            '?view=day&date=2026-12-18' => ['day', '2026-12-18', '2026-12-18'],
            '?view=month&date=2026-12-18' => ['month', '2026-11-30', '2027-01-10'],
            '?view=agenda&date=2026-12-18' => ['agenda', '2026-12-18', '2027-01-01'],
            '?view=week&date=2026-12-31' => ['week', '2026-12-28', '2027-01-03'],
            '?view=week&date=2026-03-01' => ['week', '2026-02-23', '2026-03-01'],
        ];
        $titles = [
            '?view=day&date=2026-12-18' => 'Friday, December 18, 2026',
            '?view=month&date=2026-12-18' => 'December 2026',
            '?view=agenda&date=2026-12-18' => 'Dec 18, 2026 – Jan 1, 2027',
            '?view=week&date=2026-12-31' => 'Dec 28, 2026 – Jan 3, 2027',
            '?view=week&date=2026-03-01' => 'Feb 23 – Mar 1, 2026',
        ];
        foreach ($cases as $query => [$view, $rs, $re]) {
            $html = $this->body($c->get('/admin/index.php' . $query));
            $this->assertStringContainsString('aria-live="polite">' . $titles[$query] . '</h1>', $html, $query);
            $ctx = $this->amyContext($html);
            $this->assertSame($view, $ctx['view'], $query);
            $this->assertSame($rs, $ctx['range_start'], $query);
            $this->assertSame($re, $ctx['range_end'], $query);
            $this->assertStringContainsString('data-view="' . $view . '"', $html);
            $this->assertMatchesRegularExpression('/data-view-link="' . $view . '" aria-current="page"/', $html);
        }

        // no ?view=: the client chooses (Week >= 768px, Agenda < 768px); context view is null until then
        $html = $this->body($c->get('/admin/index.php?date=2026-12-18'));
        $ctx = $this->amyContext($html);
        $this->assertNull($ctx['view']);
        $this->assertSame('2026-12-14', $ctx['range_start']);
        $this->assertStringContainsString('data-view=""', $html);
        $this->assertDoesNotMatchRegularExpression('/data-view-link="[a-z]+" aria-current/', $html);

        // invalid inputs fall back safely and are never reflected raw
        $tz = new \DateTimeZone('America/Chicago');
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        foreach (['?view=year&date=2026-02-30', '?date=%22%3E%3Cscript%3Ealert(1)%3C%2Fscript%3E', '?view[]=x&date[]=y'] as $query) {
            $res = $c->get('/admin/index.php' . $query);
            $this->assertSame(200, $res->getStatusCode(), $query);
            $html = $this->body($res);
            $this->assertStringContainsString('data-date="' . $today . '"', $html, $query);
            $this->assertStringNotContainsString('<script>alert(1)', $html);
            $this->assertNull($this->amyContext($html)['view']);
        }
    }

    public function testCalendarFiltersMapPaletteSlotsAndEscapeNames(): void
    {
        [$c, $csrf] = $this->login();
        $r = $this->api($c, $csrf, '/api/create-calendar.php', ['name' => 'Work <b>&"team"', 'color' => 'ev-4']);
        $this->assertSame(201, $r['status'], json_encode($r['data']));
        $workId = $r['data']['calendar']['id'];

        $html = $this->body($c->get('/admin/index.php?view=week&date=2026-12-18'));
        // the bootstrap calendar keeps its legacy hex colour, which must render as ev-1 (§4.1)
        $this->assertSame(2, preg_match_all('/data-calendar-id="\d+"/', $html));
        $this->assertMatchesRegularExpression('/data-calendar-id="' . $workId . '"\s+data-ev="4"\s+data-calendar-name="Work &lt;b&gt;&amp;&quot;team&quot;"/', $html);
        $this->assertStringContainsString('<span class="cal-rail__name">Work &lt;b&gt;&amp;&quot;team&quot;</span>', $html);
        $this->assertStringNotContainsString('<b>&', $html);
        $this->assertStringContainsString('<span class="cal-swatch" data-ev="4" aria-hidden="true"></span>', $html);
        $this->assertStringNotContainsString('data-no-calendars', $html);
    }

    public function testApiContractsUsedByTheWorkspace(): void
    {
        [$c, $csrf] = $this->login();
        $cal = json_decode($this->body($c->get('/api/list-calendars.php')), true)['calendars'][0];
        $created = $this->api($c, $csrf, '/api/create-event.php', [
            'calendar_id' => $cal['id'], 'title' => 'Planning', 'timezone' => 'America/Chicago', 'all_day' => false,
            'start_utc' => '2026-12-18T15:00:00Z', 'end_utc' => '2026-12-18T15:30:00Z',
            'attendees' => [['email' => 'jordan@example.com', 'name' => 'Jordan']], 'rrule' => null, 'description' => 'Agenda',
        ]);
        $this->assertSame(201, $created['status'], json_encode($created['data']));
        $ev = $created['data']['event'];

        // the week range the client requests (local midnight Monday → next Monday, America/Chicago)
        $list = json_decode($this->body($c->get('/api/list-events.php?start_utc=2026-12-14T06:00:00Z&end_utc=2026-12-21T06:00:00Z')), true);
        $this->assertSame([$ev['id']], array_column($list['events'], 'id'));
        $this->assertSame(1, $list['events'][0]['version']);
        $busy = json_decode($this->body($c->get('/api/list-external-busy.php?start_utc=2026-12-14T06:00:00Z&end_utc=2026-12-21T06:00:00Z')), true);
        $this->assertSame([], $busy['blocks']);
        $props = $c->get('/api/list-proposals.php?status=pending&include_conflicts=0&limit=500');
        $this->assertSame(200, $props->getStatusCode());

        // save with the version the drawer loaded → OK; replay the stale version → 409 with current_event
        $ok = $this->api($c, $csrf, '/api/update-event.php', ['id' => $ev['id'], 'expected_version' => 1, 'title' => 'Planning v2']);
        $this->assertSame(200, $ok['status']);
        $stale = $this->api($c, $csrf, '/api/update-event.php', ['id' => $ev['id'], 'expected_version' => 1, 'title' => 'Mine']);
        $this->assertSame(409, $stale['status']);
        $this->assertSame('event.version_conflict', $stale['data']['error_object']['code']);
        $this->assertSame(2, $stale['data']['current_event']['version']);
        $this->assertSame('Planning v2', $stale['data']['current_event']['title']);
        $this->assertArrayHasKey('updated_by_user_id', $stale['data']['current_event']);
        $this->assertArrayHasKey('updated_at', $stale['data']['current_event']);
        // "Keep mine & overwrite" resubmits with current_event.version
        $over = $this->api($c, $csrf, '/api/update-event.php', ['id' => $ev['id'], 'expected_version' => 2, 'title' => 'Mine']);
        $this->assertSame(200, $over['status']);
        $this->assertSame(3, $over['data']['event']['version']);

        // delete is a soft cancel the Undo toast can revert with the returned version
        $del = $this->api($c, $csrf, '/api/delete-event.php', ['id' => $ev['id']]);
        $this->assertSame(200, $del['status']);
        $this->assertSame('cancelled', $del['data']['event']['status']);
        $undo = $this->api($c, $csrf, '/api/update-event.php', ['id' => $ev['id'], 'status' => 'confirmed', 'expected_version' => $del['data']['event']['version']]);
        $this->assertSame(200, $undo['status']);
        $this->assertSame('confirmed', $undo['data']['event']['status']);
    }

    // ------------------------------------------------------------------ assets

    public function testAssetsAreServed(): void
    {
        [$c] = $this->login();
        foreach (['/assets/css/cal-views.css' => 'text/css', '/assets/js/cal-views.js' => 'javascript'] as $asset => $type) {
            $res = $c->get($asset);
            $this->assertSame(200, $res->getStatusCode(), $asset);
            $this->assertStringContainsString($type, $res->getHeaderLine('Content-Type'), $asset);
        }
    }

    public function testCalViewsCssHasZeroHardcodedColours(): void
    {
        $raw = (string)file_get_contents($this->publicDir . '/assets/css/cal-views.css');
        $css = self::stripCssComments($raw);
        $this->assertNotSame('', trim($css));
        // no hex (ignoring #cal-* id selectors), rgb()/hsl(), or named colours
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', (string)preg_replace('/#cal-[a-z-]+/', '', $css));
        $this->assertDoesNotMatchRegularExpression('/\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch)\(/i', $css);
        $named = 'white|black|red|green|blue|yellow|orange|purple|pink|gray|grey|silver|navy|teal|maroon|olive|lime|aqua|fuchsia|gold|crimson';
        $this->assertDoesNotMatchRegularExpression('/:\s*[^;{}]*\b(?:' . $named . ')\b/i', $css);
        // every colour-bearing declaration resolves through a --cal-* token (or transparent/inherit)
        preg_match_all('/(?<![-\w])(color|background|background-color|border(?:-(?:top|right|bottom|left))?(?:-color)?|outline|box-shadow)\s*:\s*([^;]+);/i', $css, $m, PREG_SET_ORDER);
        $this->assertNotEmpty($m);
        // local proxies (e.g. --sw for swatches) must themselves only ever be assigned --cal-* tokens
        preg_match_all('/--(?!cal-)([a-z0-9-]+)\s*:\s*([^;]+);/i', $css, $locals, PREG_SET_ORDER);
        $proxies = [];
        foreach ($locals as [, $name, $value]) {
            if (preg_match('/^var\(--cal-[a-z0-9-]+\)$/', trim($value))) {
                $proxies[$name] ??= true;
            } else {
                $proxies[$name] = false;
            }
        }
        $this->assertTrue($proxies['sw'] ?? false, '--sw must only alias --cal-* tokens');
        foreach ($m as [$decl, $prop, $value]) {
            if (preg_match('/^var\(--([a-z0-9-]+)\)$/', trim($value), $pm) && ($proxies[$pm[1]] ?? false)) {
                continue;
            }
            if (preg_match('/^(?:none|0|transparent|inherit|currentcolor)$/i', trim($value))
                || preg_match('/^\d+px solid transparent$/', trim($value))) {
                continue;
            }
            if (preg_match('/^border/i', $prop) && preg_match('/^(?:0|none)\b/', trim($value))) {
                continue;
            }
            $this->assertStringContainsString('var(--cal-', $value, $decl);
        }
        // every custom property referenced exists in calendar-base.css / skins, or is local to cal-views.css
        preg_match_all('/var\(--([a-z0-9-]+)/i', $css, $refs);
        $known = (string)file_get_contents($this->publicDir . '/assets/css/calendar-base.css')
            . (string)file_get_contents($this->publicDir . '/assets/skins/hey.css') . $css;
        foreach (array_unique($refs[1]) as $name) {
            if (str_starts_with($name, 'bs-')) {
                continue;
            }
            $this->assertMatchesRegularExpression('/--' . preg_quote($name, '/') . '\s*:/', $known, "--$name is not declared");
        }
        // responsive contract
        foreach (['(min-width: 768px)', '(min-width: 1200px)', 'data-view-link="week"', 'position: sticky', '.cal-conflict-banner', 'prefers-reduced-motion'] as $needle) {
            $this->assertStringContainsString($needle, $css);
        }
    }

    public function testCalViewsJsIsXssSafeAndFollowsTheGridGrammar(): void
    {
        $js = self::stripJsComments((string)file_get_contents($this->publicDir . '/assets/js/cal-views.js'));
        // safe DOM builders only
        $this->assertDoesNotMatchRegularExpression('/\.(?:innerHTML|outerHTML)\s*=|insertAdjacentHTML|document\.write|\beval\(|new Function\(/', $js);
        // URL is the only view state
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        // "Hold · " comes once from calendar-base.css ::before, never from the module
        $this->assertStringNotContainsString('Hold · ', $js);
        $base = (string)file_get_contents($this->publicDir . '/assets/css/calendar-base.css');
        $this->assertSame(1, substr_count($base, 'content: "Hold · "'));
        // no provenance chip on grid blocks: eventBlock() never calls provenanceChip()
        preg_match('/function eventBlock\(.*?\n}\n/s', $js, $block);
        $this->assertNotEmpty($block);
        $this->assertStringNotContainsString('provenance', strtolower($block[0]));
        $this->assertStringNotContainsString('cal-prov', $block[0]);
        // §2.5 hooks + endpoints + shortcuts + optimistic lock
        foreach (['data-event-id' => 'eventId:', 'data-status' => 'status:', 'data-ev' => 'ev:', 'data-version' => 'version:',
                  'data-hold-expires-at' => 'holdExpiresAt:', 'data-busy-feed-id' => 'busyFeedId:'] as $label => $needle) {
            $this->assertStringContainsString($needle, $js, $label);
        }
        foreach (['/api/list-events.php', '/api/list-external-busy.php', '/api/list-proposals.php', '/api/get-event.php',
                  '/api/create-event.php', '/api/update-event.php', '/api/delete-event.php', '/api/get-proposal.php',
                  '/api/approve-proposal.php', '/api/reject-proposal.php', 'expected_version', 'event.version_conflict',
                  'current_event', 'Keep mine & overwrite', 'Review changes', 'Save & Approve', 'Edit & Approve',
                  '⚡', 'Decide now', "sc('t'", "sc('n'", "sc('['", "sc('d'", "sc('w'", "sc('m'", "sc('a'", 'ArrowLeft', 'ArrowRight',
                  'calSetAmyContext', 'drawerMode'] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
        foreach (['15, 30, 45, 60', "'Custom'", "'More'", 'FREQ=DAILY', 'FREQ=WEEKLY', 'FREQ=MONTHLY', 'Discard changes?'] as $needle) {
            $this->assertStringContainsString($needle, $js, $needle);
        }
    }
}
