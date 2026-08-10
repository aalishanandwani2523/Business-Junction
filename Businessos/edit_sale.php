<?php
// File: edit_sale.php

declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('sales.manage');

$saleId = (int) (
    $_GET['id']
    ?? $_POST['sale_id']
    ?? 0
);

if ($saleId <= 0) {
    http_response_code(404);
    exit('Sale not found.');
}

$isAdmin = is_admin_user();
$userBranchId = user_branch_id();

if (
    !$isAdmin
    && $userBranchId <= 0
) {
    http_response_code(403);
    exit(
        'No valid branch is assigned to your account.'
    );
}

$error = '';

function load_editable_sale(
    PDO $pdo,
    int $saleId,
    bool $isAdmin,
    int $branchId
): ?array {
    if ($isAdmin) {
        $query = $pdo->prepare(
            'SELECT
                sales.id,
                sales.branch_id,
                sales.customer_id,
                sales.invoice_number,
                sales.subtotal,
                sales.discount_amount,
                sales.tax_amount,
                sales.grand_total,
                sales.payment_method,
                sales.payment_status,
                sales.sale_date,
                branches.name AS branch_name
             FROM sales
             INNER JOIN branches
                ON branches.id = sales.branch_id
             WHERE sales.id = ?
             LIMIT 1'
        );

        $query->execute([
            $saleId,
        ]);
    } else {
        $query = $pdo->prepare(
            'SELECT
                sales.id,
                sales.branch_id,
                sales.customer_id,
                sales.invoice_number,
                sales.subtotal,
                sales.discount_amount,
                sales.tax_amount,
                sales.grand_total,
                sales.payment_method,
                sales.payment_status,
                sales.sale_date,
                branches.name AS branch_name
             FROM sales
             INNER JOIN branches
                ON branches.id = sales.branch_id
             WHERE sales.id = ?
               AND sales.branch_id = ?
             LIMIT 1'
        );

        $query->execute([
            $saleId,
            $branchId,
        ]);
    }

    $sale = $query->fetch(
        PDO::FETCH_ASSOC
    );

    return $sale ?: null;
}

$sale = load_editable_sale(
    db(),
    $saleId,
    $isAdmin,
    $userBranchId
);

if (!$sale) {
    http_response_code(403);
    exit('You cannot edit this sale.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error =
            'Your session expired. Please try again.';
    } else {
        $quantities = $_POST['quantity'] ?? [];
        $removeItems = $_POST['remove'] ?? [];

        if (!is_array($quantities)) {
            $quantities = [];
        }

        if (!is_array($removeItems)) {
            $removeItems = [];
        }

        $paymentMethod = strtolower(
            trim(
                (string) (
                    $_POST['payment_method']
                    ?? 'cash'
                )
            )
        );

        $allowedPayments = [
            'cash',
            'upi',
            'card',
            'credit',
            'split',
        ];

        $cashAmount = round(
            max(
                0,
                (float) (
                    $_POST['cash_amount'] ?? 0
                )
            ),
            2
        );

        $upiAmount = round(
            max(
                0,
                (float) (
                    $_POST['upi_amount'] ?? 0
                )
            ),
            2
        );

        if (!in_array(
            $paymentMethod,
            $allowedPayments,
            true
        )) {
            $error =
                'Invalid payment method.';
        } else {
            $pdo = db();

            try {
                $pdo->beginTransaction();

                if ($isAdmin) {
                    $saleQuery = $pdo->prepare(
                        'SELECT
                            id,
                            branch_id,
                            customer_id,
                            invoice_number,
                            subtotal,
                            discount_amount,
                            tax_amount,
                            grand_total,
                            payment_method,
                            payment_status,
                            sale_date
                         FROM sales
                         WHERE id = ?
                         LIMIT 1
                         FOR UPDATE'
                    );

                    $saleQuery->execute([
                        $saleId,
                    ]);
                } else {
                    $saleQuery = $pdo->prepare(
                        'SELECT
                            id,
                            branch_id,
                            customer_id,
                            invoice_number,
                            subtotal,
                            discount_amount,
                            tax_amount,
                            grand_total,
                            payment_method,
                            payment_status,
                            sale_date
                         FROM sales
                         WHERE id = ?
                           AND branch_id = ?
                         LIMIT 1
                         FOR UPDATE'
                    );

                    $saleQuery->execute([
                        $saleId,
                        $userBranchId,
                    ]);
                }

                $lockedSale = $saleQuery->fetch(
                    PDO::FETCH_ASSOC
                );

                if (!$lockedSale) {
                    throw new RuntimeException(
                        'You cannot edit this sale.'
                    );
                }

                $branchId = (int) (
                    $lockedSale['branch_id']
                );

                $customerId = (int) (
                    $lockedSale['customer_id']
                    ?? 0
                );

                $oldTotal = round(
                    (float) $lockedSale['grand_total'],
                    2
                );

                $oldDiscount = round(
                    (float) (
                        $lockedSale['discount_amount']
                        ?? 0
                    ),
                    2
                );

                $oldPaymentMethod = strtolower(
                    (string) (
                        $lockedSale[
                            'payment_method'
                        ]
                    )
                );

                $invoiceNumber = (string) (
                    $lockedSale[
                        'invoice_number'
                    ]
                );

                $userId = (int) (
                    $_SESSION['user_id'] ?? 0
                );

                if ($userId <= 0) {
                    throw new RuntimeException(
                        'Your session is invalid.'
                    );
                }

                $itemQuery = $pdo->prepare(
                    'SELECT
                        id,
                        product_id,
                        product_name,
                        quantity,
                        unit_price,
                        line_total
                     FROM sale_items
                     WHERE sale_id = ?
                     ORDER BY id
                     FOR UPDATE'
                );

                $itemQuery->execute([
                    $saleId,
                ]);

                $currentItems =
                    $itemQuery->fetchAll(
                        PDO::FETCH_ASSOC
                    );

                if (count($currentItems) === 0) {
                    throw new RuntimeException(
                        'This sale has no items.'
                    );
                }

                $newItems = [];
                $newSubtotal = 0.00;

                foreach (
                    $currentItems as $item
                ) {
                    $itemId = (int) $item['id'];

                    $requestedQuantity =
                        filter_var(
                            $quantities[$itemId]
                                ?? $item['quantity'],
                            FILTER_VALIDATE_INT
                        );

                    if (
                        $requestedQuantity === false
                        || $requestedQuantity < 0
                    ) {
                        throw new RuntimeException(
                            'Invalid quantity for '
                            . $item['product_name']
                            . '.'
                        );
                    }

                    $quantity =
                        (int) $requestedQuantity;

                    if (
                        isset(
                            $removeItems[$itemId]
                        )
                        || $quantity <= 0
                    ) {
                        continue;
                    }

                    if ($quantity > 100000) {
                        throw new RuntimeException(
                            'The requested quantity is too large.'
                        );
                    }

                    $unitPrice = round(
                        (float) $item['unit_price'],
                        2
                    );

                    $lineTotal = round(
                        $unitPrice * $quantity,
                        2
                    );

                    $newItems[] = [
                        'id' => $itemId,
                        'product_id' => (int) (
                            $item['product_id']
                        ),
                        'product_name' => (string) (
                            $item['product_name']
                        ),
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'line_total' => $lineTotal,
                    ];

                    $newSubtotal = round(
                        $newSubtotal
                        + $lineTotal,
                        2
                    );
                }

                if (count($newItems) === 0) {
                    throw new RuntimeException(
                        'A sale must contain at least one product.'
                    );
                }

                $discountMode = strtolower(
                    trim(
                        (string) (
                            $_POST[
                                'discount_mode'
                            ] ?? 'percent'
                        )
                    )
                );

                if (
                    !in_array(
                        $discountMode,
                        [
                            'percent',
                            'amount',
                        ],
                        true
                    )
                ) {
                    $discountMode = 'percent';
                }

                $postedDiscountPercent = max(
                    0,
                    (float) (
                        $_POST[
                            'discount_percent'
                        ] ?? 0
                    )
                );

                $postedDiscountAmount = max(
                    0,
                    (float) (
                        $_POST[
                            'discount_amount'
                        ] ?? 0
                    )
                );

                if (
                    $postedDiscountPercent > 100
                ) {
                    throw new RuntimeException(
                        'Discount percentage cannot exceed 100%.'
                    );
                }

                if ($discountMode === 'percent') {
                    $discountPercent =
                        min(
                            100,
                            $postedDiscountPercent
                        );

                    $discountAmount = round(
                        $newSubtotal
                        * $discountPercent
                        / 100,
                        2
                    );
                } else {
                    $discountAmount = round(
                        min(
                            $newSubtotal,
                            $postedDiscountAmount
                        ),
                        2
                    );

                    $discountPercent =
                        $newSubtotal > 0
                            ? round(
                                $discountAmount
                                / $newSubtotal
                                * 100,
                                2
                            )
                            : 0.00;
                }

                $taxAmount = round(
                    (float) (
                        $lockedSale[
                            'tax_amount'
                        ] ?? 0
                    ),
                    2
                );

                $grandTotal = round(
                    $newSubtotal
                    - $discountAmount
                    + $taxAmount,
                    2
                );

                if ($paymentMethod === 'split') {
                    $splitTotal = round(
                        $cashAmount + $upiAmount,
                        2
                    );

                    if (
                        $cashAmount <= 0
                        || $upiAmount <= 0
                    ) {
                        throw new RuntimeException(
                            'For split payment, both Cash and UPI amounts are required.'
                        );
                    }

                    if (
                        abs(
                            $splitTotal - $grandTotal
                        ) > 0.01
                    ) {
                        throw new RuntimeException(
                            'Cash + UPI must equal the final bill total.'
                        );
                    }
                }

                if ($grandTotal <= 0) {
                    throw new RuntimeException(
                        'The final bill total must be greater than zero.'
                    );
                }

                $branchProductQuery = $pdo->prepare(
                    'SELECT id
                     FROM branch_products
                     WHERE branch_id = ?
                       AND product_id = ?
                       AND is_active = 1
                     LIMIT 1'
                );

                foreach (
                    $newItems as $item
                ) {
                    $branchProductQuery->execute([
                        $branchId,
                        $item['product_id'],
                    ]);

                    if (
                        !$branchProductQuery->fetch()
                    ) {
                        throw new RuntimeException(
                            'Product "'
                            . $item['product_name']
                            . '" is no longer available '
                            . 'for this branch.'
                        );
                    }
                }

                $recipeQuery = $pdo->prepare(
                    'SELECT
                        recipe_items.raw_material_id,
                        recipe_items.quantity_required
                     FROM recipes
                     INNER JOIN recipe_items
                        ON recipe_items.recipe_id =
                           recipes.id
                     WHERE recipes.product_id = ?
                       AND recipes.is_active = 1'
                );

                $oldRequirements = [];
                $newRequirements = [];

                foreach (
                    $currentItems as $item
                ) {
                    $productId = (int) (
                        $item['product_id']
                    );

                    $quantity = (int) (
                        $item['quantity']
                    );

                    if ($quantity <= 0) {
                        continue;
                    }

                    $recipeQuery->execute([
                        $productId,
                    ]);

                    foreach (
                        $recipeQuery->fetchAll()
                        as $recipe
                    ) {
                        $materialId = (int) (
                            $recipe[
                                'raw_material_id'
                            ]
                        );

                        $required =
                            (float) (
                                $recipe[
                                    'quantity_required'
                                ]
                            )
                            * $quantity;

                        $oldRequirements[
                            $materialId
                        ] =
                            (
                                $oldRequirements[
                                    $materialId
                                ] ?? 0
                            )
                            + $required;
                    }
                }

                foreach (
                    $newItems as $item
                ) {
                    $productId = (int) (
                        $item['product_id']
                    );

                    $quantity = (int) (
                        $item['quantity']
                    );

                    $recipeQuery->execute([
                        $productId,
                    ]);

                    foreach (
                        $recipeQuery->fetchAll()
                        as $recipe
                    ) {
                        $materialId = (int) (
                            $recipe[
                                'raw_material_id'
                            ]
                        );

                        $required =
                            (float) (
                                $recipe[
                                    'quantity_required'
                                ]
                            )
                            * $quantity;

                        $newRequirements[
                            $materialId
                        ] =
                            (
                                $newRequirements[
                                    $materialId
                                ] ?? 0
                            )
                            + $required;
                    }
                }

                $materialDifferences = [];

                $materialIds = array_unique(
                    array_merge(
                        array_keys(
                            $oldRequirements
                        ),
                        array_keys(
                            $newRequirements
                        )
                    )
                );

                foreach (
                    $materialIds as $materialId
                ) {
                    $oldQuantity =
                        (float) (
                            $oldRequirements[
                                $materialId
                            ] ?? 0
                        );

                    $newQuantity =
                        (float) (
                            $newRequirements[
                                $materialId
                            ] ?? 0
                        );

                    $difference = round(
                        $newQuantity
                        - $oldQuantity,
                        6
                    );

                    if (
                        abs($difference)
                        > 0.000001
                    ) {
                        $materialDifferences[
                            (int) $materialId
                        ] = $difference;
                    }
                }

                $stockQuery = $pdo->prepare(
                    'SELECT
                        current_quantity
                     FROM branch_stock
                     WHERE branch_id = ?
                       AND raw_material_id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $materialQuery = $pdo->prepare(
                    'SELECT
                        name
                     FROM raw_materials
                     WHERE id = ?
                     LIMIT 1'
                );

                foreach (
                    $materialDifferences
                    as $materialId => $difference
                ) {
                    if ($difference <= 0) {
                        continue;
                    }

                    $stockQuery->execute([
                        $branchId,
                        $materialId,
                    ]);

                    $stock = $stockQuery->fetch();

                    $available = $stock
                        ? (float) (
                            $stock[
                                'current_quantity'
                            ]
                        )
                        : 0.00;

                    if (
                        $available < $difference
                    ) {
                        $materialQuery->execute([
                            $materialId,
                        ]);

                        $material =
                            $materialQuery->fetch();

                        throw new RuntimeException(
                            'Insufficient inventory for '
                            . (
                                $material['name']
                                ?? 'a required material'
                            )
                            . '.'
                        );
                    }
                }

                $customer = null;

                if ($customerId > 0) {
                    $customerQuery = $pdo->prepare(
                        'SELECT
                            id,
                            full_name,
                            credit_limit,
                            credit_balance
                         FROM customers
                         WHERE id = ?
                           AND is_active = 1
                         LIMIT 1
                         FOR UPDATE'
                    );

                    $customerQuery->execute([
                        $customerId,
                    ]);

                    $customer =
                        $customerQuery->fetch();

                    if (!$customer) {
                        throw new RuntimeException(
                            'The customer linked to this sale '
                            . 'is no longer active.'
                        );
                    }
                }

                if (
                    $paymentMethod === 'credit'
                    && !$customer
                ) {
                    throw new RuntimeException(
                        'A customer is required for a credit sale.'
                    );
                }

                $oldCreditAmount =
                    $oldPaymentMethod === 'credit'
                        ? $oldTotal
                        : 0.00;

                $newCreditAmount =
                    $paymentMethod === 'credit'
                        ? $grandTotal
                        : 0.00;

                $creditDifference =
                    round(
                        $newCreditAmount
                        - $oldCreditAmount,
                        2
                    );

                if (
                    $customer
                    && $creditDifference > 0
                ) {
                    $currentCredit =
                        (float) (
                            $customer[
                                'credit_balance'
                            ]
                        );

                    $creditLimit =
                        (float) (
                            $customer[
                                'credit_limit'
                            ]
                        );

                    if (
                        $currentCredit
                        + $creditDifference
                        > $creditLimit
                    ) {
                        throw new RuntimeException(
                            'This edit exceeds the customer credit limit.'
                        );
                    }
                }

                if (
                    $customer
                    && $creditDifference < 0
                ) {
                    $currentCredit =
                        (float) (
                            $customer[
                                'credit_balance'
                            ]
                        );

                    $creditReduction =
                        abs(
                            $creditDifference
                        );

                    if (
                        $currentCredit
                        < $creditReduction
                    ) {
                        throw new RuntimeException(
                            'Customer credit balance is lower '
                            . 'than the amount that must be reversed.'
                        );
                    }
                }

                $updateStock = $pdo->prepare(
                    'UPDATE branch_stock
                     SET current_quantity =
                         current_quantity + ?
                     WHERE branch_id = ?
                       AND raw_material_id = ?'
                );

                $stockLog = $pdo->prepare(
                    'INSERT INTO stock_transactions (
                        branch_id,
                        raw_material_id,
                        transaction_type,
                        quantity,
                        unit_cost,
                        reference_number,
                        notes,
                        user_id
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );

                foreach (
                    $materialDifferences
                    as $materialId => $difference
                ) {
                    $updateStock->execute([
                        -$difference,
                        $branchId,
                        $materialId,
                    ]);

                    if (
                        $updateStock->rowCount() !== 1
                    ) {
                        throw new RuntimeException(
                            'Unable to update inventory.'
                        );
                    }

                    $transactionType =
                        $difference > 0
                            ? 'sale_edit_deduction'
                            : 'sale_edit_reversal';

                    $stockLog->execute([
                        $branchId,
                        $materialId,
                        $transactionType,
                        abs($difference),
                        0,
                        $invoiceNumber,
                        $difference > 0
                            ? 'Additional inventory consumed after sale edit.'
                            : 'Inventory restored after sale edit.',
                        $userId,
                    ]);
                }

                if (
                    $customer
                    && abs($creditDifference)
                    > 0.001
                ) {
                    $updateCredit = $pdo->prepare(
                        'UPDATE customers
                         SET credit_balance =
                             credit_balance + ?
                         WHERE id = ?'
                    );

                    $updateCredit->execute([
                        $creditDifference,
                        $customerId,
                    ]);
                }

                $updateItem = $pdo->prepare(
                    'UPDATE sale_items
                     SET
                        quantity = ?,
                        line_total = ?
                     WHERE id = ?
                       AND sale_id = ?'
                );

                $deleteItem = $pdo->prepare(
                    'DELETE FROM sale_items
                     WHERE id = ?
                       AND sale_id = ?'
                );

                $newItemIds = [];

                foreach (
                    $newItems as $item
                ) {
                    $newItemIds[] =
                        $item['id'];

                    $updateItem->execute([
                        $item['quantity'],
                        $item['line_total'],
                        $item['id'],
                        $saleId,
                    ]);
                }

                foreach (
                    $currentItems as $item
                ) {
                    $itemId =
                        (int) $item['id'];

                    if (
                        !in_array(
                            $itemId,
                            $newItemIds,
                            true
                        )
                    ) {
                        $deleteItem->execute([
                            $itemId,
                            $saleId,
                        ]);
                    }
                }

                $deletePayments = $pdo->prepare(
                    'DELETE FROM sale_payments
                     WHERE sale_id = ?'
                );

                $deletePayments->execute([
                    $saleId,
                ]);

                if (
                    $paymentMethod === 'split'
                ) {
                    $paymentInsert = $pdo->prepare(
                        'INSERT INTO sale_payments (
                            sale_id,
                            payment_method,
                            amount
                         ) VALUES (?, ?, ?)'
                    );

                    $paymentInsert->execute([
                        $saleId,
                        'cash',
                        $cashAmount,
                    ]);

                    $paymentInsert->execute([
                        $saleId,
                        'upi',
                        $upiAmount,
                    ]);
                } elseif (
                    $paymentMethod !== 'credit'
                ) {
                    $paymentInsert = $pdo->prepare(
                        'INSERT INTO sale_payments (
                            sale_id,
                            payment_method,
                            amount
                         ) VALUES (?, ?, ?)'
                    );

                    $paymentInsert->execute([
                        $saleId,
                        $paymentMethod,
                        $grandTotal,
                    ]);
                }

                if ($isAdmin) {
                    $updateSale = $pdo->prepare(
                        'UPDATE sales
                         SET
                            subtotal = ?,
                            discount_amount = ?,
                            tax_amount = ?,
                            grand_total = ?,
                            payment_method = ?,
                            payment_status = ?
                         WHERE id = ?'
                    );

                    $updateSale->execute([
                        $newSubtotal,
                        $discountAmount,
                        $taxAmount,
                        $grandTotal,
                        $paymentMethod,
                        $paymentMethod === 'credit'
                            ? 'pending'
                            : 'paid',
                        $saleId,
                    ]);
                } else {
                    $updateSale = $pdo->prepare(
                        'UPDATE sales
                         SET
                            subtotal = ?,
                            discount_amount = ?,
                            tax_amount = ?,
                            grand_total = ?,
                            payment_method = ?,
                            payment_status = ?
                         WHERE id = ?
                           AND branch_id = ?'
                    );

                    $updateSale->execute([
                        $newSubtotal,
                        $discountAmount,
                        $taxAmount,
                        $grandTotal,
                        $paymentMethod,
                        $paymentMethod === 'credit'
                            ? 'pending'
                            : 'paid',
                        $saleId,
                        $userBranchId,
                    ]);
                }

                if (
                    $updateSale->rowCount() !== 1
                ) {
                    throw new RuntimeException(
                        'The sale could not be updated.'
                    );
                }

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Sale updated successfully.';

                redirect(
                    'invoice.php?id=' . $saleId
                );
            } catch (Throwable $exception) {
                if (
                    $pdo->inTransaction()
                ) {
                    $pdo->rollBack();
                }

                $error =
                    $exception->getMessage();
            }
        }
    }
}

$sale = load_editable_sale(
    db(),
    $saleId,
    $isAdmin,
    $userBranchId
);

if (!$sale) {
    http_response_code(403);
    exit('You cannot edit this sale.');
}

$itemQuery = db()->prepare(
    'SELECT
        id,
        product_name,
        quantity,
        unit_price,
        line_total
     FROM sale_items
     WHERE sale_id = ?
     ORDER BY id'
);

$itemQuery->execute([
    $saleId,
]);

$items = $itemQuery->fetchAll(
    PDO::FETCH_ASSOC
);

$paymentQuery = db()->prepare(
    'SELECT
        payment_method,
        amount
     FROM sale_payments
     WHERE sale_id = ?
     ORDER BY id'
);

$paymentQuery->execute([
    $saleId,
]);

$existingPayments = $paymentQuery->fetchAll(
    PDO::FETCH_ASSOC
);

$existingCashAmount = 0.00;
$existingUpiAmount = 0.00;

foreach ($existingPayments as $payment) {
    $method = strtolower(
        (string) (
            $payment['payment_method'] ?? ''
        )
    );

    $amount = round(
        (float) (
            $payment['amount'] ?? 0
        ),
        2
    );

    if ($method === 'cash') {
        $existingCashAmount += $amount;
    } elseif ($method === 'upi') {
        $existingUpiAmount += $amount;
    }
}

$existingCashAmount = round(
    $existingCashAmount,
    2
);

$existingUpiAmount = round(
    $existingUpiAmount,
    2
);

$currentSubtotal = round(
    (float) (
        $sale['subtotal'] ?? 0
    ),
    2
);

$currentDiscount = round(
    (float) (
        $sale['discount_amount'] ?? 0
    ),
    2
);

$currentDiscountPercent =
    $currentSubtotal > 0
        ? round(
            $currentDiscount
            / $currentSubtotal
            * 100,
            2
        )
        : 0.00;
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    >

    <title>
        Edit Sale · <?= e(APP_NAME) ?>
    </title>

    <link
        rel="stylesheet"
        href="<?= e(
            url('assets/css/dashboard.css')
        ) ?>"
    >

    <style>
        .edit-sale-layout {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 360px;
            gap: 20px;
        }

        .edit-card {
            background: #fff;
            border: 1px solid #e2eaf1;
            border-radius: 14px;
            padding: 20px;
        }

        .edit-card h2 {
            margin: 0 0 6px;
        }

        .edit-card > p {
            color: #718096;
            margin-top: 0;
        }

        .edit-table {
            width: 100%;
            border-collapse: collapse;
        }

        .edit-table th,
        .edit-table td {
            padding: 12px 8px;
            border-bottom: 1px solid #edf2f7;
            text-align: left;
        }

        .edit-table th:last-child,
        .edit-table td:last-child {
            text-align: right;
        }

        .edit-quantity {
            width: 90px;
            padding: 9px;
            border: 1px solid #d5e0e9;
            border-radius: 8px;
        }

        .remove-label {
            color: #c53030;
            font-size: 13px;
        }

        .discount-switch {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
            background: #f1f5f9;
            padding: 5px;
            border-radius: 10px;
            margin: 14px 0;
        }

        .discount-switch button {
            border: 0;
            background: transparent;
            padding: 9px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            color: #64748b;
        }

        .discount-switch button.active {
            background: #fff;
            color: #1674c8;
            box-shadow: 0 2px 6px rgba(0, 0, 0, .08);
        }

        .discount-input {
            position: relative;
        }

        .discount-input span {
            position: absolute;
            top: 50%;
            transform: translateY(-50%);
            font-weight: 700;
            color: #64748b;
        }

        .discount-input .left-symbol {
            left: 12px;
        }

        .discount-input .right-symbol {
            right: 12px;
        }

        .discount-input input {
            width: 100%;
            box-sizing: border-box;
            padding: 12px 35px;
            border: 1px solid #d5e0e9;
            border-radius: 9px;
            font-size: 15px;
        }

        .discount-preview {
            display: flex;
            justify-content: space-between;
            padding: 10px 12px;
            margin-top: 10px;
            background: #f7fbff;
            border-radius: 9px;
            color: #64748b;
        }

        .discount-preview strong {
            color: #c53030;
        }

        .payment-select {
            width: 100%;
            box-sizing: border-box;
            padding: 11px;
            border: 1px solid #d5e0e9;
            border-radius: 9px;
            background: #fff;
            margin-top: 7px;
        }

        .split-payment {
            display: none;
            margin-top: 14px;
            padding: 14px;
            border: 1px solid #dceaf5;
            border-radius: 11px;
            background: #f8fcff;
        }

        .split-payment.visible {
            display: block;
        }

        .split-payment-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .split-payment-field label {
            display: block;
            margin-bottom: 6px;
            color: #64748b;
            font-size: 12px;
            font-weight: 700;
        }

        .split-payment-field input {
            width: 100%;
            box-sizing: border-box;
            padding: 10px 11px;
            border: 1px solid #d5e0e9;
            border-radius: 8px;
            background: #fff;
        }

        .split-payment-remaining {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px dashed #cbd5e1;
            color: #64748b;
            font-size: 13px;
        }

        .split-payment-remaining strong {
            color: #18324b;
        }

        .split-payment-remaining.invalid strong {
            color: #c53030;
        }

        .split-payment-remaining.valid strong {
            color: #227548;
        }

        @media (max-width: 600px) {
            .split-payment-grid {
                grid-template-columns: 1fr;
            }
        }

        .summary {
            margin-top: 20px;
        }

        .summary-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            color: #64748b;
        }

        .summary-row strong {
            color: #18324b;
        }

        .summary-row.discount {
            color: #c53030;
        }

        .summary-row.total {
            border-top: 2px solid #18324b;
            margin-top: 8px;
            padding-top: 12px;
            font-size: 20px;
            font-weight: 800;
            color: #18324b;
        }

        .save-button {
            width: 100%;
            margin-top: 18px;
            padding: 13px;
            border: 0;
            border-radius: 10px;
            background: #1674c8;
            color: #fff;
            font-weight: 700;
            cursor: pointer;
        }

        @media (max-width: 900px) {
            .edit-sale-layout {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

<aside class="sidebar">

    <div class="brand">

        <div class="brand-icon">
            B
        </div>

        <div>
            <strong>
                BusinessOS
            </strong>

            <small>
                Buba Junction
            </small>
        </div>

    </div>

    <nav>

        <?php if (!$isBranchStaff): ?>

            <a href="dashboard.php">
                Dashboard
            </a>

        <?php endif; ?>

        <a href="pos.php">
            POS Billing
        </a>

        <a
            href="sales.php"
            class="active"
        >
            Sales List
        </a>

        <?php if (!$isBranchStaff): ?>

            <?php if (
                has_permission('reports.view')
            ): ?>

                <a href="reports.php">
                    Reports
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('customers.manage')
            ): ?>

                <a href="customer.php">
                    Customers
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('products.manage')
            ): ?>

                <a href="products.php">
                    Products
                </a>

                <a href="recipes.php">
                    Recipes
                </a>

                <a href="branch_menu.php">
                    Branch Menu
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('inventory.view')
            ): ?>

                <a href="inventory.php">
                    Inventory
                </a>

            <?php endif; ?>

            <?php if ($isAdmin): ?>

                <a href="users.php">
                    Users
                </a>

                <a href="branches.php">
                    Branches
                </a>

            <?php endif; ?>

        <?php endif; ?>

    </nav>

    <a
        class="logout-link"
        href="logout.php"
    >
        Sign out
    </a>

</aside>

<main class="main-content">

    <header class="topbar">

        <span class="branch-badge">
            <?= e(
                (string) $sale['branch_name']
            ) ?>
        </span>

        <div class="profile">

            <span class="avatar">
                <?= e(
                    strtoupper(
                        substr(
                            (string) (
                                $_SESSION[
                                    'user_name'
                                ] ?? 'U'
                            ),
                            0,
                            1
                        )
                    )
                ) ?>
            </span>

            <div>

                <strong>
                    <?= e(
                        (string) (
                            $_SESSION[
                                'user_name'
                            ] ?? 'User'
                        )
                    ) ?>
                </strong>

                <small>
                    <?= e(
                        ucfirst(
                            current_user_role()
                        )
                    ) ?>
                </small>

            </div>

        </div>

    </header>

    <section class="content">

        <div class="page-header">

            <div>

                <small>
                    EDIT COMPLETED SALE
                </small>

                <h1>
                    <?= e(
                        (string) (
                            $sale[
                                'invoice_number'
                            ]
                        )
                    ) ?>
                </h1>

                <p>
                    <?= e(
                        date(
                            'd M Y, h:i A',
                            strtotime(
                                (string) (
                                    $sale[
                                        'sale_date'
                                    ]
                                )
                            )
                        )
                    ) ?>
                </p>

            </div>

            <button
                class="primary-button"
                type="button"
                onclick="window.location.href='invoice.php?id=<?= $saleId ?>'"
            >
                View Invoice
            </button>

        </div>

        <?php if ($error !== ''): ?>

            <div class="message message-error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <form
            method="post"
            id="editSaleForm"
        >

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(
                    csrf_token()
                ) ?>"
            >

            <input
                type="hidden"
                name="sale_id"
                value="<?= $saleId ?>"
            >

            <input
                type="hidden"
                name="discount_mode"
                id="discountMode"
                value="percent"
            >

            <div class="edit-sale-layout">

                <div>

                    <article class="edit-card">

                        <h2>
                            Sale Items
                        </h2>

                        <p>
                            Change quantities or remove products.
                        </p>

                        <div class="table-wrap">

                            <table class="edit-table">

                                <thead>

                                    <tr>

                                        <th>
                                            Product
                                        </th>

                                        <th>
                                            Price
                                        </th>

                                        <th>
                                            Quantity
                                        </th>

                                        <th>
                                            Remove
                                        </th>

                                    </tr>

                                </thead>

                                <tbody>

                                    <?php foreach (
                                        $items as $item
                                    ): ?>

                                        <tr>

                                            <td>
                                                <strong>
                                                    <?= e(
                                                        (string) (
                                                            $item[
                                                                'product_name'
                                                            ]
                                                        )
                                                    ) ?>
                                                </strong>
                                            </td>

                                            <td>
                                                ₹<?= number_format(
                                                    (float) (
                                                        $item[
                                                            'unit_price'
                                                        ]
                                                    ),
                                                    0
                                                ) ?>
                                            </td>

                                            <td>
                                                <input
                                                    class="edit-quantity"
                                                    type="number"
                                                    name="quantity[<?= (int) $item['id'] ?>]"
                                                    min="0"
                                                    max="100000"
                                                    step="1"
                                                    value="<?= (int) $item['quantity'] ?>"
                                                >
                                            </td>

                                            <td>

                                                <label class="remove-label">

                                                    <input
                                                        type="checkbox"
                                                        name="remove[<?= (int) $item['id'] ?>]"
                                                        value="1"
                                                    >

                                                    Remove

                                                </label>

                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                </tbody>

                            </table>

                        </div>

                    </article>

                </div>

                <div>

                    <article class="edit-card">

                        <h2>
                            Discount
                        </h2>

                        <p>
                            Choose percentage or rupee amount.
                        </p>

                        <div class="discount-switch">

                            <button
                                type="button"
                                id="percentMode"
                                class="active"
                            >
                                Percentage %
                            </button>

                            <button
                                type="button"
                                id="amountMode"
                            >
                                Amount ₹
                            </button>

                        </div>

                        <div
                            class="discount-input"
                            id="percentInput"
                        >

                            <span class="right-symbol">
                                %
                            </span>

                            <input
                                type="number"
                                name="discount_percent"
                                id="discountPercent"
                                min="0"
                                max="100"
                                step="0.01"
                                value="<?= e(
                                    (string) $currentDiscountPercent
                                ) ?>"
                            >

                        </div>

                        <div
                            class="discount-input"
                            id="amountInput"
                            hidden
                        >

                            <span class="left-symbol">
                                ₹
                            </span>

                            <input
                                type="number"
                                name="discount_amount"
                                id="discountAmount"
                                min="0"
                                step="1"
                                value="<?= e(
                                    (string) $currentDiscount
                                ) ?>"
                            >

                        </div>

                        <div class="discount-preview">

                            <span>
                                Discount applied
                            </span>

                            <strong id="discountPreview">
                                -₹<?= number_format(
                                    $currentDiscount,
                                    2
                                ) ?>
                            </strong>

                        </div>

                    </article>

                    <article class="edit-card">

                        <h2>
                            Payment
                        </h2>

                        <label>
                            Payment method

                            <select
                                class="payment-select"
                                name="payment_method"
                                id="paymentMethod"
                                required
                            >

                                <option
                                    value="cash"
                                    <?= $sale[
                                        'payment_method'
                                    ] === 'cash'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Cash
                                </option>

                                <option
                                    value="upi"
                                    <?= $sale[
                                        'payment_method'
                                    ] === 'upi'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    UPI
                                </option>

                                <option
                                    value="card"
                                    <?= $sale[
                                        'payment_method'
                                    ] === 'card'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Card
                                </option>

                                <option
                                    value="credit"
                                    <?= $sale[
                                        'payment_method'
                                    ] === 'credit'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Credit
                                </option>

                                <option
                                    value="split"
                                    <?= $sale[
                                        'payment_method'
                                    ] === 'split'
                                        ? 'selected'
                                        : '' ?>
                                >
                                    Split Cash + UPI
                                </option>

                            </select>

                        </label>

                        <div
                            class="split-payment"
                            id="splitPayment"
                        >

                            <div class="split-payment-grid">

                                <div class="split-payment-field">

                                    <label for="cashAmount">
                                        Cash
                                    </label>

                                    <input
                                        type="number"
                                        name="cash_amount"
                                        id="cashAmount"
                                        min="0"
                                        step="1"
                                        inputmode="numeric"
                                        value="<?= e(
                                            number_format(
                                                $existingCashAmount,
                                                2,
                                                '.',
                                                ''
                                            )
                                        ) ?>"
                                    >

                                </div>

                                <div class="split-payment-field">

                                    <label for="upiAmount">
                                        UPI
                                    </label>

                                    <input
                                        type="number"
                                        name="upi_amount"
                                        id="upiAmount"
                                        min="0"
                                        step="1"
                                        inputmode="numeric"
                                        value="<?= e(
                                            number_format(
                                                $existingUpiAmount,
                                                2,
                                                '.',
                                                ''
                                            )
                                        ) ?>"
                                    >

                                </div>

                            </div>

                            <div
                                class="split-payment-remaining"
                                id="splitPaymentRemaining"
                            >

                                <span>
                                    Remaining
                                </span>

                                <strong id="splitRemaining">
                                    ₹0.00
                                </strong>

                            </div>

                        </div>

                    </article>

                    </article>

                    <article class="edit-card">

                        <h2>
                            Bill Summary
                        </h2>

                        <div class="summary">

                            <div class="summary-row">

                                <span>
                                    Subtotal
                                </span>

                                <strong id="summarySubtotal">
                                    ₹<?= number_format(
                                        $currentSubtotal,
                                        0
                                    ) ?>
                                </strong>

                            </div>

                            <div class="summary-row discount">

                                <span>
                                    Discount
                                </span>

                                <strong id="summaryDiscount">
                                    -₹<?= number_format(
                                        $currentDiscount,
                                        0
                                    ) ?>
                                </strong>

                            </div>

                            <?php if (
                                (float) (
                                    $sale[
                                        'tax_amount'
                                    ] ?? 0
                                ) > 0
                            ): ?>

                                <div class="summary-row">

                                    <span>
                                        Tax
                                    </span>

                                    <strong>
                                        ₹<?= number_format(
                                            (float) (
                                                $sale[
                                                    'tax_amount'
                                                ]
                                            ),
                                            2
                                        ) ?>
                                    </strong>

                                </div>

                            <?php endif; ?>

                            <div class="summary-row total">

                                <span>
                                    Total
                                </span>

                                <strong id="summaryTotal">
                                    ₹<?= number_format(
                                        (float) (
                                            $sale[
                                                'grand_total'
                                            ]
                                        ),
                                        0
                                    ) ?>
                                </strong>

                            </div>

                        </div>

                        <button
                            type="submit"
                            class="save-button"
                        >
                            Save Sale Changes
                        </button>

                    </article>

                </div>

            </div>

        </form>

    </section>

</main>

<script>
(function () {
    'use strict';

    const percentMode =
        document.getElementById(
            'percentMode'
        );

    const amountMode =
        document.getElementById(
            'amountMode'
        );

    const percentInput =
        document.getElementById(
            'percentInput'
        );

    const amountInput =
        document.getElementById(
            'amountInput'
        );

    const discountPercent =
        document.getElementById(
            'discountPercent'
        );

    const discountAmount =
        document.getElementById(
            'discountAmount'
        );

    const discountMode =
        document.getElementById(
            'discountMode'
        );

    const discountPreview =
        document.getElementById(
            'discountPreview'
        );

    const summarySubtotal =
        document.getElementById(
            'summarySubtotal'
        );

    const summaryDiscount =
        document.getElementById(
            'summaryDiscount'
        );

    const summaryTotal =
        document.getElementById(
            'summaryTotal'
        );

    const paymentMethod =
        document.getElementById(
            'paymentMethod'
        );

    const splitPayment =
        document.getElementById(
            'splitPayment'
        );

    const cashAmount =
        document.getElementById(
            'cashAmount'
        );

    const upiAmount =
        document.getElementById(
            'upiAmount'
        );

    const splitRemaining =
        document.getElementById(
            'splitRemaining'
        );

    const splitPaymentRemaining =
        document.getElementById(
            'splitPaymentRemaining'
        );

    const quantityInputs =
        document.querySelectorAll(
            '.edit-quantity'
        );

    const removeInputs =
        document.querySelectorAll(
            'input[type="checkbox"][name^="remove"]'
        );

    let mode = 'percent';

    function number(value) {
        const parsed =
            Number(value);

        return Number.isFinite(parsed)
            ? parsed
            : 0;
    }

    function money(value) {
        return Math.round(
            number(value)
        ).toString();
    }

    function getSubtotal() {
        let subtotal = 0;

        document
            .querySelectorAll(
                '.edit-table tbody tr'
            )
            .forEach(function (row) {
                const quantityInput =
                    row.querySelector(
                        '.edit-quantity'
                    );

                if (!quantityInput) {
                    return;
                }

                const quantity =
                    Math.max(
                        0,
                        number(
                            quantityInput.value
                        )
                    );

                const priceText =
                    row.children[1]
                        ?.textContent
                        ?? '';

                const price =
                    number(
                        priceText.replace(
                            /[^\d.-]/g,
                            ''
                        )
                    );

                const remove =
                    row.querySelector(
                        'input[type="checkbox"]'
                    );

                if (
                    remove
                    && remove.checked
                ) {
                    return;
                }

                subtotal +=
                    quantity * price;
            });

        return Math.round(
            subtotal * 100
        ) / 100;
    }

    function getFinalTotal() {
        const subtotal =
            getSubtotal();

        let percent =
            number(
                discountPercent.value
            );

        let amount =
            number(
                discountAmount.value
            );

        if (mode === 'percent') {
            percent =
                Math.max(
                    0,
                    Math.min(100, percent)
                );

            amount =
                subtotal
                * percent
                / 100;

            amount =
                Math.round(
                    amount * 100
                ) / 100;
        } else {
            amount =
                Math.max(
                    0,
                    Math.min(
                        subtotal,
                        amount
                    )
                );
        }

        const tax =
            <?= json_encode(
                (float) (
                    $sale[
                        'tax_amount'
                    ] ?? 0
                )
            ) ?>;

        return Math.max(
            0,
            subtotal
            - amount
            + tax
        );
    }

    function updateSplitPayment() {
        const isSplit =
            paymentMethod.value === 'split';

        splitPayment.classList.toggle(
            'visible',
            isSplit
        );

        if (!isSplit) {
            splitPaymentRemaining.classList.remove(
                'valid',
                'invalid'
            );

            return;
        }

        const total =
            getFinalTotal();

        let cash =
            Math.max(
                0,
                number(cashAmount.value)
            );

        let upi =
            Math.max(
                0,
                number(upiAmount.value)
            );

        const entered =
            Math.round(
                (cash + upi) * 100
            ) / 100;

        const remaining =
            Math.round(
                (total - entered) * 100
            ) / 100;

        splitRemaining.textContent =
            '₹' + money(
                Math.abs(remaining) < 0.01
                    ? 0
                    : remaining
            );

        splitPaymentRemaining.classList.toggle(
            'valid',
            Math.abs(remaining) <= 0.01
            && cash > 0
            && upi > 0
        );

        splitPaymentRemaining.classList.toggle(
            'invalid',
            Math.abs(remaining) > 0.01
            || cash <= 0
            || upi <= 0
        );
    }

    function autoFillUpiFromCash() {
        if (
            paymentMethod.value !== 'split'
        ) {
            return;
        }

        const total =
            getFinalTotal();

        const cash =
            Math.max(
                0,
                number(cashAmount.value)
            );

        const upi =
            Math.max(
                0,
                total - cash
            );

        upiAmount.value =
            money(upi);

        updateSplitPayment();
    }

    function calculate() {
        const subtotal =
            getSubtotal();

        let percent =
            number(
                discountPercent.value
            );

        let amount =
            number(
                discountAmount.value
            );

        if (mode === 'percent') {
            percent =
                Math.max(
                    0,
                    Math.min(100, percent)
                );

            amount =
                subtotal
                * percent
                / 100;

            amount =
                Math.round(
                    amount * 100
                ) / 100;

            discountPercent.value =
                money(percent);

            discountAmount.value =
                Math.round(amount).toString();
        } else {
            amount =
                Math.max(
                    0,
                    Math.min(
                        subtotal,
                        amount
                    )
                );

            percent =
                subtotal > 0
                    ? amount
                        / subtotal
                        * 100
                    : 0;

            percent =
                Math.round(
                    percent * 100
                ) / 100;

            discountAmount.value =
                Math.round(amount).toString();

            discountPercent.value =
                money(percent);
        }

        const tax =
            <?= json_encode(
                (float) (
                    $sale[
                        'tax_amount'
                    ] ?? 0
                )
            ) ?>;

        const total =
            Math.max(
                0,
                subtotal
                - amount
                + tax
            );

        summarySubtotal.textContent =
            '₹' + money(subtotal);

        discountPreview.textContent =
            '-₹' + money(amount);

        summaryDiscount.textContent =
            '-₹' + money(amount);

        summaryTotal.textContent =
            '₹' + money(total);

        updateSplitPayment();
    }

    function activatePercentMode() {
        mode = 'percent';

        discountMode.value =
            'percent';

        percentMode.classList.add(
            'active'
        );

        amountMode.classList.remove(
            'active'
        );

        percentInput.hidden =
            false;

        amountInput.hidden =
            true;

        calculate();
    }

    function activateAmountMode() {
        mode = 'amount';

        discountMode.value =
            'amount';

        amountMode.classList.add(
            'active'
        );

        percentMode.classList.remove(
            'active'
        );

        percentInput.hidden =
            true;

        amountInput.hidden =
            false;

        calculate();
    }

    percentMode.addEventListener(
        'click',
        activatePercentMode
    );

    amountMode.addEventListener(
        'click',
        activateAmountMode
    );

    discountPercent.addEventListener(
        'input',
        calculate
    );

    discountAmount.addEventListener(
        'input',
        calculate
    );

    quantityInputs.forEach(
        function (input) {
            input.addEventListener(
                'input',
                calculate
            );
        }
    );

    removeInputs.forEach(
        function (input) {
            input.addEventListener(
                'change',
                calculate
            );
        }
    );

    paymentMethod.addEventListener(
        'change',
        function () {
            if (
                paymentMethod.value === 'split'
                && number(cashAmount.value) <= 0
                && number(upiAmount.value) <= 0
            ) {
                cashAmount.value = '0.00';
                upiAmount.value =
                    money(getFinalTotal());
            }

            updateSplitPayment();
        }
    );

    cashAmount.addEventListener(
        'input',
        function () {
            autoFillUpiFromCash();
        }
    );

    upiAmount.addEventListener(
        'input',
        function () {
            updateSplitPayment();
        }
    );

    document
        .getElementById('editSaleForm')
        .addEventListener(
            'submit',
            function (event) {
                calculate();

                const subtotal =
                    getSubtotal();

                const amount =
                    number(
                        discountAmount.value
                    );

                if (amount < 0) {
                    event.preventDefault();

                    alert(
                        'Discount cannot be negative.'
                    );

                    return;
                }

                if (
                    amount > subtotal
                ) {
                    event.preventDefault();

                    alert(
                        'Discount cannot be greater than the subtotal.'
                    );

                    return;
                }

                if (
                    paymentMethod.value === 'split'
                ) {
                    const total =
                        getFinalTotal();

                    const cash =
                        number(
                            cashAmount.value
                        );

                    const upi =
                        number(
                            upiAmount.value
                        );

                    const splitTotal =
                        Math.round(
                            (cash + upi) * 100
                        ) / 100;

                    if (
                        cash <= 0
                        || upi <= 0
                        || Math.abs(
                            splitTotal - total
                        ) > 0.01
                    ) {
                        event.preventDefault();

                        alert(
                            'Cash + UPI must equal the final bill total.'
                        );
                    }
                }
            }
        );

    if (
        paymentMethod.value === 'split'
    ) {
        splitPayment.classList.add(
            'visible'
        );
    }

    calculate();
})();
</script>

</body>
</html>