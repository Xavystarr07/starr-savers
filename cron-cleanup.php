<?php
declare(strict_types=1);
/** Call every 15 min from a free pinger: https://YOURDOMAIN/cron-cleanup.php?key=SECRET (key is in Admin > Settings > Store). */
require_once __DIR__ . '/php/bootstrap.php';
header('Content-Type: text/plain; charset=utf-8');
$real = (string) setting('cron_key', '');
if ($real === '' || !hash_equals($real, (string) ($_GET['key'] ?? ''))) { http_response_code(403); exit('Forbidden'); }
for ($i = 0; $i < 5; $i++) { release_stale_orders(); }
try { db()->exec('DELETE FROM ip_rate_limits WHERE hit_at < (NOW() - INTERVAL 1 DAY)'); } catch (Throwable $e) { /* table not imported yet */ }
echo 'OK ' . date('c');
