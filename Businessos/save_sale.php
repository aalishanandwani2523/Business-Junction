<?php
// File: save_sale.php

declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('pos.view');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('pos.php');
}

if (!valid_csrf_token()) {
    $_SESSION['flash_error'] =
        'Your session expired. Please try again.';

    redirect('pos.php');
}

$cartJson = (string) (
    $_POST['cart_json']
    ?? $_POST['cart']
    ?? $_POST['cart_data']
    ?? $_POST['items']
    ?? ''
);

$cart = json_decode(
    $cartJson,
    true
);

if (!is_array($cart) || count($cart) === 0) {
    $_SESSION['flash_error'] =
        'Please add at least one product to the bill.';

    redirect('pos.php');
}

$isAdmin = is_admin_user();

$userId = (int) (
    $_SESSION['user_id'] ?? 0
);

if ($userId <= 0) {
    $_SESSION['flash_error'] =
        'Your session is invalid. Please sign in again.';

    redirect('login.php');
}

/*
 * Branch users always use their authenticated branch.
 * A posted branch_id is ignored for them.
 */
$branchId = user_branch_id();

if ($isAdmin) {
    $requestedBranchId = (int) (
        $_POST['branch_id'] ?? $branchId
    );

    if ($requestedBranchId <= 0) {
        $_SESSION['flash_error'] =
            'Please select a valid branch.';

        redirect('pos.php');
    }

    $branchCheck = db()->prepare(
        'SELECT
            id,
            name
         FROM branches
         WHERE id = ?
           AND is_active = 1
         LIMIT 1'
    );

    $branchCheck->execute([
        $requestedBranchId,
    ]);

    $selectedBranch = $branchCheck->fetch();

    if (!$selectedBranch) {
        $_SESSION['flash_error'] =
            'The selected branch is invalid or inactive.';

        redirect('pos.php');
    }

    $branchId = (int) $selectedBranch['id'];
} else {
    if ($branchId <= 0) {
        $_SESSION['flash_error'] =
            'No valid branch is assigned to your account.';

        redirect('pos.php');
    }

    $branchCheck = db()->prepare(
        'SELECT
            id
         FROM branches
         WHERE id = ?
           AND is_active = 1
         LIMIT 1'
    );

    $branchCheck->execute([
        $branchId,
    ]);

    if (!$branchCheck->fetch()) {
        $_SESSION['flash_error'] =
            'Your assigned branch is inactive or unavailable.';

        redirect('pos.php');
    }
}

$paymentMethod = strtolower(
    trim(
        (string) (
            $_POST['payment_method']
            ?? 'cash'
        )
    )
);

$allowedPaymentMethods = [
    'cash',
    'upi',
    'card',
    'credit',
    'split',
];

if (!in_array(
    $paymentMethod,
    $allowedPaymentMethods,
    true
)) {
    $_SESSION['flash_error'] =
        'Invalid payment method.';

    redirect(
        'pos.php?branch_id=' . $branchId
    );
}

$customerId = (int) (
    $_POST['customer_id'] ?? 0
);

/*
 * Discount values are received from the UI for convenience,
 * but the final discount is recalculated on the server.
 */
$postedDiscountAmount = round(
    max(
        0,
        (float) (
            $_POST['discount_amount'] ?? 0
        )
    ),
    2
);

$postedDiscountPercent = round(
    max(
        0,
        (float) (
            $_POST['discount_percent'] ?? 0
        )
    ),
    2
);

$discountMode = strtolower(
    trim(
        (string) (
            $_POST['discount_mode'] ?? 'percent'
        )
    )
);

if (!in_array(
    $discountMode,
    ['percent', 'amount'],
    true
)) {
    $discountMode = 'percent';
}

if ($postedDiscountPercent > 100) {
    $_SESSION['flash_error'] =
        'Discount percentage cannot exceed 100%.';

    redirect(
        'pos.php?branch_id=' . $branchId
    );
}

try {
    $pdo = db();

    $pdo->beginTransaction();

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

        $customer = $customerQuery->fetch();

        if (!$customer) {
            throw new RuntimeException(
                'The selected customer is not active.'
            );
        }
    }

    if (
        $paymentMethod === 'credit'
        && !$customer
    ) {
        throw new RuntimeException(
            'Select a customer before creating a credit sale.'
        );
    }

    /*
     * Product prices come from the branch database.
     * Browser-submitted prices are ignored.
     */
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
         LIMIT 1
         FOR UPDATE'
    );

    $recipeQuery = $pdo->prepare(
        'SELECT
            recipe_items.raw_material_id,
            recipe_items.quantity_required
         FROM recipes
         INNER JOIN recipe_items
            ON recipe_items.recipe_id = recipes.id
         WHERE recipes.product_id = ?
           AND recipes.is_active = 1'
    );

    $saleItems = [];

    $recipeRequirements = [];

    $subtotal = 0.00;

    foreach ($cart as $cartItem) {
        if (!is_array($cartItem)) {
            continue;
        }

        $productId = (int) (
            $cartItem['product_id']
            ?? $cartItem['id']
            ?? 0
        );

        $quantity = (int) (
            $cartItem['quantity']
            ?? $cartItem['qty']
            ?? 0
        );

        if (
            $productId <= 0
            || $quantity <= 0
        ) {
            continue;
        }

        if ($quantity > 100000) {
            throw new RuntimeException(
                'The requested product quantity is too large.'
            );
        }

        $productQuery->execute([
            $branchId,
            $productId,
        ]);

        $product = $productQuery->fetch();

        if (!$product) {
            throw new RuntimeException(
                'One or more products are unavailable '
                . 'for this branch.'
            );
        }

        $unitPrice = round(
            (float) $product['selling_price'],
            2
        );

        if ($unitPrice <= 0) {
            throw new RuntimeException(
                'Product "'
                . $product['name']
                . '" has an invalid branch price.'
            );
        }

        $lineTotal = round(
            $unitPrice * $quantity,
            2
        );

        $subtotal = round(
            $subtotal + $lineTotal,
            2
        );

        $saleItems[] = [
            'product_id' => (int) $product['id'],
            'product_name' => (string) $product['name'],
            'unit_price' => $unitPrice,
            'quantity' => $quantity,
            'line_total' => $lineTotal,
        ];

        $recipeQuery->execute([
            (int) $product['id'],
        ]);

        foreach (
            $recipeQuery->fetchAll()
            as $recipeItem
        ) {
            $materialId = (int) (
                $recipeItem['raw_material_id']
            );

            $requiredQuantity = round(
                (float) $recipeItem[
                    'quantity_required'
                ] * $quantity,
                6
            );

            $recipeRequirements[$materialId] =
                (
                    $recipeRequirements[$materialId]
                    ?? 0
                )
                + $requiredQuantity;
        }
    }

    if (count($saleItems) === 0) {
        throw new RuntimeException(
            'Please add valid products to the bill.'
        );
    }

    /*
     * Calculate the discount from the selected UI mode.
     * The browser never determines the final bill total.
     */
    if ($discountMode === 'amount') {
        if ($postedDiscountAmount > $subtotal) {
            throw new RuntimeException(
                'Discount cannot be greater than the subtotal.'
            );
        }

        $discountAmount = round(
            max(
                0,
                min(
                    $subtotal,
                    $postedDiscountAmount
                )
            ),
            2
        );
    } else {
        if ($postedDiscountPercent > 100) {
            throw new RuntimeException(
                'Discount percentage cannot exceed 100%.'
            );
        }

        $postedDiscountPercent = min(
            100,
            max(
                0,
                $postedDiscountPercent
            )
        );

        $discountAmount = round(
            $subtotal
            * $postedDiscountPercent
            / 100,
            2
        );
    }

    $discountAmount = round(
        max(
            0,
            min(
                $subtotal,
                $discountAmount
            )
        ),
        2
    );

    $discountPercent = round(
        $subtotal > 0
            ? (
                $discountAmount
                / $subtotal
                * 100
            )
            : 0,
        2
    );

    /*
     * No tax was requested in the current POS design.
     */
    $taxAmount = 0.00;

    $grandTotal = round(
        $subtotal
        - $discountAmount
        + $taxAmount,
        2
    );

    if ($grandTotal <= 0) {
        throw new RuntimeException(
            'The final bill total must be greater than zero.'
        );
    }

    /*
     * Build and validate payment records.
     */
    $payments = [];

    if ($paymentMethod === 'split') {
        $cashAmount = round(
            max(
                0,
                (float) (
                    $_POST['cash_amount'] ?? 0
                )
            )
        );

        $upiAmount = round(
            max(
                0,
                (float) (
                    $_POST['upi_amount'] ?? 0
                )
            )
        );

        $splitTotal =
            $cashAmount + $upiAmount;

        $paymentTotal =
            round($grandTotal);

        if (
            $splitTotal !== $paymentTotal
        ) {
            throw new RuntimeException(
                'Cash + UPI must equal the final bill total.'
            );
        }

        if (
            $cashAmount <= 0
            || $upiAmount <= 0
        ) {
            throw new RuntimeException(
                'For split payment, enter both Cash and UPI amounts.'
            );
        }

        $payments[] = [
            'method' => 'cash',
            'amount' => $cashAmount,
        ];

        $payments[] = [
            'method' => 'upi',
            'amount' => $upiAmount,
        ];
    } elseif ($paymentMethod === 'credit') {
        /*
         * Credit does not create an immediate payment record.
         * The amount is added to the customer's credit balance.
         */
        $payments = [];
    } else {
        $payments[] = [
            'method' => $paymentMethod,
            'amount' => round($grandTotal),
        ];
    }

    /*
     * Check inventory before inserting the sale.
     */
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
        $recipeRequirements
        as $materialId => $requiredQuantity
    ) {
        $stockQuery->execute([
            $branchId,
            $materialId,
        ]);

        $stock = $stockQuery->fetch();

        $availableQuantity = $stock
            ? (float) $stock['current_quantity']
            : 0.00;

        if (
            $availableQuantity
            < $requiredQuantity
        ) {
            $materialQuery->execute([
                $materialId,
            ]);

            $material = $materialQuery->fetch();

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

    /*
     * Validate credit limit after the final discounted total
     * has been calculated.
     */
    if (
        $paymentMethod === 'credit'
        && $customer
    ) {
        $currentCredit = (float) (
            $customer['credit_balance']
        );

        $creditLimit = (float) (
            $customer['credit_limit']
        );

        if (
            $currentCredit + $grandTotal
            > $creditLimit
        ) {
            throw new RuntimeException(
                'This sale exceeds the customer credit limit.'
            );
        }
    }

    $invoiceNumber =
        'BJ-'
        . $branchId
        . '-'
        . date('Ymd-His')
        . '-'
        . random_int(100, 999);

    $paymentStatus =
        $paymentMethod === 'credit'
            ? 'pending'
            : 'paid';

    /*
     * Store the calculated discount amount and final total.
     *
     * The discount percentage is not required by the existing
     * sales schema, so the actual ₹ discount is persisted in
     * discount_amount.
     */
    $saleInsert = $pdo->prepare(
        'INSERT INTO sales (
            branch_id,
            customer_id,
            cashier_id,
            invoice_number,
            subtotal,
            discount_amount,
            tax_amount,
            grand_total,
            payment_method,
            payment_status,
            sale_date
         ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()
         )'
    );

    $saleInsert->execute([
        $branchId,
        $customerId > 0
            ? $customerId
            : null,
        $userId,
        $invoiceNumber,
        $subtotal,
        $discountAmount,
        $taxAmount,
        $grandTotal,
        $paymentMethod,
        $paymentStatus,
    ]);

    $saleId = (int) $pdo->lastInsertId();

    if ($saleId <= 0) {
        throw new RuntimeException(
            'The sale could not be created.'
        );
    }

    $saleItemInsert = $pdo->prepare(
        'INSERT INTO sale_items (
            sale_id,
            product_id,
            product_name,
            unit_price,
            quantity,
            line_total
         ) VALUES (?, ?, ?, ?, ?, ?)'
    );

    foreach ($saleItems as $saleItem) {
        $saleItemInsert->execute([
            $saleId,
            $saleItem['product_id'],
            $saleItem['product_name'],
            $saleItem['unit_price'],
            $saleItem['quantity'],
            $saleItem['line_total'],
        ]);
    }

    if (count($payments) > 0) {
        $paymentInsert = $pdo->prepare(
            'INSERT INTO sale_payments (
                sale_id,
                payment_method,
                amount
             ) VALUES (?, ?, ?)'
        );

        foreach ($payments as $payment) {
            $paymentInsert->execute([
                $saleId,
                $payment['method'],
                $payment['amount'],
            ]);
        }
    }

    /*
     * Deduct recipe inventory from this branch only.
     */
    $deductStock = $pdo->prepare(
        'UPDATE branch_stock
         SET current_quantity =
             current_quantity - ?
         WHERE branch_id = ?
           AND raw_material_id = ?
           AND current_quantity >= ?'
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
        $recipeRequirements
        as $materialId => $quantity
    ) {
        $deductStock->execute([
            $quantity,
            $branchId,
            $materialId,
            $quantity,
        ]);

        if ($deductStock->rowCount() !== 1) {
            throw new RuntimeException(
                'Inventory changed while processing the sale. '
                . 'Please try again.'
            );
        }

        $stockLog->execute([
            $branchId,
            $materialId,
            'recipe_deduction',
            $quantity,
            0,
            $invoiceNumber,
            'Automatic deduction from POS sale.',
            $userId,
        ]);
    }

    /*
     * Add the final discounted total to customer credit.
     */
    if (
        $paymentMethod === 'credit'
        && $customer
    ) {
        $creditUpdate = $pdo->prepare(
            'UPDATE customers
             SET credit_balance =
                 credit_balance + ?
             WHERE id = ?'
        );

        $creditUpdate->execute([
            $grandTotal,
            $customerId,
        ]);
    }

    $pdo->commit();

    $_SESSION['flash_success'] =
        'Sale completed successfully. Invoice: '
        . $invoiceNumber;

    redirect(
        'invoice.php?id=' . $saleId
    );
} catch (Throwable $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }

    $_SESSION['flash_error'] =
        $exception->getMessage();

    redirect(
        'pos.php?branch_id=' . $branchId
    );
}