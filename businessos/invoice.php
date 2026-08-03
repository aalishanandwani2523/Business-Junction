<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

$saleId = (int) ($_GET['id'] ?? 0);

if ($saleId <= 0) {
    exit('Invoice not found.');
}

$saleQuery = db()->prepare(
    'SELECT
        sales.id,
        sales.branch_id,
        sales.invoice_number,
        sales.subtotal,
        sales.grand_total,
        sales.payment_method,
        sales.payment_status,
        sales.sale_date,
        branches.name AS branch_name,
        branches.address AS branch_address,
        branches.phone AS branch_phone,
        users.full_name AS cashier_name,
        customers.full_name AS customer_name,
        customers.phone AS customer_phone
     FROM sales
     INNER JOIN branches ON branches.id = sales.branch_id
     INNER JOIN users ON users.id = sales.cashier_id
     LEFT JOIN customers ON customers.id = sales.customer_id
     WHERE sales.id = ?
     LIMIT 1'
);

$saleQuery->execute([$saleId]);
$sale = $saleQuery->fetch();

if (!$sale) {
    exit('Invoice not found.');
}

if (
    !is_admin_user()
    && (int) $sale['branch_id'] !== (int) $_SESSION['branch_id']
) {
    http_response_code(403);
    exit('You cannot view another branch invoice.');
}

$itemQuery = db()->prepare(
    'SELECT product_name, quantity, unit_price, line_total
     FROM sale_items
     WHERE sale_id = ?
     ORDER BY id'
);

$itemQuery->execute([$saleId]);
$items = $itemQuery->fetchAll();

$paymentQuery = db()->prepare(
    'SELECT payment_method, amount
     FROM sale_payments
     WHERE sale_id = ?
     ORDER BY id'
);

$paymentQuery->execute([$saleId]);
$payments = $paymentQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Invoice <?= e($sale['invoice_number']) ?> · BusinessOS</title>

<style>
*{box-sizing:border-box}
body{margin:0;color:#173b57;background:#edf7fc;font:14px/1.45 "Segoe UI",Arial,sans-serif}
.invoice-page{width:min(100% - 32px,820px);margin:36px auto}
.invoice-actions{display:flex;justify-content:space-between;margin-bottom:16px}
.back-button,.print-button{padding:10px 15px;border:0;border-radius:8px;cursor:pointer;font:700 13px inherit;text-decoration:none}
.back-button{color:#0879b9;background:#fff;border:1px solid #d5e8f3}
.print-button{color:#fff;background:linear-gradient(135deg,#087dc0,#18afe7)}
.invoice{padding:42px;background:#fff;border-radius:14px;box-shadow:0 12px 34px rgba(19,101,148,.12)}
.invoice-header{display:flex;justify-content:space-between;gap:20px;padding-bottom:22px;border-bottom:1px dashed #bddbe9}
.logo-row{display:flex;align-items:center;gap:10px}.logo{width:42px;height:42px;display:grid;place-items:center;border-radius:11px;color:#fff;font-size:20px;font-weight:800;background:linear-gradient(135deg,#1bb8f1,#087cbe)}
.business-name{display:block;color:#123d5e;font-size:19px;font-weight:800}.branch-name{display:block;color:#7190a2;font-size:12px}
.invoice-title{text-align:right}.invoice-title strong{display:block;color:#0879b9;font-size:20px}.invoice-title span{color:#7190a2;font-size:12px}
.details{display:grid;grid-template-columns:repeat(4,1fr);gap:15px;padding:22px 0}.details span,.details strong,.details small{display:block}.details span{margin-bottom:3px;color:#7190a2;font-size:11px;font-weight:700;text-transform:uppercase}.details strong{font-size:13px}.details small{color:#7190a2;font-size:11px}
table{width:100%;border-collapse:collapse}th{padding:11px;color:#7190a2;font-size:11px;text-align:left;text-transform:uppercase;background:#f2faff}td{padding:13px 11px;border-bottom:1px solid #e4f0f6}th:last-child,td:last-child{text-align:right}th:nth-child(2),td:nth-child(2){text-align:center}
.payment-breakdown,.totals{width:280px;margin:22px 0 0 auto}.payment-breakdown{padding:14px;border-radius:9px;background:#f2faff}.payment-breakdown h3{margin:0 0 8px;color:#0879b9;font-size:12px;text-transform:uppercase}.payment-row,.total-row{display:flex;justify-content:space-between;padding:6px 0}.payment-row{color:#31556e}.total-row{color:#7190a2}.grand-total{margin-top:5px;padding-top:12px;border-top:1px solid #cde3ee;color:#123d5e;font-size:18px;font-weight:800}
.invoice-footer{margin-top:36px;padding-top:20px;color:#7190a2;font-size:12px;text-align:center;border-top:1px dashed #bddbe9}
@media(max-width:600px){.invoice-page{width:calc(100% - 20px);margin:10px auto}.invoice{padding:22px 16px;border-radius:0}.invoice-header,.invoice-actions{align-items:flex-start;flex-direction:column}.invoice-title{text-align:left}.details{grid-template-columns:repeat(2,1fr)}.payment-breakdown,.totals{width:100%}}
@media print{body{background:#fff}.invoice-page{width:100%;margin:0}.invoice-actions{display:none}.invoice{padding:0;border-radius:0;box-shadow:none}}
</style>
</head>
<body>
<main class="invoice-page">
<div class="invoice-actions">
<a class="back-button" href="pos.php">← Back to POS</a>
<button class="print-button" type="button" onclick="window.print()">Print Invoice</button>
</div>

<article class="invoice">
<header class="invoice-header">
<div>
<div class="logo-row"><span class="logo">B</span><div><span class="business-name">Buba Junction</span><span class="branch-name"><?=e($sale['branch_name'])?></span></div></div>
<?php if($sale['branch_address']): ?><p class="branch-name"><?=e($sale['branch_address'])?></p><?php endif; ?>
<?php if($sale['branch_phone']): ?><span class="branch-name"><?=e($sale['branch_phone'])?></span><?php endif; ?>
</div>
<div class="invoice-title"><strong>Tax Invoice</strong><span><?=e($sale['invoice_number'])?></span></div>
</header>

<section class="details">
<div><span>Date & Time</span><strong><?=date('d M Y, h:i A',strtotime($sale['sale_date']))?></strong></div>
<div><span>Cashier</span><strong><?=e($sale['cashier_name'])?></strong></div>
<div><span>Customer</span><strong><?=e($sale['customer_name']?:'Walk-in Customer')?></strong><?php if($sale['customer_phone']): ?><small><?=e($sale['customer_phone'])?></small><?php endif; ?></div>
<div><span>Payment</span><strong><?=e(ucfirst($sale['payment_method']))?></strong><small><?=e(ucfirst($sale['payment_status']))?></small></div>
</section>

<table>
<thead><tr><th>Item</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
<tbody>
<?php foreach($items as $item): ?>
<tr>
<td><?=e($item['product_name'])?></td>
<td><?= (int)$item['quantity'] ?></td>
<td>₹<?=number_format((float)$item['unit_price'],2)?></td>
<td>₹<?=number_format((float)$item['line_total'],2)?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>

<?php if($payments): ?>
<section class="payment-breakdown">
<h3>Payment Breakdown</h3>
<?php foreach($payments as $payment): ?>
<div class="payment-row">
<span><?=e(ucfirst($payment['payment_method']))?></span>
<strong>₹<?=number_format((float)$payment['amount'],2)?></strong>
</div>
<?php endforeach; ?>
</section>
<?php endif; ?>

<section class="totals">
<div class="total-row"><span>Subtotal</span><strong>₹<?=number_format((float)$sale['subtotal'],2)?></strong></div>
<div class="total-row grand-total"><span>Total</span><strong>₹<?=number_format((float)$sale['grand_total'],2)?></strong></div>
</section>

<footer class="invoice-footer">
Thank you for visiting Buba Junction.<br>
Please visit again!
</footer>
</article>
</main>
</body>
</html>