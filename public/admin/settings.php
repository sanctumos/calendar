<?php
// Sanctum Calendar - Settings (VISUAL-SPEC §1, §11). Tabs are real links; each tab has one primary Save.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/audit.php';

$user = calRequireAdminPage();
$isAdmin = calIsAdmin($user);

$tab = (string)($_GET['tab'] ?? 'appearance');
if ($tab === 'account') {
    $tab = 'availability';
}
if ($tab === 'feeds' && calFeedsPageExists()) {
    calRedirect('/admin/feeds.php', 302);
}
if (!in_array($tab, ['appearance', 'availability', 'feeds'], true)) {
    $tab = 'appearance';
}

// ------------------------------------------------------------------ POST actions (PRG)
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $back = in_array($action, ['save_timezone', 'change_password'], true) ? 'availability' : 'appearance';
    $csrf = $_POST['csrf_token'] ?? null;
    if (!calVerifyCsrfToken(is_string($csrf) ? $csrf : null)) {
        calFlash('danger', 'Your session expired. Please try again.');
        calRedirect('/admin/settings.php?tab=' . $back, 303);
    }
    try {
        switch ($action) {
            case 'save_skin':
                $slug = calSaveUserSkin($user['id'], (string)($_POST['skin_slug'] ?? ''));
                calRecordAudit($user['id'], 'user.skin_update', 'user', (string)$user['id'], ['skin_slug' => $slug]);
                calFlash('success', $slug === null ? 'Using the site default skin.' : 'Skin set to ' . calSkinLabel($slug) . '.');
                break;
            case 'save_default_skin':
                if (!$isAdmin) {
                    throw new InvalidArgumentException('Only administrators can change the site default.');
                }
                $slug = calSetDefaultSkin((string)($_POST['default_skin_slug'] ?? ''));
                calRecordAudit($user['id'], 'settings.update', 'app_setting', 'default_skin_slug', ['value' => $slug]);
                calFlash('success', 'Site default skin set to ' . calSkinLabel($slug) . '.');
                break;
            case 'save_book_accent':
                if (!$isAdmin) {
                    throw new InvalidArgumentException('Only administrators can change the booking page accent.');
                }
                try {
                    calSetBookAccent((string)($_POST['book_accent'] ?? ''));
                } catch (InvalidArgumentException $e) {
                    $_SESSION['cal_field_errors'] = ['book_accent' => $e->getMessage()];
                    $_SESSION['cal_field_values'] = ['book_accent' => (string)($_POST['book_accent'] ?? '')];
                    throw $e;
                }
                calRecordAudit($user['id'], 'settings.update', 'app_setting', 'book_accent', ['value' => calGetBookAccent()]);
                calFlash('success', 'Booking page accent saved.');
                break;
            case 'save_timezone':
                calUpdateUser($user['id'], ['timezone' => (string)($_POST['timezone'] ?? '')]);
                calRecordAudit($user['id'], 'user.update', 'user', (string)$user['id'], ['fields' => ['timezone']]);
                calFlash('success', 'Timezone saved.');
                break;
            case 'change_password':
                $current = (string)($_POST['current_password'] ?? '');
                $new = (string)($_POST['new_password'] ?? '');
                if (calVerifyPassword($user['username'], $current) === null) {
                    throw new InvalidArgumentException('Your current password is incorrect.');
                }
                if ($new !== (string)($_POST['confirm_password'] ?? '')) {
                    throw new InvalidArgumentException('The new passwords do not match.');
                }
                calUpdateUser($user['id'], ['password' => $new, 'must_change_password' => false]);
                calRecordAudit($user['id'], 'user.password_change', 'user', (string)$user['id']);
                calFlash('success', 'Password changed.');
                break;
            default:
                throw new InvalidArgumentException('Unknown action.');
        }
    } catch (InvalidArgumentException $e) {
        calFlash('danger', $e->getMessage());
    }
    calRedirect('/admin/settings.php?tab=' . $back, 303);
}

// ------------------------------------------------------------------ view
$activeSkin = calResolveSkin($user);
$siteDefault = calGetDefaultSkin();
$fieldErrors = is_array($_SESSION['cal_field_errors'] ?? null) ? $_SESSION['cal_field_errors'] : [];
$fieldValues = is_array($_SESSION['cal_field_values'] ?? null) ? $_SESSION['cal_field_values'] : [];
unset($_SESSION['cal_field_errors'], $_SESSION['cal_field_values']);
$bookAccent = calGetBookAccent();

/** Inline --cal-* declarations from a skin file, so its preview renders in that skin's real palette. */
$previewStyle = static function (string $slug): string {
    $decls = [];
    foreach (calSkinTokens($slug) as $name => $value) {
        $decls[] = '--' . $name . ':' . $value;
    }
    return implode(';', $decls);
};

calRenderHeader('Settings', 'settings', $user, ['amy_context' => ['page' => 'settings']]);
?>
<div class="container-xl">
  <div class="page-header">
    <div>
      <h1 class="page-header__title">Settings</h1>
      <p class="page-header__subtitle">Appearance, timezone and account.</p>
    </div>
  </div>
  <?php calRenderSettingsTabs($tab); ?>

<?php if ($tab === 'appearance'): ?>
  <section class="cal-card mb-4" aria-labelledby="skin-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="skin-heading">Your skin</h2>
      <form method="post" action="/admin/settings.php?tab=appearance">
        <?= calCsrfField() ?>
        <input type="hidden" name="action" value="save_skin">
        <div class="cal-skin-grid mb-3" role="radiogroup" aria-labelledby="skin-heading">
          <?php foreach (calSkinCatalog() as $slug => $skin): ?>
          <label class="cal-skin-card" data-skin-card="<?= calE($slug) ?>">
            <input class="form-check-input" type="radio" name="skin_slug" value="<?= calE($slug) ?>"<?= ($user['skin_slug'] ?? null) === $slug ? ' checked' : '' ?>>
            <span class="cal-skin-card__name"><?= calE($skin['label']) ?></span>
            <span class="cal-skin-card__desc"><?= calE($skin['description']) ?></span>
            <span class="cal-skin-preview" style="<?= calE($previewStyle($slug)) ?>" aria-hidden="true">
              <span class="cal-ev" data-status="confirmed" data-ev="1"><span class="cal-ev__title">Team sync</span><span class="cal-ev__time">10:00 – 10:30</span></span>
              <span class="cal-ev" data-status="tentative" data-ev="3"><span class="cal-ev__title">Acme renewal</span><span class="cal-ev__ttl">⏳ <span class="cal-ev__ttl-text">2h 14m</span></span></span>
              <span class="cal-busy cal-busy--static">Busy</span>
              <span class="cal-skin-swatches">
                <?php for ($i = 1; $i <= 6; $i++): ?><span class="cal-skin-swatch" style="--sw:var(--cal-ev-<?= $i ?>)"></span><?php endfor; ?>
              </span>
            </span>
          </label>
          <?php endforeach; ?>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="radio" name="skin_slug" value="" id="skin-default"<?= calSkinNormalizeSlug($user['skin_slug'] ?? null) === null ? ' checked' : '' ?>>
          <label class="form-check-label" for="skin-default">Use the site default (<?= calE(calSkinLabel($siteDefault)) ?>)</label>
        </div>
        <button type="submit" class="btn btn-primary">Save</button>
        <?php if ($isAdmin): ?>
          <span class="form-text ms-2">Admins can preview any skin with <code>?preview_skin=</code>; previews are never saved.</span>
        <?php endif; ?>
      </form>
    </div>
  </section>

  <?php if ($isAdmin): ?>
  <section class="cal-card mb-4" aria-labelledby="site-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="site-heading">Site defaults</h2>
      <form method="post" action="/admin/settings.php?tab=appearance" class="row g-2 align-items-end mb-4">
        <?= calCsrfField() ?>
        <input type="hidden" name="action" value="save_default_skin">
        <div class="col-sm-6 col-lg-4">
          <label class="form-label" for="default_skin_slug">Site default skin</label>
          <select class="form-select" id="default_skin_slug" name="default_skin_slug">
            <?php foreach (calSkinCatalog() as $slug => $skin): ?>
              <option value="<?= calE($slug) ?>"<?= $slug === $siteDefault ? ' selected' : '' ?>><?= calE($skin['label']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Save default</button></div>
      </form>

      <form method="post" action="/admin/settings.php?tab=appearance" novalidate>
        <?= calCsrfField() ?>
        <input type="hidden" name="action" value="save_book_accent">
        <label class="form-label" for="book_accent">Public booking page accent</label>
        <div class="cal-accent-row">
          <input type="color" class="form-control form-control-color<?= isset($fieldErrors['book_accent']) ? ' is-invalid' : '' ?>" id="book_accent" name="book_accent"
                 value="<?= calE(calNormalizeHex((string)($fieldValues['book_accent'] ?? '')) ?? $bookAccent) ?>"
                 aria-describedby="book_accent_help<?= isset($fieldErrors['book_accent']) ? ' book_accent_error' : '' ?>">
          <span class="cal-book-preview" style="--book-accent:<?= calE($bookAccent) ?>;--book-on-accent:#ffffff">Book</span>
          <span class="form-text">Current <?= calE($bookAccent) ?> · <?= number_format(calContrastRatio($bookAccent, '#ffffff'), 2) ?>:1 on white</span>
          <button type="submit" class="btn btn-outline-primary">Save accent</button>
        </div>
        <?php if (isset($fieldErrors['book_accent'])): ?>
          <div class="cal-field-error mt-1" id="book_accent_error" role="alert"><?= calE($fieldErrors['book_accent']) ?></div>
        <?php endif; ?>
        <div class="form-text" id="book_accent_help">Shown on <code>/book.php</code>. Needs at least 4.5:1 contrast against white.</div>
      </form>
    </div>
  </section>
  <?php endif; ?>

<?php elseif ($tab === 'availability'): ?>
  <section class="cal-card mb-4" aria-labelledby="tz-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="tz-heading">Timezone</h2>
      <form method="post" action="/admin/settings.php?tab=availability" class="row g-2 align-items-end">
        <?= calCsrfField() ?>
        <input type="hidden" name="action" value="save_timezone">
        <div class="col-sm-8 col-lg-5">
          <label class="form-label" for="timezone">Your timezone</label>
          <select class="form-select" id="timezone" name="timezone">
            <?php foreach (DateTimeZone::listIdentifiers() as $tz): ?>
              <option value="<?= calE($tz) ?>"<?= $tz === $user['timezone'] ? ' selected' : '' ?>><?= calE(str_replace('_', ' ', $tz)) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-auto"><button type="submit" class="btn btn-primary">Save</button></div>
      </form>
    </div>
  </section>

  <section class="cal-card mb-4" aria-labelledby="pw-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="pw-heading">Password</h2>
      <?php if (!empty($user['must_change_password'])): ?>
        <div class="alert alert-warning cal-alert" role="status">Please choose a new password.</div>
      <?php endif; ?>
      <form method="post" action="/admin/settings.php?tab=availability" class="row g-3" style="max-width:32rem">
        <?= calCsrfField() ?>
        <input type="hidden" name="action" value="change_password">
        <input type="text" name="username" value="<?= calE($user['username']) ?>" autocomplete="username" hidden>
        <div class="col-12">
          <label class="form-label" for="current_password">Current password</label>
          <input class="form-control" id="current_password" name="current_password" type="password" autocomplete="current-password" required>
        </div>
        <div class="col-sm-6">
          <label class="form-label" for="new_password">New password</label>
          <input class="form-control" id="new_password" name="new_password" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <div class="col-sm-6">
          <label class="form-label" for="confirm_password">Confirm new password</label>
          <input class="form-control" id="confirm_password" name="confirm_password" type="password" autocomplete="new-password" minlength="8" required>
        </div>
        <div class="col-12"><button type="submit" class="btn btn-outline-primary">Change password</button></div>
      </form>
    </div>
  </section>

<?php else: ?>
  <section class="cal-card mb-4" aria-labelledby="feeds-heading">
    <div class="cal-card__body">
      <h2 class="cal-section-title" id="feeds-heading">Feeds &amp; Sync</h2>
      <p class="mb-2">Private calendar feeds and external <code>.ics</code> subscriptions will live here.</p>
      <p class="cal-muted mb-0">This section isn't available yet. <a href="/admin/settings.php?tab=appearance">Back to Appearance</a></p>
    </div>
  </section>
<?php endif; ?>
</div>
<?php calRenderFooter();
