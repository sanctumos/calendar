<?php
// Sanctum Calendar - Agents & Policies (VISUAL-SPEC §7). One card per agent account (users.account_type='agent'),
// each policy row edited with a 5-segment control bound 1:1 to agent_policies.permission_level.
// Saving is explicit ([Save policy], via POST /api/upsert-agent-policy.php); there is no autosave.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/agent_policies.php';

$user = calRequireAdminPage();
$isAdmin = calIsAdmin($user);
$ownerId = (int)$user['id'];

/** Levels in display order, verbatim labels and sentences from §7. */
$levels = [
    ['value' => 'freebusy_only', 'label' => 'Free/Busy Only', 'sentence' => 'Can check open times; never sees titles or attendees.'],
    ['value' => 'read_details', 'label' => 'Read Details', 'sentence' => 'Can read events and attendees; cannot create holds or book.'],
    ['value' => 'propose_hold', 'label' => 'Hold & Ask', 'sentence' => 'Places tentative holds; you approve each one in Proposals.'],
    ['value' => 'book_within_rules', 'label' => 'Book in Rules', 'sentence' => 'Auto-books within your guardrails; falls back to Proposals when exceeded.'],
    ['value' => 'full_manage', 'label' => 'Full Manage', 'sentence' => 'Full create/edit/cancel on scoped calendars; every action audit-logged.'],
];

$agents = [];
$policies = [];
$calendars = [];
$schedules = [];
$loadError = null;
try {
    foreach (calListUsers(['account_type' => 'agent', 'include_inactive' => true]) as $a) {
        $row = ['id' => $a['id'], 'username' => $a['username'], 'is_active' => $a['is_active']];
        if ($isAdmin) {
            $row['email'] = $a['email'];
            $row['api_keys'] = array_map(
                static fn(array $k): array => array_intersect_key($k, array_flip(['id', 'name', 'key_prefix', 'revoked_at', 'last_used_at', 'created_at', 'expires_at'])),
                calListApiKeys($a['id'])
            );
        }
        $agents[] = $row;
    }
    $policies = calListAgentPolicies($ownerId);
    $calendars = array_map(
        static fn(array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'color' => $c['color']],
        calListCalendars($ownerId)
    );
    $schedules = array_map(
        static fn(array $s): array => ['id' => $s['id'], 'name' => $s['name'], 'is_default' => $s['is_default']],
        calListAvailabilitySchedules($ownerId)
    );
} catch (Throwable $e) {
    $loadError = 'Agents could not be loaded. Try again in a moment.';
}

$boot = [
    'is_admin' => $isAdmin,
    'owner_user_id' => $ownerId,
    'levels' => $levels,
    'source_types' => CAL_POLICY_SOURCE_TYPES,
    'agents' => $agents,
    'policies' => $policies,
    'calendars' => $calendars,
    'schedules' => $schedules,
    'error' => $loadError,
];

calRenderHeader('Agents', 'agents', $user, ['amy_context' => ['page' => 'agents']]);
?>
<link rel="stylesheet" href="/assets/css/cal-ops.css?v=<?= calE(CAL_ASSET_VERSION) ?>">
<div class="container-xl" data-cal-ops="agents">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Agents</h1>
      <p class="page-header__subtitle">What each agent may do on your calendars. New agents start at <strong>Hold &amp; Ask</strong>.</p>
    </div>
    <?php if ($isAdmin): ?>
      <button type="button" class="btn btn-primary" data-action="new-agent" data-bs-toggle="modal" data-bs-target="#cal-new-agent">+ New Agent</button>
    <?php endif; ?>
  </div>

  <div id="cal-agents-list"></div>

  <div id="cal-agents-empty" class="cal-ops-empty" hidden>
    <p class="cal-ops-empty__title">No agent accounts yet.</p>
    <p class="mb-0"><?= $isAdmin ? 'Create one with <strong>+ New Agent</strong>, then mint it an API key.' : 'Ask an administrator to create an agent account.' ?></p>
  </div>
</div>

<div class="modal fade" id="cal-ops-confirm" tabindex="-1" aria-labelledby="cal-ops-confirm-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content cal-card">
    <div class="modal-header"><h2 class="modal-title h5" id="cal-ops-confirm-title">Allow confirmed bookings?</h2>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><p class="mb-0" data-confirm-text>This agent will create confirmed events without asking.</p></div>
    <div class="modal-footer">
      <button type="button" class="btn btn-outline" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-primary" data-confirm-ok>Allow</button>
    </div>
  </div></div>
</div>

<?php if ($isAdmin): ?>
<div class="modal fade" id="cal-new-agent" tabindex="-1" aria-labelledby="cal-new-agent-title" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered"><div class="modal-content cal-card">
    <form id="cal-new-agent-form" novalidate>
      <div class="modal-header"><h2 class="modal-title h5" id="cal-new-agent-title">New agent</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <div data-step="form">
          <div class="mb-3">
            <label class="form-label" for="na-username">Agent name</label>
            <input class="form-control" id="na-username" name="username" required maxlength="64" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{1,63}" autocomplete="off" placeholder="amy">
            <div class="form-text">Letters, digits, <code>_ . -</code> (2–64 characters).</div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="na-email">Contact email</label>
            <input class="form-control" id="na-email" name="email" type="email" required maxlength="200" autocomplete="off" placeholder="amy@agents.invalid">
          </div>
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="na-mint" name="mint" checked>
            <label class="form-check-label" for="na-mint">Mint an API key now</label>
          </div>
          <p class="cal-ops-note mb-0">The agent starts at <strong>Hold &amp; Ask</strong> on your calendars.</p>
          <div class="cal-ops-error mt-2" data-error role="alert" hidden></div>
        </div>
        <div data-step="key" hidden>
          <p class="mb-2"><strong>Copy this API key now.</strong> It is shown once and cannot be retrieved later.</p>
          <div class="cal-secret">
            <label class="visually-hidden" for="na-key">API key</label>
            <input class="form-control" id="na-key" readonly>
            <button type="button" class="btn btn-outline" data-copy-target="#na-key">Copy</button>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" data-bs-dismiss="modal">Close</button>
        <button type="submit" class="btn btn-primary" data-step="form">Create agent</button>
      </div>
    </form>
  </div></div>
</div>
<?php endif; ?>
<script type="application/json" id="cal-agents-data"><?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<?php calRenderFooter(['scripts' => ['/assets/js/cal-agents.js?v=' . CAL_ASSET_VERSION]]);
