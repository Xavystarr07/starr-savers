<?php
declare(strict_types=1);

/**
 * Starr Savers — /admin/site-tests.php   (NEW FILE — goes in the admin folder)
 * ---------------------------------------------------------------------------
 * "Bot tester": runs the whole 10-minute test route by itself and prints a report.
 *   - A GUEST bot (own cookies) browses, builds a cart, places an EFT order, uploads proof of payment,
 *     starts a return and cancels a second order — all through real HTTP requests to your own site.
 *   - An ADMIN bot re-uses YOUR current admin login (server-side only) to confirm payment, pack, collect,
 *     approve the return, receive the goods, refund, and open every admin page + search box.
 *   - SECURITY bots check a visitor cannot reach admin or config files, spam-style requests are rejected, etc.
 * Test data is labelled "ZZ TEST BOT". If every step passes it deletes itself; otherwise it is kept so you can
 * look at it, and the "Delete test data" button removes it.
 * Emails: the test customer is YOUR admin email, so expect about 6 emails per run (order, return, cancel).
 * Needs: APP_URL in config/app.local.php to be the address that works in your browser (http://localhost:8081).
 */

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../php/refund-helper.php';
require_once __DIR__ . '/../php/returns-helper.php';

start_session();
$admin = require_admin();
$pdo = db();

const BOT_NAME   = 'ZZ TEST BOT';
const BOT_COUPON = 'ZZBOT10';

// ---------------------------------------------------------------------------
// Helpers (all prefixed bot_ so they never clash with other files)
// ---------------------------------------------------------------------------

/** One HTTP request to our own site. Options: jar (cookie file), sid (admin session id), body, headers, follow. */
function bot_http(string $method, string $path, array $o = []): array
{
    $ch = curl_init(rtrim((string) APP_URL, '/') . $path);
    $headers = $o['headers'] ?? [];
    $headers[] = 'Accept: application/json, text/html';
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60,
             CURLOPT_FOLLOWLOCATION => !empty($o['follow']), CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => $headers];
    if ($method === 'POST') { $opts[CURLOPT_POST] = true; $opts[CURLOPT_POSTFIELDS] = $o['body'] ?? ''; }   // POST (not CUSTOMREQUEST) so redirects turn into GET
    if (!empty($o['jar'])) { $opts[CURLOPT_COOKIEFILE] = $o['jar']; $opts[CURLOPT_COOKIEJAR] = $o['jar']; }
    if (!empty($o['sid'])) { $opts[CURLOPT_COOKIE] = 'starr_sid=' . $o['sid']; }
    curl_setopt_array($ch, $opts);
    $raw   = curl_exec($ch);
    $err   = curl_error($ch);
    $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($raw === false) { return ['code' => 0, 'head' => '', 'body' => '', 'ctype' => '', 'loc' => '', 'err' => $err, 'json' => null]; }
    $head = substr((string) $raw, 0, $hsize);
    $body = substr((string) $raw, $hsize);
    $loc  = preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : '';
    $json = json_decode($body, true);
    return ['code' => $code, 'head' => $head, 'body' => $body, 'ctype' => $ctype, 'loc' => $loc, 'err' => $err, 'json' => is_array($json) ? $json : null];
}

/** Reads the green/red flash message out of a page: ['success'|'error'|'', 'text']. */
function bot_flash(string $html): array
{
    if (preg_match('/class="alert alert--(success|error)"[^>]*>(.*?)<\/div>/s', $html, $m)) {
        return [$m[1], trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES, 'UTF-8')))];
    }
    return ['', ''];
}

/** True when the page text contains a PHP / SQL error message. */
function bot_has_error(string $body): bool
{
    return (bool) preg_match('/(Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught|SQLSTATE)/i', $body);
}

/** Deletes everything the bots created (orders, returns, refunds, proof files, test coupon). Stock is put back for unfinished orders. */
function bot_cleanup(PDO $pdo): string
{
    $pdo->prepare('DELETE FROM coupons WHERE code = :c')->execute([':c' => BOT_COUPON]);
    $s = $pdo->prepare('SELECT id, status, pop_file_path FROM orders WHERE customer_name = :n');
    $s->execute([':n' => BOT_NAME]);
    $orders = $s->fetchAll();
    if (!$orders) { return 'No test orders found. Nothing to delete.'; }
    $files = [];
    $pdo->beginTransaction();
    try {
        foreach ($orders as $o) {
            $id = (int) $o['id'];
            if (in_array($o['status'], ['pending', 'confirmed', 'packing', 'ready_for_collection'], true)) { restock_order($id); }   // unfinished orders still hold stock
            if (!empty($o['pop_file_path'])) { $files[] = (string) $o['pop_file_path']; }
            $r = $pdo->prepare('SELECT id FROM return_requests WHERE order_id = :o');
            $r->execute([':o' => $id]);
            foreach ($r->fetchAll(PDO::FETCH_COLUMN) as $rid) {
                $pdo->prepare('DELETE FROM return_logistics WHERE return_id = :r')->execute([':r' => $rid]);
                $pdo->prepare('DELETE FROM return_items WHERE return_id = :r')->execute([':r' => $rid]);
            }
            foreach (['refunds', 'return_requests', 'coupon_redemptions', 'order_items'] as $t) {
                $pdo->prepare("DELETE FROM $t WHERE order_id = :o")->execute([':o' => $id]);
            }
            $pdo->prepare('DELETE FROM orders WHERE id = :o')->execute([':o' => $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        return 'Could not delete test data: ' . $e->getMessage();
    }
    foreach ($files as $f) { if (str_starts_with($f, 'uploads/pop/')) { @unlink(STARR_ROOT . '/' . $f); } }
    return count($orders) . ' test order(s) deleted (with their returns, refunds and proof files).';
}

// ---------------------------------------------------------------------------
// Handle the buttons
// ---------------------------------------------------------------------------
$R = [];            // results: [group, name, pass|fail|warn, detail]
$ran = false; $note = ''; $secs = 0.0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_verify()) {
        $note = 'Your session expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'cleanup') {
        $note = bot_cleanup($pdo);
    } elseif (($_POST['action'] ?? '') === 'run') {
        $ran = true;
        $t0 = microtime(true);
        @set_time_limit(300);
        $doCancel = !empty($_POST['cancel_test']);

        // The admin bot re-uses THIS admin session. Release the session lock first or the bot would wait forever.
        $sid  = session_id();
        $csrf = csrf_token();
        session_write_close();

        $rec = function (string $g, string $n, string $s, string $d = '') use (&$R): void { $R[] = [$g, $n, $s, $d]; };
        $chk = function (string $g, string $n, bool $ok, string $d = '', string $failAs = 'fail') use (&$R): void { $R[] = [$g, $n, $ok ? 'pass' : $failAs, $d]; };
        $near  = static fn ($a, $b): bool => abs((float) $a - (float) $b) < 0.011;
        $stock = function (int $id) use ($pdo): int { $s = $pdo->prepare('SELECT stock_qty FROM products WHERE id = :i'); $s->execute([':i' => $id]); return (int) $s->fetchColumn(); };
        $row   = function (string $sql, array $p) use ($pdo): array { $s = $pdo->prepare($sql); $s->execute($p); $r = $s->fetch(); return is_array($r) ? $r : []; };

        // Admin POST helper: sends the form with the admin's CSRF token, follows the redirect, reads the flash message.
        $adm = function (string $path, array $f) use ($sid, $csrf): array {
            $f['csrf_token'] = $csrf;
            $r = bot_http('POST', $path, ['sid' => $sid, 'body' => http_build_query($f), 'follow' => true, 'headers' => ['Content-Type: application/x-www-form-urlencoded']]);
            [$r['ft'], $r['fm']] = bot_flash($r['body']);
            return $r;
        };
        // JSON POST helper for the guest bot.
        $jpost = function (string $path, array $payload, string $jar, string $tok) {
            return bot_http('POST', $path, ['jar' => $jar, 'body' => json_encode($payload),
                'headers' => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok, 'X-Requested-With: XMLHttpRequest']]);
        };

        $jar = tempnam(sys_get_temp_dir(), 'sbot');
        $g   = bot_http('GET', '/php/auth-handler.php?action=csrf', ['jar' => $jar]);
        $gcsrf = (string) ($g['json']['csrf'] ?? '');
        if ($gcsrf === '') { $rec('Setup', 'Bot can reach your site at ' . APP_URL, 'fail', 'HTTP ' . $g['code'] . ' ' . $g['err'] . ' — APP_URL in config/app.local.php must be http://localhost:8081'); }

        // Pick two test products (active, in stock, no sizes).
        $prods = $pdo->query("SELECT * FROM products WHERE is_active = 1 AND stock_qty >= 5 AND (sizes IS NULL OR sizes = '') ORDER BY is_flash_deal ASC, id ASC LIMIT 2")->fetchAll();
        $branch = collection_quote(null);
        $ok0 = $gcsrf !== '' && count($prods) === 2 && !empty($branch['available']);
        if ($gcsrf !== '' && !$ok0) { $rec('Setup', 'Need 2 active in-stock products without sizes, and one branch with collection', 'fail', 'Add products / enable collection on a branch.'); }

        if ($ok0) {
            $p0 = (int) $prods[0]['id']; $p1 = (int) $prods[1]['id'];
            $snap0 = $stock($p0); $snap1 = $stock($p1);                                    // stock before, to prove it comes back
            [$pr0] = effective_price($prods[0]); [$pr1] = effective_price($prods[1]);
            $sub = round($pr0 * 2 + $pr1 * 1, 2);
            $lines = [['id' => $p0, 'size' => '', 'qty' => 2], ['id' => $p1, 'size' => '', 'qty' => 1]];
            $branchId = (int) $branch['branch']['id'];
            $email = (string) $admin['email'];
            $vatRate = (float) setting('vat_rate', '15');

            // ============ 1. PAGES (guest) ============
            try {
                $pages = [['/index.php', 'Shop home'], ['/product.php?slug=' . rawurlencode((string) $prods[0]['slug']), 'Product page'], ['/cart.php', 'Cart page'],
                    ['/checkout.php', 'Checkout page'], ['/faq.php', 'FAQ'], ['/contact.php', 'Contact'], ['/legal.php', 'Legal page'], ['/account.php', 'Customer login page'],
                    ['/wishlist.php', 'Wishlist page'], ['/sitemap.php', 'Sitemap'], ['/robots.txt', 'robots.txt'], ['/admin/login.php', 'Admin login page']];
                foreach ($pages as [$path, $label]) {
                    $r = bot_http('GET', $path, ['jar' => $jar]);
                    $bad = bot_has_error($r['body']);
                    $chk('Pages', $label, $r['code'] === 200 && !$bad, 'HTTP ' . $r['code'] . ($bad ? ' + error text on the page' : '') . ($r['err'] !== '' ? ' ' . $r['err'] : ''));
                }
                $r = bot_http('GET', '/robots.txt');
                $chk('Pages', 'robots.txt has your real domain in the Sitemap line', !str_contains($r['body'], 'YOUR-DOMAIN'), 'Replace YOUR-DOMAIN before launch.', 'warn');
            } catch (Throwable $e) { $rec('Pages', 'Runner error', 'fail', $e->getMessage()); }

            // ============ 2. SECURITY ============
            try {
                foreach (['/admin/index.php', '/admin/products.php', '/admin/settings.php', '/admin/export.php?type=customers', '/admin/health.php', '/admin/site-tests.php'] as $p) {
                    $r = bot_http('GET', $p);   // no cookies at all = a stranger
                    $ok = in_array($r['code'], [301, 302, 303], true) && (stripos($r['loc'], 'login') !== false || stripos($r['loc'], 'admin=1') !== false);
                    $chk('Security', 'Stranger is blocked from ' . $p, $ok, 'HTTP ' . $r['code'] . ' Location: ' . $r['loc']);
                }
                $r = bot_http('GET', '/admin/pop.php?id=1');
                $chk('Security', 'Stranger cannot view proofs of payment', $r['code'] === 403, 'HTTP ' . $r['code']);
                foreach (['/config/db.php', '/config/app.local.php', '/config/db.local.php', '/uploads/pop/', '/.htaccess'] as $p) {
                    $r = bot_http('GET', $p);
                    $chk('Security', 'Private path is closed: ' . $p, in_array($r['code'], [403, 404], true), 'HTTP ' . $r['code'] . ' (should be 403)');
                }
                $r = bot_http('GET', '/cron-cleanup.php');
                $chk('Security', 'Cleanup page refuses a missing key', $r['code'] === 403, 'HTTP ' . $r['code']);
                $r = bot_http('GET', '/cron-cleanup.php?key=WRONGKEY123');
                $chk('Security', 'Cleanup page refuses a wrong key', $r['code'] === 403, 'HTTP ' . $r['code']);
                $r = bot_http('POST', '/php/auth-handler.php', ['body' => http_build_query(['action' => 'login', 'email' => 'x@example.com', 'password' => 'x'])]);
                $chk('Security', 'Login without a security token is rejected', $r['code'] === 419, 'HTTP ' . $r['code'] . ' (should be 419)');
                $r = bot_http('GET', '/index.php?q=' . rawurlencode('"><script>alert(1)</script>'));
                $chk('Security', 'Script typed into search is not echoed back', !str_contains($r['body'], '<script>alert(1)</script>'), 'Raw script tag appeared in the page.');
                $r = bot_http('GET', '/index.php?q=' . rawurlencode("' OR 1=1 --") . '&cat=' . rawurlencode("' OR '1'='1"));
                $chk('Security', 'SQL-style text in the shop URL causes no error', $r['code'] === 200 && !bot_has_error($r['body']), 'HTTP ' . $r['code']);
                $r = bot_http('GET', '/product.php?slug=' . rawurlencode("' OR 1=1 --"));
                $chk('Security', 'SQL-style text in a product link is handled', in_array($r['code'], [200, 404], true) && !bot_has_error($r['body']), 'HTTP ' . $r['code']);
                $r = bot_http('GET', '/index.php');
                $chk('Security', 'Login cookie is HttpOnly', stripos($r['head'], 'HttpOnly') !== false, 'Cookie flags missing.');
                $chk('Security', 'Site is on HTTPS', str_starts_with((string) APP_URL, 'https://'), 'Fine locally. Must be https when live.', 'warn');
            } catch (Throwable $e) { $rec('Security', 'Runner error', 'fail', $e->getMessage()); }

            // ============ 3. CART, PRICES, DELIVERY, DISCOUNTS ============
            try {
                $tamper = [['id' => $p0, 'size' => '', 'qty' => 2, 'price' => 0.01], ['id' => $p1, 'size' => '', 'qty' => 1, 'price' => 0.01]];
                $r = $jpost('/php/cart-api.php?action=hydrate', ['lines' => $tamper], $jar, $gcsrf);
                $chk('Cart', 'Server ignores a tampered price from the browser', !empty($r['json']['ok']) && $near($r['json']['subtotal'] ?? -1, $sub), 'Expected ' . $sub . ', got ' . ($r['json']['subtotal'] ?? 'nothing'));
                $r = $jpost('/php/cart-api.php?action=hydrate', ['lines' => [['id' => $p0, 'size' => '', 'qty' => 99]]], $jar, $gcsrf);
                $expQ = min(99, $stock($p0));
                $chk('Cart', 'Quantity above stock is reduced', (int) ($r['json']['lines'][0]['qty'] ?? -1) === $expQ, 'Expected ' . $expQ . ', got ' . ($r['json']['lines'][0]['qty'] ?? 'none'));
                $r = $jpost('/php/cart-api.php?action=hydrate', ['lines' => [['id' => 99999999, 'size' => '', 'qty' => 1]]], $jar, $gcsrf);
                $chk('Cart', 'Unknown product is removed', !empty($r['json']['issues']) && empty($r['json']['lines']), 'Unknown id was accepted.');
                $r = $jpost('/php/cart-api.php?action=quote', ['lines' => $lines, 'mode' => 'collect', 'branch_id' => $branchId], $jar, $gcsrf);
                $chk('Cart', 'Collection quote: free, total = items', !empty($r['json']['ok']) && !empty($r['json']['delivery']['available']) && $near($r['json']['totals']['total'] ?? -1, $sub), 'Got ' . json_encode($r['json']['totals'] ?? null));
                $r = $jpost('/php/cart-api.php?action=quote', ['lines' => $lines, 'mode' => 'delivery', 'lat' => -29.8586, 'lng' => 31.0218], $jar, $gcsrf);
                $d = $r['json']['delivery'] ?? [];
                $chk('Cart', 'Delivery quote for central Durban', !empty($d['available']), 'Not deliverable: ' . ($d['message'] ?? 'no reply') . ' (check branch coordinates / zones)', 'warn');
                if (!empty($d['available'])) { $rec('Cart', 'Delivery chosen', 'pass', ($d['method'] ?? '?') . ', fee R' . ($d['fee'] ?? '?') . ', ' . ($d['distance_km'] ?? '?') . ' km from ' . ($d['branch']['name'] ?? '?')); }
                $r = $jpost('/php/cart-api.php?action=quote', ['lines' => $lines, 'mode' => 'delivery', 'lat' => -33.9249, 'lng' => 18.4241], $jar, $gcsrf);
                $chk('Cart', 'Far-away address (Cape Town) is refused', empty($r['json']['delivery']['available']), 'Cape Town was accepted for delivery.', 'warn');
                // temporary 10% discount code
                $pdo->prepare('DELETE FROM coupons WHERE code = :c')->execute([':c' => BOT_COUPON]);
                $pdo->prepare("INSERT INTO coupons (code, type, value, min_subtotal, max_uses, starts_at, expires_at, is_active) VALUES (:c, 'percent', 10, 0, NULL, NULL, NULL, 1)")->execute([':c' => BOT_COUPON]);
                $r = $jpost('/php/cart-api.php?action=quote', ['lines' => $lines, 'mode' => 'collect', 'branch_id' => $branchId, 'coupon' => BOT_COUPON], $jar, $gcsrf);
                $disc = round($sub * 0.10, 2);
                $chk('Cart', 'Discount code takes 10% off', !empty($r['json']['coupon']['ok']) && $near($r['json']['totals']['discount'] ?? -1, $disc) && $near($r['json']['totals']['total'] ?? -1, $sub - $disc), 'Coupon reply: ' . json_encode($r['json']['coupon'] ?? null));
                $r = $jpost('/php/cart-api.php?action=quote', ['lines' => $lines, 'mode' => 'collect', 'branch_id' => $branchId, 'coupon' => 'NOPE-CODE'], $jar, $gcsrf);
                $chk('Cart', 'Wrong discount code is refused', isset($r['json']['coupon']['ok']) && $r['json']['coupon']['ok'] === false, 'Bad code was accepted.');
                $pdo->prepare('DELETE FROM coupons WHERE code = :c')->execute([':c' => BOT_COUPON]);
                $r = $jpost('/php/wishlist-api.php?action=products', ['ids' => [$p0]], $jar, $gcsrf);
                $chk('Cart', 'Wishlist returns the product card', !empty($r['json']['ok']) && str_contains((string) ($r['json']['html'] ?? ''), 'product-card'), 'HTTP ' . $r['code']);
            } catch (Throwable $e) { $rec('Cart', 'Runner error', 'fail', $e->getMessage()); }

            // ============ 4. PLACE AN ORDER (guest, EFT, collect) ============
            $oid = 0; $on = ''; $tok = '';
            $mkOrder = function (array $ls) use ($jar, $gcsrf, $email, $branchId) {
                return bot_http('POST', '/php/order-submit.php?action=create', ['jar' => $jar, 'headers' => ['X-CSRF-Token: ' . $gcsrf, 'X-Requested-With: XMLHttpRequest'],
                    'body' => ['full_name' => BOT_NAME, 'email' => $email, 'phone' => '0821234567', 'accept_terms' => '1', 'payment_method' => 'eft',
                               'delivery_mode' => 'collect', 'branch_id' => (string) $branchId, 'lines' => json_encode($ls), 'csrf_token' => $gcsrf]]);
            };
            try {
                $r = $mkOrder($lines);
                $oj = $r['json'] ?? [];
                if (empty($oj['ok']) || empty($oj['order_number'])) {
                    $rec('Order', 'Guest places an EFT order for collection', 'fail', 'HTTP ' . $r['code'] . ': ' . ($oj['error'] ?? substr(strip_tags($r['body']), 0, 200)));
                } else {
                    $on = (string) $oj['order_number']; $tok = (string) ($oj['token'] ?? '');
                    $o = $row('SELECT * FROM orders WHERE order_number = :n', [':n' => $on]);
                    $oid = (int) ($o['id'] ?? 0);
                    $rec('Order', 'Guest places an EFT order for collection', 'pass', 'Order ' . $on);
                    $chk('Order', 'Order link token is correct', $tok === order_token($on), 'Token mismatch.');
                    $chk('Order', 'Saved as pending / unpaid / EFT / collect', ($o['status'] ?? '') === 'pending' && ($o['payment_status'] ?? '') === 'pending' && ($o['payment_method'] ?? '') === 'eft' && ($o['delivery_method'] ?? '') === 'collect', json_encode([$o['status'] ?? null, $o['payment_status'] ?? null, $o['delivery_method'] ?? null]));
                    $chk('Order', 'Total is correct (items, no delivery)', $near($o['total'] ?? -1, $sub), 'Expected ' . $sub . ', saved ' . ($o['total'] ?? '?'));
                    $chk('Order', 'VAT is correct', $near($o['vat_amount'] ?? -1, round($sub * $vatRate / (100 + $vatRate), 2)), 'Saved ' . ($o['vat_amount'] ?? '?'));
                    $chk('Order', 'Stock was reserved', $stock($p0) === $snap0 - 2 && $stock($p1) === $snap1 - 1, 'Stock now ' . $stock($p0) . ' / ' . $stock($p1) . ' (was ' . $snap0 . ' / ' . $snap1 . ')');
                    $c = $row('SELECT COUNT(*) AS n FROM order_items WHERE order_id = :o', [':o' => $oid]);
                    $chk('Order', 'Order lines saved', (int) ($c['n'] ?? 0) === 2, 'Found ' . ($c['n'] ?? 0));

                    $r = bot_http('GET', '/account.php?order=' . rawurlencode($on) . '&t=' . $tok, ['jar' => $jar]);
                    $chk('Order', 'Guest opens the order with the right link', $r['code'] === 200 && str_contains($r['body'], $on) && !bot_has_error($r['body']), 'HTTP ' . $r['code']);
                    $r = bot_http('GET', '/account.php?order=' . rawurlencode($on) . '&t=WRONGTOKEN');
                    $chk('Order', 'Wrong link is refused', str_contains($r['body'], 'find that order') && !str_contains($r['body'], $on), 'Order was shown with a bad token!');
                    $r = bot_http('GET', '/account.php?order=' . rawurlencode($on));
                    $chk('Order', 'No link, no order', str_contains($r['body'], 'find that order') && !str_contains($r['body'], $on), 'Order was shown without a token!');

                    // proof of payment: a fake text file must be refused, a real PNG accepted
                    $bad = tempnam(sys_get_temp_dir(), 'sbad'); file_put_contents($bad, 'this is not an image or pdf');
                    $png = tempnam(sys_get_temp_dir(), 'spng'); file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
                    $up = function (string $file, string $mime, string $name) use ($jar, $gcsrf, $on, $tok) {
                        return bot_http('POST', '/php/order-submit.php?action=upload_pop', ['jar' => $jar, 'headers' => ['X-CSRF-Token: ' . $gcsrf, 'X-Requested-With: XMLHttpRequest'],
                            'body' => ['order_number' => $on, 'token' => $tok, 'csrf_token' => $gcsrf, 'pop' => new CURLFile($file, $mime, $name)]]);
                    };
                    $r = $up($bad, 'application/pdf', 'fake.pdf');
                    $chk('Order', 'Fake proof of payment (text file) is refused', $r['code'] === 422 && empty($r['json']['ok']), 'HTTP ' . $r['code']);
                    $r = $up($png, 'image/png', 'proof.png');
                    $chk('Order', 'Real proof of payment is accepted', !empty($r['json']['ok']), 'HTTP ' . $r['code'] . ' ' . ($r['json']['error'] ?? ''));
                    $o = $row('SELECT pop_file_path, payment_status FROM orders WHERE id = :i', [':i' => $oid]);
                    $chk('Order', 'Proof saved; order now "awaiting verification"', !empty($o['pop_file_path']) && is_file(STARR_ROOT . '/' . $o['pop_file_path']) && ($o['payment_status'] ?? '') === 'awaiting_verification', json_encode($o));
                    if (!empty($o['pop_file_path'])) {
                        $r = bot_http('GET', '/' . $o['pop_file_path']);
                        $chk('Security', 'Proof file cannot be opened from the web', in_array($r['code'], [403, 404], true), 'HTTP ' . $r['code'] . ' — bank details would be public!');
                    }
                    @unlink($bad); @unlink($png);
                }
            } catch (Throwable $e) { $rec('Order', 'Runner error', 'fail', $e->getMessage()); }

            // ============ 5. ADMIN BOT ============
            if ($oid > 0) {
                try {
                    $A = function (string $path) use ($sid) { return bot_http('GET', $path, ['sid' => $sid]); };
                    $r = $A('/admin/pop.php?id=' . $oid);
                    $chk('Admin', 'Admin can view the proof of payment', $r['code'] === 200 && str_contains($r['ctype'], 'image/png'), 'HTTP ' . $r['code'] . ' ' . $r['ctype']);
                    $r = $A('/admin/index.php?order=' . $oid);
                    $chk('Admin', 'Order page opens', $r['code'] === 200 && str_contains($r['body'], $on) && !bot_has_error($r['body']), 'HTTP ' . $r['code']);

                    // every admin page + the search boxes (this is where the old ":q used 4 times" bug would show)
                    foreach (['/admin/index.php?q=ZZ+TEST' => 'Orders search', '/admin/index.php?s=verify' => 'Orders: to verify tab', '/admin/products.php' => 'Products',
                              '/admin/products.php?q=a' => 'Products search', '/admin/products.php?stock=low' => 'Products low stock', '/admin/categories.php' => 'Categories',
                              '/admin/coupons.php' => 'Discounts', '/admin/returns.php' => 'Returns', '/admin/refunds.php' => 'Refunds', '/admin/messages.php' => 'Messages',
                              '/admin/reports.php' => 'Reports', '/admin/customers.php' => 'Customers', '/admin/customers.php?q=a' => 'Customers search', '/admin/settings.php' => 'Settings',
                              '/admin/settings.php?tab=branches' => 'Settings: branches', '/admin/settings.php?tab=zones' => 'Settings: delivery fees', '/admin/health.php' => 'Health'] as $p => $label) {
                        $r = $A($p);
                        $chk('Admin pages', $label, $r['code'] === 200 && !bot_has_error($r['body']), 'HTTP ' . $r['code'] . (bot_has_error($r['body']) ? ' + error text' : ''));
                    }
                    $r = $A('/admin/index.php?q=ZZ+TEST');
                    $chk('Admin pages', 'Orders search finds the test order', str_contains($r['body'], $on), 'Search did not list ' . $on);

                    $a = $adm('/admin/index.php', ['action' => 'confirm_payment', 'order_id' => $oid]);
                    $o = $row('SELECT status, payment_status FROM orders WHERE id = :i', [':i' => $oid]);
                    $chk('Admin', 'Confirm EFT payment', $a['ft'] === 'success' && $o['payment_status'] === 'paid' && $o['status'] === 'confirmed', $a['fm'] . ' | ' . json_encode($o));
                    $a = $adm('/admin/index.php', ['action' => 'set_status', 'order_id' => $oid, 'status' => 'out_for_delivery']);
                    $chk('Admin', 'Collection order refuses "out for delivery"', $a['ft'] === 'error', 'Wrong status was accepted: ' . $a['fm']);
                    foreach (['packing', 'ready_for_collection', 'collected'] as $st) {
                        $a = $adm('/admin/index.php', ['action' => 'set_status', 'order_id' => $oid, 'status' => $st]);
                        $o = $row('SELECT status FROM orders WHERE id = :i', [':i' => $oid]);
                        $chk('Admin', 'Status -> ' . $st, $a['ft'] === 'success' && ($o['status'] ?? '') === $st, $a['fm']);
                    }
                    $r = $A('/admin/packing-slip.php?id=' . $oid);
                    $chk('Admin', 'Packing slip prints', $r['code'] === 200 && str_contains($r['body'], 'PACKING SLIP') && str_contains($r['body'], $on), 'HTTP ' . $r['code']);
                    foreach (['orders', 'customers', 'sales'] as $ty) {
                        $r = $A('/admin/export.php?type=' . $ty);
                        $chk('Admin', 'CSV export: ' . $ty, $r['code'] === 200 && str_contains($r['ctype'], 'text/csv') && ($ty !== 'orders' || str_contains($r['body'], $on)), 'HTTP ' . $r['code'] . ' ' . $r['ctype']);
                    }
                } catch (Throwable $e) { $rec('Admin', 'Runner error', 'fail', $e->getMessage()); }

                // ============ 6. RETURN -> REFUND ============
                try {
                    $its = $pdo->prepare('SELECT id, quantity FROM order_items WHERE order_id = :o'); $its->execute([':o' => $oid]); $its = $its->fetchAll();
                    $pick = []; $qty = [];
                    foreach ($its as $it) { $pick[(int) $it['id']] = '1'; $qty[(int) $it['id']] = (string) (int) $it['quantity']; }
                    $retBody = http_build_query(['order_number' => $on, 't' => $tok, 'reason' => 'faulty', 'notes' => 'ZZ bot return', 'pick' => $pick, 'qty' => $qty, 'csrf_token' => $gcsrf]);
                    $mkRet = function () use ($jar, $retBody) { return bot_http('POST', '/returns.php', ['jar' => $jar, 'body' => $retBody, 'follow' => true, 'headers' => ['Content-Type: application/x-www-form-urlencoded']]); };
                    $r = $mkRet();
                    [$ft, $fm] = bot_flash($r['body']);
                    $rr = $row('SELECT * FROM return_requests WHERE order_id = :o', [':o' => $oid]);
                    $rid = (int) ($rr['id'] ?? 0);
                    $chk('Return', 'Customer sends a return request', $ft === 'success' && $rid > 0 && ($rr['status'] ?? '') === 'requested', $fm);
                    if ($rid > 0) {
                        $r = $mkRet(); [$ft, $fm] = bot_flash($r['body']);
                        $chk('Return', 'Same items cannot be returned twice', $ft === 'error', 'Second return was accepted: ' . $fm);

                        $a = $adm('/admin/returns.php', ['action' => 'approve', 'id' => $rid]);
                        $chk('Return', 'Admin approves', $a['ft'] === 'success', $a['fm']);
                        $a = $adm('/admin/returns.php', ['action' => 'schedule', 'id' => $rid, 'pickup_method' => 'dropoff', 'pickup_at' => date('Y-m-d\TH:i', strtotime('+1 day')), 'pickup_note' => 'ZZ bot']);
                        $chk('Return', 'Admin books drop-off', $a['ft'] === 'success', $a['fm']);
                        $a = $adm('/admin/returns.php', ['action' => 'collected', 'id' => $rid, 'collected_by' => 'ZZ Bot Driver']);
                        $chk('Return', 'Admin marks collected', $a['ft'] === 'success', $a['fm']);
                        $a = $adm('/admin/returns.php', ['action' => 'received', 'id' => $rid, 'received_by' => 'ZZ Bot', 'condition_status' => 'good', 'condition_note' => '']);
                        $chk('Return', 'Admin records goods received (good)', $a['ft'] === 'success', $a['fm']);
                        $a = $adm('/admin/returns.php', ['action' => 'decide', 'id' => $rid, 'outcome' => 'full_refund', 'restock' => '1', 'outcome_note' => '']);
                        $chk('Return', 'Admin decides full refund + restock', $a['ft'] === 'success', $a['fm']);
                        $val = return_value($rid);
                        $a = $adm('/admin/refunds.php', ['action' => 'create', 'order_id' => $oid, 'return_id' => $rid, 'amount' => number_format($val, 2, '.', ''), 'reason' => 'ZZ bot refund', 'customer_note' => '']);
                        $rf = $row('SELECT * FROM refunds WHERE order_id = :o', [':o' => $oid]);
                        $chk('Refund', 'Admin creates the EFT refund', $a['ft'] === 'success' && ($rf['status'] ?? '') === 'processing' && $near($rf['amount'] ?? -1, $val), $a['fm'] . ' | ' . json_encode([$rf['status'] ?? null, $rf['amount'] ?? null]));
                        $a = $adm('/admin/refunds.php', ['action' => 'create', 'order_id' => $oid, 'amount' => '5.00', 'reason' => 'ZZ bot over-refund']);
                        $o = $row('SELECT status, payment_status FROM orders WHERE id = :i', [':i' => $oid]);
                        if (!empty($rf['id'])) {
                            $a = $adm('/admin/refunds.php', ['action' => 'mark_paid', 'id' => (int) $rf['id'], 'bank_reference' => 'ZZ-BOT-REF']);
                            $rf = $row('SELECT * FROM refunds WHERE id = :i', [':i' => $rf['id']]);
                            $o = $row('SELECT status, payment_status FROM orders WHERE id = :i', [':i' => $oid]);
                            $rr = $row('SELECT status FROM return_requests WHERE id = :i', [':i' => $rid]);
                            $chk('Refund', 'Refund marked paid back', ($rf['status'] ?? '') === 'processed', $a['fm']);
                            $chk('Refund', 'Order becomes "refunded"', ($o['status'] ?? '') === 'refunded' && ($o['payment_status'] ?? '') === 'refunded', json_encode($o));
                            $chk('Return', 'Return closes as "refunded"', ($rr['status'] ?? '') === 'refunded', json_encode($rr));
                            $a = $adm('/admin/refunds.php', ['action' => 'create', 'order_id' => $oid, 'amount' => '5.00', 'reason' => 'ZZ bot second refund']);
                            $chk('Refund', 'Refunding an already-refunded order is blocked', $a['ft'] === 'error', 'Second refund went through: ' . $a['fm']);
                            $chk('Refund', 'Stock came back after the return', $stock($p0) === $snap0 && $stock($p1) === $snap1, 'Stock ' . $stock($p0) . ' / ' . $stock($p1) . ' should be ' . $snap0 . ' / ' . $snap1);
                            $r = bot_http('GET', '/returns.php?order=' . rawurlencode($on) . '&t=' . $tok);
                            $chk('Return', 'Customer tracker says refund completed', str_contains($r['body'], 'Your refund has been completed'), 'Tracker text not found.');
                            $r = bot_http('GET', '/refund-slip.php?r=' . rawurlencode((string) $rf['refund_number']) . '&t=' . $tok);
                            $chk('Refund', 'Refund slip opens with the link', $r['code'] === 200 && str_contains($r['body'], 'REFUND SLIP'), 'HTTP ' . $r['code']);
                            $r = bot_http('GET', '/refund-slip.php?r=' . rawurlencode((string) $rf['refund_number']));
                            $chk('Security', 'Refund slip is hidden without the link', $r['code'] === 404, 'HTTP ' . $r['code']);
                        }
                    }
                } catch (Throwable $e) { $rec('Return', 'Runner error', 'fail', $e->getMessage()); }
            }

            // ============ 7. CUSTOMER CANCELS HIS OWN ORDER ============
            if ($doCancel) {
                try {
                    $before = $stock($p0);
                    $r = $mkOrder([['id' => $p0, 'size' => '', 'qty' => 1]]);
                    $oj = $r['json'] ?? [];
                    if (empty($oj['ok'])) { $rec('Cancel', 'Place a second order', 'fail', 'HTTP ' . $r['code'] . ' ' . ($oj['error'] ?? '')); }
                    else {
                        $on2 = (string) $oj['order_number']; $tok2 = (string) ($oj['token'] ?? '');
                        $chk('Cancel', 'Second order reserved stock', $stock($p0) === $before - 2, 'Stock ' . $stock($p0) . ' expected ' . ($before - 2));
                        $r = bot_http('POST', '/php/order-cancel.php', ['jar' => $jar, 'follow' => true, 'headers' => ['Content-Type: application/x-www-form-urlencoded'],
                            'body' => http_build_query(['order_number' => $on2, 't' => $tok2, 'csrf_token' => $gcsrf])]);
                        [$ft, $fm] = bot_flash($r['body']);
                        $o2 = $row('SELECT status FROM orders WHERE order_number = :n', [':n' => $on2]);
                        $chk('Cancel', 'Customer cancels before packing', $ft === 'success' && ($o2['status'] ?? '') === 'cancelled', $fm);
                        $chk('Cancel', 'Cancelled order put its stock back', $stock($p0) === $before, 'Stock ' . $stock($p0) . ' expected ' . $before);
                    }
                } catch (Throwable $e) { $rec('Cancel', 'Runner error', 'fail', $e->getMessage()); }
            }

            // ============ 8. HOUSEKEEPING ============
            try {
                $key = (string) setting('cron_key', '');
                $r = bot_http('GET', '/cron-cleanup.php?key=' . rawurlencode($key));
                $chk('Housekeeping', 'Cleanup page runs with the real key', $key !== '' && $r['code'] === 200 && str_starts_with(trim($r['body']), 'OK'), 'HTTP ' . $r['code'] . ' ' . substr($r['body'], 0, 60));
                $chk('Housekeeping', 'Final stock matches the start (nothing leaked)', $stock($p0) === $snap0 && $stock($p1) === $snap1, 'Stock ' . $stock($p0) . ' / ' . $stock($p1) . ' vs ' . $snap0 . ' / ' . $snap1);
            } catch (Throwable $e) { $rec('Housekeeping', 'Runner error', 'fail', $e->getMessage()); }

            $anyFail = false; foreach ($R as $x) { if ($x[2] === 'fail') { $anyFail = true; } }
            if (!$anyFail) { $rec('Housekeeping', 'Test data removed', 'pass', bot_cleanup($pdo)); }
            else { $rec('Housekeeping', 'Test data KEPT so you can inspect it', 'warn', 'Press "Delete test data" when finished.'); }
        }
        @unlink($jar);
        $secs = microtime(true) - $t0;
    }
}

// ---------------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------------
$cnt = ['pass' => 0, 'fail' => 0, 'warn' => 0];
foreach ($R as $x) { $cnt[$x[2]]++; }
$txt = '';
if ($ran) {
    $txt = 'STARR SITE TEST REPORT ' . date('Y-m-d H:i') . ' | PHP ' . PHP_VERSION . ' | pass=' . $cnt['pass'] . ' fail=' . $cnt['fail'] . ' warn=' . $cnt['warn'] . ' | ' . round($secs) . "s\n";
    foreach ($R as [$g0, $n0, $s0, $d0]) { if ($s0 === 'pass') { continue; } $txt .= '[' . strtoupper($s0) . '] ' . $g0 . ': ' . $n0 . ($d0 !== '' ? ' - ' . $d0 : '') . "\n"; }
    $txt .= '(' . $cnt['pass'] . " passing steps omitted)\n";
}
$adminNav = 'tests'; $adminTitle = 'Site tests';
require __DIR__ . '/_header.php';
?>
      <h1 style="margin-bottom:8px">Site tests (bots)</h1>
      <p class="text-muted" style="max-width:760px;margin-bottom:16px">Bots test the shop like real people: browse, order, pay by EFT, return, refund, cancel, plus security checks and every admin page. Takes about a minute. The test customer is <strong><?= e((string) $admin['email']) ?></strong>, so you will receive about 6 test emails (order, return, cancel).</p>

<?php if ($note !== ''): ?><div class="alert alert--success" style="margin-bottom:16px"><?= e($note) ?></div><?php endif; ?>

      <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;margin-bottom:20px">
        <form method="post" onsubmit="this.querySelector('button').classList.add('is-loading')">
          <?= csrf_field() ?><input type="hidden" name="action" value="run">
          <label class="check" style="margin-bottom:8px"><input type="checkbox" name="cancel_test" value="1" checked><span>Also test customer cancel (adds 2 emails)</span></label>
          <button class="btn btn--lg" type="submit">Run all tests</button>
        </form>
        <form method="post" onsubmit="return confirm('Delete every order, return and refund labelled ZZ TEST BOT?')"><?= csrf_field() ?><input type="hidden" name="action" value="cleanup"><button class="btn btn--outline" type="submit">Delete test data</button></form>
      </div>

<?php if ($ran): ?>
      <div class="stat-grid" style="margin-bottom:16px">
        <div class="stat"><div class="stat__label">Failed</div><div class="stat__value" style="color:<?= $cnt['fail'] ? 'var(--color-danger)' : 'inherit' ?>"><?= $cnt['fail'] ?></div></div>
        <div class="stat"><div class="stat__label">Warnings</div><div class="stat__value"><?= $cnt['warn'] ?></div></div>
        <div class="stat"><div class="stat__label">Passed</div><div class="stat__value"><?= $cnt['pass'] ?></div></div>
        <div class="stat"><div class="stat__label">Seconds</div><div class="stat__value"><?= (int) round($secs) ?></div></div>
      </div>
      <div style="margin-bottom:12px"><button type="button" class="btn" onclick="var t=document.getElementById('rep');t.select();try{navigator.clipboard.writeText(t.value);}catch(e){document.execCommand('copy');}this.textContent='Copied! Paste it to Claude'">Copy report</button></div>
      <textarea id="rep" class="textarea" rows="6" readonly style="margin-bottom:16px;font-family:monospace;font-size:12px"><?= e($txt) ?></textarea>
<?php
    $by = []; foreach ($R as $x) { $by[$x[0]][] = $x; }
    $cls = ['pass' => 'paid', 'fail' => 'failed', 'warn' => 'pending']; $lab = ['pass' => 'PASS', 'fail' => 'FAIL', 'warn' => 'WARN'];
    foreach ($by as $grp => $rows): ?>
      <section class="card" style="margin-bottom:12px"><h2 style="font-size:var(--fs-lg);margin-bottom:8px"><?= e($grp) ?></h2>
<?php foreach ($rows as [$g1, $n1, $s1, $d1]): ?>
        <div style="display:flex;gap:10px;align-items:flex-start;padding:7px 0;border-top:1px solid var(--color-border-soft)"><span class="pill pill--<?= e($cls[$s1]) ?>" style="min-width:52px;text-align:center"><?= e($lab[$s1]) ?></span>
          <span><strong class="text-sm"><?= e($n1) ?></strong><?= $d1 !== '' ? '<br><span class="text-xs text-muted" style="word-break:break-word">' . e($d1) . '</span>' : '' ?></span></div>
<?php endforeach; ?></section>
<?php endforeach; endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
