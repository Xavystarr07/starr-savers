<?php
declare(strict_types=1);
/** CSV downloads for admins: ?type=orders|customers|sales (&from=&to= for orders/sales, &marketing=1 for customers) */
require_once __DIR__ . '/../includes/helpers.php';
start_session();
require_admin();
$pdo = db();
$type = (string) ($_GET['type'] ?? '');
$okd = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
$from = $okd((string) ($_GET['from'] ?? '')) ? (string) $_GET['from'] : null;
$to   = $okd((string) ($_GET['to'] ?? '')) ? (string) $_GET['to'] : null;

function csv_cell(mixed $v): mixed
{
    return is_string($v) && $v !== '' && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;   // stops spreadsheet formula injection
}
function csv_start(string $name, array $head): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Ymd') . '.csv"');
    header('Cache-Control: private, no-store');
    echo "\xEF\xBB\xBF";
    fputcsv(fopen('php://output', 'w'), $head);
}
$out = fopen('php://output', 'w');

if ($type === 'orders') {
    $w = '1=1'; $p = [];
    if ($from) { $w .= ' AND DATE(created_at) >= :f'; $p[':f'] = $from; }
    if ($to)   { $w .= ' AND DATE(created_at) <= :t'; $p[':t'] = $to; }
    $s = $pdo->prepare("SELECT * FROM orders WHERE $w ORDER BY id DESC LIMIT 20000"); $s->execute($p);
    csv_start('orders', ['Order', 'Date', 'Customer', 'Email', 'Phone', 'Payment method', 'Payment status', 'Status', 'Fulfilment', 'Subtotal', 'Discount', 'Delivery', 'VAT included', 'Total']);
    foreach ($s as $r) {
        fputcsv($out, array_map('csv_cell', [$r['order_number'], $r['created_at'], $r['customer_name'], $r['customer_email'], $r['customer_phone'], $r['payment_method'],
            $r['payment_status'], $r['status'], $r['delivery_method'], $r['subtotal'], $r['discount_amount'], $r['delivery_fee'], $r['vat_amount'], $r['total']]));
    }
} elseif ($type === 'customers') {
    $w = "u.role = 'customer'" . (!empty($_GET['marketing']) ? ' AND u.marketing_opt_in = 1' : '');
    $s = $pdo->query("SELECT u.full_name, u.email, u.phone, u.marketing_opt_in, u.created_at,
        (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) orders,
        (SELECT COALESCE(SUM(o.total),0) FROM orders o WHERE o.user_id = u.id AND o.payment_status = 'paid' AND o.status NOT IN ('cancelled','refunded')) spent
        FROM users u WHERE $w ORDER BY u.created_at DESC LIMIT 20000");
    csv_start('customers', ['Name', 'Email', 'Phone', 'Marketing opt-in', 'Joined', 'Orders', 'Spent']);
    foreach ($s as $r) { fputcsv($out, array_map('csv_cell', [$r['full_name'], $r['email'], $r['phone'], $r['marketing_opt_in'] ? 'Yes' : 'No', $r['created_at'], $r['orders'], $r['spent']])); }
} elseif ($type === 'sales') {
    $f = $from ?? date('Y-m-d', strtotime('-29 days')); $t = $to ?? date('Y-m-d');
    $s = $pdo->prepare("SELECT DATE(created_at) d, COUNT(*) n, SUM(subtotal) sub, SUM(discount_amount) disc, SUM(delivery_fee) del, SUM(vat_amount) vat, SUM(total) tot
        FROM orders WHERE payment_status = 'paid' AND status NOT IN ('cancelled','refunded') AND DATE(created_at) BETWEEN :f AND :t GROUP BY DATE(created_at) ORDER BY d");
    $s->execute([':f' => $f, ':t' => $t]);
    csv_start('sales', ['Date', 'Orders', 'Items subtotal', 'Discounts', 'Delivery fees', 'VAT included', 'Total']);
    foreach ($s as $r) { fputcsv($out, [$r['d'], $r['n'], $r['sub'], $r['disc'], $r['del'], $r['vat'], $r['tot']]); }
} else {
    http_response_code(400); exit('Unknown export.');
}
