<?php
// Sanctum Calendar - public booking page: GET /book.php?slug=<slug>
// Contract: docs/VISUAL-SPEC.md §9 (locked #3). Neutral public brand: never the admin skin, no Google Fonts,
// no Ask Amy, no admin navbar. Loads only /assets/css/book.css and /assets/js/book.js.
require_once __DIR__ . '/includes/security_headers.php';
require_once __DIR__ . '/includes/booking.php';

calSendSecurityHeaders(true);
if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header(
        "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; style-src-attr 'unsafe-inline'; "
        . "connect-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'"
    );
}

$slugParam = $_GET['slug'] ?? '';
$slug = is_string($slugParam) ? trim($slugParam) : '';
$meta = null;
$status = 200;
try {
    $meta = calPublicBookingMetadata($slug);
} catch (CalDomainException $e) {
    $status = $e->status === 404 ? 404 : 400;
} catch (Throwable $e) {
    $status = 500;
}

/** Accent is validated by calGetBookAccent(); re-check here because it is emitted into a style attribute. */
$accent = CAL_DEFAULT_BOOK_ACCENT;
if ($meta !== null && is_string($meta['book_accent']) && calNormalizeHex($meta['book_accent']) !== null) {
    $accent = calNormalizeHex($meta['book_accent']);
} elseif ($meta === null && $status !== 500) {
    try {
        $accent = calGetBookAccent();
    } catch (Throwable) {
        $accent = CAL_DEFAULT_BOOK_ACCENT;
    }
}

http_response_code($status);

function bookE(mixed $v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bookLocationLabel(string $type): string
{
    return match ($type) {
        'video' => 'Video call',
        'in_person' => 'In person',
        'phone' => 'Phone call',
        default => 'Details after booking',
    };
}

/** IANA zones grouped by region for the <select>. @return array<string, list<array{0:string,1:string}>> */
function bookTimezoneGroups(): array
{
    $groups = [];
    foreach (DateTimeZone::listIdentifiers() as $id) {
        $parts = explode('/', $id, 2);
        $group = count($parts) === 2 ? $parts[0] : 'Other';
        $label = str_replace(['_', '/'], [' ', ' / '], count($parts) === 2 ? $parts[1] : $id);
        $groups[$group][] = [$id, $label];
    }
    return $groups;
}

$pageTitle = $meta === null ? 'Booking page not found' : $meta['title'] . ' · ' . $meta['host']['display_name'];
?>
<!doctype html>
<html lang="en" data-bs-theme="light" style="--book-accent:<?= bookE($accent) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <?php if ($meta === null): ?>
    <meta name="robots" content="noindex">
    <?php endif; ?>
    <meta name="referrer" content="same-origin">
    <link rel="icon" href="data:,">
    <title><?= bookE($pageTitle) ?></title>
    <link rel="stylesheet" href="/assets/css/book.css?v=1">
    <?php if ($meta !== null): ?>
    <script type="module" src="/assets/js/book.js?v=1"></script>
    <?php endif; ?>
</head>
<body class="book-body">
<main class="book-shell">
<?php if ($meta === null): ?>
    <section class="book-card book-card--message" aria-labelledby="book-missing-title">
        <div class="book-message">
            <p class="book-message__code" aria-hidden="true"><?= $status === 500 ? '!' : '404' ?></p>
            <?php if ($status === 500): ?>
            <h1 id="book-missing-title" class="book-message__title">Something went wrong</h1>
            <p class="book-message__text">This booking page could not be loaded right now. Please try again in a moment.</p>
            <?php else: ?>
            <h1 id="book-missing-title" class="book-message__title">This booking page isn't available</h1>
            <p class="book-message__text">The link may be mistyped, or the page may have been turned off. Please check with the person who shared it.</p>
            <?php endif; ?>
        </div>
    </section>
<?php else:
    $host = (string)$meta['host']['display_name'];
    $initial = mb_strtoupper(mb_substr($host, 0, 1)) ?: '?';
    $description = trim((string)($meta['description'] ?? ''));
    $hostTz = (string)$meta['host_timezone'];
    $metaJson = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
?>
    <div class="book-card" id="book-app" data-step="pick" data-pane="date" data-book-meta="<?= bookE($metaJson) ?>">
        <noscript>
            <p class="book-banner book-banner--error book-noscript">Please enable JavaScript to pick a time.</p>
        </noscript>

        <!-- Step 1: pick a date + time -->
        <header class="book-ctx" aria-label="About this meeting">
            <div class="book-host">
                <span class="book-avatar" aria-hidden="true"><?= bookE($initial) ?></span>
                <span class="book-host__name"><?= bookE($host) ?></span>
            </div>
            <h1 class="book-title"><?= bookE($meta['title']) ?></h1>
            <ul class="book-pills" aria-label="Meeting details">
                <li class="book-pill"><span aria-hidden="true">⏱</span> <?= (int)$meta['duration_minutes'] ?> min</li>
                <li class="book-pill"><?= bookE(bookLocationLabel((string)$meta['location_type'])) ?></li>
                <?php if ($meta['requires_approval']): ?>
                <li class="book-pill">Requires confirmation</li>
                <?php endif; ?>
            </ul>
            <?php if ($description !== ''): ?>
            <div class="book-desc-wrap" data-expanded="false">
                <p class="book-desc" id="book-desc"><?= bookE($description) ?></p>
                <button type="button" class="book-link book-desc-toggle" aria-controls="book-desc" aria-expanded="false" hidden>Show more</button>
            </div>
            <?php endif; ?>
        </header>

        <div class="book-tz">
            <label class="book-label" for="book-tz-select">Timezone</label>
            <input type="search" class="book-input book-tz__search" id="book-tz-search" placeholder="Search timezones" aria-label="Search timezones" aria-controls="book-tz-select" autocomplete="off" spellcheck="false">
            <select class="book-input book-tz__select" id="book-tz-select" data-host-tz="<?= bookE($hostTz) ?>">
                <?php foreach (bookTimezoneGroups() as $group => $zones): ?>
                <optgroup label="<?= bookE($group) ?>">
                    <?php foreach ($zones as [$id, $label]): ?>
                    <option value="<?= bookE($id) ?>"<?= $id === $hostTz ? ' selected' : '' ?>><?= bookE($label) ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select>
        </div>

        <section class="book-cal" aria-labelledby="book-month-label">
            <div class="book-cal__head">
                <h2 class="book-cal__month" id="book-month-label" aria-live="polite">&nbsp;</h2>
                <div class="book-cal__nav">
                    <button type="button" class="book-icon-btn" data-nav="-1" aria-label="Previous month">‹</button>
                    <button type="button" class="book-icon-btn" data-nav="1" aria-label="Next month">›</button>
                </div>
            </div>
            <div class="book-cal__weekdays" aria-hidden="true"></div>
            <div class="book-cal__grid" role="group" aria-labelledby="book-month-label" aria-busy="true"></div>
            <p class="book-cal__status book-muted" role="status"></p>
        </section>

        <section class="book-times" aria-labelledby="book-times-heading">
            <button type="button" class="book-back-mobile book-link" data-action="pane-back">‹ Back</button>
            <div class="book-times__head">
                <h2 class="book-times__heading" id="book-times-heading" tabindex="-1">Pick a date</h2>
                <div class="book-clock" role="group" aria-label="Time format">
                    <button type="button" class="book-clock__btn" data-clock="12" aria-pressed="true">12h</button>
                    <button type="button" class="book-clock__btn" data-clock="24" aria-pressed="false">24h</button>
                </div>
            </div>
            <div class="book-race" hidden role="alert"></div>
            <ul class="book-slots" aria-labelledby="book-times-heading"></ul>
            <p class="book-times__empty book-muted" role="status"></p>
        </section>

        <!-- Step 2: details form -->
        <section class="book-details" aria-labelledby="book-details-heading" hidden>
            <div class="book-summary">
                <div class="book-host">
                    <span class="book-avatar" aria-hidden="true"><?= bookE($initial) ?></span>
                    <span class="book-host__name"><?= bookE($host) ?></span>
                </div>
                <h2 class="book-title" id="book-details-heading" tabindex="-1"><?= bookE($meta['title']) ?></h2>
                <dl class="book-facts">
                    <div><dt>When</dt><dd data-summary="when"></dd></div>
                    <div><dt>Duration</dt><dd><?= (int)$meta['duration_minutes'] ?> min</dd></div>
                    <div><dt>Timezone</dt><dd data-summary="tz"></dd></div>
                    <div><dt>Location</dt><dd><?= bookE(bookLocationLabel((string)$meta['location_type'])) ?></dd></div>
                </dl>
            </div>
            <form class="book-form" novalidate>
                <div class="book-banner book-banner--error" role="alert" hidden></div>
                <div class="book-field">
                    <label class="book-label" for="book-guest-name">Your name <span class="book-req" aria-hidden="true">*</span></label>
                    <input class="book-input" id="book-guest-name" name="guest_name" type="text" maxlength="120" autocomplete="name" required>
                </div>
                <div class="book-field">
                    <label class="book-label" for="book-guest-email">Email address <span class="book-req" aria-hidden="true">*</span></label>
                    <input class="book-input" id="book-guest-email" name="guest_email" type="email" maxlength="254" autocomplete="email" inputmode="email" required>
                </div>
                <div class="book-questions"></div>
                <div class="book-field">
                    <label class="book-label" for="book-notes">Additional notes</label>
                    <textarea class="book-input" id="book-notes" name="notes" rows="3" maxlength="2000" placeholder="Anything that will help prepare for the meeting"></textarea>
                </div>
                <div class="book-hp" aria-hidden="true">
                    <label for="book-website">Website</label>
                    <input id="book-website" name="website" type="text" tabindex="-1" autocomplete="off">
                </div>
                <div class="book-form__actions">
                    <button type="button" class="book-btn book-btn--ghost" data-action="details-back">← Back</button>
                    <button type="submit" class="book-btn book-btn--primary">Confirm Booking</button>
                </div>
            </form>
        </section>

        <!-- Step 3: confirmation -->
        <section class="book-done" aria-labelledby="book-done-heading" hidden>
            <div class="book-done__icon" aria-hidden="true">✓</div>
            <h2 class="book-done__title" id="book-done-heading" tabindex="-1">This meeting is scheduled</h2>
            <p class="book-done__lead book-muted"></p>
            <dl class="book-facts book-facts--done">
                <div><dt>What</dt><dd data-done="what"></dd></div>
                <div><dt>Your time</dt><dd data-done="guest"></dd></div>
                <div><dt>Host time</dt><dd data-done="host"></dd></div>
                <div><dt>Who</dt><dd data-done="who"></dd></div>
            </dl>
            <div class="book-done__actions">
                <button type="button" class="book-btn book-btn--primary book-btn--lg" data-action="ics">Download .ics</button>
                <a class="book-btn book-btn--ghost book-btn--lg" data-done="gcal" href="#" target="_blank" rel="noopener noreferrer">Add to Google Calendar</a>
            </div>
        </section>

        <p class="book-sr" aria-live="polite" data-live></p>
    </div>
<?php endif; ?>
</main>
</body>
</html>
