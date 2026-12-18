<?php
// Sanctum Calendar - human sign-in (site default skin, CSRF, session auth).
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/audit.php';

calSendPageHeaders();
$next = calSafeNextPath($_POST['next'] ?? $_GET['next'] ?? null);

if (calCurrentSessionUser() !== null) {
    calRedirect($next);
}

$error = null;
$login = '';
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $login = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (!calVerifyCsrfToken(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        $error = 'Your session expired. Please try again.';
    } elseif ($login === '' || $password === '') {
        http_response_code(400);
        $error = 'Enter your username and password.';
    } else {
        $user = calVerifyPassword($login, $password);
        if ($user === null || $user['account_type'] !== 'human') {
            calRecordAudit(null, 'auth.login_failed', 'user', null, ['login' => mb_substr($login, 0, 100), 'via' => 'admin_login']);
            http_response_code(401);
            $error = 'Invalid username or password.';
        } else {
            calLoginSession($user['id']);
            calRecordAudit($user['id'], 'auth.login', 'user', (string)$user['id'], ['via' => 'admin_login']);
            calRedirect($next);
        }
    }
}

calRenderHeader('Sign in', 'login', [], ['show_nav' => false, 'body_class' => 'cal-login-page']);
?>
<div class="cal-login">
  <div class="cal-card cal-login__card">
    <div class="cal-card__body">
      <p class="cal-login__brand"><span class="cal-brand__mark" aria-hidden="true">◆</span> Sanctum Calendar</p>
      <h1 class="h5 mb-3">Sign in</h1>
      <?php if (isset($_GET['signed_out']) && $error === null): ?>
        <div class="alert alert-success cal-alert" role="status">You have been signed out.</div>
      <?php endif; ?>
      <?php if ($error !== null): ?>
        <div class="alert alert-danger cal-alert" role="alert" id="login-error"><?= calE($error) ?></div>
      <?php endif; ?>
      <form method="post" action="/admin/login.php" novalidate>
        <?= calCsrfField() ?>
        <input type="hidden" name="next" value="<?= calE($next) ?>">
        <div class="mb-3">
          <label class="form-label" for="username">Username or email</label>
          <input class="form-control" id="username" name="username" type="text" autocomplete="username" required autofocus
                 value="<?= calE($login) ?>"<?= $error !== null ? ' aria-describedby="login-error"' : '' ?>>
        </div>
        <div class="mb-3">
          <label class="form-label" for="password">Password</label>
          <input class="form-control" id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button type="submit" class="btn btn-primary w-100">Sign in</button>
      </form>
    </div>
  </div>
</div>
<?php calRenderFooter(['chrome' => false]);
