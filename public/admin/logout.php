<?php
// Sanctum Calendar - sign out. POST (CSRF) from the user menu; GET needs ?token= or shows a confirm button.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/audit.php';

calSendPageHeaders();
$user = calCurrentSessionUser();
if ($user === null) {
    calRedirect('/admin/login.php');
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$token = $method === 'POST' ? ($_POST['csrf_token'] ?? null) : ($_GET['token'] ?? null);

if (is_string($token) && calVerifyCsrfToken($token)) {
    calRecordAudit($user['id'], 'auth.logout', 'user', (string)$user['id']);
    calLogoutSession();
    calRedirect('/admin/login.php?signed_out=1');
}
if ($method === 'POST') {
    http_response_code(403);
}

calRenderHeader('Sign out', 'logout', [], ['show_nav' => false, 'body_class' => 'cal-login-page']);
?>
<div class="cal-login">
  <div class="cal-card cal-login__card">
    <div class="cal-card__body">
      <h1 class="cal-login__brand">Sign out?</h1>
      <p class="cal-muted">Signed in as <?= calE($user['username']) ?>.</p>
      <form method="post" action="/admin/logout.php" class="d-flex gap-2">
        <?= calCsrfField() ?>
        <button type="submit" class="btn btn-primary">Sign out</button>
        <a class="btn btn-outline-secondary" href="/admin/index.php">Cancel</a>
      </form>
    </div>
  </div>
</div>
<?php calRenderFooter(['chrome' => false]);
