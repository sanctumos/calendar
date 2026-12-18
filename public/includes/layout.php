<?php
// Sanctum Calendar - shared admin page shell (header, nav, footer, auth guard, flash).
// Contract: docs/VISUAL-SPEC.md §1, §2 and §12.

require_once __DIR__ . '/security_headers.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/skin.php';

const CAL_BOOTSTRAP_CSS = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css';
const CAL_BOOTSTRAP_CSS_SRI = 'sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH';
const CAL_BOOTSTRAP_JS = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js';
const CAL_BOOTSTRAP_JS_SRI = 'sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz';
const CAL_ASSET_VERSION = '1';

/** Thrown instead of header()+exit when calTestMode() is on. */
class CalPageRedirect extends RuntimeException
{
    public function __construct(public string $location, public int $status = 302)
    {
        parent::__construct('Redirect ' . $status . ' ' . $location);
    }
}

function calE(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function calRedirect(string $location, int $status = 302): void
{
    if (calTestMode()) {
        throw new CalPageRedirect($location, $status);
    }
    header('Location: ' . $location, true, $status);
    exit();
}

/** Only same-origin absolute paths are allowed as post-login destinations (no open redirects). */
function calSafeNextPath(mixed $next, string $fallback = '/admin/index.php'): string
{
    if (!is_string($next) || $next === '' || $next[0] !== '/' || str_starts_with($next, '//')
        || preg_match('/[\\\\\x00-\x1f\x7f]/', $next) === 1) {
        return $fallback;
    }
    return $next;
}

/** Security headers for HTML admin pages (never cached). */
function calSendPageHeaders(): void
{
    calSendSecurityHeaders(true);
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
}

/**
 * Require a logged-in human session for an /admin/* page.
 * Redirects to /admin/login.php?next=<current path> when unauthenticated.
 */
function calRequireAdminPage(?PDO $db = null): array
{
    calSendPageHeaders();
    $user = calCurrentSessionUser($db);
    if ($user === null || $user['account_type'] !== 'human') {
        $next = calSafeNextPath($_SERVER['REQUEST_URI'] ?? null);
        calRedirect('/admin/login.php?next=' . rawurlencode($next));
    }
    return $user;
}

function calIsAdmin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin' && ($user['account_type'] ?? '') === 'human';
}

// ------------------------------------------------------------ flash messages

function calFlash(string $type, string $message): void
{
    calStartSession();
    $_SESSION['cal_flash'][] = ['type' => $type, 'message' => $message];
}

/** @return list<array{type:string,message:string}> */
function calTakeFlashes(): array
{
    calStartSession();
    $out = is_array($_SESSION['cal_flash'] ?? null) ? array_values($_SESSION['cal_flash']) : [];
    unset($_SESSION['cal_flash']);
    return $out;
}

function calCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . calE(calCsrfToken()) . '">';
}

// ------------------------------------------------------------ nav + context

/** @return list<array{key:string,label:string,href:string}> Exactly 4 items + Settings (§2.4). */
function calAdminNavItems(): array
{
    return [
        ['key' => 'calendar', 'label' => 'Calendar', 'href' => '/admin/index.php'],
        ['key' => 'proposals', 'label' => 'Proposals', 'href' => '/admin/proposals.php'],
        ['key' => 'booking-types', 'label' => 'Booking Types', 'href' => '/admin/booking-types.php'],
        ['key' => 'agents', 'label' => 'Agents', 'href' => '/admin/agents.php'],
        ['key' => 'settings', 'label' => 'Settings', 'href' => '/admin/settings.php'],
    ];
}

/**
 * Normalised Amy context with exactly the keys from §2.3 (absent concepts are null).
 *
 * @param array<string,mixed> $ctx
 * @return array<string,mixed>
 */
function calAmyContext(array $ctx, ?string $defaultTz = null): array
{
    $pages = ['calendar', 'proposals', 'booking-types', 'agents', 'settings', 'feeds'];
    $views = ['day', 'week', 'month', 'agenda'];
    $id = static fn($v) => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : null;
    $str = static fn($v) => is_string($v) && $v !== '' ? $v : null;
    return [
        'page' => in_array($ctx['page'] ?? null, $pages, true) ? $ctx['page'] : null,
        'view' => in_array($ctx['view'] ?? null, $views, true) ? $ctx['view'] : null,
        'range_start' => $str($ctx['range_start'] ?? null),
        'range_end' => $str($ctx['range_end'] ?? null),
        'tz' => $str($ctx['tz'] ?? null) ?? $defaultTz,
        'selected_event_id' => $id($ctx['selected_event_id'] ?? null),
        'focused_proposal_id' => $id($ctx['focused_proposal_id'] ?? null),
    ];
}

/**
 * Pending + urgent proposal counts for calendars the user owns.
 * Urgent = pending with no expiry (imminent-slot guard, §6.4).
 *
 * @return array{pending:int,urgent:int}
 */
function calProposalCounts(int $ownerUserId, ?PDO $db = null): array
{
    $db = $db ?? calGetDb();
    $stmt = $db->prepare(
        "SELECT COUNT(*) AS pending, COALESCE(SUM(CASE WHEN p.expires_at IS NULL THEN 1 ELSE 0 END), 0) AS urgent
         FROM proposals p JOIN calendars c ON c.id = p.calendar_id
         WHERE c.owner_user_id = :u AND p.status = 'pending'"
    );
    $stmt->execute([':u' => $ownerUserId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['pending' => (int)($row['pending'] ?? 0), 'urgent' => (int)($row['urgent'] ?? 0)];
}

function calPendingProposalsCount(int $ownerUserId, ?PDO $db = null): int
{
    return calProposalCounts($ownerUserId, $db)['pending'];
}

// ------------------------------------------------------------ render

/**
 * Emit the document head, top navbar and open `<main id="cal-main">`.
 *
 * Options: skin (string, forced slug), amy_context (array), db (PDO), query (array, defaults to $_GET),
 * show_nav (bool, default true), body_class (string), proposal_counts (array{pending,urgent}).
 */
function calRenderHeader(string $pageTitle, string $activeNav, array $user, array $options = []): void
{
    $db = $options['db'] ?? null;
    $hasUser = isset($user['id']);
    $skin = calSkinNormalizeSlug($options['skin'] ?? null)
        ?? calResolveSkin($hasUser ? $user : null, $options['query'] ?? null, $db);
    $showNav = ($options['show_nav'] ?? true) && $hasUser;
    $ctx = calAmyContext(($options['amy_context'] ?? []) + ['page' => $activeNav], $user['timezone'] ?? null);
    $fonts = calSkinFontsHref($skin);
    $title = trim($pageTitle) === '' ? 'Sanctum Calendar' : $pageTitle . ' · Sanctum Calendar';
    $bodyClass = trim('cal-app ' . (string)($options['body_class'] ?? ''));

    echo "<!DOCTYPE html>\n";
    echo '<html lang="en" data-skin-comp="' . calE($skin) . '" data-bs-theme="' . calSkinBootstrapTheme($skin) . "\">\n<head>\n";
    echo "<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n";
    echo '<meta name="csrf-token" content="' . calE(calCsrfToken()) . "\">\n";
    echo '<title>' . calE($title) . "</title>\n";
    echo '<link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 viewBox=%270 0 32 32%27%3E%3Crect width=%2732%27 height=%2732%27 rx=%276%27 fill=%27%231d4ed8%27/%3E%3Cpath d=%27M16 6l10 10-10 10L6 16z%27 fill=%27%23fff%27/%3E%3C/svg%3E">' . "\n";
    echo '<link rel="stylesheet" href="' . CAL_BOOTSTRAP_CSS . '" integrity="' . CAL_BOOTSTRAP_CSS_SRI . "\" crossorigin=\"anonymous\">\n";
    if ($fonts !== null) {
        echo "<link rel=\"preconnect\" href=\"https://fonts.googleapis.com\">\n";
        echo "<link rel=\"preconnect\" href=\"https://fonts.gstatic.com\" crossorigin>\n";
        echo '<link rel="stylesheet" href="' . calE($fonts) . "\">\n";
    }
    echo '<link rel="stylesheet" href="/assets/css/calendar-base.css?v=' . CAL_ASSET_VERSION . "\">\n";
    echo '<link rel="stylesheet" href="' . calE(calSkinStylesheetHref($skin)) . "\">\n";
    echo "</head>\n";
    echo '<body class="' . calE($bodyClass) . '" data-cal-overlay="closed" data-cal-page="' . calE($activeNav) . "\">\n";
    echo "<a class=\"visually-hidden-focusable cal-skip-link\" href=\"#cal-main\">Skip to content</a>\n";

    if ($showNav) {
        calRenderNavbar($activeNav, $user, $skin, $options['proposal_counts'] ?? calProposalCounts((int)$user['id'], $db));
    }
    calRenderFlashes();
    echo '<main id="cal-main" class="cal-main" data-amy-context=\''
        . htmlspecialchars((string)json_encode($ctx, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') . "'>\n";
}

/** @param array{pending:int,urgent:int} $counts */
function calRenderNavbar(string $activeNav, array $user, string $skin, array $counts): void
{
    $pending = max(0, (int)($counts['pending'] ?? 0));
    $urgent = max(0, (int)($counts['urgent'] ?? 0));
    $navTone = calSkinUsesLightNav($skin) ? 'navbar-light' : 'navbar-dark';
    $items = calAdminNavItems();
    $settings = array_pop($items);
    $link = static function (array $item, string $extra = '') use ($activeNav): string {
        $active = $item['key'] === $activeNav || ($item['key'] === 'settings' && $activeNav === 'feeds');
        return '<a class="nav-link' . ($active ? ' active' : '') . '" href="' . $item['href'] . '"'
            . ($active ? ' aria-current="page"' : '') . ' data-nav="' . $item['key'] . '">'
            . calE($item['label']) . $extra . '</a>';
    };

    echo '<nav class="navbar navbar-expand-md ' . $navTone . ' cal-navbar" aria-label="Main">' . "\n";
    echo "<div class=\"container-fluid\">\n";
    echo "<a class=\"navbar-brand cal-brand\" href=\"/admin/index.php\"><span class=\"cal-brand__mark\" aria-hidden=\"true\">◆</span> Calendar</a>\n";
    echo '<button class="navbar-toggler cal-navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#cal-nav" '
        . 'aria-controls="cal-nav" aria-expanded="false" aria-label="Toggle navigation" data-pending-dot="' . ($pending > 0 ? '1' : '0') . '">'
        . "<span class=\"navbar-toggler-icon\"></span></button>\n";
    echo "<div class=\"collapse navbar-collapse\" id=\"cal-nav\">\n<ul class=\"navbar-nav me-auto\">\n";
    foreach ($items as $item) {
        $badge = '';
        if ($item['key'] === 'proposals') {
            $badge = ' <span class="badge rounded-pill cal-nav-badge' . ($urgent > 0 ? ' cal-nav-badge--urgent' : '') . '"'
                . ' data-proposals-badge data-poll-url="/api/proposals-count.php"'
                . ($pending > 0 ? ' aria-label="' . $pending . ' pending"' : ' hidden') . '>'
                . ($pending > 0 ? $pending : '') . '</span>';
        }
        echo '<li class="nav-item">' . $link($item, $badge) . "</li>\n";
    }
    echo "</ul>\n<ul class=\"navbar-nav ms-auto align-items-md-center\">\n";
    echo '<li class="nav-item">' . $link($settings) . "</li>\n";
    echo "<li class=\"nav-item dropdown\">\n";
    echo '<a class="nav-link dropdown-toggle cal-user-menu" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">'
        . calE($user['username'] ?? 'Account') . "</a>\n";
    echo "<ul class=\"dropdown-menu dropdown-menu-end\">\n";
    echo '<li><span class="dropdown-item-text cal-user-menu__meta">' . calE($user['email'] ?? '') . "</span></li>\n";
    echo "<li><a class=\"dropdown-item\" href=\"/admin/settings.php?tab=availability\">Account &amp; timezone</a></li>\n";
    echo "<li><hr class=\"dropdown-divider\"></li>\n";
    echo '<li><form method="post" action="/admin/logout.php" class="m-0">' . calCsrfField()
        . "<button type=\"submit\" class=\"dropdown-item\">Sign out</button></form></li>\n";
    echo "</ul>\n</li>\n</ul>\n</div>\n</div>\n</nav>\n";
}

function calRenderFlashes(): void
{
    $flashes = calTakeFlashes();
    if ($flashes === []) {
        return;
    }
    echo "<div class=\"container-xl cal-flashes\">\n";
    foreach ($flashes as $f) {
        $type = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info';
        echo '<div class="alert alert-' . $type . ' cal-alert" role="' . ($type === 'danger' ? 'alert' : 'status') . '">'
            . calE($f['message']) . "</div>\n";
    }
    echo "</div>\n";
}

/** True once the Feeds & Sync route (/admin/feeds.php) is deployed. */
function calFeedsPageExists(?string $adminDir = null): bool
{
    return is_file(($adminDir ?? dirname(__DIR__) . '/admin') . '/feeds.php');
}

/**
 * Settings tab bar shared by settings.php and feeds.php (§1). Real links, not JS tabs.
 * Until feeds.php ships, the Feeds & Sync tab points at the settings placeholder instead of a 404.
 */
function calRenderSettingsTabs(string $active, ?bool $feedsExists = null): void
{
    $feedsExists = $feedsExists ?? calFeedsPageExists();
    $tabs = [
        'appearance' => ['Appearance', '/admin/settings.php?tab=appearance'],
        'availability' => ['Timezone & Availability', '/admin/settings.php?tab=availability'],
        'feeds' => ['Feeds & Sync', $feedsExists ? '/admin/feeds.php' : '/admin/settings.php?tab=feeds'],
    ];
    echo "<ul class=\"nav nav-tabs cal-settings-tabs\">\n";
    foreach ($tabs as $key => [$label, $href]) {
        $on = $key === $active;
        echo '<li class="nav-item"><a class="nav-link' . ($on ? ' active' : '') . '" href="' . $href . '"'
            . ($on ? ' aria-current="page"' : '') . ' data-tab="' . $key . '">' . calE($label) . "</a></li>\n";
    }
    echo "</ul>\n";
}

/**
 * Close `<main>`, render the shared drawer/toast/shortcut shells, scripts and (when present) Ask Amy.
 *
 * Options: chrome (bool, default true: drawer + shortcuts + Amy), scripts (list of module URLs),
 * amy_include (string path override, used by tests).
 */
function calRenderFooter(array $options = []): void
{
    $chrome = $options['chrome'] ?? true;
    echo "</main>\n";
    echo "<div id=\"cal-toasts\" class=\"cal-toast-stack\" aria-live=\"polite\" aria-atomic=\"false\"></div>\n";
    if ($chrome) {
        echo "<div class=\"offcanvas offcanvas-end cal-drawer\" tabindex=\"-1\" id=\"cal-drawer\" data-drawer-mode=\"event\" aria-labelledby=\"cal-drawer-title\">\n"
            . "<div class=\"offcanvas-header\"><h2 class=\"offcanvas-title h5\" id=\"cal-drawer-title\"></h2>"
            . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"offcanvas\" aria-label=\"Close\"></button></div>\n"
            . "<div class=\"offcanvas-body\" id=\"cal-drawer-body\"></div>\n</div>\n";
        calRenderShortcutsModal();
    }
    echo '<script src="' . CAL_BOOTSTRAP_JS . '" integrity="' . CAL_BOOTSTRAP_JS_SRI . "\" crossorigin=\"anonymous\"></script>\n";
    echo '<script type="module" src="/assets/js/cal-shell.js?v=' . CAL_ASSET_VERSION . "\"></script>\n";
    foreach ((array)($options['scripts'] ?? []) as $src) {
        echo '<script type="module" src="' . calE($src) . "\"></script>\n";
    }
    $amy = $options['amy_include'] ?? dirname(__DIR__) . '/admin/_ask_amy.php';
    if ($chrome && is_string($amy) && file_exists($amy)) {
        include $amy;
    }
    echo "</body>\n</html>\n";
}

function calRenderShortcutsModal(): void
{
    $rows = [
        ['T', 'Today'], ['← / →', 'Previous / next range'], ['D W M A', 'Day, week, month, agenda'],
        ['N', 'New event'], ['[', 'Toggle filter rail'], ['G then P', 'Go to Proposals'],
        ['/', 'Ask Amy'], ['?', 'This cheat-sheet'],
    ];
    echo "<div class=\"modal fade\" id=\"cal-shortcuts\" tabindex=\"-1\" aria-labelledby=\"cal-shortcuts-title\" aria-hidden=\"true\">\n"
        . "<div class=\"modal-dialog modal-dialog-centered\"><div class=\"modal-content cal-card\">\n"
        . "<div class=\"modal-header\"><h2 class=\"modal-title h5\" id=\"cal-shortcuts-title\">Keyboard shortcuts</h2>"
        . "<button type=\"button\" class=\"btn-close\" data-bs-dismiss=\"modal\" aria-label=\"Close\"></button></div>\n"
        . "<div class=\"modal-body\"><dl class=\"cal-shortcuts\">\n";
    foreach ($rows as [$key, $label]) {
        echo '<dt><kbd>' . calE($key) . '</kbd></dt><dd>' . calE($label) . "</dd>\n";
    }
    echo "</dl></div>\n</div></div>\n</div>\n";
}
