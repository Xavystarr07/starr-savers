<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';
start_session();
require_admin();
$pdo = db();

$ok = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$to   = $ok((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : date('Y-m-d');
$from = $ok((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : date('Y-m-d', strtotime('-29 days'));
$cond = "o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded') AND DATE(o.created_at) BETWEEN :f AND :t";
$p = [':f' => $from, ':t' => $to];

$q = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) rev, COALESCE(SUM(o.delivery_fee),0) del, COALESCE(SUM(o.discount_amount),0) disc, COALESCE(SUM(o.vat_amount),0) vat FROM orders o WHERE $cond");
$q->execute($p); $sum = $q->fetch();
$q = $pdo->prepare("SELECT DATE(o.created_at) d, COUNT(*) n, SUM(o.total) t FROM orders o WHERE $cond GROUP BY DATE(o.created_at) ORDER BY d DESC");
$q->execute($p); $days = $q->fetchAll();
$q = $pdo->prepare("SELECT oi.product_name, SUM(oi.quantity) q, SUM(oi.line_total) r FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE $cond GROUP BY oi.sku, oi.product_name ORDER BY r DESC LIMIT 10");
$q->execute($p); $top = $q->fetchAll();
$q = $pdo->prepare("SELECT o.payment_method m, COUNT(*) n, SUM(o.total) t FROM orders o WHERE $cond GROUP BY o.payment_method");
$q->execute($p); $methods = $q->fetchAll();
$max = 0.0; foreach ($days as $d) { $max = max($max, (float) $d['t']); }
$avg = (int) $sum['n'] > 0 ? (float) $sum['rev'] / (int) $sum['n'] : 0.0;

$adminNav = 'reports';
$adminTitle = 'Reports';
require __DIR__ . '/_header.php';
?>
      <h1 style="margin-bottom:16px">Sales report</h1>
      <form method="get" style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin-bottom:16px">
        <div class="field"><label for="f">From</label><input class="input" type="date" id="f" name="from" value="<?= e($from) ?>"></div>
        <div class="field"><label for="t">To</label><input class="input" type="date" id="t" name="to" value="<?= e($to) ?>"></div>
        <button class="btn" type="submit">Show</button>
        <a class="btn btn--outline" href="/admin/export.php?type=sales&from=<?= e($from) ?>&to=<?= e($to) ?>">Download CSV</a>
      </form>
      <p class="text-xs text-muted" style="margin-bottom:12px">Only paid orders that are not cancelled or refunded are counted.</p>
      <div class="stat-grid" style="margin-bottom:20px">
        <div class="stat stat--accent"><div class="stat__label">Revenue</div><div class="stat__value"><?= e(zar((float) $sum['rev'])) ?></div></div>
        <div class="stat"><div class="stat__label">Orders</div><div class="stat__value"><?= (int) $sum['n'] ?></div></div>
        <div class="stat"><div class="stat__label">Average order</div><div class="stat__value"><?= e(zar($avg)) ?></div></div>
        <div class="stat"><div class="stat__label">VAT included</div><div class="stat__value"><?= e(zar((float) $sum['vat'])) ?></div></div>
      </div>
      <p class="text-sm text-muted" style="margin-bottom:16px">Delivery fees collected: <strong><?= e(zar((float) $sum['del'])) ?></strong> &middot; Discounts given: <strong><?= e(zar((float) $sum['disc'])) ?></strong>
<?php foreach ($methods as $m): ?> &middot; <?= $m['m'] === 'paystack' ? 'Card' : 'EFT' ?>: <strong><?= e(zar((float) $m['t'])) ?></strong> (<?= (int) $m['n'] ?>)<?php endforeach; ?></p>
      <div class="split split--checkout">
        <section class="card"><h2 style="font-size:var(--fs-lg);margin-bottom:12px">By day</h2>
<?php if (!$days): ?><p class="text-muted">No paid orders in this period.</p><?php else: ?>
          <div class="table-wrap" style="box-shadow:none;border:1px solid var(--color-border-soft);max-height:420px;overflow:auto"><table class="table" style="min-width:420px">
            <thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Revenue</th><th style="width:35%"></th></tr></thead><tbody>
<?php foreach ($days as $d): ?><tr><td><?= e(date('D j M', strtotime((string) $d['d']))) ?></td><td class="num"><?= (int) $d['n'] ?></td><td class="num"><?= e(zar((float) $d['t'])) ?></td>
              <td><div style="height:10px;border-radius:6px;background:var(--color-royal);width:<?= $max > 0 ? max(2, (int) round((float) $d['t'] / $max * 100)) : 0 ?>%"></div></td></tr><?php endforeach; ?>
            </tbody></table></div>
<?php endif; ?></section>
        <section class="card"><h2 style="font-size:var(--fs-lg);margin-bottom:12px">Top 10 products</h2>
<?php if (!$top): ?><p class="text-muted">Nothing sold yet.</p><?php else: ?>
          <div class="table-wrap" style="box-shadow:none;border:1px solid var(--color-border-soft)"><table class="table" style="min-width:300px"><thead><tr><th>Product</th><th class="num">Sold</th><th class="num">Revenue</th></tr></thead><tbody>
<?php foreach ($top as $t): ?><tr><td><?= e($t['product_name']) ?></td><td class="num"><?= (int) $t['q'] ?></td><td class="num"><?= e(zar((float) $t['r'])) ?></td></tr><?php endforeach; ?>
          </tbody></table></div>
<?php endif; ?></section>
      </div>
<?php require __DIR__ . '/_footer.php'; ?>
