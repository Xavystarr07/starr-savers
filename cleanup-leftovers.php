<?php
declare(strict_types=1);
/**
 * Starr Savers - cleanup-leftovers.php
 * Admin only. Shows leftover patch/backup/SQL/note files by group, and deletes the groups you tick.
 * Never touches: uploads/, config/, php/PHPMailer/, or any normal site file.
 * It can delete itself at the end. Safe to run again.
 */
require_once __DIR__ . '/includes/helpers.php';
start_session();
require_admin();

$root = realpath(STARR_ROOT) ?: STARR_ROOT;
$self = 'cleanup-leftovers.php';

$groups = [
    'patch'    => ['Patch pages (apply-phase*.php)', 'One-time helpers. Safe to delete once they said PATCHED / already done.', true],
    'backup'   => ['Backup copies (*.bak-*)', 'Old versions of files. Deleting means you can no longer roll back, so make a zip copy of the folder first if unsure.', true],
    'mailtest' => ['Email test page (send-test-mail.php)', 'Keep until your test email says SENT.', false],
    'sql'      => ['Database files (*.sql)', 'KEEP until you have imported them on the live server. Delete from the LIVE server afterwards.', false],
    'notes'    => ['Guides and notes (README / SETUP / GO-LIVE / TEST-CHECKLIST)', 'KEEP while you still follow them. Delete from the LIVE server.', false],
];

function classify(string $rel): ?string
{
    $b = basename($rel);
    if (preg_match('/^apply-phase.*\.php$/i', $b)) { return 'patch'; }
    if (preg_match('/\.bak/i', $b)) { return 'backup'; }
    if ($b === 'send-test-mail.php') { return 'mailtest'; }
    if (preg_match('/\.sql$/i', $b)) { return 'sql'; }
    if (preg_match('/^(README|SETUP|GO-LIVE|TEST-)/i', $b) && preg_match('/\.txt$/i', $b)) { return 'notes'; }
    if ($b === 'starr-savers') { return 'notes'; }
    return null;
}

function scan(string $root): array
{
    $found = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) { continue; }
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if (preg_match('#^(uploads|config|\.git|node_modules)/#', $rel) || str_starts_with($rel, 'php/PHPMailer/')) { continue; }
        $g = classify($rel);
        if ($g !== null) { $found[$g][] = $rel; }
    }
    foreach ($found as &$list) { sort($list); }
    return $found;
}

$result = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_verify()) { flash_set('error', 'Your session expired. Please try again.'); header('Location: /' . $self); exit; }
    $picked = array_keys(array_filter((array) ($_POST['g'] ?? [])));
    $found = scan($root);
    foreach ($picked as $g) {
        if (!isset($groups[$g])) { continue; }
        foreach ($found[$g] ?? [] as $rel) {
            $path = realpath($root . '/' . $rel);
            if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) { $result[] = ['FAILED', $rel . ' (not found)']; continue; }
            $result[] = [@unlink($path) ? 'Deleted' : 'FAILED', $rel];
        }
    }
    $selfDeleted = false;
    if (!empty($_POST['delete_self'])) { $selfDeleted = @unlink(__FILE__); }
    $left = scan($root);
    $adminNav = ''; $adminTitle = 'Clean-up';
    require __DIR__ . '/admin/_header.php';
    ?>
      <h1 style="margin-bottom:12px">Clean-up result</h1>
      <section class="card" style="margin-bottom:16px">
<?php if (!$result): ?><p class="text-muted">Nothing was ticked, so nothing was deleted.</p><?php endif; ?>
<?php foreach ($result as [$s, $f]): ?>
        <div class="text-sm" style="padding:4px 0"><span class="pill pill--<?= $s === 'Deleted' ? 'paid' : 'failed' ?>"><?= e($s) ?></span> <?= e($f) ?></div>
<?php endforeach; ?>
      </section>
      <p class="text-sm"><?= $selfDeleted ? 'This clean-up page deleted itself.' : (!empty($_POST['delete_self']) ? 'Could not delete this page. Delete cleanup-leftovers.php by hand.' : 'This page is still here. Delete cleanup-leftovers.php when you are finished.') ?></p>
      <p class="text-sm" style="margin-top:8px">Files still left: <strong><?= array_sum(array_map('count', $left)) ?></strong>. Next: open <a href="/admin/health.php">Health</a> and press Copy report.</p>
    <?php
    require __DIR__ . '/admin/_footer.php';
    exit;
}

$found = scan($root);
$adminNav = ''; $adminTitle = 'Clean-up';
require __DIR__ . '/admin/_header.php';
?>
      <h1 style="margin-bottom:8px">Clean-up leftover files</h1>
      <p class="text-muted" style="margin-bottom:16px">Tick the groups you want deleted, then press the button. The first two are ticked for you. The others stay unticked on purpose.</p>
      <form method="post" onsubmit="return confirm('Delete every file in the ticked groups? This cannot be undone.')">
        <?= csrf_field() ?>
<?php foreach ($groups as $g => [$title, $why, $def]): $list = $found[$g] ?? []; ?>
        <section class="card" style="margin-bottom:12px">
          <label class="check"><input type="checkbox" name="g[<?= e($g) ?>]" value="1"<?= $def && $list ? ' checked' : '' ?><?= $list ? '' : ' disabled' ?>><span><strong><?= e($title) ?></strong> (<?= count($list) ?>)</span></label>
          <p class="text-xs text-muted" style="margin:6px 0 6px 34px"><?= e($why) ?></p>
<?php if ($list): ?><details style="margin-left:34px"><summary class="text-xs" style="cursor:pointer">Show files</summary><div class="text-xs text-muted" style="word-break:break-all;margin-top:6px"><?= e(implode(', ', $list)) ?></div></details><?php endif; ?>
        </section>
<?php endforeach; ?>
        <label class="check" style="margin:12px 0"><input type="checkbox" name="delete_self" value="1" checked><span>Also delete this clean-up page afterwards</span></label>
        <button class="btn btn--lg btn--danger" type="submit">Delete ticked files</button>
      </form>
<?php require __DIR__ . '/admin/_footer.php'; ?>
