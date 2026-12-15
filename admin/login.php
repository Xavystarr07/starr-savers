<?php
declare(strict_types=1);

/**
 * Starr Savers — /admin/login.php
 * NEW: the ONLY place administrators log in. Customers never see this page.
 * Handles: login form, emailed 6-digit code screen, forgot-password form.
 * Posts to /php/auth-handler.php (actions: login with admin=1, verify_admin_code, forgot).
 */

require_once __DIR__ . '/../includes/helpers.php';   // also loads security-helper.php (Turnstile, 2FA)

start_session();
$user = current_user();

// Already logged in as admin? Go straight to the admin area.
if ($user && $user['role'] === 'admin') {
    header('Location: /admin/index.php');
    exit;
}

$flash     = flash_get();                                                     // success / error message from the last action
$storeName = (string) setting('store_name', 'Starr Savers');
$verify    = isset($_GET['verify']) && !empty($_SESSION['admin_pending']);     // true = show the 6-digit code screen
$assetVer  = static function (string $path): string {
    $f = STARR_ROOT . $path;
    return $path . (is_file($f) ? '?v=' . filemtime($f) : '');
};
?>
<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Admin login · <?= e($storeName) ?></title>
  <link rel="stylesheet" href="<?= e($assetVer('/css/theme.css')) ?>">
  <link rel="stylesheet" href="<?= e($assetVer('/css/layout.css')) ?>">
  <link rel="stylesheet" href="<?= e($assetVer('/css/components.css')) ?>">
</head>
<body class="admin-body" style="display:grid;place-items:center;min-height:100vh;padding:24px">
  <main style="width:100%;max-width:440px">
    <p style="text-align:center;margin-bottom:16px;font-family:var(--font-display);font-weight:800;font-size:1.4rem;color:var(--color-cobalt)"><?= e($storeName) ?> <span style="color:var(--color-text-faint)">Admin</span></p>

<?php if ($flash): ?>
    <div class="alert alert--<?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="status" style="margin-bottom:16px"><?= e($flash['message']) ?></div>
<?php endif; ?>

<?php if ($verify): ?>
    <!-- ============ 6-digit code screen (after correct password) ============ -->
    <div class="card">
      <h1 style="font-size:var(--fs-xl);margin-bottom:8px">Check your email</h1>
      <p class="text-muted text-sm" style="margin-bottom:16px">We sent a 6-digit code. It works for 10 minutes.</p>
      <form method="post" action="/php/auth-handler.php" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="verify_admin_code">
        <input type="hidden" name="redirect_error" value="/admin/login.php?verify=1">
        <div class="field"><label class="req" for="vc">Login code</label>
          <input class="input" id="vc" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus></div>
        <button class="btn btn--lg btn--block" type="submit">Confirm</button>
      </form>
      <p class="text-xs text-muted" style="margin-top:12px"><a href="/admin/login.php">Start again</a></p>
    </div>

<?php else: ?>
    <!-- ============ Admin login ============ -->
    <div class="card">
      <h1 style="font-size:var(--fs-xl);margin-bottom:16px">Admin login</h1>
      <form method="post" action="/php/auth-handler.php" class="form-grid">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="login">
        <input type="hidden" name="admin" value="1">                                     <!-- tells the server this is the ADMIN door -->
        <input type="hidden" name="redirect" value="/admin/index.php">
        <input type="hidden" name="redirect_error" value="/admin/login.php">
        <div class="field"><label class="req" for="ae">Email</label>
          <input class="input" id="ae" name="email" type="email" autocomplete="email" inputmode="email" required autofocus></div>
        <div class="field"><label class="req" for="ap">Password</label>
          <input class="input" id="ap" name="password" type="password" autocomplete="current-password" required></div>
        <?= turnstile_widget() ?>
        <button class="btn btn--lg btn--block" type="submit">Log in</button>
      </form>

      <details style="margin-top:16px">
        <summary class="text-sm fw-600" style="cursor:pointer;color:var(--color-royal)">Forgot your password?</summary>
        <form method="post" action="/php/auth-handler.php" class="form-grid" style="margin-top:12px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="forgot">
          <input type="hidden" name="redirect" value="/admin/login.php">
          <div class="field"><label for="fe">Your admin email</label>
            <input class="input" id="fe" name="email" type="email" autocomplete="email" required></div>
          <button class="btn btn--outline" type="submit">Email me a reset link</button>
        </form>
      </details>
    </div>
<?php endif; ?>

    <p class="text-xs text-muted" style="text-align:center;margin-top:16px"><a href="/index.php">&larr; Back to the shop</a></p>
  </main>
</body>
</html>