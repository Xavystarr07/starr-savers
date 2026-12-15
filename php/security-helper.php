<?php
declare(strict_types=1);

/**
 * Starr Savers - /php/security-helper.php
 * IP rate limiting, Cloudflare Turnstile spam check, admin email login code.
 * Optional keys in config/app.local.php: TURNSTILE_SITE_KEY, TURNSTILE_SECRET_KEY
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/mail-helper.php';

/** Per-IP throttle stored in the database (cannot be dodged by clearing cookies). Fails open if the table is missing. */
function ip_rate_limit(string $bucket, int $max, int $windowSeconds): bool
{
    try {
        $pdo = db();
        $w = max(1, $windowSeconds);
        if (mt_rand(1, 50) === 1) { $pdo->exec('DELETE FROM ip_rate_limits WHERE hit_at < (NOW() - INTERVAL 1 DAY)'); }
        $c = $pdo->prepare("SELECT COUNT(*) FROM ip_rate_limits WHERE bucket = :b AND ip = :i AND hit_at > (NOW() - INTERVAL {$w} SECOND)");
        $c->execute([':b' => $bucket, ':i' => client_ip()]);
        if ((int) $c->fetchColumn() >= $max) { return false; }
        $pdo->prepare('INSERT INTO ip_rate_limits (bucket, ip) VALUES (:b, :i)')->execute([':b' => $bucket, ':i' => client_ip()]);
        return true;
    } catch (Throwable $e) {
        error_log('[StarrSavers][iprl] ' . $e->getMessage());
        return true;
    }
}

function turnstile_enabled(): bool
{
    return defined('TURNSTILE_SITE_KEY') && defined('TURNSTILE_SECRET_KEY') && (string) TURNSTILE_SITE_KEY !== '' && (string) TURNSTILE_SECRET_KEY !== '';
}

function turnstile_widget(): string
{
    static $loaded = false;
    if (!turnstile_enabled()) { return ''; }
    $js = $loaded ? '' : '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>';
    $loaded = true;
    return $js . '<div class="cf-turnstile" data-sitekey="' . e((string) TURNSTILE_SITE_KEY) . '" style="margin:4px 0"></div>';
}

function turnstile_ok(): bool
{
    if (!turnstile_enabled()) { return true; }
    $t = (string) ($_POST['cf-turnstile-response'] ?? (request_data()['cf-turnstile-response'] ?? ''));
    if ($t === '' || !function_exists('curl_init')) { return false; }
    $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => TURNSTILE_SECRET_KEY, 'response' => $t, 'remoteip' => client_ip()])]);
    $body = curl_exec($ch);
    curl_close($ch);
    $j = is_string($body) ? json_decode($body, true) : null;
    return is_array($j) && !empty($j['success']);
}

/** IP limit for any bucket; Turnstile check too for login and sign-up. Throws ApiError. */
function security_guard(string $bucket, int $max, int $window): void
{
    if (!ip_rate_limit($bucket, $max, $window)) {
        fail('Too many attempts from your connection. Please wait a few minutes and try again.', 429);
    }
    if (in_array($bucket, ['login', 'register'], true) && !turnstile_ok()) {
        fail('Please complete the security check and try again.', 422);
    }
}

// ----------------------------- admin email code ------------------------------
function admin_2fa_required(): bool
{
    return (string) setting('admin_2fa', '1') === '1' && (string) SMTP_HOST !== 'smtp.example.com' && (string) SMTP_PASS !== '';
}

/** Called instead of logging an admin straight in. Emails a code and sends the admin to the code screen. */
function admin_2fa_begin(array $user): void
{
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $sent = send_mail((string) $user['email'], (string) $user['full_name'], 'Your admin login code',
        mail_layout('Your login code', '<p>Your code is <strong style="font-size:24px;letter-spacing:5px">' . $code . '</strong></p>'
            . '<p style="color:#51607C">It works for 10 minutes. If this was not you, change your password now.</p>'));
    if (!$sent) { return; }     // mail is down: do not lock the owner out, continue with a normal login
    $_SESSION['admin_pending'] = ['id' => (int) $user['id'], 'h' => hash_hmac('sha256', $code, (string) APP_SECRET), 'exp' => time() + 600, 'tries' => 0];
    // CHANGED: the code screen now lives on the separate admin login page (was /account.php?admin=1&verify=1)
    respond(true, 'We emailed you a 6-digit code.', ['verify' => true], '/admin/login.php?verify=1');
}

function admin_2fa_verify(): void
{
    security_guard('2fa', 12, 900);
    $p = $_SESSION['admin_pending'] ?? null;
    if (!is_array($p) || $p['exp'] < time()) { unset($_SESSION['admin_pending']); fail('That code has expired. Please log in again.', 400); }
    $_SESSION['admin_pending']['tries']++;
    if ($_SESSION['admin_pending']['tries'] > 5) { unset($_SESSION['admin_pending']); fail('Too many wrong codes. Please log in again.', 429); }
    $code = preg_replace('/\D+/', '', (string) (request_data()['code'] ?? '')) ?? '';
    if (!hash_equals((string) $p['h'], hash_hmac('sha256', $code, (string) APP_SECRET))) { fail('That code is not correct.', 422); }
    unset($_SESSION['admin_pending']);
    $s = db()->prepare("SELECT * FROM users WHERE id = :id AND role = 'admin' AND is_active = 1");
    $s->execute([':id' => $p['id']]);
    $u = $s->fetch();
    if (!$u) { fail('Account not found.', 400); }
    log_user_in_real($u);
    respond(true, 'Welcome back!', ['user' => public_user($u), 'csrf' => csrf_token()], '/admin/index.php');
}