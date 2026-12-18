<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;
use SanctumCalendar\Tests\TestCase;
use Symfony\Component\Process\Process;

/**
 * Live `php -S` tests for the P5-3 ops pages: Proposals inbox, Agents & Policies, Booking Types and
 * Settings → Feeds & Sync (VISUAL-SPEC §1, §6–8, §10, §11), plus the shared cal-ops.css token contract.
 */
final class OpsPagesTest extends TestCase
{
    private const PAGES = [
        '/admin/proposals.php' => ['nav' => 'proposals', 'ctx' => 'proposals', 'js' => 'cal-proposals.js'],
        '/admin/agents.php' => ['nav' => 'agents', 'ctx' => 'agents', 'js' => 'cal-agents.js'],
        '/admin/booking-types.php' => ['nav' => 'booking-types', 'ctx' => 'booking-types', 'js' => 'cal-booking-types.js'],
        '/admin/feeds.php' => ['nav' => 'settings', 'ctx' => 'feeds', 'js' => 'cal-feeds.js'],
    ];
    private const SKINS = ['hey', 'ledger', 'brutalist', 'obsidian'];
    private const PUBLIC_DIR = __DIR__ . '/../../../public';

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $adminPw = 'admin-pass-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/ops.db';
        [$code] = $this->runCli(
            ['--username=admin', '--email=admin@example.com', '--password=' . $this->adminPw],
            ['CALENDAR_DB_PATH' => $this->dbPath]
        );
        $this->assertSame(0, $code);
        $port = random_int(40001, 60000);
        $this->base = "http://127.0.0.1:$port";
        $this->server = new Process(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', self::PUBLIC_DIR],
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

    // ------------------------------------------------------------------ helpers

    private function client(?CookieJar $jar = null): Client
    {
        return new Client([
            'base_uri' => $this->base, 'http_errors' => false, 'timeout' => 15,
            'allow_redirects' => false, 'cookies' => $jar ?? new CookieJar(),
        ]);
    }

    private function body(ResponseInterface $r): string
    {
        return (string)$r->getBody();
    }

    private function j(ResponseInterface $r): array
    {
        $d = json_decode($this->body($r), true);
        $this->assertIsArray($d, $this->body($r));
        return $d;
    }

    /** @return array{0:Client,1:string} session client + CSRF token */
    private function login(string $user = 'admin', ?string $pw = null): array
    {
        $c = $this->client();
        $res = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pw ?? $this->adminPw]]);
        $this->assertSame(200, $res->getStatusCode(), $this->body($res));
        return [$c, $this->j($res)['data']['csrf_token']];
    }

    /** @return array{0:int,1:array} */
    private function post(Client $c, string $csrf, string $path, array $json): array
    {
        $res = $c->post('/api/' . $path, ['json' => $json, 'headers' => ['X-CSRF-Token' => $csrf]]);
        return [$res->getStatusCode(), $this->j($res)];
    }

    /** @return array{0:int,1:array} */
    private function keyCall(string $key, string $path, array $json): array
    {
        $res = $this->client()->post('/api/' . $path, ['json' => $json, 'headers' => ['X-API-Key' => $key]]);
        return [$res->getStatusCode(), $this->j($res)];
    }

    /** Decoded bootstrap JSON a page hands to its ES module. */
    private function bootData(string $html, string $id): array
    {
        $this->assertMatchesRegularExpression('#<script type="application/json" id="' . preg_quote($id, '#') . '">(.*?)</script>#s', $html);
        preg_match('#<script type="application/json" id="' . preg_quote($id, '#') . '">(.*?)</script>#s', $html, $m);
        $data = json_decode($m[1], true);
        $this->assertIsArray($data);
        return $data;
    }

    private function amyContext(string $html): array
    {
        $this->assertMatchesRegularExpression('/<main id="cal-main" class="cal-main" data-amy-context=\'([^\']*)\'>/', $html);
        preg_match('/<main id="cal-main" class="cal-main" data-amy-context=\'([^\']*)\'>/', $html, $m);
        return json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
    }

    private function slot(string $when, int $minutes = 30): array
    {
        $s = new \DateTimeImmutable($when . ' UTC');
        return ['start_utc' => $s->format('Y-m-d\TH:i:s\Z'), 'end_utc' => $s->modify("+$minutes minutes")->format('Y-m-d\TH:i:s\Z')];
    }

    /**
     * Admin calendar + agent "amy" (propose_hold) + one pending proposal.
     *
     * @return array{client:Client,csrf:string,cal:int,agent:int,agentKey:string,proposal:int}
     */
    private function seedProposal(string $title = 'Renewal check-in', string $when = '+5 days 16:00'): array
    {
        [$c, $csrf] = $this->login();
        [$s, $b] = $this->post($c, $csrf, 'create-calendar.php', ['name' => 'Work', 'color' => 'ev-3']);
        $this->assertSame(201, $s, json_encode($b));
        $cal = $b['data']['calendar']['id'];
        [$s, $b] = $this->post($c, $csrf, 'create-user.php', ['username' => 'amy', 'email' => 'amy@agents.invalid', 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($b));
        $agent = $b['data']['user']['id'];
        [$s, $b] = $this->post($c, $csrf, 'create-api-key.php', ['user_id' => $agent, 'name' => 'amy key']);
        $this->assertSame(201, $s, json_encode($b));
        $agentKey = $b['data']['api_key']['api_key'];
        [$s, $b] = $this->post($c, $csrf, 'upsert-agent-policy.php', ['agent_user_id' => $agent, 'permission_level' => 'propose_hold']);
        $this->assertContains($s, [200, 201], json_encode($b));
        [$s, $b] = $this->keyCall($agentKey, 'propose-event.php', [
            'calendar_id' => $cal, 'title' => $title, 'rationale' => 'Jordan asked in Tuesday\'s email.',
            'source_type' => 'crm', 'source_url' => 'https://crm.example.com/deals/482',
            'attendees' => [['name' => 'Jordan Lee', 'email' => 'jordan@example.com']],
        ] + $this->slot($when));
        $this->assertSame(201, $s, json_encode($b));
        return ['client' => $c, 'csrf' => $csrf, 'cal' => $cal, 'agent' => $agent, 'agentKey' => $agentKey, 'proposal' => $b['data']['proposal']['id']];
    }

    // ------------------------------------------------------------------ routing + shell

    public function testPagesRedirectWhenUnauthenticated(): void
    {
        $c = $this->client();
        foreach (array_keys(self::PAGES) as $path) {
            $res = $c->get($path);
            $this->assertSame(302, $res->getStatusCode(), $path);
            $this->assertSame('/admin/login.php?next=' . rawurlencode($path), $res->getHeaderLine('Location'), $path);
            $this->assertSame('no-store', $res->getHeaderLine('Cache-Control'), $path);
        }
        // query strings survive the round trip through ?next=
        $res = $c->get('/admin/proposals.php?status=rejected');
        $this->assertSame('/admin/login.php?next=' . rawurlencode('/admin/proposals.php?status=rejected'), $res->getHeaderLine('Location'));
    }

    public function testAgentApiKeyCannotOpenAdminPages(): void
    {
        $seed = $this->seedProposal();
        foreach (array_keys(self::PAGES) as $path) {
            $res = $this->client()->get($path, ['headers' => ['X-API-Key' => $seed['agentKey']]]);
            $this->assertSame(302, $res->getStatusCode(), $path);
        }
    }

    public function testAllPagesRenderInEverySkin(): void
    {
        [$c] = $this->login();
        foreach (self::PAGES as $path => $meta) {
            foreach (self::SKINS as $skin) {
                $res = $c->get($path . '?preview_skin=' . $skin);
                $this->assertSame(200, $res->getStatusCode(), "$path [$skin]");
                $html = $this->body($res);
                $theme = $skin === 'obsidian' ? 'dark' : 'light';
                $this->assertStringContainsString("<html lang=\"en\" data-skin-comp=\"$skin\" data-bs-theme=\"$theme\">", $html, "$path [$skin]");
                $this->assertStringContainsString("/assets/skins/$skin.css", $html);
                $this->assertStringContainsString('/assets/css/calendar-base.css', $html);
                $this->assertStringContainsString('<link rel="stylesheet" href="/assets/css/cal-ops.css?v=', $html);
                $this->assertStringContainsString('<script type="module" src="/assets/js/' . $meta['js'] . '?v=', $html);
                $this->assertStringContainsString('<script type="module" src="/assets/js/cal-shell.js?v=', $html);
                // active nav (Feeds lives under Settings)
                $this->assertMatchesRegularExpression(
                    '#<a class="nav-link active" href="[^"]+" aria-current="page" data-nav="' . preg_quote($meta['nav'], '#') . '">#',
                    $html,
                    "$path [$skin]"
                );
                $this->assertSame(1, preg_match_all('/class="nav-link active" href="[^"]*" aria-current="page" data-nav=/', $html), "$path [$skin]: exactly one active nav item");
                // one shared drawer, the Amy bubble, and a valid Amy context
                $this->assertSame(1, substr_count($html, 'id="cal-drawer"'), $path);
                $this->assertStringContainsString('class="cal-amy-bubble"', $html);
                $ctx = $this->amyContext($html);
                $this->assertSame($meta['ctx'], $ctx['page'], $path);
                $this->assertSame(
                    ['page', 'view', 'range_start', 'range_end', 'tz', 'selected_event_id', 'focused_proposal_id'],
                    array_keys($ctx)
                );
                // retired routes are never linked (§1)
                $this->assertStringNotContainsString('/admin/policies.php', $html);
                $this->assertStringNotContainsString('/admin/sources.php', $html);
            }
        }
    }

    public function testFeedsIsTheSettingsFeedsTab(): void
    {
        [$c] = $this->login();
        $res = $c->get('/admin/settings.php?tab=feeds');
        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame('/admin/feeds.php', $res->getHeaderLine('Location'));

        $html = $this->body($c->get('/admin/feeds.php'));
        $this->assertStringContainsString('<ul class="nav nav-tabs cal-settings-tabs">', $html);
        $this->assertStringContainsString('href="/admin/settings.php?tab=appearance" data-tab="appearance">Appearance</a>', $html);
        $this->assertStringContainsString('href="/admin/settings.php?tab=availability" data-tab="availability">Timezone &amp; Availability</a>', $html);
        $this->assertStringContainsString('class="nav-link active" href="/admin/feeds.php" aria-current="page" data-tab="feeds">Feeds &amp; Sync</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page" data-tab='));
        // and settings.php links its Feeds tab here too
        $settings = $this->body($c->get('/admin/settings.php'));
        $this->assertStringContainsString('href="/admin/feeds.php" data-tab="feeds">Feeds &amp; Sync</a>', $settings);
    }

    // ------------------------------------------------------------------ Proposals (§6)

    public function testProposalsInboxHasNoBulkApprove(): void
    {
        $this->seedProposal();
        [$c] = $this->login();
        $html = $this->body($c->get('/admin/proposals.php'));
        $js = (string)file_get_contents(self::PUBLIC_DIR . '/assets/js/cal-proposals.js');
        // the module's own comments explain the rule ("no bulk approve"), so check code only
        $code = (string)preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', $js);
        foreach ([$html, $code] as $src) {
            $this->assertDoesNotMatchRegularExpression('/approve[\s_-]*all|bulk[\s_-]*approve|select[\s_-]*all|approve[\s_-]*selected/i', $src);
            $this->assertDoesNotMatchRegularExpression('/type=["\']?checkbox|\.type\s*=\s*[\'"]checkbox/i', $src);
        }
        $this->assertStringNotContainsString('data-bulk', $html);
        // decisions are strictly per-id: one id per approve/reject request
        $this->assertStringContainsString("'/api/approve-proposal.php'", $js);
        $this->assertStringContainsString("'/api/reject-proposal.php'", $js);
        $this->assertDoesNotMatchRegularExpression('/\bids\s*:/', $js);
        // no sticky bottom action bar that could collide with Ask Amy
        $this->assertStringNotContainsString('sticky-bottom', $html . $js);
        $this->assertFalse(is_file(self::PUBLIC_DIR . '/api/bulk-approve-proposals.php'));
    }

    public function testProposalsBootstrapsSortedEscapedCards(): void
    {
        $evil = '<img src=x onerror=alert(1)> "quoted" & \'apos\'';
        $seed = $this->seedProposal($evil);
        // an imminent proposal (slot < 2h away) must sort first and be urgent
        [$s, $b] = $this->keyCall($seed['agentKey'], 'propose-event.php', [
            'calendar_id' => $seed['cal'], 'title' => 'Imminent sync', 'source_type' => 'agent',
        ] + $this->slot('+90 minutes'));
        $this->assertSame(201, $s, json_encode($b));
        $urgentId = $b['data']['proposal']['id'];

        $res = $seed['client']->get('/admin/proposals.php');
        $this->assertSame(200, $res->getStatusCode());
        $html = $this->body($res);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('"quoted"', substr($html, strpos($html, 'id="cal-proposals-data"')));

        $data = $this->bootData($html, 'cal-proposals-data');
        $this->assertSame('pending', $data['status']);
        $this->assertSame('America/Chicago', $data['tz']);
        $this->assertCount(2, $data['proposals']);
        $this->assertSame($urgentId, $data['proposals'][0]['id']);
        $this->assertTrue($data['proposals'][0]['urgent']);
        $this->assertNull($data['proposals'][0]['expires_at']);
        $second = $data['proposals'][1];
        $this->assertSame($evil, $second['title']);
        $this->assertSame('crm', $second['source_type']);
        $this->assertSame('https://crm.example.com/deals/482', $second['source_url']);
        $this->assertSame('amy', $second['proposed_by']);
        $this->assertSame([], $second['conflicts']);
        $this->assertSame('Jordan Lee', $second['event']['attendees'][0]['name']);

        // filter pills: Pending pressed by default; other statuses reachable
        $this->assertStringContainsString('data-status-filter="pending" role="button" aria-pressed="true">Pending</a>', $html);
        foreach (['approved' => 'Approved', 'rejected' => 'Rejected', 'expired' => 'Expired'] as $k => $label) {
            $this->assertStringContainsString("data-status-filter=\"$k\" role=\"button\" aria-pressed=\"false\">$label</a>", $html);
        }
        $this->assertStringContainsString('Nothing waiting. Agents will put proposals here.', $html);
        $this->assertStringContainsString('<a href="/admin/agents.php">', $html);
    }

    public function testProposalsConflictOverrideAndRejectContracts(): void
    {
        $seed = $this->seedProposal('Acme renewal', '+6 days 15:00');
        [$c, $csrf] = [$seed['client'], $seed['csrf']];

        // a confirmed event lands on top of the hold -> live conflict on the card + 409 on Approve
        [$s, $b] = $this->post($c, $csrf, 'create-event.php', ['calendar_id' => $seed['cal'], 'title' => 'Dentist'] + $this->slot('+6 days 15:15'));
        $this->assertSame(201, $s, json_encode($b));
        $data = $this->bootData($this->body($c->get('/admin/proposals.php')), 'cal-proposals-data');
        $this->assertSame('Dentist', $data['proposals'][0]['conflicts'][0]['title']);

        [$s, $b] = $this->post($c, $csrf, 'approve-proposal.php', ['id' => $seed['proposal']]);
        $this->assertSame(409, $s);
        $this->assertSame('proposal.conflict_detected', $b['error_object']['code']);
        $this->assertSame('Dentist', $b['conflicts'][0]['title']);

        // "Approve anyway (override conflict)" sends force_conflicts: true
        [$s, $b] = $this->post($c, $csrf, 'approve-proposal.php', ['id' => $seed['proposal'], 'force_conflicts' => true]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('approved', $b['data']['proposal']['status']);

        // Edit & Approve payload shape (edits{}) + Reject with an inline one-line reason
        [$s, $b] = $this->keyCall($seed['agentKey'], 'propose-event.php', ['calendar_id' => $seed['cal'], 'title' => 'Draft', 'source_type' => 'email'] + $this->slot('+7 days 18:00'));
        $this->assertSame(201, $s, json_encode($b));
        $editId = $b['data']['proposal']['id'];
        [$s, $b] = $this->post($c, $csrf, 'approve-proposal.php', ['id' => $editId, 'edits' => [
            'title' => 'Edited title', 'location' => 'Room 4', 'description' => 'Notes',
        ] + $this->slot('+7 days 19:00', 45)]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertSame('Edited title', $b['data']['proposal']['title']);

        [$s, $b] = $this->keyCall($seed['agentKey'], 'propose-event.php', ['calendar_id' => $seed['cal'], 'title' => 'Nope', 'source_type' => 'tasks'] + $this->slot('+8 days 18:00'));
        $this->assertSame(201, $s, json_encode($b));
        [$s, $b] = $this->post($c, $csrf, 'reject-proposal.php', ['id' => $b['data']['proposal']['id'], 'reason' => 'Too late in the day']);
        $this->assertSame(200, $s, json_encode($b));

        $html = $this->body($c->get('/admin/proposals.php?status=rejected'));
        $this->assertStringContainsString('data-status-filter="rejected" role="button" aria-pressed="true"', $html);
        $data = $this->bootData($html, 'cal-proposals-data');
        $this->assertSame('rejected', $data['status']);
        $this->assertSame('Too late in the day', $data['proposals'][0]['decision_note']);
        $this->assertCount(0, $this->bootData($this->body($c->get('/admin/proposals.php')), 'cal-proposals-data')['proposals']);
        // unknown status falls back to pending
        $this->assertSame('pending', $this->bootData($this->body($c->get('/admin/proposals.php?status=bogus')), 'cal-proposals-data')['status']);
    }

    // ------------------------------------------------------------------ Agents (§7)

    public function testAgentsPageForAdminAndNonAdmin(): void
    {
        $seed = $this->seedProposal();
        [$c, $csrf] = [$seed['client'], $seed['csrf']];
        $html = $this->body($c->get('/admin/agents.php'));
        $this->assertStringContainsString('data-action="new-agent"', $html);
        $this->assertStringContainsString('id="cal-new-agent"', $html);
        $this->assertStringContainsString('This agent will create confirmed events without asking.', $html);
        $data = $this->bootData($html, 'cal-agents-data');
        $this->assertTrue($data['is_admin']);
        $this->assertSame(
            ['freebusy_only', 'read_details', 'propose_hold', 'book_within_rules', 'full_manage'],
            array_column($data['levels'], 'value')
        );
        $this->assertSame(['Free/Busy Only', 'Read Details', 'Hold & Ask', 'Book in Rules', 'Full Manage'], array_column($data['levels'], 'label'));
        $this->assertSame('Places tentative holds; you approve each one in Proposals.', $data['levels'][2]['sentence']);
        $this->assertSame(['amy'], array_column($data['agents'], 'username'));
        $this->assertSame('amy@agents.invalid', $data['agents'][0]['email']);
        $this->assertCount(1, $data['agents'][0]['api_keys']);
        $this->assertArrayNotHasKey('api_key', $data['agents'][0]['api_keys'][0], 'plaintext keys are never re-shown');
        $this->assertSame('propose_hold', $data['policies'][0]['permission_level']);
        $this->assertSame(1440, $data['policies'][0]['hold_ttl_minutes']);
        $this->assertSame(['Personal', 'Work'], array_column($data['calendars'], 'name'));
        $this->assertArrayNotHasKey('feed_token', $data['calendars'][0]);

        // guardrails save (hours -> minutes) through the same endpoint the [Save policy] button uses
        [$s, $b] = $this->post($c, $csrf, 'upsert-agent-policy.php', [
            'id' => $data['policies'][0]['id'], 'agent_user_id' => $seed['agent'], 'permission_level' => 'book_within_rules',
            'hold_ttl_minutes' => 120, 'max_duration_minutes' => 45, 'min_notice_minutes' => 30, 'max_advance_days' => 14,
            'auto_confirm_max_attendees' => 2, 'allow_double_book' => false, 'allowed_source_types' => ['crm'], 'is_active' => true,
        ]);
        $this->assertSame(200, $s, json_encode($b));
        $policy = $this->bootData($this->body($c->get('/admin/agents.php')), 'cal-agents-data')['policies'][0];
        $this->assertSame('book_within_rules', $policy['permission_level']);
        $this->assertSame(120, $policy['hold_ttl_minutes']);
        $this->assertSame(['crm'], $policy['allowed_source_types']);

        // a regular (non-admin) human sees agents but no admin controls, emails or keys
        [$s] = $this->post($c, $csrf, 'create-user.php', ['username' => 'bob', 'email' => 'bob@example.com', 'password' => 'bob-pass-123']);
        $this->assertSame(201, $s);
        [$bob] = $this->login('bob', 'bob-pass-123');
        $res = $bob->get('/admin/agents.php');
        $this->assertSame(200, $res->getStatusCode());
        $html = $this->body($res);
        $this->assertStringNotContainsString('data-action="new-agent"', $html);
        $this->assertStringNotContainsString('id="cal-new-agent"', $html);
        $this->assertStringNotContainsString('amy@agents.invalid', $html);
        $data = $this->bootData($html, 'cal-agents-data');
        $this->assertFalse($data['is_admin']);
        $this->assertSame([['id' => $seed['agent'], 'username' => 'amy', 'is_active' => true]], $data['agents']);
        $this->assertSame([], $data['policies'], 'bob only sees policies on his own calendars');
    }

    // ------------------------------------------------------------------ Booking types (§8)

    public function testBookingTypesPage(): void
    {
        [$c, $csrf] = $this->login();
        $html = $this->body($c->get('/admin/booking-types.php'));
        $this->assertSame([], $this->bootData($html, 'cal-bt-data')['booking_types']);
        $this->assertStringContainsString('No booking types yet.', $html);

        [, $b] = $this->post($c, $csrf, 'create-calendar.php', ['name' => 'Work']);
        $cal = $b['data']['calendar']['id'];
        $evil = '</script><script>alert(1)</script>';
        [$s, $b] = $this->post($c, $csrf, 'create-booking-type.php', [
            'title' => $evil, 'slug' => 'intro-call', 'calendar_id' => $cal, 'duration_minutes' => 45,
            'location_type' => 'phone', 'requires_approval' => true,
        ]);
        $this->assertSame(201, $s, json_encode($b));

        $html = $this->body($c->get('/admin/booking-types.php'));
        $this->assertStringContainsString('data-action="new-booking-type">', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        preg_match('#<script type="application/json" id="cal-bt-data">(.*?)</script>#s', $html, $raw);
        $this->assertStringNotContainsString('<', $raw[1], 'bootstrap JSON cannot break out of its script tag');
        $data = $this->bootData($html, 'cal-bt-data');
        $bt = $data['booking_types'][0];
        $this->assertSame($evil, $bt['title']);
        $this->assertSame('intro-call', $bt['slug']);
        $this->assertSame(45, $bt['duration_minutes']);
        $this->assertTrue($bt['requires_approval']);
        $this->assertSame(['video', 'in_person', 'phone', 'custom'], $data['location_types']);
        $this->assertSame(['Personal', 'Work'], array_column($data['calendars'], 'name'));

        // slug uniqueness is surfaced as booking.slug_taken (shown inline under the slug field)
        [$s, $b] = $this->post($c, $csrf, 'create-booking-type.php', ['title' => 'Other', 'slug' => 'intro-call', 'calendar_id' => $cal]);
        $this->assertSame(409, $s);
        $this->assertSame('booking.slug_taken', $b['error_object']['code']);
        // the active switch writes is_active only
        [$s, $b] = $this->post($c, $csrf, 'update-booking-type.php', ['id' => $bt['id'], 'is_active' => false]);
        $this->assertSame(200, $s, json_encode($b));
        $this->assertFalse($b['data']['booking_type']['is_active']);
        $this->assertSame(45, $b['data']['booking_type']['duration_minutes']);

        $js = (string)file_get_contents(self::PUBLIC_DIR . '/assets/js/cal-booking-types.js');
        $this->assertStringContainsString("drawer.dataset.drawerMode = 'booking-type'", $js);
        $this->assertStringContainsString('Copied ✓', $js);
        $this->assertStringContainsString('/book.php?slug=${encodeURIComponent(slug)}', $js);
    }

    // ------------------------------------------------------------------ Feeds & Sync (§11)

    public function testFeedsPageCalendarsAndExternalFeeds(): void
    {
        [$c, $csrf] = $this->login();
        [, $b] = $this->post($c, $csrf, 'create-calendar.php', ['name' => 'Home <b>', 'color' => 'ev-4', 'export_mode' => 'busy_only']);
        $calId = $b['data']['calendar']['id'];

        // SSRF guard surfaces as 422 feed.url_blocked (rendered inline by the add-feed form)
        [$s, $b] = $this->post($c, $csrf, 'create-external-feed.php', ['name' => 'Local', 'url' => 'http://127.0.0.1/cal.ics']);
        $this->assertSame(422, $s, json_encode($b));
        $this->assertSame('feed.url_blocked', $b['error_object']['code']);

        $html = $this->body($c->get('/admin/feeds.php'));
        $this->assertStringNotContainsString('Home <b>', $html);
        $data = $this->bootData($html, 'cal-feeds-data');
        // default calendar first; legacy hex colours are passed through (the swatch picker renders them as ev-1)
        $this->assertSame(['Personal', 'Home <b>'], array_column($data['calendars'], 'name'));
        $this->assertTrue($data['calendars'][0]['is_default']);
        $home = $data['calendars'][1];
        $this->assertSame($calId, $home['id']);
        $this->assertSame('ev-4', $home['color']);
        $this->assertSame('busy_only', $home['export_mode']);
        $this->assertTrue($home['include_in_freebusy']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $home['feed_token']);
        $this->assertSame([], $data['feeds']);
        for ($i = 1; $i <= 6; $i++) {
            $this->assertStringContainsString("cal-swatch cal-swatch--$i", $html);
        }
        $this->assertStringContainsString('id="cal-import-ics"', $html);
        $this->assertStringContainsString('id="cal-new-feed"', $html);

        // the private feed URL the page shows actually serves text/calendar; rotating invalidates it
        $token = $home['feed_token'];
        $feed = $this->client()->get('/feed.php?token=' . $token);
        $this->assertSame(200, $feed->getStatusCode());
        $this->assertStringStartsWith('text/calendar', $feed->getHeaderLine('Content-Type'));
        [$s] = $this->post($c, $csrf, 'update-calendar.php', ['id' => $calId, 'rotate_feed_token' => true]);
        $this->assertSame(200, $s);
        $this->assertSame(404, $this->client()->get('/feed.php?token=' . $token)->getStatusCode());
        $this->assertNotSame($token, $this->bootData($this->body($c->get('/admin/feeds.php')), 'cal-feeds-data')['calendars'][1]['feed_token']);

        // .ics import via multipart upload, as the import form sends it
        $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//t//t//EN\r\nBEGIN:VEVENT\r\nUID:imp-1@example.com\r\n"
            . "DTSTAMP:20261201T000000Z\r\nDTSTART:20270105T150000Z\r\nDTEND:20270105T160000Z\r\nSUMMARY:Imported\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $res = $c->post('/api/import-ics.php', [
            'headers' => ['X-CSRF-Token' => $csrf],
            'multipart' => [
                ['name' => 'calendar_id', 'contents' => (string)$calId],
                ['name' => 'file', 'contents' => $ics, 'filename' => 'import.ics', 'headers' => ['Content-Type' => 'text/calendar']],
            ],
        ]);
        $this->assertSame(200, $res->getStatusCode(), $this->body($res));
        $this->assertSame(1, $this->j($res)['data']['created']);

        // export link
        $res = $c->get('/api/export-ics.php?calendar_id=' . $calId);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('SUMMARY:Imported', $this->body($res));
    }

    // ------------------------------------------------------------------ static contracts

    public function testOpsCssUsesOnlyCalTokens(): void
    {
        $css = (string)file_get_contents(self::PUBLIC_DIR . '/assets/css/cal-ops.css');
        $this->assertNotSame('', $css);
        $code = (string)preg_replace('#/\*.*?\*/#s', '', $css);

        // every custom property consumed is a --cal-* token (or the local --sw swatch alias)
        preg_match_all('/var\(\s*(--[A-Za-z0-9_-]+)/', $code, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $var) {
            $this->assertMatchesRegularExpression('/^--(cal-[a-z0-9-]+|sw)$/', $var, "non --cal-* token $var");
        }
        preg_match_all('/(--sw)\s*:\s*([^;}]+)/', $code, $sw);
        foreach ($sw[2] as $value) {
            $this->assertMatchesRegularExpression('/^var\(--cal-ev-[1-6]\)$/', trim($value));
        }

        // zero hard-coded colours in any declaration value
        preg_match_all('/:\s*([^;{}]+)[;}]/', $code, $decls);
        $named = 'aliceblue|antiquewhite|aqua|aquamarine|azure|beige|bisque|black|blanchedalmond|blue|blueviolet|brown|'
            . 'burlywood|cadetblue|chartreuse|chocolate|coral|cornflowerblue|cornsilk|crimson|cyan|darkblue|darkcyan|'
            . 'darkgoldenrod|darkgray|darkgreen|darkgrey|darkkhaki|darkmagenta|darkolivegreen|darkorange|darkorchid|darkred|'
            . 'darksalmon|darkseagreen|darkslateblue|darkslategray|darkslategrey|darkturquoise|darkviolet|deeppink|deepskyblue|'
            . 'dimgray|dimgrey|dodgerblue|firebrick|floralwhite|forestgreen|fuchsia|gainsboro|ghostwhite|gold|goldenrod|gray|'
            . 'green|greenyellow|grey|honeydew|hotpink|indianred|indigo|ivory|khaki|lavender|lavenderblush|lawngreen|'
            . 'lemonchiffon|lightblue|lightcoral|lightcyan|lightgoldenrodyellow|lightgray|lightgreen|lightgrey|lightpink|'
            . 'lightsalmon|lightseagreen|lightskyblue|lightslategray|lightslategrey|lightsteelblue|lightyellow|lime|limegreen|'
            . 'linen|magenta|maroon|mediumaquamarine|mediumblue|mediumorchid|mediumpurple|mediumseagreen|mediumslateblue|'
            . 'mediumspringgreen|mediumturquoise|mediumvioletred|midnightblue|mintcream|mistyrose|moccasin|navajowhite|navy|'
            . 'oldlace|olive|olivedrab|orange|orangered|orchid|palegoldenrod|palegreen|paleturquoise|palevioletred|papayawhip|'
            . 'peachpuff|peru|pink|plum|powderblue|purple|rebeccapurple|red|rosybrown|royalblue|saddlebrown|salmon|sandybrown|'
            . 'seagreen|seashell|sienna|silver|skyblue|slateblue|slategray|slategrey|snow|springgreen|steelblue|tan|teal|'
            . 'thistle|tomato|turquoise|violet|wheat|white|whitesmoke|yellow|yellowgreen|canvas|canvastext|buttonface|buttontext';
        $this->assertGreaterThan(50, count($decls[1]));
        foreach ($decls[1] as $value) {
            $v = (string)preg_replace('/"[^"]*"|\'[^\']*\'/', '', $value); // ignore string literals (content: "✓")
            $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}\b/', $v, "hex colour in: $value");
            $this->assertDoesNotMatchRegularExpression('/\b(rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\s*\(/i', $v, "colour function in: $value");
            $this->assertDoesNotMatchRegularExpression('/(?<![\w-])(' . $named . ')(?![\w-])/i', $v, "named colour in: $value");
        }
    }

    public function testOpsScriptsNeverInjectHtml(): void
    {
        foreach (['cal-proposals.js', 'cal-agents.js', 'cal-booking-types.js', 'cal-feeds.js'] as $file) {
            $js = (string)file_get_contents(self::PUBLIC_DIR . '/assets/js/' . $file);
            $this->assertNotSame('', $js, $file);
            $this->assertDoesNotMatchRegularExpression('/\.(innerHTML|outerHTML)\s*=|insertAdjacentHTML|document\.write\s*\(|\beval\s*\(/', $js, $file);
            $this->assertStringContainsString('textContent', $js, $file);
        }
    }

    public function testAgentsScriptWritesExactlyTheEnumAndConfirmsUpgrades(): void
    {
        $js = (string)file_get_contents(self::PUBLIC_DIR . '/assets/js/cal-agents.js');
        $this->assertStringContainsString("'/api/upsert-agent-policy.php'", $js);
        $this->assertStringContainsString('This agent will create confirmed events without asking.', $js);
        $this->assertStringContainsString("permission_level: 'propose_hold'", $js, 'new agents default to Hold & Ask');
        $this->assertStringContainsString('Math.round(ttlHours * 60)', $js, 'hold TTL entered in hours, stored in minutes');
        $this->assertStringContainsString("'Save policy'", $js);
        // no autosave: the level control never posts on its own
        $this->assertDoesNotMatchRegularExpression("/group\.addEventListener\('change'[^}]*calApiFetch/s", $js);
    }
}
