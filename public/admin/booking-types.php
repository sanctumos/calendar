<?php
// Sanctum Calendar - Booking Types (VISUAL-SPEC §8). Responsive card grid; create/edit in the shared #cal-drawer
// (data-drawer-mode="booking-type"). Cards render client-side (/assets/js/cal-booking-types.js, textContent only).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/booking.php';

$user = calRequireAdminPage();
$ownerId = (int)$user['id'];

$types = [];
$calendars = [];
$schedules = [];
$loadError = null;
try {
    $types = calListBookingTypes($ownerId, true);
    $calendars = array_map(
        static fn(array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'color' => $c['color'], 'is_default' => $c['is_default']],
        calListCalendars($ownerId)
    );
    $schedules = array_map(
        static fn(array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'is_default' => $s['is_default']],
        calListAvailabilitySchedules($ownerId)
    );
} catch (Throwable $e) {
    $loadError = 'Booking types could not be loaded. Try again in a moment.';
}

$boot = [
    'booking_types' => $types,
    'calendars' => $calendars,
    'schedules' => $schedules,
    'location_types' => CAL_BOOKING_LOCATION_TYPES,
    'error' => $loadError,
];

calRenderHeader('Booking Types', 'booking-types', $user, ['amy_context' => ['page' => 'booking-types']]);
?>
<link rel="stylesheet" href="/assets/css/cal-ops.css?v=<?= calE(CAL_ASSET_VERSION) ?>">
<div class="container-xl" data-cal-ops="booking-types">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Booking Types</h1>
      <p class="page-header__subtitle">Public links people use to book time with you.</p>
    </div>
    <button type="button" class="btn btn-primary" data-action="new-booking-type"<?= $calendars === [] ? ' disabled' : '' ?>>+ New Booking Type</button>
  </div>

  <?php if ($calendars === [] && $loadError === null): ?>
    <div class="alert alert-warning cal-alert" role="status">
      You need a calendar before creating booking types. <a href="/admin/feeds.php">Create one in Feeds &amp; Sync</a>.
    </div>
  <?php endif; ?>

  <div id="cal-bt-grid" class="cal-bt-grid"></div>

  <div id="cal-bt-empty" class="cal-ops-empty" hidden>
    <p class="cal-ops-empty__title">No booking types yet.</p>
    <p class="mb-0">Create one, then share its link so people can book a time with you.</p>
  </div>

  <?php if (calIsAdmin($user)): ?>
    <p class="cal-ops-note mt-4 mb-0">The public page accent colour lives in <a href="/admin/settings.php?tab=appearance">Settings &rarr; Appearance</a>.</p>
  <?php endif; ?>
</div>
<script type="application/json" id="cal-bt-data"><?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php calRenderFooter(['scripts' => ['/assets/js/cal-booking-types.js?v=' . CAL_ASSET_VERSION]]);
