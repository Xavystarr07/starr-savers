<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/helpers.php';
start_session();
require_admin();
$pdo = db();
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['p'] ?? 1));
$per = 25;
$where = "u.role = 'customer'"; $params = [];
if ($q !== '') { $where .= ' AND (u.full_name LIKE :q1 OR u.email LIKE :q2 OR u.phone LIKE :q3)'; $params = [':q1' => "%$q%", ':q2' => "%$q%", ':q3' => "%$q%"]; }
$c = $pdo->prepare("SELECT COUNT(*) FROM users u WHERE $where"); $c->execute($params);
$total = (int) $c->fetchColumn();
$pages = max(1, (int) ceil($total / $per)); $page = min($page, $pages);
$s = $pdo->prepare("SELECT u.id, u.full_name, u.email, u.phone, u.marketing_opt_in, u.created_at,
    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS orders,
    (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.user_id = u.id AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded')) AS spent
    FROM users u WHERE $where ORDER BY u.created_at DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$s->execute($params);
$rows = $s->fetchAll();
$adminNav = 'customers';
$adminTitle = 'Customers';
require __DIR__ . '/_header.php';
?>
      <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px">
        <h1>Customers <span class="text-muted" style="font-size:var(--fs-base);font-weight:500">(<?= $total ?>)</span></h1>
        <div style="display:flex;gap:8px;flex-wrap:wrap"><a class="btn btn--outline btn--sm" href="/admin/export.php?type=customers">Download all (CSV)</a>
          <a class="btn btn--outline btn--sm" href="/admin/export.php?type=customers&marketing=1">Marketing opt-ins only (CSV)</a></div>
      </div>
      <form method="get" style="display:flex;gap:8px;margin-bottom:16px;max-width:520px"><input class="input" type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, email or phone" aria-label="Search customers"><button class="btn" type="submit">Search</button></form>
<?php if (!$rows): ?><div class="empty-state"><?= icon('user') ?><h2>No customers found</h2></div><?php else: ?>
      <div class="table-wrap"><table class="table"><thead><tr><th>Name</th><th>Email</th><th>Phone</th><th class="num">Orders</th><th class="num">Spent</th><th>Marketing</th><th>Joined</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr><td><strong><?= e($r['full_name']) ?></strong></td><td><a href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a></td><td><?= e((string) $r['phone']) ?></td>
        <td class="num"><?= (int) $r['orders'] ?></td><td class="num"><?= e(zar((float) $r['spent'])) ?></td><td><?= $r['marketing_opt_in'] ? 'Yes' : 'No' ?></td><td><?= e(fmt_date($r['created_at'])) ?></td></tr><?php endforeach; ?>
      </tbody></table></div>
<?php if ($pages > 1): ?><nav class="pagination" aria-label="Pages"><?php for ($i = 1; $i <= $pages; $i++): ?><?= $i === $page ? '<span class="is-current">' . $i . '</span>' : '<a href="/admin/customers.php?' . e(http_build_query(array_filter(['q' => $q ?: null, 'p' => $i]))) . '">' . $i . '</a>' ?><?php endfor; ?></nav><?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/_footer.php'; ?>
