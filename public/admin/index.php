<?php
// Sanctum Calendar - flagship Calendar workspace (VISUAL-SPEC §2-§5, §13).
// /admin/index.php?view=day|week|month|agenda&date=YYYY-MM-DD
// The URL is the only view state. Without ?view= the client picks Week (>= 768px) or Agenda (< 768px).
// All rendering of events is done client-side by /assets/js/cal-views.js through the JSON API.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/calendars.php';

$user = calRequireAdminPage();

$tz = (string)($user['timezone'] ?? 'UTC');
try {
    $zone = new DateTimeZone($tz);
} catch (Throwable) {
    $tz = 'UTC';
    $zone = new DateTimeZone('UTC');
}
$today = (new DateTimeImmutable('now', $zone))->format('Y-m-d');

$views = ['day', 'week', 'month', 'agenda'];
$view = in_array($_GET['view'] ?? null, $views, true) ? (string)$_GET['view'] : null;

$date = $today;
$rawDate = $_GET['date'] ?? null;
if (is_string($rawDate) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $rawDate, $m) === 1
    && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
    $date = $rawDate;
}

/** Inclusive visible range for the Amy context (mirrors cal-views.js rangeFor()). */
$rangeFor = static function (?string $view, string $date): array {
    $d = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'));
    switch ($view) {
        case 'day':
            return [$d, $d];
        case 'agenda':
            return [$d, $d->modify('+14 days')];
        case 'month':
            $first = $d->modify('first day of this month');
            $start = $first->modify('-' . ((int)$first->format('N') - 1) . ' days');
            return [$start, $start->modify('+41 days')];
        default:
            $start = $d->modify('-' . ((int)$d->format('N') - 1) . ' days');
            return [$start, $start->modify('+6 days')];
    }
};
[$rs, $re] = $rangeFor($view ?? 'week', $date);

/** Toolbar title, same format as cal-views.js: "Dec 14 – 20, 2026", "Fri, December 18, 2026", "December 2026". */
$rangeTitle = static function (?string $view, string $date, DateTimeImmutable $rs, DateTimeImmutable $re): string {
    $d = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'));
    if ($view === 'day') {
        return $d->format('l, F j, Y');
    }
    if ($view === 'month') {
        return $d->format('F Y');
    }
    if ($rs->format('Y') !== $re->format('Y')) {
        return $rs->format('M j, Y') . ' – ' . $re->format('M j, Y');
    }
    if ($rs->format('m') !== $re->format('m')) {
        return $rs->format('M j') . ' – ' . $re->format('M j, Y');
    }
    return $rs->format('M j') . ' – ' . $re->format('j, Y');
};

$calendars = [];
try {
    $calendars = calListCalendars((int)$user['id']);
} catch (Throwable) {
    $calendars = [];
}
$slotOf = static function (mixed $color): int {
    return is_string($color) && preg_match('/^ev-([1-6])$/', $color, $mm) === 1 ? (int)$mm[1] : 1;
};

calRenderHeader('Calendar', 'calendar', $user, [
    'body_class' => 'cal-calendar-page',
    'amy_context' => [
        'view' => $view,
        'range_start' => $rs->format('Y-m-d'),
        'range_end' => $re->format('Y-m-d'),
        'tz' => $tz,
    ],
]);

$viewLabels = ['day' => 'Day', 'week' => 'Week', 'month' => 'Month', 'agenda' => 'Agenda'];
$viewKeys = ['day' => 'D', 'week' => 'W', 'month' => 'M', 'agenda' => 'A'];
?>
<link rel="stylesheet" href="/assets/css/cal-views.css?v=<?= calE(CAL_ASSET_VERSION) ?>">
<div id="cal-app" class="cal-views"
     data-tz="<?= calE($tz) ?>"
     data-today="<?= calE($today) ?>"
     data-view="<?= calE($view ?? '') ?>"
     data-date="<?= calE($date) ?>"
     data-user-id="<?= (int)$user['id'] ?>"
     data-username="<?= calE($user['username'] ?? '') ?>">

  <div class="cal-toolbar" role="toolbar" aria-label="Calendar navigation">
    <div class="cal-toolbar__nav">
      <a class="btn btn-outline-secondary btn-sm cal-toolbar__today" href="?<?= calE(http_build_query(array_filter(['view' => $view, 'date' => $today]))) ?>" data-nav-action="today" title="Today (T)">Today</a>
      <div class="btn-group btn-group-sm" role="group" aria-label="Previous / next">
        <a class="btn btn-outline-secondary cal-toolbar__step" href="#" data-nav-action="prev" aria-label="Previous range" title="Previous (←)">‹</a>
        <a class="btn btn-outline-secondary cal-toolbar__step" href="#" data-nav-action="next" aria-label="Next range" title="Next (→)">›</a>
      </div>
      <h1 class="cal-toolbar__title" id="cal-range-title" aria-live="polite"><?= calE($rangeTitle($view, $date, $rs, $re)) ?></h1>
    </div>
    <div class="cal-toolbar__actions">
      <button type="button" class="btn btn-outline-secondary btn-sm cal-toolbar__filters" id="cal-filter-btn"
              aria-controls="cal-rail" aria-expanded="false" title="Filters">
        <span aria-hidden="true">⚲</span> Filters
      </button>
      <div class="btn-group btn-group-sm cal-viewswitch" role="group" aria-label="View">
<?php foreach ($viewLabels as $key => $label): ?>
        <a class="btn btn-outline-secondary cal-viewswitch__btn<?= $view === $key ? ' active' : '' ?>"
           href="?<?= calE(http_build_query(['view' => $key, 'date' => $date])) ?>"
           data-view-link="<?= $key ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>
           title="<?= calE($label . ' (' . $viewKeys[$key] . ')') ?>"><?= calE($label) ?></a>
<?php endforeach; ?>
      </div>
      <button type="button" class="btn btn-primary btn-sm cal-toolbar__new" id="cal-new-btn" title="New event (N)">+ New</button>
    </div>
  </div>

  <div class="cal-layout cal-views__layout">
    <aside class="cal-rail" id="cal-rail" aria-label="Filters">
      <div class="cal-rail__head">
        <button type="button" class="btn btn-sm btn-link cal-rail__toggle" id="cal-rail-toggle"
                aria-controls="cal-rail-body" aria-expanded="true" title="Toggle filters ([)">
          <span aria-hidden="true">☰</span><span class="visually-hidden">Toggle filters</span>
        </button>
        <span class="cal-rail__label">Filters</span>
        <button type="button" class="btn-close cal-rail__close" id="cal-rail-close" aria-label="Close filters"></button>
      </div>
      <div class="cal-rail__body" id="cal-rail-body">
        <div class="cal-minimonth" id="cal-minimonth" aria-label="Date navigator"></div>

        <h2 class="cal-rail__heading">Calendars</h2>
<?php if ($calendars === []): ?>
        <p class="cal-rail__empty" data-no-calendars>No calendars yet.</p>
<?php endif; ?>
        <ul class="cal-rail__list" id="cal-calendar-filters">
<?php foreach ($calendars as $cal): $slot = $slotOf($cal['color']); ?>
          <li>
            <label class="cal-rail__check">
              <input type="checkbox" class="form-check-input" checked
                     data-calendar-id="<?= (int)$cal['id'] ?>"
                     data-ev="<?= $slot ?>"
                     data-calendar-name="<?= calE($cal['name']) ?>"
                     data-default="<?= $cal['is_default'] ? '1' : '0' ?>">
              <span class="cal-swatch" data-ev="<?= $slot ?>" aria-hidden="true"></span>
              <span class="cal-rail__name"><?= calE($cal['name']) ?></span>
            </label>
          </li>
<?php endforeach; ?>
        </ul>

        <h2 class="cal-rail__heading">Other</h2>
        <ul class="cal-rail__list">
          <li>
            <label class="cal-rail__check">
              <input type="checkbox" class="form-check-input" id="cal-busy-toggle" checked>
              <span class="cal-swatch cal-swatch--ghost" aria-hidden="true"></span>
              <span class="cal-rail__name">Busy (external)</span>
            </label>
          </li>
        </ul>
      </div>
    </aside>

    <section class="cal-stage" id="cal-stage" aria-label="Calendar" aria-busy="true">
      <noscript><p class="cal-stage__empty">The calendar needs JavaScript enabled.</p></noscript>
    </section>
  </div>
</div>
<?php
calRenderFooter(['scripts' => ['/assets/js/cal-views.js?v=' . CAL_ASSET_VERSION]]);
