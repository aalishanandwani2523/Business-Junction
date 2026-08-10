<?php
// File: delete_sale.php

declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('sales.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed.');
}

if (!valid_csrf_token()) {
    $_SESSION['flash_error'] =
        'Your session expired. Please try again.';

    redirect('sales.php');
}

$saleId = (int) (
    $_POST['sale_id']
    ?? $_POST['id']
    ?? 0
);

if ($saleId <= 0) {
    $_SESSION['flash_error'] =
        'Invalid sale selected.';

    redirect('sales.php');
}

$isAdmin = is_admin_user();
$userBranchId = user_branch_id();
$userId = (int) (
    $_SESSION['user_id'] ?? 0
);

if (!$isAdmin && $userBranchId <= 0) {
    http_response_code(403);
    exit(
        'No valid branch is assigned to your account.'
    );
}

if ($userId <= 0) {
    $_SESSION['flash_error'] =
        'Your session is invalid. Please sign in again.';

    redirect('login.php');
}

try {
    $pdo = db();

    $pdo->beginTransaction();

    if ($isAdmin) {
        $saleQuery = $pdo->prepare(
            'SELECT
                id,
                branch_id,
                customer_id,
                invoice_number,
                grand_total,
                payment_method,
                payment_status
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
                grand_total,
                payment_method,
                payment_status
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

    $sale = $saleQuery->fetch(
        PDO::FETCH_ASSOC
    );

    if (!$sale) {
        throw new RuntimeException(
            'Sale not found or you do not have permission to delete it.'
        );
    }

    $branchId = (int) $sale['branch_id'];

    $customerId = (int) (
        $sale['customer_id'] ?? 0
    );

    $grandTotal = round(
        (float) $sale['grand_total'],
        2
    );

    $paymentMethod = strtolower(
        (string) $sale['payment_method']
    );

    $invoiceNumber = (string) (
        $sale['invoice_number']
    );

    /*
     * Lock the sale items before calculating the inventory
     * that needs to be restored.
     */
    $itemsQuery = $pdo->prepare(
        'SELECT
            product_id,
            quantity
         FROM sale_items
         WHERE sale_id = ?
         FOR UPDATE'
    );

    $itemsQuery->execute([
        $saleId,
    ]);

    $saleItems =
        $itemsQuery->fetchAll(
            PDO::FETCH_ASSOC
        );

    if (count($saleItems) === 0) {
        throw new RuntimeException(
            'The sale has no items and cannot be safely deleted.'
        );
    }

    /*
     * Calculate the raw-material inventory consumed by
     * the original sale.
     */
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

    $inventoryToRestore = [];

    foreach ($saleItems as $item) {
        $productId = (int) (
            $item['product_id']
        );

        $quantity = (int) (
            $item['quantity']
        );

        if (
            $productId <= 0
            || $quantity <= 0
        ) {
            continue;
        }

        $recipeQuery->execute([
            $productId,
        ]);

        $recipeItems =
            $recipeQuery->fetchAll(
                PDO::FETCH_ASSOC
            );

        foreach ($recipeItems as $recipeItem) {
            $materialId = (int) (
                $recipeItem[
                    'raw_material_id'
                ]
            );

            $required = round(
                (float) (
                    $recipeItem[
                        'quantity_required'
                    ]
                )
                * $quantity,
                6
            );

            if ($required <= 0) {
                continue;
            }

            $inventoryToRestore[
                $materialId
            ] = round(
                (
                    $inventoryToRestore[
                        $materialId
                    ] ?? 0
                )
                + $required,
                6
            );
        }
    }

    /*
     * Lock stock rows before restoring them.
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

    $stockInsert = $pdo->prepare(
        'INSERT INTO branch_stock (
            branch_id,
            raw_material_id,
            current_quantity
         ) VALUES (?, ?, ?)'
    );

    $stockUpdate = $pdo->prepare(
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
        $inventoryToRestore
        as $materialId => $quantity
    ) {
        $stockQuery->execute([
            $branchId,
            $materialId,
        ]);

        $stock = $stockQuery->fetch();

        if ($stock) {
            $stockUpdate->execute([
                $quantity,
                $branchId,
                $materialId,
            ]);

            if (
                $stockUpdate->rowCount() !== 1
            ) {
                throw new RuntimeException(
                    'Unable to restore inventory.'
                );
            }
        } else {
            $stockInsert->execute([
                $branchId,
                $materialId,
                $quantity,
            ]);
        }

        $stockLog->execute([
            $branchId,
            $materialId,
            'sale_delete_reversal',
            $quantity,
            0,
            $invoiceNumber,
            'Inventory restored after POS sale deletion.',
            $userId,
        ]);
    }

    /*
     * If the deleted sale was a credit sale, reverse the
     * amount from the customer's outstanding credit.
     */
    if (
        $paymentMethod === 'credit'
        && $customerId > 0
        && $grandTotal > 0
    ) {
        $customerQuery = $pdo->prepare(
            'SELECT
                id,
                credit_balance
             FROM customers
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );

        $customerQuery->execute([
            $customerId,
        ]);

        $customer = $customerQuery->fetch(
            PDO::FETCH_ASSOC
        );

        if (!$customer) {
            throw new RuntimeException(
                'The customer attached to this credit sale no longer exists.'
            );
        }

        $currentCredit = round(
            (float) $customer[
                'credit_balance'
            ],
            2
        );

        $newCredit = round(
            $currentCredit - $grandTotal,
            2
        );

        if ($newCredit < 0) {
            $newCredit = 0.00;
        }

        $creditUpdate = $pdo->prepare(
            'UPDATE customers
             SET credit_balance = ?
             WHERE id = ?'
        );

        $creditUpdate->execute([
            $newCredit,
            $customerId,
        ]);
    }

    /*
     * Remove payment records first.
     */
    $deletePayments = $pdo->prepare(
        'DELETE FROM sale_payments
         WHERE sale_id = ?'
    );

    $deletePayments->execute([
        $saleId,
    ]);

    /*
     * Remove sale items.
     */
    $deleteItems = $pdo->prepare(
        'DELETE FROM sale_items
         WHERE sale_id = ?'
    );

    $deleteItems->execute([
        $saleId,
    ]);

    /*
     * Finally remove the sale itself.
     */
    $deleteSale = $pdo->prepare(
        'DELETE FROM sales
         WHERE id = ?'
    );

    $deleteSale->execute([
        $saleId,
    ]);

    if ($deleteSale->rowCount() !== 1) {
        throw new RuntimeException(
            'The sale could not be deleted.'
        );
    }

    $pdo->commit();

    $_SESSION['flash_success'] =
        'Sale '
        . $invoiceNumber
        . ' was deleted successfully.';

    redirect('sales.php');
} catch (Throwable $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }

    $_SESSION['flash_error'] =
        $exception->getMessage();

    redirect(
        'sales.php'
    );
}