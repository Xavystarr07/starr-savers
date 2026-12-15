<?php
declare(strict_types=1);
/** Starr Savers project health check. Admin only. Read-only: changes nothing. DELETE before going live (optional, it is admin-only). */
require_once __DIR__ . '/../includes/helpers.php';
start_session();
require_admin();
@set_time_limit(60);
$pdo = db();
$R = []; // [section, level(ok|warn|bad|info), label, detail]
$add = static function (string $s, string $l, string $t, string $d = '') use (&$R): void { $R[] = [$s, $l, $t, $d]; };
$root = STARR_ROOT;

// ---- collect files ----
$files = []; $leftovers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
    if (preg_match('#^(uploads|\.git|node_modules)/#', $rel)) { continue; }
    $base = basename($rel);
    if (preg_match('/\.bak/i', $base) || preg_match('/\.sql$/i', $base) || preg_match('/^(apply-phase|send-test-mail)/', $base)
        || preg_match('/^(README|SETUP|GO-LIVE|TEST-)/i', $base) || $base === 'starr-savers') { $leftovers[] = $rel; continue; }
    if (str_ends_with($rel, '.php') && !str_contains($rel, 'PHPMailer/')) { $files[] = $rel; }
}
sort($files); sort($leftovers);

// ---- 1. syntax + duplicate functions ----
$defs = [];
foreach ($files as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    try { $tok = token_get_all($src, TOKEN_PARSE); }
    catch (ParseError $e) { $add('Code errors', 'bad', 'Syntax error in ' . $rel, 'Line ' . $e->getLine() . ': ' . $e->getMessage()); continue; }
    $depth = 0; $classDepth = null; $pend = false; $n = count($tok);
    for ($i = 0; $i < $n; $i++) {
        $t = $tok[$i];
        if (is_array($t)) {
            if (in_array($t[0], [T_CLASS, T_INTERFACE, T_TRAIT], true)) {
                $j = $i - 1; while ($j >= 0 && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j--; }
                if (!($j >= 0 && is_array($tok[$j]) && $tok[$j][0] === T_DOUBLE_COLON)) { $pend = true; }
            } elseif ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES) { $depth++; }
            elseif ($t[0] === T_FUNCTION && $classDepth === null && !$pend) {
                $j = $i + 1; while ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
                if ($j < $n && is_array($tok[$j]) && $tok[$j][0] === T_STRING) { $defs[$tok[$j][1]][] = $rel; }
            }
        } elseif ($t === '{') { $depth++; if ($pend) { $classDepth = $depth; $pend = false; } }
        elseif ($t === '}') { if ($classDepth === $depth) { $classDepth = null; } $depth--; }
    }
}
$bad = 0;
$shared = static fn (string $f): bool => (bool) preg_match('#^(php|includes)/#', $f);
foreach ($defs as $fn => $where) {
    $where = array_values(array_unique($where));
    if (count($where) < 2) { continue; }
    $both = count(array_filter($where, $shared)) >= 2;
    $add('Duplicate code', $both ? 'bad' : 'info', 'function ' . $fn . '() is defined in ' . count($where) . ' files', implode(', ', $where) . ($both ? ' - both are shared files, this will crash a page.' : ' - harmless if these pages never load together (normal for admin pages).'));
    if ($both) { $bad++; }
}
if (!$bad) { $add('Duplicate code', 'ok', 'No conflicting duplicate functions in shared files'); }
if (!array_filter($R, static fn ($r) => $r[0] === 'Code errors')) { $add('Code errors', 'ok', count($files) . ' PHP files parsed with no syntax errors'); }

// ---- 2. required files ----
$need = ['php/bootstrap.php','php/cart-api.php','php/auth-handler.php','php/order-submit.php','php/order-cancel.php','php/paystack-verify.php','php/mail-helper.php','php/refund-helper.php','php/returns-helper.php','php/coupon-helper.php','php/alerts-helper.php','php/security-helper.php','php/wishlist-api.php','php/PHPMailer/src/PHPMailer.php','php/PHPMailer/src/SMTP.php','php/PHPMailer/src/Exception.php',
 'includes/header.php','includes/footer.php','includes/helpers.php','includes/seo.php','includes/account-nav.php',
 'js/cart.js','js/delivery-calc.js','js/filters.js','js/paystack-init.js','js/coupon.js','js/suburbs.js','js/wishlist.js','css/theme.css','css/layout.css','css/components.css','css/redesign.css',
 'index.php','product.php','cart.php','checkout.php','account.php','orders.php','returns.php','wishlist.php','faq.php','contact.php','legal.php','refund-slip.php','sitemap.php','cron-cleanup.php','robots.txt','.htaccess','config/db.php','config/db.local.php','config/app.local.php','config/.htaccess','uploads/pop/.htaccess',
 'admin/index.php','admin/products.php','admin/coupons.php','admin/returns.php','admin/refunds.php','admin/messages.php','admin/reports.php','admin/customers.php','admin/settings.php','admin/export.php','admin/packing-slip.php','admin/pop.php','admin/_header.php','admin/_footer.php'];
$missing = array_filter($need, static fn ($f) => !is_file($root . '/' . $f));
foreach ($missing as $m) { $add('Files', 'bad', 'Missing file: ' . $m, 'Copy it from the zip it came in.'); }
if (!$missing) { $add('Files', 'ok', 'All ' . count($need) . ' required files are present'); }

// ---- 3. patches applied ----
$marks = [['php/auth-handler.php', "security_guard('login'", 'Phase 3 login protection'], ['php/auth-handler.php', 'log_user_in_real', 'Phase 3 admin email code'], ['php/auth-handler.php', 'verify_admin_code', 'Phase 3 code check action'],
 ['account.php', 'turnstile_widget', 'Phase 3 spam check on forms'], ['account.php', 'verify_admin_code', 'Phase 3 code screen'], ['includes/helpers.php', 'security-helper.php', 'Phase 3 helper loaded'],
 ['admin/_header.php', '/admin/reports.php', 'Phase 3 admin menu'], ['admin/index.php', 'packing-slip.php', 'Phase 3 packing slip button'], ['php/order-submit.php', "ip_rate_limit('order_create'", 'Phase 3 order IP limit'],
 ['php/paystack-verify.php', 'refund_webhook', 'Phase 2 refund webhook'], ['returns.php', 'return_status_card', 'Phase 2b return tracker'], ['admin/refunds.php', 'return_assert_refundable', 'Phase 2b refund rules'], ['php/cart-api.php', 'apply_coupon_code', 'Discount codes'], ['.htaccess', 'STARR-PHASE3-BLOCK', 'Backups/SQL download block']];
foreach ($marks as [$f, $needle, $label]) {
    if (!is_file($root . '/' . $f)) { continue; }
    $has = str_contains((string) file_get_contents($root . '/' . $f), $needle);
    $add('Patches', $has ? 'ok' : 'bad', $label . ($has ? '' : ' NOT applied'), $has ? $f : $f . ' is missing this change. Re-run the apply page or send me this line.');
}

// ---- 4. database ----
$tables = ['users','password_resets','branches','delivery_zones','delivery_weight_tiers','categories','products','cart_items','orders','order_items','site_settings','coupons','coupon_redemptions','wishlist_items','return_requests','return_items','return_logistics','refunds','contact_messages','ip_rate_limits'];
$have = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$mt = array_diff($tables, $have);
foreach ($mt as $t) { $add('Database', 'bad', 'Missing table: ' . $t, 'Import the migrate-*.sql file that creates it (phase1, orders-returns-wishlist, phase2, phase2b, phase3).'); }
if (!$mt) { $add('Database', 'ok', 'All ' . count($tables) . ' tables exist'); }
if (in_array('return_requests', $have, true)) {
    $c = $pdo->query("SHOW COLUMNS FROM return_requests LIKE 'status'")->fetch();
    $okE = $c && str_contains((string) $c['Type'], 'pickup_scheduled');
    $add('Database', $okE ? 'ok' : 'bad', $okE ? 'Return statuses are up to date' : 'return_requests.status is old', $okE ? '' : 'Import migrate-phase2b.sql.');
}
$cnt = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
if (!$mt) {
    $add('Content', $cnt('SELECT COUNT(*) FROM products WHERE is_active=1') > 0 ? 'ok' : 'bad', $cnt('SELECT COUNT(*) FROM products WHERE is_active=1') . ' active products');
    $add('Content', $cnt('SELECT COUNT(*) FROM branches WHERE is_active=1') > 0 ? 'ok' : 'bad', $cnt('SELECT COUNT(*) FROM branches WHERE is_active=1') . ' active branches', 'Delivery needs at least one.');
    $add('Content', $cnt('SELECT COUNT(*) FROM delivery_zones WHERE is_active=1') > 0 ? 'ok' : 'bad', $cnt('SELECT COUNT(*) FROM delivery_zones WHERE is_active=1') . ' delivery zones');
    $sample = $cnt("SELECT COUNT(*) FROM products WHERE sku REGEXP '^(GRO|ESS|CLO|PRM)-00'");
    $add('Content', $sample ? 'warn' : 'ok', $sample ? $sample . ' sample products still in the shop' : 'No sample products left', $sample ? 'Replace with real products before launch.' : '');
    $adm = $pdo->query("SELECT email, password_hash FROM users WHERE role='admin'")->fetchAll();
    foreach ($adm as $a) {
        if (password_verify('ChangeMe!2026', (string) $a['password_hash'])) { $add('Security', 'warn', 'Admin ' . $a['email'] . ' still uses the sample password', 'Account > Change password.'); }
        if ($a['email'] === 'admin@starrsavers.co.za') { $add('Security', 'info', 'Admin email is still the sample address'); }
    }
    foreach (['cron_key' => 'Cleanup secret key', 'admin_2fa' => 'Admin email code setting'] as $k => $l) {
        $add('Settings', $cnt("SELECT COUNT(*) FROM site_settings WHERE setting_key='$k'") ? 'ok' : 'bad', $l . (setting($k) !== null ? ' exists' : ' missing'), 'Import migrate-phase3.sql.');
    }
    if ($cnt("SELECT COUNT(*) FROM site_settings WHERE setting_key='legal_reg_number'") && setting('legal_reg_number') === '2026/000000/07') { $add('Settings', 'warn', 'Company registration number is still the sample', 'Admin > Settings.'); }
    if (setting('eft_account_number') === '62000000000') { $add('Settings', 'warn', 'EFT bank account is still the sample', 'Admin > Settings > Payments.'); }
    if (setting('vat_number') === '4000000000') { $add('Settings', 'warn', 'VAT number is still the sample'); }
}

// ---- 5. config + server ----
$add('Config', 'info', 'APP_URL = ' . APP_URL, str_contains((string) APP_URL, 'localhost') ? 'Fine for local. Must be your https domain when live.' : '');
$add('Config', (str_starts_with((string) APP_SECRET, 'local-dev') || str_starts_with((string) APP_SECRET, 'change-this')) ? 'warn' : 'ok', 'APP_SECRET', 'Must be a new long random string on the live server.');
$add('Config', STARR_DEBUG ? 'bad' : 'ok', STARR_DEBUG ? 'STARR_DEBUG is ON' : 'Debug is off', 'Keep false in config/db.php.');
$add('Email', SMTP_HOST === 'smtp.example.com' || SMTP_PASS === '' ? 'warn' : 'ok', SMTP_HOST === 'smtp.example.com' || SMTP_PASS === '' ? 'Email not set up yet (placeholders)' : 'SMTP details filled in', 'See SETUP-EMAIL.txt. Receipts and password resets are NOT sent until this is done.');
$add('Payments', str_starts_with((string) PAYSTACK_SECRET_KEY, 'sk_live') ? 'ok' : 'info', str_starts_with((string) PAYSTACK_SECRET_KEY, 'sk_live') ? 'Paystack LIVE keys' : 'Paystack in TEST mode', 'Test mode is right until you launch.');
$add('Security', turnstile_enabled() ? 'ok' : 'warn', turnstile_enabled() ? 'Turnstile spam check is on' : 'Turnstile keys not added (spam check skipped)', 'See GO-LIVE-GUIDE.txt section B.');
foreach (['curl' => 'cURL (Paystack, Turnstile)', 'fileinfo' => 'fileinfo (uploads)', 'mbstring' => 'mbstring', 'openssl' => 'openssl (email TLS)'] as $x => $l) { $add('Server', extension_loaded($x) ? 'ok' : 'bad', $l . (extension_loaded($x) ? '' : ' is missing'), 'Enable it in php.ini.'); }
$add('Server', 'info', 'PHP ' . PHP_VERSION);
foreach (['uploads/pop', 'uploads/products'] as $d) { $p = $root . '/' . $d; $add('Server', is_dir($p) && is_writable($p) ? 'ok' : 'warn', $d . (is_writable($p) ? ' is writable' : ' missing or not writable')); }

// ---- 6. leftovers ----
if ($leftovers) { $add('Clean-up before launch', 'warn', count($leftovers) . ' leftover files (fine locally, DELETE from the live server)', implode(', ', $leftovers)); }
else { $add('Clean-up before launch', 'ok', 'No leftover backup / patch / SQL files'); }

$cls = ['ok' => 'paid', 'warn' => 'pending', 'bad' => 'failed', 'info' => ''];
$lab = ['ok' => 'OK', 'warn' => 'Check', 'bad' => 'Fix', 'info' => 'Note'];
$tot = ['ok' => 0, 'warn' => 0, 'bad' => 0, 'info' => 0]; foreach ($R as $r) { $tot[$r[1]]++; }
$adminNav = 'health'; $adminTitle = 'Health check';
require __DIR__ . '/_header.php';
?>
      <h1 style="margin-bottom:8px">Project health check</h1>
      <p class="text-muted" style="margin-bottom:16px">Read-only. It changes nothing. Fix every red item first; amber items matter before launch. Refresh after each fix.</p>
      <div class="stat-grid" style="margin-bottom:20px">
        <div class="stat"><div class="stat__label">Fix (red)</div><div class="stat__value" style="color:<?= $tot['bad'] ? 'var(--color-danger)' : 'inherit' ?>"><?= $tot['bad'] ?></div></div>
        <div class="stat"><div class="stat__label">Check (amber)</div><div class="stat__value"><?= $tot['warn'] ?></div></div>
        <div class="stat"><div class="stat__label">OK (green)</div><div class="stat__value"><?= $tot['ok'] ?></div></div>
        <div class="stat"><div class="stat__label">Notes</div><div class="stat__value"><?= $tot['info'] ?></div></div>
      </div>
<?php
$report = 'STARR SAVERS HEALTH REPORT ' . date('Y-m-d H:i') . "\nPHP " . PHP_VERSION . ' | Fix: ' . $tot['bad'] . '  Check: ' . $tot['warn'] . '  OK: ' . $tot['ok'] . "\n";
foreach ($R as [$s, $l, $t, $d]) { $report .= "\n[" . strtoupper($lab[$l]) . '] ' . $s . ': ' . $t . ($d !== '' ? ' - ' . $d : ''); }
?>
      <div style="margin-bottom:16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <button type="button" class="btn" id="copy-report">Copy report</button>
        <span class="text-sm text-muted" id="copy-msg" aria-live="polite"></span>
      </div>
      <textarea id="report-text" readonly aria-hidden="true" tabindex="-1" style="position:absolute;left:-9999px;top:0"><?= e($report) ?></textarea>
      <script>
      (function () {
        var btn = document.getElementById('copy-report'), msg = document.getElementById('copy-msg'), ta = document.getElementById('report-text');
        function done(ok) { msg.textContent = ok ? 'Copied. Paste it into the chat.' : 'Could not copy. Select the text manually.'; }
        btn.addEventListener('click', function () {
          if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(ta.value).then(function () { done(true); }, function () { fallback(); });
          } else { fallback(); }
        });
        function fallback() {
          try { ta.style.left = '0'; ta.select(); var ok = document.execCommand('copy'); ta.style.left = '-9999px'; done(ok); }
          catch (e) { done(false); }
        }
      })();
      </script>
<?php $by = []; foreach ($R as $r) { $by[$r[0]][] = $r; } foreach ($by as $sec => $rows): ?>
      <section class="card" style="margin-bottom:12px"><h2 style="font-size:var(--fs-lg);margin-bottom:8px"><?= e($sec) ?></h2>
<?php foreach ($rows as [$s, $l, $t, $d]): ?>
        <div style="display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-top:1px solid var(--color-border-soft)"><span class="pill pill--<?= e($cls[$l]) ?>" style="min-width:56px;text-align:center"><?= e($lab[$l]) ?></span>
          <span><strong class="text-sm"><?= e($t) ?></strong><?= $d !== '' ? '<br><span class="text-xs text-muted" style="word-break:break-word">' . e($d) . '</span>' : '' ?></span></div>
<?php endforeach; ?></section>
<?php endforeach; ?>
<?php require __DIR__ . '/_footer.php'; ?>
