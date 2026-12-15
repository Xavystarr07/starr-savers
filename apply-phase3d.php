<?php
declare(strict_types=1);
/**
 * ONE-TIME PATCH PAGE. Log in as admin, open once, read the result, then DELETE this file.
 * Apache turns the unknown status 419 into a 500, so an expired/missing security token now answers 403.
 * Changed files are backed up as *.bak-phase3d (delete before going live).
 */
require_once __DIR__ . '/php/bootstrap.php';
start_session();
require_admin();
header('Content-Type: text/plain; charset=utf-8');

$edits = [
    ['php/bootstrap.php',
        "fail('Your session expired. Please refresh the page and try again.', 419);",
        "fail('Your session expired. Please refresh the page and try again.', 403);",
        "try again.', 403);"],
    ['js/paystack-init.js',
        'err && err.status === 419',
        'err && (err.status === 419 || err.status === 403)',
        'err.status === 403'],
    ['admin/site-tests.php',
        "\$r['code'] === 419, 'HTTP ' . \$r['code'] . ' (should be 419)'",
        "\$r['code'] === 403, 'HTTP ' . \$r['code'] . ' (should be 403)'",
        '(should be 403)'],
];

$ok = 0; $bad = 0;
foreach ($edits as [$file, $find, $replace, $done]) {
    $path = __DIR__ . '/' . $file;
    if (!is_file($path)) { echo "MISSING FILE   $file\n"; $bad++; continue; }
    $src = (string) file_get_contents($path);
    if (str_contains($src, $done)) { echo "already done   $file\n"; continue; }
    if (substr_count($src, $find) !== 1) { echo "NOT FOUND      $file  (looking for: " . substr($find, 0, 60) . "...)\n"; $bad++; continue; }
    if (!is_file($path . '.bak-phase3d')) { copy($path, $path . '.bak-phase3d'); }
    file_put_contents($path, str_replace($find, $replace, $src));
    echo "PATCHED        $file\n"; $ok++;
}
echo "\n$ok patched, $bad problems.\n";
echo $bad === 0 ? "All good. Now DELETE apply-phase3d.php.\n" : "Send me the NOT FOUND / MISSING lines above.\n";
