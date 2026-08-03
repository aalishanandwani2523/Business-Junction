<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!has_permission('pos.view')) {
    http_response_code(403);
    exit('Access denied.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !valid_csrf_token()) {
    exit('Invalid sale request. Return to POS and try again.');
}

$cart = json_decode($_POST['cart_json'] ?? '', true);
$paymentMethod = (string) ($_POST['payment_method'] ?? 'cash');
$customerId = (int) ($_POST['customer_id'] ?? 0);
$cashAmount = (float) ($_POST['cash_amount'] ?? 0);
$upiAmount = (float) ($_POST['upi_amount'] ?? 0);

$allowedPayments = ['cash', 'upi', 'card', 'credit', 'split'];

if (!in_array($paymentMethod, $allowedPayments, true)) {
    $paymentMethod = 'cash';
}

if (!is_array($cart) || count($cart) === 0) {
    exit('Please add products to the bill.');
}

$branchId = (int) ($_SESSION['branch_id'] ?? 0);
$cashierId = (int) ($_SESSION['user_id'] ?? 0);

if ($branchId <= 0 || $cashierId <= 0) {
    exit('Your login session is incomplete. Log in again.');
}

$pdo = db();
$items = [];
$grandTotal = 0;

$productQuery = $pdo->prepare(
    'SELECT
        products.id,
        products.name,
        branch_products.selling_price
     FROM branch_products
     INNER JOIN products
        ON products.id = branch_products.product_id
     WHERE branch_products.branch_id = ?
       AND branch_products.product_id = ?
       AND branch_products.is_active = 1
       AND products.is_active = 1
     LIMIT 1'
);

foreach ($cart as $cartItem) {
    $productId = (int) ($cartItem['id'] ?? 0);
    $quantity = (int) ($cartItem['quantity'] ?? 0);

    if ($productId <= 0 || $quantity <= 0) {
        continue;
    }

    $productQuery->execute([$branchId, $productId]);
    $product = $productQuery->fetch();

    if (!$product) {
        continue;
    }

    $unitPrice = (float) $product['selling_price'];
    $lineTotal = $unitPrice * $quantity;

    $items[] = [
        'product_id' => (int) $product['id'],
        'product_name' => $product['name'],
        'quantity' => $quantity,
        'unit_price' => $unitPrice,
        'line_total' => $lineTotal,
    ];

    $grandTotal += $lineTotal;
}

if (count($items) === 0) {
    exit('No valid products were selected for this branch.');
}

if ($paymentMethod === 'credit' && $customerId <= 0) {
    exit('Select a customer before creating a credit sale.');
}

if ($paymentMethod === 'split') {
    $splitTotal = $cashAmount + $upiAmount;

    if (
        $cashAmount < 0
        || $upiAmount < 0
        || abs($splitTotal - $grandTotal) > 0.01
    ) {
        exit('Cash and UPI amounts must equal the total bill amount.');
    }
}

$invoiceNumber = 'BJ-' . date('Ymd-His') . '-' . random_int(100, 999);

$pdo->beginTransaction();

try {
    $customer = null;

    if ($customerId > 0) {
        $customerQuery = $pdo->prepare(
            'SELECT
                id,
                credit_limit,
                credit_balance
             FROM customers
             WHERE id = ?
               AND branch_id = ?
               AND is_active = 1
             FOR UPDATE'
        );

        $customerQuery->execute([$customerId, $branchId]);
        $customer = $customerQuery->fetch();

        if (!$customer) {
            throw new RuntimeException(
                'The selected customer does not belong to this branch.'
            );
        }

        if ($paymentMethod === 'credit') {
            $newBalance =
                (float) $customer['credit_balance']
                + $grandTotal;

            if ($newBalance > (float) $customer['credit_limit']) {
                throw new RuntimeException(
                    'Customer credit limit has been exceeded.'
                );
            }
        }
    }

    $saleInsert = $pdo->prepare(
        'INSERT INTO sales (
            branch_id,
            cashier_id,
            customer_id,
            invoice_number,
            subtotal,
            discount_amount,
            tax_amount,
            grand_total,
            payment_method,
            payment_status
        ) VALUES (?, ?, ?, ?, ?, 0, 0, ?, ?, ?)'
    );

    $saleInsert->execute([
        $branchId,
        $cashierId,
        $customerId > 0 ? $customerId : null,
        $invoiceNumber,
        $grandTotal,
        $grandTotal,
        $paymentMethod,
        $paymentMethod === 'credit' ? 'unpaid' : 'paid',
    ]);

    $saleId = (int) $pdo->lastInsertId();

    $saleItemInsert = $pdo->prepare(
        'INSERT INTO sale_items (
            sale_id,
            product_id,
            product_name,
            quantity,
            unit_price,
            line_total
        ) VALUES (?, ?, ?, ?, ?, ?)'
    );

    foreach ($items as $item) {
        $saleItemInsert->execute([
            $saleId,
            $item['product_id'],
            $item['product_name'],
            $item['quantity'],
            $item['unit_price'],
            $item['line_total'],
        ]);
    }

    $paymentInsert = $pdo->prepare(
        'INSERT INTO sale_payments (
            sale_id,
            payment_method,
            amount
        ) VALUES (?, ?, ?)'
    );

    if ($paymentMethod === 'split') {
        if ($cashAmount > 0) {
            $paymentInsert->execute([
                $saleId,
                'cash',
                $cashAmount,
            ]);
        }

        if ($upiAmount > 0) {
            $paymentInsert->execute([
                $saleId,
                'upi',
                $upiAmount,
            ]);
        }
    } elseif (in_array($paymentMethod, ['cash', 'upi', 'card'], true)) {
        $paymentInsert->execute([
            $saleId,
            $paymentMethod,
            $grandTotal,
        ]);
    }

    if ($customerId > 0) {
        if ($paymentMethod === 'credit') {
            $creditUpdate = $pdo->prepare(
                'UPDATE customers
                 SET credit_balance = credit_balance + ?
                 WHERE id = ?'
            );

            $creditUpdate->execute([
                $grandTotal,
                $customerId,
            ]);
        }

        $loyaltyPoints = (int) floor($grandTotal / 100);

        if ($loyaltyPoints > 0) {
            $pointsUpdate = $pdo->prepare(
                'UPDATE customers
                 SET loyalty_points = loyalty_points + ?
                 WHERE id = ?'
            );

            $pointsUpdate->execute([
                $loyaltyPoints,
                $customerId,
            ]);
        }
    }

    $pdo->commit();

    redirect('invoice.php?id=' . $saleId);
} catch (Throwable $exception) {
    $pdo->rollBack();

    exit(
        'Sale could not be completed: '
        . e($exception->getMessage())
    );
}