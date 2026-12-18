<?php
// Sanctum Calendar - skin catalog, resolver, app settings and WCAG contrast helpers.
// Contract: docs/VISUAL-SPEC.md §2.1 (resolution) and §10 (tokens). Same slugs/labels as Invoicing, Tasks and CRM.

require_once __DIR__ . '/auth.php';

const CAL_DEFAULT_SKIN = 'hey';
const CAL_DEFAULT_BOOK_ACCENT = '#0047ff';
const CAL_MIN_TEXT_CONTRAST = 4.5;

/**
 * Skin catalog keyed by slug (display order).
 *
 * @return array<string, array{slug:string,label:string,description:string,theme:string,fonts_href:?string}>
 */
function calSkinCatalog(): array
{
    $fonts = 'https://fonts.googleapis.com/css2?';
    return [
        'hey' => [
            'slug' => 'hey',
            'label' => 'HEY Bold',
            'description' => 'High contrast, stamp-framed cards, electric blue accent.',
            'theme' => 'light',
            'fonts_href' => $fonts . 'family=Fraunces:opsz,wght@9..144,700;9..144,800&family=IBM+Plex+Sans:wght@400;600;700&display=swap',
        ],
        'ledger' => [
            'slug' => 'ledger',
            'label' => 'Ledger & Ink',
            'description' => 'Cream paper, editorial serif, muted inks.',
            'theme' => 'light',
            'fonts_href' => $fonts . 'family=Crimson+Pro:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap',
        ],
        'brutalist' => [
            'slug' => 'brutalist',
            'label' => 'Brutalist Signal',
            'description' => 'Concrete gray, zero radius, signal colours, big headings.',
            'theme' => 'light',
            'fonts_href' => $fonts . 'family=Barlow+Condensed:wght@400;500;600;700&family=IBM+Plex+Mono:wght@500;600&family=Teko:wght@500;600&display=swap',
        ],
        'obsidian' => [
            'slug' => 'obsidian',
            'label' => 'Obsidian Focus',
            'description' => 'OLED dark, warm cream type, gold accent.',
            'theme' => 'dark',
            'fonts_href' => $fonts . 'family=Crimson+Pro:wght@600;700&family=Source+Sans+3:wght@400;600&display=swap',
        ],
    ];
}

/** @return list<string> */
function calSkinSlugs(): array
{
    return array_keys(calSkinCatalog());
}

/** Lower-cased known slug, or null for anything unknown/empty. */
function calSkinNormalizeSlug(mixed $slug): ?string
{
    if (!is_string($slug)) {
        return null;
    }
    $s = strtolower(trim($slug));
    return in_array($s, calSkinSlugs(), true) ? $s : null;
}

function calSkinLabel(string $slug): string
{
    return calSkinCatalog()[calSkinNormalizeSlug($slug) ?? CAL_DEFAULT_SKIN]['label'];
}

/** Admin `?preview_skin=` is honoured only for active human admins (VISUAL-SPEC §2.1). */
function calSkinCanPreview(?array $user): bool
{
    return $user !== null
        && ($user['role'] ?? '') === 'admin'
        && ($user['account_type'] ?? '') === 'human';
}

/**
 * Resolution chain: `?preview_skin=` (admins only, never persisted) -> users.skin_slug
 * -> app_settings['default_skin_slug'] -> `hey`. Unknown slugs fall through to the next step.
 *
 * @param array<string,mixed>|null $query defaults to $_GET
 */
function calResolveSkin(?array $user = null, ?array $query = null, ?PDO $db = null): string
{
    $query = $query ?? $_GET;
    if (calSkinCanPreview($user)) {
        $preview = calSkinNormalizeSlug($query['preview_skin'] ?? null);
        if ($preview !== null) {
            return $preview;
        }
    }
    $own = calSkinNormalizeSlug($user['skin_slug'] ?? null);
    if ($own !== null) {
        return $own;
    }
    return calGetDefaultSkin($db);
}

function calSkinUsesDarkTheme(string $slug): bool
{
    return calSkinNormalizeSlug($slug) === 'obsidian';
}

function calSkinBootstrapTheme(string $slug): string
{
    return calSkinUsesDarkTheme($slug) ? 'dark' : 'light';
}

/** Light skins paint pale chrome; a navbar-dark toggler would be invisible on them. */
function calSkinUsesLightNav(string $slug): bool
{
    return in_array(calSkinNormalizeSlug($slug), ['hey', 'ledger', 'brutalist'], true);
}

/** The Tasks/CRM Skin Lab sticky comp bar never ships in Calendar. Preferences live in Settings -> Appearance. */
function calSkinShouldShowCompBar(): bool
{
    return false;
}

function calSkinStylesheetHref(string $slug): string
{
    return '/assets/skins/' . (calSkinNormalizeSlug($slug) ?? CAL_DEFAULT_SKIN) . '.css?v=1';
}

function calSkinFontsHref(string $slug): ?string
{
    return calSkinCatalog()[calSkinNormalizeSlug($slug) ?? CAL_DEFAULT_SKIN]['fonts_href'];
}

function calSkinCssPath(string $slug): string
{
    return dirname(__DIR__) . '/assets/skins/' . (calSkinNormalizeSlug($slug) ?? CAL_DEFAULT_SKIN) . '.css';
}

/**
 * `--cal-*` custom properties declared in a skin stylesheet (first declaration wins).
 * The skin file is the single source of truth, so Settings previews never drift from it.
 *
 * @return array<string,string> token name (without leading dashes) => value
 */
function calSkinTokens(string $slug): array
{
    static $cache = [];
    $path = calSkinCssPath($slug);
    if (isset($cache[$path])) {
        return $cache[$path];
    }
    $css = is_file($path) ? (string)file_get_contents($path) : '';
    return $cache[$path] = calParseCssTokens($css);
}

/** @return array<string,string> */
function calParseCssTokens(string $css): array
{
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    preg_match_all('/--(cal-[a-z0-9-]+)\s*:\s*([^;}]+)/i', $css, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $hit) {
        $name = strtolower($hit[1]);
        if (!isset($out[$name])) {
            $out[$name] = trim($hit[2]);
        }
    }
    return $out;
}

// ------------------------------------------------------------ app settings

function calGetAppSetting(string $key, ?string $default = null, ?PDO $db = null): ?string
{
    return calGetSetting($key, $default, $db);
}

function calSetAppSetting(string $key, string $value, ?PDO $db = null): void
{
    calSetSetting($key, $value, null, $db);
}

function calGetDefaultSkin(?PDO $db = null): string
{
    return calSkinNormalizeSlug(calGetAppSetting('default_skin_slug', null, $db)) ?? CAL_DEFAULT_SKIN;
}

/** @throws InvalidArgumentException for an unknown slug */
function calSetDefaultSkin(string $slug, ?PDO $db = null): string
{
    $normalized = calSkinNormalizeSlug($slug);
    if ($normalized === null) {
        throw new InvalidArgumentException('Unknown skin.');
    }
    calSetAppSetting('default_skin_slug', $normalized, $db);
    return $normalized;
}

/**
 * Save a user's own skin. Empty/null clears it (falls back to the site default).
 *
 * @throws InvalidArgumentException for an unknown slug or missing user
 */
function calSaveUserSkin(int $userId, ?string $slug, ?PDO $db = null): ?string
{
    $normalized = null;
    if ($slug !== null && trim($slug) !== '') {
        $normalized = calSkinNormalizeSlug($slug);
        if ($normalized === null) {
            throw new InvalidArgumentException('Unknown skin.');
        }
    }
    if (calUpdateUser($userId, ['skin_slug' => $normalized], $db) === null) {
        throw new InvalidArgumentException('User not found.');
    }
    return $normalized;
}

// ------------------------------------------------------------ colour maths

/** `#abc` / `#aabbcc` (any case, optional #) -> `#aabbcc`; null when invalid. */
function calNormalizeHex(string $hex): ?string
{
    $h = ltrim(strtolower(trim($hex)), '#');
    if (preg_match('/^[0-9a-f]{3}$/', $h) === 1) {
        $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    }
    return preg_match('/^[0-9a-f]{6}$/', $h) === 1 ? '#' . $h : null;
}

/**
 * @return array{0:int,1:int,2:int}
 * @throws InvalidArgumentException
 */
function calHexToRgb(string $hex): array
{
    $n = calNormalizeHex($hex);
    if ($n === null) {
        throw new InvalidArgumentException('Invalid hex colour: ' . $hex);
    }
    return [(int)hexdec(substr($n, 1, 2)), (int)hexdec(substr($n, 3, 2)), (int)hexdec(substr($n, 5, 2))];
}

/** @param array{0:int|float,1:int|float,2:int|float} $rgb */
function calRgbToHex(array $rgb): string
{
    return sprintf('#%02x%02x%02x', ...array_map(static fn($c) => max(0, min(255, (int)round($c))), $rgb));
}

/** WCAG 2.1 relative luminance of an sRGB triplet (0..255). */
function calRelativeLuminance(array $rgb): float
{
    $lin = array_map(static function ($c): float {
        $s = $c / 255;
        return $s <= 0.04045 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    }, $rgb);
    return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
}

/**
 * WCAG 2.1 contrast ratio (1..21) between two hex colours.
 *
 * @throws InvalidArgumentException for invalid hex
 */
function calContrastRatio(string $hexFg, string $hexBg): float
{
    $a = calRelativeLuminance(calHexToRgb($hexFg));
    $b = calRelativeLuminance(calHexToRgb($hexBg));
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

/** CSS `color-mix(in srgb, $a $pct%, $b)` for opaque hex colours. */
function calMixHex(string $a, float $pct, string $b): string
{
    $ra = calHexToRgb($a);
    $rb = calHexToRgb($b);
    $w = max(0.0, min(100.0, $pct)) / 100;
    return calRgbToHex([$ra[0] * $w + $rb[0] * (1 - $w), $ra[1] * $w + $rb[1] * (1 - $w), $ra[2] * $w + $rb[2] * (1 - $w)]);
}

/**
 * Composite a CSS colour (`#hex` or `rgba(r,g,b,a)`) over an opaque hex background.
 *
 * @throws InvalidArgumentException for unsupported colours
 */
function calCompositeOver(string $color, string $bgHex): string
{
    $color = trim($color);
    if (preg_match('/^rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)\s*(?:,\s*([\d.]+)\s*)?\)$/i', $color, $m) === 1) {
        $alpha = isset($m[4]) && $m[4] !== '' ? (float)$m[4] : 1.0;
        $bg = calHexToRgb($bgHex);
        return calRgbToHex([
            (float)$m[1] * $alpha + $bg[0] * (1 - $alpha),
            (float)$m[2] * $alpha + $bg[1] * (1 - $alpha),
            (float)$m[3] * $alpha + $bg[2] * (1 - $alpha),
        ]);
    }
    $hex = calNormalizeHex($color);
    if ($hex === null) {
        throw new InvalidArgumentException('Unsupported colour: ' . $color);
    }
    return $hex;
}

// ------------------------------------------------------------ booking accent

function calGetBookAccent(?PDO $db = null): string
{
    $stored = calNormalizeHex((string)calGetAppSetting('book_accent', '', $db));
    if ($stored === null || calContrastRatio($stored, '#ffffff') < CAL_MIN_TEXT_CONTRAST) {
        return CAL_DEFAULT_BOOK_ACCENT;
    }
    return $stored;
}

/**
 * Persist the public booking page accent (`--book-accent`).
 *
 * @throws InvalidArgumentException for invalid hex or contrast below 4.5:1 against #ffffff
 */
function calSetBookAccent(string $hex, ?PDO $db = null): void
{
    $normalized = calNormalizeHex($hex);
    if ($normalized === null) {
        throw new InvalidArgumentException('Accent must be a hex colour like #0047ff.');
    }
    $ratio = calContrastRatio($normalized, '#ffffff');
    if ($ratio < CAL_MIN_TEXT_CONTRAST) {
        throw new InvalidArgumentException(sprintf(
            'Accent %s has %.2f:1 contrast against white; at least 4.5:1 is required.',
            $normalized,
            floor($ratio * 100) / 100
        ));
    }
    calSetAppSetting('book_accent', $normalized, $db);
}
