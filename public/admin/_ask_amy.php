<?php
// Ask Amy bubble (VISUAL-SPEC §12). Included by calRenderFooter() on every /admin/* page that renders chrome.
// The chat itself renders into the shared #cal-drawer (data-drawer-mode="amy") via /assets/js/ask-amy.js.
require_once __DIR__ . '/../includes/amy_bridge.php';

$calAmyEnabled = calAmyBridgeEnabled();
?>
<button type="button" class="cal-amy-bubble" aria-label="Ask Amy" aria-controls="cal-drawer" data-attention="0"
        data-amy-enabled="<?= $calAmyEnabled ? '1' : '0' ?>" data-amy-base="/amy-bridge" title="Ask Amy (/)">
  <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.6 8.6 0 0 1-3.6-.8L3 20l1-4.6A8.4 8.4 0 1 1 21 11.5z"/></svg>
</button>
<script type="module" src="/assets/js/ask-amy.js?v=<?= calE(CAL_ASSET_VERSION) ?>"></script>
