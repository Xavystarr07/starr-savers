<?php
declare(strict_types=1);
/**
 * ONE-TIME PATCH PAGE for Phase 3. Log in as admin, open once, read the result, then DELETE this file.
 * Every changed file is backed up as *.bak-phase3 (delete those before going live).
 */
require_once __DIR__ . '/php/bootstrap.php';
start_session();
require_admin();
header('Content-Type: text/plain; charset=utf-8');

$edits = [];
function edit(array &$edits, string $file, string $find, string $replace, string $done): void { $edits[] = [$file, $find, $replace, $done]; }

// ---- auth handler: IP limits, Turnstile, admin email code ----
edit($edits, 'php/auth-handler.php', "require_once __DIR__ . '/mail-helper.php';", <<<'T'
{FIND}
require_once __DIR__ . '/security-helper.php';
T, 'security-helper.php');
edit($edits, 'php/auth-handler.php', "if (!rate_limit('register', 5, 3600)) {", <<<'T'
security_guard('register', 10, 3600);
    {FIND}
T, "security_guard('register'");
edit($edits, 'php/auth-handler.php', "if (!rate_limit('login', 15, 900)) {", <<<'T'
security_guard('login', 30, 900);
    {FIND}
T, "security_guard('login'");
edit($edits, 'php/auth-handler.php', "if (!rate_limit('forgot', 4, 3600)) {", <<<'T'
security_guard('forgot', 8, 3600);
    {FIND}
T, "security_guard('forgot'");
edit($edits, 'php/auth-handler.php', "function log_user_in(array \$user): void", <<<'T'
function log_user_in(array $user): void
{
    if (($user['role'] ?? '') === 'admin' && admin_2fa_required()) { admin_2fa_begin($user); }
    log_user_in_real($user);
}

function log_user_in_real(array $user): void
T, 'log_user_in_real');
edit($edits, 'php/auth-handler.php', "default:                fail('Unknown action.', 404);", <<<'T'
case 'verify_admin_code': admin_2fa_verify(); break;
        {FIND}
T, 'verify_admin_code');

// ---- account page: code screen + spam check on login/sign-up ----
edit($edits, 'account.php', "elseif (\$resetToken !== '' && !\$user): ?>", <<<'T'
elseif (isset($_GET['verify']) && !$user && !empty($_SESSION['admin_pending'])): ?>
      <div class="container--form" style="margin-inline:auto;max-width:520px"><div class="card">
        <h1 style="font-size:var(--fs-2xl);margin-bottom:8px">Check your email</h1>
        <p class="text-muted text-sm" style="margin-bottom:16px">We sent a 6-digit code. It works for 10 minutes.</p>
        <form method="post" action="/php/auth-handler.php" class="form-grid">
          <?= csrf_field() ?><input type="hidden" name="action" value="verify_admin_code"><input type="hidden" name="redirect_error" value="/account.php?admin=1&amp;verify=1">
          <div class="field"><label class="req" for="vc">Login code</label><input class="input" id="vc" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required></div>
          <button class="btn btn--lg btn--block" type="submit">Confirm</button>
        </form></div></div>

<?php
{FIND}
T, 'verify_admin_code');
edit($edits, 'account.php', '<button class="btn btn--lg btn--block" type="submit">Log in</button>', <<<'T'
<?= turnstile_widget() ?>
              {FIND}
T, 'turnstile_widget');
edit($edits, 'account.php', '<button class="btn btn--lg btn--block" type="submit">Create account</button>', <<<'T'
<?= turnstile_widget() ?>
              {FIND}
T, '<?= turnstile_widget() ?>
              <button class="btn btn--lg btn--block" type="submit">Create');

edit($edits, 'includes/helpers.php', "require_once __DIR__ . '/../php/bootstrap.php';", <<<'T'
{FIND}
require_once __DIR__ . '/../php/security-helper.php';
T, 'security-helper.php');

edit($edits, 'php/order-submit.php', "if (!rate_limit('order_create', 10, 600)) {", <<<'T'
require_once __DIR__ . '/security-helper.php';
    if (!ip_rate_limit('order_create', 20, 600)) { fail('You are placing orders too quickly. Please wait a few minutes.', 429); }
    {FIND}
T, "ip_rate_limit('order_create'");

// ---- admin menu, packing slip button, orders export ----
edit($edits, 'admin/_header.php', "<a href=\"/admin/settings.php\" class=\"<?= \$adminNav === 'settings' ? 'is-active' : '' ?>\">Settings</a>", <<<'T'
<a href="/admin/reports.php" class="<?= $adminNav === 'reports' ? 'is-active' : '' ?>">Reports</a>
      <a href="/admin/customers.php" class="<?= $adminNav === 'customers' ? 'is-active' : '' ?>">Customers</a>
      {FIND}
T, '/admin/reports.php');
edit($edits, 'admin/index.php', '<h2 style="font-size:var(--fs-lg);margin-bottom:12px">Order status</h2>', <<<'T'
<a class="btn btn--secondary btn--sm" style="margin-bottom:12px" target="_blank" rel="noopener" href="/admin/packing-slip.php?id=<?= (int) $o['id'] ?>">Print packing slip</a>
            {FIND}
T, 'packing-slip.php');
edit($edits, 'admin/index.php', '<h1 style="margin-bottom:16px">Orders</h1>', <<<'T'
{FIND}
      <p style="margin-bottom:12px"><a href="/admin/export.php?type=orders">Download all orders (CSV)</a></p>
T, 'export.php?type=orders');

$ok = 0; $bad = 0;
foreach ($edits as [$file, $find, $replace, $done]) {
    $path = __DIR__ . '/' . $file;
    if (!is_file($path)) { echo "MISSING FILE   $file\n"; $bad++; continue; }
    $src = (string) file_get_contents($path);
    if (str_contains($src, $done)) { echo "already done   $file\n"; continue; }
    if (substr_count($src, $find) !== 1) { echo "NOT FOUND      $file  (looking for: " . substr($find, 0, 60) . "...)\n"; $bad++; continue; }
    if (!is_file($path . '.bak-phase3')) { copy($path, $path . '.bak-phase3'); }
    file_put_contents($path, str_replace($find, str_replace('{FIND}', $find, $replace), $src));
    echo "PATCHED        $file\n"; $ok++;
}

// ---- block backups / SQL / notes from being downloaded ----
$ht = __DIR__ . '/.htaccess';
$cur = is_file($ht) ? (string) file_get_contents($ht) : '';
if (!str_contains($cur, '# STARR-PHASE3-BLOCK')) {
    if (is_file($ht) && !is_file($ht . '.bak-phase3')) { copy($ht, $ht . '.bak-phase3'); }
    $block = <<<'H'

# STARR-PHASE3-BLOCK
<FilesMatch "\.(bak[^.]*|sql|log)$">
  Require all denied
</FilesMatch>
<FilesMatch "^(README|SETUP).*\.txt$">
  Require all denied
</FilesMatch>
H;
    file_put_contents($ht, $cur . $block . "\n");
    echo "PATCHED        .htaccess (blocks .bak / .sql / .log / README files)\n"; $ok++;
} else { echo "already done   .htaccess\n"; }

echo "\n$ok patched, $bad problems.\n";
echo $bad === 0 ? "All good. Now DELETE apply-phase3.php.\n" : "Send me the NOT FOUND / MISSING lines above.\n";
