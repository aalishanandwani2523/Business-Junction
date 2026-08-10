<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('sales.view');

$isAdmin = is_admin_user();
$isBranchStaff = is_branch_staff();

$branches = [];
$branchId = (int) ($_SESSION['branch_id'] ?? 0);
$showAllBranches = false;

if (is_admin_user()) {
    $branches = db()->query(
        'SELECT id, name
         FROM branches
         WHERE is_active = 1
         ORDER BY name'
    )->fetchAll();

    if (
        !isset($_GET['branch_id'])
        || (int) $_GET['branch_id'] <= 0
    ) {
        $showAllBranches = true;
    } else {
        $requestedBranchId = (int) $_GET['branch_id'];

        $branchExists = db()->prepare(
            'SELECT id
             FROM branches
             WHERE id = ?
               AND is_active = 1
             LIMIT 1'
        );

        $branchExists->execute([
            $requestedBranchId,
        ]);

        if ($branchExists->fetch()) {
            $branchId = $requestedBranchId;
        } else {
            $showAllBranches = true;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('sales.manage');

    if (!valid_csrf_token()) {
        $_SESSION['flash_error'] =
            'Your session expired. Please try again.';

        redirect('sales.php');
    }

    $saleId = (int) ($_POST['sale_id'] ?? 0);

    if ($saleId <= 0) {
        $_SESSION['flash_error'] = 'Invalid sale.';
        redirect('sales.php');
    }

    $pdo = db();

    try {
        $pdo->beginTransaction();

        /*
         * Lock the sale so it cannot be deleted or modified concurrently.
         */
        $saleQuery = $pdo->prepare(
            'SELECT
                id,
                branch_id,
                customer_id,
                invoice_number,
                grand_total,
                payment_method
             FROM sales
             WHERE id = ?
             LIMIT 1
             FOR UPDATE'
        );

        $saleQuery->execute([$saleId]);
        $sale = $saleQuery->fetch();

        if (!$sale) {
            throw new RuntimeException('Sale not found.');
        }

        $saleBranchId = (int) $sale['branch_id'];

        if (
            !is_admin_user()
            && $saleBranchId !== (int) $_SESSION['branch_id']
        ) {
            throw new RuntimeException(
                'You cannot delete another branch sale.'
            );
        }

        $customerId = (int) ($sale['customer_id'] ?? 0);
        $grandTotal = (float) $sale['grand_total'];
        $invoiceNumber = (string) $sale['invoice_number'];
        $paymentMethod = (string) $sale['payment_method'];
        $userId = (int) ($_SESSION['user_id'] ?? 0);

        /*
         * Lock the inventory transactions belonging to this sale.
         */
        $stockQuery = $pdo->prepare(
            'SELECT
                raw_material_id,
                quantity
             FROM stock_transactions
             WHERE branch_id = ?
               AND reference_number = ?
               AND transaction_type = ?
             FOR UPDATE'
        );

        $stockQuery->execute([
            $saleBranchId,
            $invoiceNumber,
            'recipe_deduction',
        ]);

        $stockDeductions = $stockQuery->fetchAll();

        /*
         * Restore inventory consumed by the sale.
         */
        $restoreStock = $pdo->prepare(
            'UPDATE branch_stock
             SET current_quantity = current_quantity + ?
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

        foreach ($stockDeductions as $deduction) {
            $materialId = (int) $deduction['raw_material_id'];
            $quantity = (float) $deduction['quantity'];

            if ($quantity <= 0) {
                continue;
            }

            $restoreStock->execute([
                $quantity,
                $saleBranchId,
                $materialId,
            ]);

            if ($restoreStock->rowCount() !== 1) {
                throw new RuntimeException(
                    'Unable to restore inventory for material ID '
                    . $materialId . '.'
                );
            }

            $stockLog->execute([
                $saleBranchId,
                $materialId,
                'sale_reversal',
                $quantity,
                0,
                $invoiceNumber,
                'Inventory restored after sale deletion.',
                $userId,
            ]);
        }

        /*
         * Reverse customer credit for credit sales.
         */
        if ($paymentMethod === 'credit' && $customerId > 0) {
            $customerQuery = $pdo->prepare(
                'SELECT
                    id,
                    credit_balance
                 FROM customers
                 WHERE id = ?
                 LIMIT 1
                 FOR UPDATE'
            );

            $customerQuery->execute([$customerId]);
            $customer = $customerQuery->fetch();

            if (!$customer) {
                throw new RuntimeException(
                    'The customer linked to this credit sale '
                    . 'could not be found.'
                );
            }

            $creditBalance = (float) $customer['credit_balance'];

            if ($creditBalance < $grandTotal) {
                throw new RuntimeException(
                    'Customer credit balance is lower than the '
                    . 'sale amount. Sale deletion was cancelled.'
                );
            }

            $reverseCredit = $pdo->prepare(
                'UPDATE customers
                 SET credit_balance = credit_balance - ?
                 WHERE id = ?'
            );

            $reverseCredit->execute([
                $grandTotal,
                $customerId,
            ]);
        }

        /*
         * Delete dependent sale records before deleting the sale.
         */
        $deletePayments = $pdo->prepare(
            'DELETE FROM sale_payments
             WHERE sale_id = ?'
        );

        $deletePayments->execute([$saleId]);

        $deleteItems = $pdo->prepare(
            'DELETE FROM sale_items
             WHERE sale_id = ?'
        );

        $deleteItems->execute([$saleId]);

        $deleteSale = $pdo->prepare(
            'DELETE FROM sales
             WHERE id = ?'
        );

        $deleteSale->execute([$saleId]);

        if ($deleteSale->rowCount() !== 1) {
            throw new RuntimeException(
                'The sale could not be deleted.'
            );
        }

        $pdo->commit();

        $_SESSION['flash_success'] =
            'Sale deleted successfully. Inventory and customer '
            . 'credit were restored.';

        redirect(
            'sales.php?branch_id=' . $saleBranchId
        );
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $_SESSION['flash_error'] =
            $exception->getMessage();

        redirect(
            'sales.php?branch_id=' . $branchId
        );
    }
}

if ($isAdmin && $showAllBranches) {
    $salesQuery = db()->query(
        'SELECT
            sales.id,
            sales.invoice_number,
            sales.grand_total,
            sales.payment_method,
            sales.payment_status,
            sales.sale_date,
            branches.name AS branch_name,
            users.full_name AS cashier_name,
            COUNT(sale_items.id) AS item_count
         FROM sales
         INNER JOIN branches
            ON branches.id = sales.branch_id
         INNER JOIN users
            ON users.id = sales.cashier_id
         LEFT JOIN sale_items
            ON sale_items.sale_id = sales.id
         GROUP BY
            sales.id,
            sales.invoice_number,
            sales.grand_total,
            sales.payment_method,
            sales.payment_status,
            sales.sale_date,
            branches.name,
            users.full_name
         ORDER BY sales.id DESC'
    );

    $sales = $salesQuery->fetchAll();
} else {
    $salesQuery = db()->prepare(
        'SELECT
            sales.id,
            sales.invoice_number,
            sales.grand_total,
            sales.payment_method,
            sales.payment_status,
            sales.sale_date,
            branches.name AS branch_name,
            users.full_name AS cashier_name,
            COUNT(sale_items.id) AS item_count
         FROM sales
         INNER JOIN branches
            ON branches.id = sales.branch_id
         INNER JOIN users
            ON users.id = sales.cashier_id
         LEFT JOIN sale_items
            ON sale_items.sale_id = sales.id
         WHERE sales.branch_id = ?
         GROUP BY
            sales.id,
            sales.invoice_number,
            sales.grand_total,
            sales.payment_method,
            sales.payment_status,
            sales.sale_date,
            branches.name,
            users.full_name
         ORDER BY sales.id DESC'
    );

    $salesQuery->execute([
        $branchId,
    ]);

    $sales = $salesQuery->fetchAll();
}

$success = $_SESSION['flash_success'] ?? '';
$error = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sales List · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/dashboard.css')) ?>">
</head>
<body>
    <aside class="sidebar">
        <div class="brand">
            <div class="brand-icon">B</div>
            <div>
                <strong>BusinessOS</strong>
                <small>Buba Junction</small>
            </div>
        </div>

        <nav>
            <?php if (!$isBranchStaff): ?>
                <a href="dashboard.php">▦ Dashboard</a>
            <?php endif; ?>

            <a href="pos.php">▣ POS Billing</a>
            <a class="active" href="sales.php">◴ Sales List</a>

            <?php if (is_admin_user()): ?>
                <a href="products.php">
                    ▤ Products <small>Admin</small>
                </a>

                <a href="inventory.php">
                    ◫ Inventory <small>Admin</small>
                </a>

                <a href="branch_menu.php">
                    ☷ Branch Menu <small>Admin</small>
                </a>

                <a href="users.php">
                    ♙ Users <small>Admin</small>
                </a>

                <a href="branches.php">
                    ⌘ Branches <small>Admin</small>
                </a>
            <?php endif; ?>
        </nav>

        <a class="logout-link" href="logout.php">
            ⇥ Sign out
        </a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">
                Sales Management
            </span>

            <div class="profile">
                <span class="avatar">
                    <?= e(
                        strtoupper(
                            substr(
                                $_SESSION['user_name'],
                                0,
                                1
                            )
                        )
                    ) ?>
                </span>

                <div>
                    <strong>
                        <?= e($_SESSION['user_name']) ?>
                    </strong>

                    <small>
                        <?= e(
                            ucfirst(
                                $_SESSION['user_role']
                            )
                        ) ?>
                    </small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>BRANCH-WISE SALES</small>

                    <h1>Sales List</h1>
                <p>
                    <?= $showAllBranches
                        ? 'All branches'
                        : e(
                            $branchId > 0
                                ? (
                                    $branches[array_search(
                                        $branchId,
                                        array_column(
                                            $branches,
                                            'id'
                                        )
                                    )]['name']
                                    ?? 'Selected branch'
                                )
                                : 'Selected branch'
                        ) ?>
                </p>

                    <p>
                        View invoices and manage completed sales.
                    </p>
                </div>

                <div>
                    <?php if (is_admin_user()): ?>
                        <form method="get">
                            <select
                                class="branch-select"
                                name="branch_id"
                                onchange="this.form.submit()"
                            >
                                <?php foreach ($branches as $branch): ?>
                                    <option
                                        value="<?= (int) $branch['id'] ?>"
                                        <?= (int) $branch['id'] === $branchId
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        <?= e($branch['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($success): ?>
                <div class="message message-success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="message message-error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <article class="panel user-table-panel">
                <h2>Completed sales</h2>

                <p>
                    Sales shown here belong to the selected branch only.
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Invoice</th>
                                <th>Date</th>
                                <th>Cashier</th>
                                <th>Items</th>
                                <th>Payment</th>

                                <?php if (!$isBranchStaff): ?>
                                    <th>Total</th>
                                <?php endif; ?>

                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($sales) === 0): ?>
                                <tr>
                                    <td colspan="<?= $isBranchStaff ? 6 : 7 ?>">
                                        No sales have been completed
                                        for this branch.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($sales as $sale): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= e(
                                                $sale['invoice_number']
                                            ) ?>
                                        </strong>

                                        <?php if (!$isBranchStaff): ?>
                                            <small>
                                                <?= e(
                                                    $sale['branch_name']
                                                ) ?>
                                            </small>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?= date(
                                            'd M Y, h:i A',
                                            strtotime(
                                                $sale['sale_date']
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $sale['cashier_name']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= (int) $sale['item_count'] ?>
                                    </td>

                                    <td>
                                        <span class="role-badge">
                                            <?= e(
                                                ucfirst(
                                                    $sale['payment_method']
                                                )
                                            ) ?>
                                        </span>
                                    </td>

                                    <?php if (!$isBranchStaff): ?>
                                        <td class="price-cell">
                                            ₹<?= number_format(
                                                (float) $sale['grand_total'],
                                                0
                                            ) ?>
                                        </td>
                                    <?php endif; ?>

                                    <td>
                                        <div class="sale-actions">
                                            <a
                                                class="status-button"
                                                href="invoice.php?id=<?= (int) $sale['id'] ?>"
                                            >
                                                View
                                            </a>

                                            <a
                                                class="status-button"
                                                href="edit_sale.php?id=<?= (int) $sale['id'] ?>"
                                            >
                                                Edit
                                            </a>

                                            <form
                                                method="post"
                                                onsubmit="return confirm(
                                                    'This will permanently delete the sale and reverse its inventory and customer credit. Continue?'
                                                );"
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
                                                    value="<?= (int) $sale['id'] ?>"
                                                >

                                                <button
                                                    class="status-button delete-button"
                                                    type="submit"
                                                >
                                                    Delete
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </article>
        </section>
    </main>
</body>
</html>