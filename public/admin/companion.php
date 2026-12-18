<?php
// Sanctum Calendar - fullscreen Ask Amy companion (VISUAL-SPEC §1, §12). Same skin + nav, no bubble.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/amy_bridge.php';
require_once __DIR__ . '/../includes/events.php';

$user = calRequireAdminPage();
$enabled = calAmyBridgeEnabled();

// Context handed over from the drawer's "Expand" link (?ctx=<url-encoded JSON>).
$ctx = [];
if (isset($_GET['ctx']) && is_string($_GET['ctx']) && strlen($_GET['ctx']) < 2000) {
    $decoded = json_decode($_GET['ctx'], true);
    $ctx = is_array($decoded) ? calAmyNormalizePageContext($decoded) : [];
}

// Quick context: today (in the user's timezone) + pending proposals.
$tzName = calIsValidTimezone((string)($user['timezone'] ?? '')) ? (string)$user['timezone'] : 'UTC';
$tz = new DateTimeZone($tzName);
$dayStart = new DateTimeImmutable('today', $tz);
$today = [];
try {
    $today = calListEventsInRange([
        'owner_user_id' => (int)$user['id'],
        'start_utc' => $dayStart->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        'end_utc' => $dayStart->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
    ]);
} catch (Throwable $e) {
    $today = [];
}
$pending = calProposalCounts((int)$user['id'])['pending'];

calRenderHeader('Ask Amy', 'calendar', $user, ['amy_context' => $ctx + ['page' => 'calendar']]);
?>
<div class="container-xl">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Ask Amy</h1>
      <p class="page-header__subtitle">Your calendar companion.</p>
    </div>
  </div>
  <div class="row g-4">
    <div class="col-lg-8">
      <div class="cal-amy-companion" id="amy-companion" data-amy-enabled="<?= $enabled ? '1' : '0' ?>" data-amy-base="/amy-bridge"
           data-amy-ctx="<?= calE(json_encode($ctx, JSON_UNESCAPED_SLASHES)) ?>"></div>
    </div>
    <aside class="col-lg-4" aria-label="Quick context">
      <section class="cal-card mb-3">
        <div class="cal-card__body">
          <h2 class="cal-section-title">Today</h2>
          <p class="text-muted small mb-2"><?= calE($dayStart->format('l, M j')) ?> · <?= calE($tzName) ?></p>
<?php if ($today === []): ?>
          <p class="mb-0" data-companion-today-empty>Nothing scheduled.</p>
<?php else: ?>
          <p class="mb-2" data-companion-today-count><?= count($today) ?> event<?= count($today) === 1 ? '' : 's' ?></p>
          <ul class="list-unstyled mb-0">
<?php foreach (array_slice($today, 0, 6) as $ev):
    $start = (new DateTimeImmutable((string)$ev['start_utc']))->setTimezone($tz)->format('g:i A'); ?>
            <li><span class="text-muted"><?= calE($start) ?></span> <?= calE($ev['title'] ?? '') ?></li>
<?php endforeach; ?>
          </ul>
<?php endif; ?>
        </div>
      </section>
      <section class="cal-card">
        <div class="cal-card__body">
          <h2 class="cal-section-title">Proposals</h2>
          <p class="mb-0" data-companion-pending><a href="/admin/proposals.php"><?= $pending ?> pending</a></p>
        </div>
      </section>
    </aside>
  </div>
</div>
<?php calRenderFooter(['chrome' => false, 'scripts' => ['/assets/js/ask-amy.js?v=' . CAL_ASSET_VERSION]]); ?>
