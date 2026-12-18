<?php
declare(strict_types=1);

namespace SanctumCalendar\Tests\Unit;

use CalPageRedirect;
use InvalidArgumentException;
use PDO;
use SanctumCalendar\Tests\TestCase;

final class SkinAndLayoutTest extends TestCase
{
    private const SKINS = ['hey', 'ledger', 'brutalist', 'obsidian'];

    /** VISUAL-SPEC §10.1–10.3, verbatim. */
    private const SPEC_TOKENS = [
        'cal-bg-app' => ['#e9edf3', '#faf6ef', '#d8d8d6', '#0a0b0f'],
        'cal-bg-surface' => ['#ffffff', '#fffdf8', '#ececea', '#14161c'],
        'cal-bg-soft' => ['#ffffff', '#f5f0e6', '#cfcfcf', '#101218'],
        'cal-bg-elevated' => ['#ffffff', '#fffdf8', '#f2f2f0', '#1a1d24'],
        'cal-bg-input' => ['#ffffff', '#ffffff', '#ffffff', '#0d1117'],
        'cal-border-subtle' => ['#000000', 'rgba(26,24,20,.14)', '#000000', 'rgba(242,235,227,.10)'],
        'cal-border-strong' => ['#000000', 'rgba(26,24,20,.28)', '#000000', 'rgba(242,235,227,.20)'],
        'cal-text-primary' => ['#000000', '#1a1814', '#000000', '#f2ebe3'],
        'cal-text-secondary' => ['#111111', '#3d3830', '#111111', '#cfc5b8'],
        'cal-text-muted' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'cal-accent' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'cal-accent-soft' => ['#e8f0ff', '#efe9dc', '#c8c8c6', 'rgba(232,168,56,.12)'],
        'cal-accent-hover' => ['#0036cc', '#000000', '#000000', '#f0b84a'],
        'cal-shadow-sm' => ['2px 2px 0 rgba(0,0,0,.12)', '0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)', 'none', '0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)'],
        'cal-shadow-md' => ['3px 3px 0 rgba(0,0,0,.14)', '0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)', 'none', '0 12px 32px rgba(0,0,0,.55)'],
        'cal-radius' => ['12px', '0', '0', '10px'],
        'cal-radius-sm' => ['8px', '0', '0', '8px'],
        'cal-today-bg' => ['#0047ff', '#1a1814', '#000000', '#e8a838'],
        'cal-today-fg' => ['#ffffff', '#fffdf8', '#ffffff', '#0a0b0f'],
        'cal-now' => ['#e5252a', '#9b1c1c', '#ff2a00', '#e8a838'],
        'cal-grid-line' => ['rgba(0,0,0,.08)', 'rgba(26,24,20,.08)', 'rgba(0,0,0,.18)', 'rgba(242,235,227,.06)'],
        'cal-grid-hour' => ['rgba(0,0,0,.16)', 'rgba(26,24,20,.18)', '#000000', 'rgba(242,235,227,.12)'],
        'cal-ev-fill-pct' => ['14%', '12%', '18%', '24%'],
        'cal-ev-rail-w' => ['3px', '3px', '4px', '3px'],
        'cal-ev-radius' => ['6px', '0', '0', '6px'],
        'cal-hold-hatch' => ['rgba(0,71,255,.16)', 'rgba(26,24,20,.12)', 'rgba(0,0,0,.22)', 'rgba(242,235,227,.14)'],
        'cal-ghost-bg' => ['rgba(0,0,0,.05)', 'rgba(26,24,20,.05)', 'rgba(0,0,0,.08)', 'rgba(242,235,227,.05)'],
        'cal-ghost-fg' => ['#444444', '#6b6458', '#333333', '#8f877c'],
        'cal-ok' => ['#0a7a3d', '#2f5d3a', '#006b2e', '#6fcf8e'],
        'cal-danger' => ['#c8102e', '#9b1c1c', '#b00000', '#ff6b6b'],
        'cal-focus-ring' => ['0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff', '0 0 0 2px #1a1814', '0 0 0 3px #000000', '0 0 0 3px rgba(232,168,56,.35)'],
        'cal-ev-1' => ['#0047ff', '#2b4c7e', '#0033cc', '#8fb3e8'],
        'cal-ev-2' => ['#d1242f', '#7a2840', '#d40000', '#e8949a'],
        'cal-ev-3' => ['#16804f', '#4a6b3a', '#007a33', '#8fcfa6'],
        'cal-ev-4' => ['#b35c00', '#8a6200', '#b34700', '#e0be7a'],
        'cal-ev-5' => ['#6e3ad6', '#6b3a5e', '#7a00cc', '#b9a2e3'],
        'cal-ev-6' => ['#00777a', '#4a5866', '#006b75', '#86c9c4'],
    ];

    /** §10.4 tint column (ev-1..6 per skin). */
    private const SPEC_TINTS = [
        'hey' => ['#dbe5ff', '#f9e0e2', '#deede6', '#f4e8db', '#ebe3f9', '#dbecec'],
        'ledger' => ['#e6e8e9', '#efe3e2', '#e9ebe1', '#f1eada', '#ede6e6', '#e9e9e6'],
        'brutalist' => ['#c2cbe5', '#e8c2c0', '#c2d7c9', '#e2cec0', '#d7c2e5', '#c2d5d5'],
        'obsidian' => ['#323c4d', '#47343a', '#32423d', '#453e33', '#3c384c', '#2f4144'],
    ];

    private PDO $db;
    private string $publicDir;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/layout.php';
        $GLOBALS['__cal_test_mode'] = true;
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = [];
        $this->db = $this->memDb();
        $GLOBALS['__cal_db'] = $this->db;
        $this->publicDir = realpath(__DIR__ . '/../../../public');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__cal_test_mode']);
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = [];
        parent::tearDown();
    }

    private function user(string $name = 'alice', array $extra = []): array
    {
        return calCreateUser(array_merge(['username' => $name, 'email' => "$name@example.com", 'password' => 'correct-horse'], $extra), $this->db);
    }

    private function norm(string $v): string
    {
        $v = strtolower((string)preg_replace('/\s+/', '', $v));
        return (string)preg_replace('/(?<![\d.])0\.(\d)/', '.$1', $v);
    }

    private function render(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $out = (string)ob_get_clean();
        }
        return $out;
    }

    // ------------------------------------------------------------ catalog & resolver

    public function testCatalogHasExactlyTheFourSanctumSkins(): void
    {
        $cat = calSkinCatalog();
        $this->assertSame(self::SKINS, array_keys($cat));
        $this->assertSame(self::SKINS, calSkinSlugs());
        $this->assertSame(
            ['HEY Bold', 'Ledger & Ink', 'Brutalist Signal', 'Obsidian Focus'],
            array_column($cat, 'label')
        );
        foreach ($cat as $slug => $skin) {
            $this->assertSame($slug, $skin['slug']);
            $this->assertStringStartsWith('https://fonts.googleapis.com/css2?', (string)$skin['fonts_href']);
            $this->assertSame($slug === 'obsidian' ? 'dark' : 'light', $skin['theme']);
        }
        $this->assertSame('hey', calSkinNormalizeSlug(' HEY '));
        $this->assertNull(calSkinNormalizeSlug('dark'));
        $this->assertNull(calSkinNormalizeSlug(''));
        $this->assertNull(calSkinNormalizeSlug(null));
        $this->assertNull(calSkinNormalizeSlug(['hey']));
        $this->assertSame('Ledger & Ink', calSkinLabel('ledger'));
        $this->assertSame('HEY Bold', calSkinLabel('bogus'));
    }

    public function testResolvePrecedence(): void
    {
        $admin = $this->user('root', ['role' => 'admin']);
        $plain = $this->user('bob', ['skin_slug' => 'ledger']);

        // fallback chain bottom: hey
        $this->assertSame('hey', calResolveSkin(null, [], $this->db));
        // site default
        calSetAppSetting('default_skin_slug', 'brutalist', $this->db);
        $this->assertSame('brutalist', calResolveSkin(null, [], $this->db));
        $this->assertSame('brutalist', calResolveSkin($admin, [], $this->db));
        // user skin beats site default
        $this->assertSame('ledger', calResolveSkin($plain, [], $this->db));
        // admin preview beats everything, not persisted
        $this->assertSame('obsidian', calResolveSkin($admin, ['preview_skin' => 'obsidian'], $this->db));
        $this->assertNull(calGetUserById($admin['id'], $this->db)['skin_slug']);
        // non-admins and anonymous visitors cannot preview
        $this->assertSame('ledger', calResolveSkin($plain, ['preview_skin' => 'obsidian'], $this->db));
        $this->assertSame('brutalist', calResolveSkin(null, ['preview_skin' => 'obsidian'], $this->db));
        // unknown values fall through each step
        $this->assertSame('brutalist', calResolveSkin($admin + ['skin_slug' => 'nope'], ['preview_skin' => 'neon'], $this->db));
        calSetAppSetting('default_skin_slug', 'mystery', $this->db);
        $this->assertSame('hey', calResolveSkin(['skin_slug' => 'dark'], [], $this->db));
        // $query defaults to $_GET
        $_GET = ['preview_skin' => 'ledger'];
        $this->assertSame('ledger', calResolveSkin($admin, null, $this->db));
        $this->assertTrue(calSkinCanPreview($admin));
        $this->assertFalse(calSkinCanPreview(null));
        $this->assertFalse(calSkinCanPreview(['role' => 'admin', 'account_type' => 'agent']));
    }

    public function testThemeNavAndCompBarFlags(): void
    {
        $this->assertFalse(calSkinShouldShowCompBar());
        foreach (self::SKINS as $s) {
            $dark = $s === 'obsidian';
            $this->assertSame($dark, calSkinUsesDarkTheme($s), $s);
            $this->assertSame(!$dark, calSkinUsesLightNav($s), $s);
            $this->assertSame($dark ? 'dark' : 'light', calSkinBootstrapTheme($s));
            $this->assertSame("/assets/skins/$s.css?v=1", calSkinStylesheetHref($s));
            $this->assertSame(calSkinCatalog()[$s]['fonts_href'], calSkinFontsHref($s));
        }
        $this->assertFalse(calSkinUsesDarkTheme('nope'));
        $this->assertFalse(calSkinUsesLightNav('nope'));
        $this->assertSame('/assets/skins/hey.css?v=1', calSkinStylesheetHref('../../etc/passwd'));
    }

    public function testDefaultSkinAndUserSkinPersistence(): void
    {
        $this->assertSame('hey', calGetDefaultSkin($this->db));
        $this->assertSame('obsidian', calSetDefaultSkin('Obsidian', $this->db));
        $this->assertSame('obsidian', calGetAppSetting('default_skin_slug', null, $this->db));
        try {
            calSetDefaultSkin('dark', $this->db);
            $this->fail('expected rejection');
        } catch (InvalidArgumentException) {
            $this->assertSame('obsidian', calGetDefaultSkin($this->db));
        }

        $u = $this->user();
        $this->assertSame('brutalist', calSaveUserSkin($u['id'], 'brutalist', $this->db));
        $this->assertSame('brutalist', calGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(calSaveUserSkin($u['id'], '', $this->db));
        $this->assertNull(calGetUserById($u['id'], $this->db)['skin_slug']);
        $this->assertNull(calSaveUserSkin($u['id'], null, $this->db));
        $this->expectException(InvalidArgumentException::class);
        calSaveUserSkin($u['id'], 'neon', $this->db);
    }

    public function testSaveUserSkinRejectsMissingUser(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('User not found.');
        calSaveUserSkin(9999, 'hey', $this->db);
    }

    public function testAppSettingsRoundTrip(): void
    {
        $this->assertNull(calGetAppSetting('x.missing', null, $this->db));
        $this->assertSame('dflt', calGetAppSetting('x.missing', 'dflt', $this->db));
        calSetAppSetting('x.key', 'one', $this->db);
        calSetAppSetting('x.key', 'two', $this->db);
        $this->assertSame('two', calGetAppSetting('x.key', null, $this->db));
        // uses the global DB when none passed
        calSetAppSetting('x.global', 'g');
        $this->assertSame('g', calGetAppSetting('x.global'));
    }

    // ------------------------------------------------------------ colour maths

    public function testContrastRatioMath(): void
    {
        $this->assertEqualsWithDelta(21.0, calContrastRatio('#000000', '#ffffff'), 1e-9);
        $this->assertEqualsWithDelta(21.0, calContrastRatio('#fff', '#000'), 1e-9);
        $this->assertEqualsWithDelta(1.0, calContrastRatio('#777777', '777777'), 1e-9);
        $this->assertEqualsWithDelta(6.28, calContrastRatio('#0047ff', '#ffffff'), 0.01);
        $this->assertEqualsWithDelta(calContrastRatio('#0047ff', '#fff'), calContrastRatio('#FFFFFF', '#0047FF'), 1e-12);
        $this->assertEqualsWithDelta(4.54, calContrastRatio('#767676', '#ffffff'), 0.01);
        $this->assertLessThan(4.5, calContrastRatio('#cccccc', '#ffffff'));
        $this->assertSame('#aabbcc', calNormalizeHex('ABC'));
        $this->assertNull(calNormalizeHex('#ggg'));
        $this->assertNull(calNormalizeHex('#12345'));
        $this->assertSame([0, 71, 255], calHexToRgb('#0047ff'));
        $this->assertSame('#0047ff', calRgbToHex([0, 71.2, 300]));
        $this->assertSame('#dbe5ff', calMixHex('#0047ff', 14, '#ffffff'));
        $this->assertSame('#ffffff', calMixHex('#000000', -5, '#ffffff'));
        $this->assertSame('#808080', calCompositeOver('rgba(0, 0, 0, 0.5)', '#ffffff'));
        $this->assertSame('#102030', calCompositeOver('rgb(16,32,48)', '#ffffff'));
        $this->assertSame('#abcdef', calCompositeOver('#ABCDEF', '#000000'));
        $this->expectException(InvalidArgumentException::class);
        calContrastRatio('blue', '#ffffff');
    }

    public function testCompositeRejectsUnsupportedColour(): void
    {
        $this->expectException(InvalidArgumentException::class);
        calCompositeOver('hsl(0 0% 0%)', '#ffffff');
    }

    public function testBookAccentValidation(): void
    {
        $this->assertSame('#0047ff', calGetBookAccent($this->db));
        calSetBookAccent('#0047FF', $this->db);
        $this->assertSame('#0047ff', calGetAppSetting('book_accent', null, $this->db));
        calSetBookAccent('#1a1814', $this->db);
        $this->assertSame('#1a1814', calGetBookAccent($this->db));

        foreach (['#cccccc', '#ffff00', 'nope', '', '#12'] as $bad) {
            try {
                calSetBookAccent($bad, $this->db);
                $this->fail("accepted $bad");
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame('#1a1814', calGetBookAccent($this->db));
        try {
            calSetBookAccent('#cccccc', $this->db);
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('4.5:1', $e->getMessage());
            $this->assertStringContainsString('1.6', $e->getMessage());
        }
        // A bad value that slipped into the DB by other means falls back to the default.
        calSetAppSetting('book_accent', '#eeeeee', $this->db);
        $this->assertSame('#0047ff', calGetBookAccent($this->db));
        calSetAppSetting('book_accent', 'garbage', $this->db);
        $this->assertSame('#0047ff', calGetBookAccent($this->db));
    }

    // ------------------------------------------------------------ skin CSS files

    public function testSkinFilesDeclareExactSpecTokens(): void
    {
        foreach (self::SKINS as $i => $slug) {
            $path = calSkinCssPath($slug);
            $this->assertFileExists($path);
            $css = (string)file_get_contents($path);
            $this->assertStringContainsString('html[data-skin-comp="' . $slug . '"]', $css);
            $this->assertStringNotContainsString('@import', $css, 'fonts are loaded by layout.php, only for the active skin');
            $tokens = calSkinTokens($slug);
            $this->assertSame($tokens, calSkinTokens($slug)); // cached
            foreach (self::SPEC_TOKENS as $name => $values) {
                $this->assertArrayHasKey($name, $tokens, "$slug missing --$name");
                $this->assertSame($this->norm($values[$i]), $this->norm($tokens[$name]), "$slug --$name");
            }
            $this->assertArrayHasKey('cal-on-accent', $tokens);
            $this->assertGreaterThanOrEqual(4.5, calContrastRatio($tokens['cal-on-accent'], $tokens['cal-accent']), "$slug on-accent");
        }
        $this->assertSame([], calParseCssTokens('/* --cal-x: #fff; */ body{color:red}'));
        $this->assertSame(['cal-a' => '1px'], calParseCssTokens('a{--cal-a: 1px; --cal-a: 2px}'));
    }

    public function testEventPaletteMeetsWcagContrast(): void
    {
        foreach (self::SKINS as $slug) {
            $t = calSkinTokens($slug);
            $surface = $t['cal-bg-surface'];
            $pct = (float)rtrim($t['cal-ev-fill-pct'], '%');
            for ($n = 1; $n <= 6; $n++) {
                $ev = $t["cal-ev-$n"];
                $tint = calMixHex($ev, $pct, $surface);
                $spec = self::SPEC_TINTS[$slug][$n - 1];
                foreach ([1, 3, 5] as $o) {
                    $this->assertLessThanOrEqual(1, abs(hexdec(substr($tint, $o, 2)) - hexdec(substr($spec, $o, 2))), "$slug ev-$n tint $tint vs $spec");
                }
                $hatched = calCompositeOver($t['cal-hold-hatch'], $tint);
                $this->assertGreaterThanOrEqual(4.5, calContrastRatio($t['cal-text-primary'], $tint), "$slug ev-$n text/tint");
                $this->assertGreaterThanOrEqual(4.5, calContrastRatio($t['cal-text-primary'], $hatched), "$slug ev-$n text/hatch");
                $this->assertGreaterThanOrEqual(3.0, calContrastRatio($ev, $surface), "$slug ev-$n rail");
            }
            foreach (['cal-ok', 'cal-danger'] as $state) {
                $this->assertGreaterThanOrEqual(4.5, calContrastRatio($t[$state], $surface), "$slug $state");
            }
            $ghost = calCompositeOver($t['cal-ghost-bg'], $surface);
            $this->assertGreaterThanOrEqual(4.5, calContrastRatio($t['cal-ghost-fg'], $ghost), "$slug ghost");
        }
        // Obsidian keeps alarm red separate from identity gold.
        $o = calSkinTokens('obsidian');
        $this->assertNotSame($o['cal-accent'], $o['cal-danger']);
    }

    public function testSkinGuardrails(): void
    {
        $strip = static fn(string $css) => (string)preg_replace('#/\*.*?\*/#s', '', $css);
        $brutal = $strip((string)file_get_contents(calSkinCssPath('brutalist')));
        // uppercase appears only for the page header title and day headers
        preg_match_all('/([^{}]+)\{[^}]*text-transform:\s*uppercase/', $brutal, $m);
        foreach ($m[1] as $selector) {
            $this->assertMatchesRegularExpression('/\.page-header__title|\.cal-grid__dayhead/', $selector);
            $this->assertDoesNotMatchRegularExpression('/\.cal-ev|drawer|\.cal-proposal/', $selector);
        }
        // display face only on .page-header__title
        preg_match_all('/([^{}]+)\{[^}]*Impact/', $brutal, $m);
        $this->assertSame(['html[data-skin-comp="brutalist"] .page-header__title'], array_map('trim', $m[1]));
        // HEY stamp frames never on event blocks
        $hey = $strip((string)file_get_contents(calSkinCssPath('hey')));
        preg_match_all('/([^{}]+)\{[^}]*(?:border:\s*2px|box-shadow:\s*var\(--cal-shadow)/', $hey, $m);
        foreach ($m[1] as $selector) {
            $this->assertStringNotContainsString('.cal-ev', $selector);
        }
        // base CSS consumes tokens only: no hex / rgb() / named colours
        $base = $strip((string)file_get_contents($this->publicDir . '/assets/css/calendar-base.css'));
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-f]{3,8}\b/i', (string)preg_replace('/#cal-[a-z-]+/', '', $base));
        $this->assertDoesNotMatchRegularExpression('/\brgba?\(|\bhsla?\(/i', $base);
        $this->assertDoesNotMatchRegularExpression('/:\s*(white|black|red|blue|gray|grey)\b/i', $base);
        foreach (['repeating-linear-gradient(45deg, var(--cal-hold-hatch) 0 2px, transparent 2px 7px)',
                  'border: 1.5px dashed var(--ev)', 'content: "Hold · "', 'body[data-cal-overlay="open"] .cal-amy-bubble',
                  '.cal-busy', 'pointer-events: none', '.cal-toast-stack', 'left: 16px', '(min-width: 768px)',
                  '(min-width: 992px)', '(min-width: 1200px)', 'prefers-reduced-motion'] as $needle) {
            $this->assertStringContainsString($needle, $base);
        }
        $this->assertFileExists($this->publicDir . '/assets/js/cal-shell.js');
    }

    // ------------------------------------------------------------ layout helpers

    public function testEscapingRedirectAndSafeNext(): void
    {
        $this->assertSame('&lt;a href=&quot;x&quot;&gt;&#039;', calE('<a href="x">\''));
        try {
            calRedirect('/admin/login.php', 303);
            $this->fail('expected redirect');
        } catch (CalPageRedirect $r) {
            $this->assertSame('/admin/login.php', $r->location);
            $this->assertSame(303, $r->status);
        }
        $this->assertSame('/admin/settings.php?tab=x', calSafeNextPath('/admin/settings.php?tab=x'));
        foreach ([null, '', 'https://evil.test/', '//evil.test', '/\\evil', "/a\nb", 'admin', ['x']] as $bad) {
            $this->assertSame('/admin/index.php', calSafeNextPath($bad));
        }
        $this->assertSame('/fallback', calSafeNextPath('//x', '/fallback'));
    }

    public function testRequireAdminPageRedirectsAnonymousAndAgents(): void
    {
        $_SERVER['REQUEST_URI'] = '/admin/settings.php?tab=appearance';
        try {
            calRequireAdminPage($this->db);
            $this->fail('expected redirect');
        } catch (CalPageRedirect $r) {
            $this->assertSame('/admin/login.php?next=' . rawurlencode('/admin/settings.php?tab=appearance'), $r->location);
            $this->assertSame(302, $r->status);
        }
        $agent = $this->user('amy', ['account_type' => 'agent']);
        $_SESSION['cal_user_id'] = $agent['id'];
        $_SERVER['REQUEST_URI'] = '//evil.example';
        try {
            calRequireAdminPage($this->db);
            $this->fail('expected redirect');
        } catch (CalPageRedirect $r) {
            $this->assertSame('/admin/login.php?next=' . rawurlencode('/admin/index.php'), $r->location);
        }
        $human = $this->user('alice');
        calLoginSession($human['id']);
        $got = calRequireAdminPage($this->db);
        $this->assertSame($human['id'], $got['id']);
        $this->assertFalse(calIsAdmin($got));
        $this->assertTrue(calIsAdmin(['role' => 'admin', 'account_type' => 'human']));
    }

    public function testFlashesAndCsrfField(): void
    {
        $this->assertSame([], calTakeFlashes());
        calFlash('success', 'Saved.');
        calFlash('danger', 'Nope <b>');
        $this->assertSame([['type' => 'success', 'message' => 'Saved.'], ['type' => 'danger', 'message' => 'Nope <b>']], calTakeFlashes());
        $this->assertSame([], calTakeFlashes());
        $field = calCsrfField();
        $this->assertSame('<input type="hidden" name="csrf_token" value="' . calCsrfToken() . '">', $field);
    }

    public function testNavItemsAndAmyContext(): void
    {
        $this->assertSame(['Calendar', 'Proposals', 'Booking Types', 'Agents', 'Settings'], array_column(calAdminNavItems(), 'label'));
        $this->assertSame(
            ['/admin/index.php', '/admin/proposals.php', '/admin/booking-types.php', '/admin/agents.php', '/admin/settings.php'],
            array_column(calAdminNavItems(), 'href')
        );
        $ctx = calAmyContext(['page' => 'calendar', 'view' => 'week', 'range_start' => '2026-12-14', 'range_end' => '2026-12-20',
            'selected_event_id' => '42', 'focused_proposal_id' => 7, 'extra' => 'dropped'], 'America/Chicago');
        $this->assertSame([
            'page' => 'calendar', 'view' => 'week', 'range_start' => '2026-12-14', 'range_end' => '2026-12-20',
            'tz' => 'America/Chicago', 'selected_event_id' => 42, 'focused_proposal_id' => 7,
        ], $ctx);
        $empty = calAmyContext(['page' => 'login', 'view' => 'year', 'tz' => 'UTC', 'selected_event_id' => 'x']);
        $this->assertSame(['page', 'view', 'range_start', 'range_end', 'tz', 'selected_event_id', 'focused_proposal_id'], array_keys($empty));
        $this->assertNull($empty['page']);
        $this->assertNull($empty['view']);
        $this->assertSame('UTC', $empty['tz']);
        $this->assertNull($empty['selected_event_id']);
    }

    public function testPendingProposalCounts(): void
    {
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $agent = $this->user('amy', ['account_type' => 'agent']);
        $cal = static fn(PDO $db, int $uid) => (int)$db->query("SELECT id FROM calendars WHERE owner_user_id = $uid")->fetchColumn();
        $ins = $this->db->prepare("INSERT INTO proposals (calendar_id, proposed_by_user_id, action, status, expires_at, created_at, updated_at)
                                   VALUES (:c, :a, 'create', :s, :x, :t, :t)");
        $t = calUtcNow();
        foreach ([
            [$cal($this->db, $alice['id']), 'pending', '2999-01-01T00:00:00Z'],
            [$cal($this->db, $alice['id']), 'pending', null],
            [$cal($this->db, $alice['id']), 'approved', null],
            [$cal($this->db, $bob['id']), 'pending', null],
        ] as [$c, $s, $x]) {
            $ins->execute([':c' => $c, ':a' => $agent['id'], ':s' => $s, ':x' => $x, ':t' => $t]);
        }
        $this->assertSame(['pending' => 2, 'urgent' => 1], calProposalCounts($alice['id'], $this->db));
        $this->assertSame(2, calPendingProposalsCount($alice['id'], $this->db));
        $this->assertSame(1, calPendingProposalsCount($bob['id']));
        $this->assertSame(['pending' => 0, 'urgent' => 0], calProposalCounts(9999, $this->db));
    }

    // ------------------------------------------------------------ rendering

    private function amyContextFrom(string $html): array
    {
        $this->assertMatchesRegularExpression("/<main id=\"cal-main\"[^>]* data-amy-context='([^']*)'>/", $html);
        preg_match("/data-amy-context='([^']*)'/", $html, $m);
        $ctx = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($ctx);
        return $ctx;
    }

    public function testRenderHeaderAttributesAcrossSkins(): void
    {
        $admin = $this->user('root', ['role' => 'admin', 'timezone' => 'Europe/Paris']);
        foreach (self::SKINS as $slug) {
            $html = $this->render(fn() => calRenderHeader('Settings', 'settings', $admin, ['db' => $this->db, 'query' => ['preview_skin' => $slug]]));
            $dark = $slug === 'obsidian';
            $this->assertStringStartsWith("<!DOCTYPE html>\n", $html);
            $this->assertStringContainsString('<html lang="en" data-skin-comp="' . $slug . '" data-bs-theme="' . ($dark ? 'dark' : 'light') . '">', $html);
            $this->assertStringContainsString('href="/assets/skins/' . $slug . '.css?v=1"', $html);
            $this->assertStringContainsString('href="/assets/css/calendar-base.css?v=1"', $html);
            $this->assertStringContainsString('bootstrap@5.3.3/dist/css/bootstrap.min.css" integrity="sha384-', $html);
            $this->assertStringContainsString(calE((string)calSkinFontsHref($slug)), $html);
            foreach (self::SKINS as $other) {
                if ($other !== $slug) {
                    $this->assertStringNotContainsString("/assets/skins/$other.css", $html);
                }
            }
            $this->assertStringContainsString($dark ? 'navbar-dark' : 'navbar-light', $html);
            $this->assertStringContainsString('<body class="cal-app" data-cal-overlay="closed" data-cal-page="settings">', $html);
            $this->assertStringContainsString('<meta name="csrf-token" content="' . calCsrfToken() . '">', $html);
            $this->assertStringContainsString('<title>Settings · Sanctum Calendar</title>', $html);
            $this->assertStringNotContainsString('skin-lab', strtolower($html));
            $ctx = $this->amyContextFrom($html);
            $this->assertSame('settings', $ctx['page']);
            $this->assertSame('Europe/Paris', $ctx['tz']);
            $this->assertNull($ctx['view']);
        }
        // nav: 4 + Settings in order, Settings active, logout form with CSRF
        $html = $this->render(fn() => calRenderHeader('Settings', 'settings', $admin, ['db' => $this->db, 'query' => []]));
        preg_match_all('/data-nav="([a-z-]+)"/', $html, $m);
        $this->assertSame(['calendar', 'proposals', 'booking-types', 'agents', 'settings'], $m[1]);
        $this->assertStringContainsString('class="nav-link active" href="/admin/settings.php" aria-current="page"', $html);
        $this->assertStringContainsString('action="/admin/logout.php"', $html);
        $this->assertStringNotContainsString('policies.php', $html);
        $this->assertStringNotContainsString('sources.php', $html);
        // badge hidden at 0 and never renders "0"
        $this->assertMatchesRegularExpression('/data-proposals-badge[^>]* hidden><\/span>/', $html);
        $this->assertStringContainsString('data-pending-dot="0"', $html);
    }

    public function testRenderHeaderBadgeFlashesAndLoginVariant(): void
    {
        $u = $this->user('alice', ['skin_slug' => 'ledger']);
        calFlash('success', 'Saved <ok>');
        calFlash('weird', 'Typed');
        $html = $this->render(fn() => calRenderHeader('Proposals', 'proposals', $u, [
            'db' => $this->db, 'query' => [], 'proposal_counts' => ['pending' => 3, 'urgent' => 1],
            'amy_context' => ['view' => 'agenda', 'focused_proposal_id' => 5], 'body_class' => 'extra',
        ]));
        $this->assertStringContainsString('data-skin-comp="ledger"', $html);
        $this->assertStringContainsString('cal-nav-badge cal-nav-badge--urgent"', $html);
        $this->assertStringContainsString('aria-label="3 pending">3</span>', $html);
        $this->assertStringContainsString('data-pending-dot="1"', $html);
        $this->assertStringContainsString('class="nav-link active" href="/admin/proposals.php"', $html);
        $this->assertStringContainsString('class="alert alert-success cal-alert" role="status">Saved &lt;ok&gt;', $html);
        $this->assertStringContainsString('class="alert alert-info cal-alert" role="status">Typed', $html);
        $this->assertStringContainsString('<body class="cal-app extra"', $html);
        $ctx = $this->amyContextFrom($html);
        $this->assertSame(['proposals', 'agenda', 5], [$ctx['page'], $ctx['view'], $ctx['focused_proposal_id']]);

        // feeds keeps Settings active; danger flash uses role=alert
        calFlash('danger', 'Bad');
        $html = $this->render(fn() => calRenderHeader('', 'feeds', $u, ['db' => $this->db, 'query' => [], 'proposal_counts' => ['pending' => 0, 'urgent' => 0]]));
        $this->assertStringContainsString('class="nav-link active" href="/admin/settings.php"', $html);
        $this->assertStringContainsString('role="alert">Bad', $html);
        $this->assertStringContainsString('<title>Sanctum Calendar</title>', $html);
        $this->assertSame('feeds', $this->amyContextFrom($html)['page']);

        // login variant: no user -> site default skin, no navbar; forced skin option
        calSetDefaultSkin('obsidian', $this->db);
        $html = $this->render(fn() => calRenderHeader('Sign in', 'login', [], ['db' => $this->db, 'query' => ['preview_skin' => 'hey'], 'show_nav' => false]));
        $this->assertStringContainsString('data-skin-comp="obsidian" data-bs-theme="dark"', $html);
        $this->assertStringNotContainsString('cal-navbar', $html);
        $this->assertNull($this->amyContextFrom($html)['page']);
        $html = $this->render(fn() => calRenderHeader('X', 'calendar', $u, ['db' => $this->db, 'skin' => 'brutalist', 'proposal_counts' => ['pending' => 0]]));
        $this->assertStringContainsString('data-skin-comp="brutalist"', $html);
    }

    public function testSettingsTabsAndFeedsDetection(): void
    {
        $html = $this->render(fn() => calRenderSettingsTabs('appearance', true));
        $this->assertStringContainsString('<a class="nav-link active" href="/admin/settings.php?tab=appearance" aria-current="page" data-tab="appearance">Appearance</a>', $html);
        $this->assertStringContainsString('href="/admin/settings.php?tab=availability" data-tab="availability">Timezone &amp; Availability</a>', $html);
        $this->assertStringContainsString('href="/admin/feeds.php" data-tab="feeds">Feeds &amp; Sync</a>', $html);
        $this->assertSame(1, substr_count($html, 'aria-current'));
        $html = $this->render(fn() => calRenderSettingsTabs('feeds', false));
        $this->assertStringContainsString('class="nav-link active" href="/admin/settings.php?tab=feeds" aria-current="page"', $html);

        $this->assertFalse(calFeedsPageExists($this->tmpDir));
        touch($this->tmpDir . '/feeds.php');
        $this->assertTrue(calFeedsPageExists($this->tmpDir));
        $this->assertSame(is_file($this->publicDir . '/admin/feeds.php'), calFeedsPageExists());
        $this->render(fn() => calRenderSettingsTabs('availability'));
    }

    public function testRenderFooterChromeAndAmyInclude(): void
    {
        $html = $this->render(fn() => calRenderFooter(['amy_include' => $this->tmpDir . '/missing.php', 'scripts' => ['/assets/js/x.js?a=1&b=2']]));
        $this->assertStringStartsWith("</main>\n", $html);
        $this->assertSame(1, substr_count($html, 'id="cal-drawer"'));
        $this->assertStringContainsString('class="offcanvas offcanvas-end cal-drawer"', $html);
        $this->assertStringContainsString('data-drawer-mode="event"', $html);
        $this->assertStringContainsString('id="cal-toasts" class="cal-toast-stack"', $html);
        $this->assertStringContainsString('id="cal-shortcuts"', $html);
        $this->assertStringContainsString('<kbd>G then P</kbd>', $html);
        $this->assertStringContainsString('bootstrap.bundle.min.js" integrity="sha384-', $html);
        $this->assertStringContainsString('<script type="module" src="/assets/js/cal-shell.js?v=1"></script>', $html);
        $this->assertStringContainsString('src="/assets/js/x.js?a=1&amp;b=2"', $html);
        $this->assertStringEndsWith("</body>\n</html>\n", $html);
        $this->assertLessThan(strpos($html, 'cal-shell.js'), strpos($html, 'bootstrap.bundle'));

        file_put_contents($this->tmpDir . '/_ask_amy.php', '<button class="cal-amy-bubble" aria-label="Ask Amy" data-attention="0"></button>');
        $html = $this->render(fn() => calRenderFooter(['amy_include' => $this->tmpDir . '/_ask_amy.php']));
        $this->assertStringContainsString('aria-label="Ask Amy"', $html);
        $this->assertLessThan(strpos($html, '</body>'), strpos($html, 'cal-amy-bubble'));

        $html = $this->render(fn() => calRenderFooter(['chrome' => false, 'amy_include' => $this->tmpDir . '/_ask_amy.php']));
        $this->assertStringNotContainsString('cal-drawer', $html);
        $this->assertStringNotContainsString('cal-amy-bubble', $html);
        $this->assertStringContainsString('id="cal-toasts"', $html);

        // default path: no Amy include until P5-4 ships public/admin/_ask_amy.php
        $html = $this->render(fn() => calRenderFooter());
        $this->assertSame(is_file($this->publicDir . '/admin/_ask_amy.php'), str_contains($html, 'cal-amy-bubble'));
    }

}
