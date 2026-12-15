<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';
start_session();
require_admin();
$s = db()->prepare('SELECT o.*, b.name AS branch_name FROM orders o LEFT JOIN branches b ON b.id = o.branch_id WHERE o.id = :id');
$s->execute([':id' => (int) ($_GET['id'] ?? 0)]);
$o = $s->fetch();
if (!$o) { http_response_code(404); exit('Order not found'); }
$items = order_items_for((int) $o['id']);
$addr = implode(', ', array_filter([$o['delivery_address1'], $o['delivery_address2'], $o['delivery_suburb'], $o['delivery_city'], $o['delivery_postal_code']]));
?>
<!doctype html><html lang="en-ZA"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>Packing slip <?= e($o['order_number']) ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#EEF2F9;font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;color:#0E1B36;line-height:1.5}
.bar{max-width:760px;margin:16px auto 0;padding:0 16px;display:flex;gap:8px;justify-content:flex-end}
.bar a,.bar button{font:inherit;font-weight:600;padding:10px 16px;border-radius:10px;border:1.5px solid #1E64F0;background:#1E64F0;color:#fff;cursor:pointer;text-decoration:none}.bar a{background:#fff;color:#1E64F0}
.slip{max-width:760px;margin:16px auto 32px;background:#fff;border-radius:16px;padding:32px;box-shadow:0 8px 30px rgba(14,27,54,.1)}
h1{font-size:22px;margin:0}.small{font-size:12px;color:#51607C}.top{display:flex;justify-content:space-between;gap:16px;border-bottom:2px solid #0B3D91;padding-bottom:14px;margin-bottom:16px}
.cols{display:grid;grid-template-columns:1fr 1fr;gap:20px;margin-bottom:16px}table{width:100%;border-collapse:collapse}th{text-align:left;font-size:12px;color:#51607C;border-bottom:1px solid #C4D3EC;padding:6px 4px}
td{padding:9px 4px;border-bottom:1px solid #E8EDF5;vertical-align:top}.box{width:18px;height:18px;border:2px solid #0B3D91;border-radius:4px;display:inline-block}.n{text-align:center;width:60px;font-weight:700;font-size:16px}
@media print{body{background:#fff}.bar{display:none}.slip{box-shadow:none;margin:0;max-width:none;border-radius:0}}
</style></head><body>
<div class="bar"><a href="/admin/index.php?order=<?= (int) $o['id'] ?>">Back</a><button onclick="window.print()">Print</button></div>
<div class="slip">
  <div class="top"><div><h1>PACKING SLIP</h1><div class="small"><?= e((string) setting('store_name', 'Starr Savers')) ?></div></div>
    <div style="text-align:right"><strong style="font-size:18px"><?= e($o['order_number']) ?></strong><div class="small"><?= e(fmt_date($o['created_at'])) ?></div></div></div>
  <div class="cols">
    <div><strong>Customer</strong><br><?= e($o['customer_name']) ?><br><?= e($o['customer_phone']) ?><br><span class="small"><?= e($o['customer_email']) ?></span></div>
    <div><strong><?= e(fulfilment_label($o)) ?></strong><br><?= $o['delivery_method'] === 'collect' ? 'Collect at ' . e((string) $o['branch_name']) : e($addr) ?><br>
      <span class="small">From <?= e((string) $o['branch_name']) ?><?= $o['delivery_distance_km'] !== null ? ' &middot; ' . e((string) $o['delivery_distance_km']) . ' km' : '' ?></span></div>
  </div>
<?php if ($o['delivery_notes']): ?><p><strong>Delivery notes:</strong> <?= e($o['delivery_notes']) ?></p><?php endif; ?>
  <table><thead><tr><th></th><th>Item</th><th>Code</th><th>Size</th><th class="n">Qty</th></tr></thead><tbody>
<?php foreach ($items as $it): ?>
    <tr><td><span class="box"></span></td><td><?= e($it['product_name']) ?></td><td class="small"><?= e($it['sku']) ?></td><td><?= e($it['size'] ?: '-') ?></td><td class="n"><?= (int) $it['quantity'] ?></td></tr>
<?php endforeach; ?>
  </tbody></table>
  <p class="small" style="margin-top:12px">Total weight <?= e(number_format((float) $o['total_weight_kg'], 1)) ?> kg &middot; Payment: <?= e(strtoupper((string) $o['payment_method'])) ?> (<?= e(payment_status_label((string) $o['payment_status'])) ?>)</p>
  <p class="small">Packed by: ______________________ &nbsp; Checked by: ______________________</p>
</div></body></html>
