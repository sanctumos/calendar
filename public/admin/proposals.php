<?php
// Sanctum Calendar - Proposals inbox (VISUAL-SPEC §6). Strictly one-by-one decisions: there is NO bulk approve
// (locked decision #1) - no row checkboxes, no select-all, no multi-decision endpoint.
// Cards render client-side (/assets/js/cal-proposals.js, textContent only) from the bootstrapped JSON below,
// then stay live through GET /api/list-proposals.php.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/proposals.php';

$user = calRequireAdminPage();

$statuses = ['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'expired' => 'Expired'];
$status = is_string($_GET['status'] ?? null) && isset($statuses[$_GET['status']]) ? $_GET['status'] : 'pending';
$tz = calIsValidTimezone((string)($user['timezone'] ?? '')) ? (string)$user['timezone'] : 'UTC';

$proposals = [];
$loadError = null;
try {
    $proposals = calListProposals((int)$user['id'], ['status' => $status]);
} catch (Throwable $e) {
    $loadError = 'Proposals could not be loaded. Try again in a moment.';
}

$boot = [
    'status' => $status,
    'tz' => $tz,
    'proposals' => $proposals,
    'error' => $loadError,
];

calRenderHeader('Proposals', 'proposals', $user, ['amy_context' => ['page' => 'proposals', 'tz' => $tz]]);
?>
<link rel="stylesheet" href="/assets/css/cal-ops.css?v=<?= calE(CAL_ASSET_VERSION) ?>">
<div class="container-xl cal-proposals" data-cal-ops="proposals">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Proposals</h1>
      <p class="page-header__subtitle">Agents ask, you decide &mdash; one at a time.</p>
    </div>
  </div>

  <div class="cal-ops-toolbar">
    <div class="cal-filter-pills" role="group" aria-label="Filter by status">
      <?php foreach ($statuses as $key => $label): ?>
        <a class="cal-filter-pill text-decoration-none" href="/admin/proposals.php?status=<?= calE($key) ?>"
           data-status-filter="<?= calE($key) ?>" role="button" aria-pressed="<?= $key === $status ? 'true' : 'false' ?>"><?= calE($label) ?></a>
      <?php endforeach; ?>
    </div>
    <span class="cal-ops-note ms-auto d-none d-md-inline">
      <kbd>J</kbd>/<kbd>K</kbd> move &middot; <kbd>A</kbd> approve &middot; <kbd>E</kbd> edit &amp; approve &middot; <kbd>R</kbd> reject
    </span>
  </div>

  <div id="cal-proposals-list" aria-live="polite" data-status="<?= calE($status) ?>"></div>

  <div id="cal-proposals-empty" class="cal-ops-empty" hidden>
    <p class="cal-ops-empty__title" data-empty-text>Nothing waiting. Agents will put proposals here.</p>
    <p class="mb-0"><a href="/admin/agents.php">Manage agents &amp; their permissions</a></p>
  </div>
</div>
<script type="application/json" id="cal-proposals-data"><?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php calRenderFooter(['scripts' => ['/assets/js/cal-proposals.js?v=' . CAL_ASSET_VERSION]]);
