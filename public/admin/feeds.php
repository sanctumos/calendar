<?php
// Sanctum Calendar - Settings → Feeds & Sync (VISUAL-SPEC §1, §10, §11). Its own route, rendered inside the
// Settings shell (same tab bar as settings.php; settings.php?tab=feeds now 302s here).
//   (1) Your calendars + private .ics subscription feeds (/feed.php?token=…), swatch picker, rotate token,
//       export, and .ics file import.
//   (2) External read-only .ics busy-feed overlays (Google / Outlook), with Sync now.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/calendars.php';
require_once __DIR__ . '/../includes/external_feeds.php';

$user = calRequireAdminPage();
$ownerId = (int)$user['id'];

$calendars = [];
$feeds = [];
$loadError = null;
try {
    $calendars = array_map(static fn(array $c): array => array_intersect_key($c, array_flip([
        'id', 'name', 'color', 'timezone', 'is_default', 'include_in_freebusy', 'export_mode', 'feed_token',
    ])), calListCalendars($ownerId));
    $feeds = calListExternalFeeds($ownerId);
} catch (Throwable $e) {
    $loadError = 'Feeds could not be loaded. Try again in a moment.';
}

$boot = [
    'calendars' => $calendars,
    'feeds' => $feeds,
    'timezone' => (string)($user['timezone'] ?? 'UTC'),
    'error' => $loadError,
];

calRenderHeader('Feeds & Sync', 'settings', $user, ['amy_context' => ['page' => 'feeds']]);
?>
<link rel="stylesheet" href="/assets/css/cal-ops.css?v=<?= calE(CAL_ASSET_VERSION) ?>">
<div class="container-xl" data-cal-ops="feeds">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Settings</h1>
      <p class="page-header__subtitle">Your calendars, private subscription feeds and external busy overlays.</p>
    </div>
  </div>
  <?php calRenderSettingsTabs('feeds'); ?>

  <section class="cal-card mb-4" aria-labelledby="cals-heading">
    <div class="cal-card__body">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 class="cal-section-title mb-0" id="cals-heading">Your calendars &amp; private feeds</h2>
        <button type="button" class="btn btn-outline btn-sm ms-auto" data-action="new-calendar" aria-expanded="false" aria-controls="cal-new-calendar">+ New Calendar</button>
      </div>
      <p class="cal-ops-note">Subscribe to a private feed URL from any calendar app. Anyone with the link can read it &mdash; rotate the token to revoke old links.</p>

      <form id="cal-new-calendar" class="row g-2 align-items-end mb-3" novalidate hidden>
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="nc-name">Calendar name</label>
          <input class="form-control" id="nc-name" name="name" required maxlength="100" autocomplete="off">
        </div>
        <div class="col-auto">
          <span class="form-label d-block" id="nc-color-label">Colour</span>
          <span class="cal-swatches" role="radiogroup" aria-labelledby="nc-color-label">
            <?php for ($i = 1; $i <= 6; $i++): ?>
              <label class="cal-swatch cal-swatch--<?= $i ?>" title="Colour <?= $i ?>"><input type="radio" name="color" value="ev-<?= $i ?>"<?= $i === 1 ? ' checked' : '' ?> aria-label="Colour <?= $i ?>"></label>
            <?php endfor; ?>
          </span>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Create calendar</button></div>
        <div class="col-12 cal-ops-error" data-error role="alert"></div>
      </form>

      <ul class="cal-feed-list" id="cal-calendars-list"></ul>
      <p class="cal-ops-note mb-0" id="cal-calendars-empty" hidden>No calendars yet. Create one to get a private feed.</p>
    </div>
  </section>

  <section class="cal-card mb-4" aria-labelledby="import-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="import-heading">Import an <code>.ics</code> file</h2>
      <form id="cal-import-ics" class="row g-2 align-items-end" enctype="multipart/form-data" novalidate>
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="imp-calendar">Into calendar</label>
          <select class="form-select" id="imp-calendar" name="calendar_id" required></select>
        </div>
        <div class="col-sm-6 col-lg-5">
          <label class="form-label" for="imp-file">File</label>
          <input class="form-control" type="file" id="imp-file" name="file" accept=".ics,text/calendar" required>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Import</button></div>
        <div class="col-12" data-result role="status" aria-live="polite"></div>
      </form>
    </div>
  </section>

  <section class="cal-card mb-4" aria-labelledby="ext-heading">
    <div class="cal-card__body">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 class="cal-section-title mb-0" id="ext-heading">External busy feeds</h2>
        <button type="button" class="btn btn-outline btn-sm ms-auto" data-action="new-feed" aria-expanded="false" aria-controls="cal-new-feed">+ Add External Feed</button>
      </div>
      <p class="cal-ops-note">Read-only <code>.ics</code> links from Google Calendar, Outlook and others. Their events show as <strong>Busy</strong> overlays and can block booking slots.</p>

      <form id="cal-new-feed" class="row g-2 align-items-end mb-3" novalidate hidden>
        <div class="col-sm-4">
          <label class="form-label" for="nf-name">Name</label>
          <input class="form-control" id="nf-name" name="name" required maxlength="120" autocomplete="off" placeholder="Work (Google)">
        </div>
        <div class="col-sm-8">
          <label class="form-label" for="nf-url">Secret <code>.ics</code> address</label>
          <input class="form-control" id="nf-url" name="url" type="url" required inputmode="url" autocomplete="off" placeholder="https://calendar.google.com/calendar/ical/…/basic.ics">
        </div>
        <div class="col-sm-4 col-lg-3">
          <label class="form-label" for="nf-interval">Check every</label>
          <select class="form-select" id="nf-interval" name="poll_interval_minutes">
            <option value="5">5 minutes</option>
            <option value="15" selected>15 minutes</option>
            <option value="30">30 minutes</option>
            <option value="60">1 hour</option>
            <option value="240">4 hours</option>
            <option value="1440">1 day</option>
          </select>
        </div>
        <div class="col-auto">
          <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" id="nf-freebusy" name="include_in_freebusy" checked>
            <label class="form-check-label" for="nf-freebusy">Counts as busy</label>
          </div>
        </div>
        <div class="col-auto ms-sm-auto"><button type="submit" class="btn btn-primary">Add feed</button></div>
        <div class="col-12 cal-ops-error" data-error role="alert"></div>
      </form>

      <ul class="cal-feed-list" id="cal-ext-feeds-list"></ul>
      <p class="cal-ops-note mb-0" id="cal-ext-feeds-empty" hidden>No external feeds yet.</p>
    </div>
  </section>
</div>
<script type="application/json" id="cal-feeds-data"><?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php calRenderFooter(['scripts' => ['/assets/js/cal-feeds.js?v=' . CAL_ASSET_VERSION]]);
