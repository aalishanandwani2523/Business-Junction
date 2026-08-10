<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!has_permission('dashboard.view')) {
    http_response_code(403);
    exit('Access denied.');
}

$userName = (string) (
    $_SESSION['user_name'] ?? 'User'
);

$userRole = current_user_role();

if ($userRole === '') {
    $userRole = 'staff';
}

$isAdmin = is_admin_user();

$branchId = (int) (
    $_SESSION['branch_id'] ?? 0
);

$branchName = 'All Branches';
$dashboardScopeLabel = 'All branches';

if ($isAdmin) {
    $salesQuery = db()->query(
        'SELECT
            COUNT(*) AS order_count,
            COALESCE(
                SUM(grand_total),
                0
            ) AS sales_total
         FROM sales
         WHERE DATE(sale_date) = CURDATE()'
    );

    $todaySales = $salesQuery->fetch();

    $orderCount = (int) (
        $todaySales['order_count'] ?? 0
    );

    $salesTotal = (float) (
        $todaySales['sales_total'] ?? 0
    );

    $inventoryQuery = db()->query(
        'SELECT
            COALESCE(
                SUM(
                    branch_stock.current_quantity
                    * raw_materials.unit_cost
                ),
                0
            ) AS inventory_value
         FROM branch_stock
         INNER JOIN raw_materials
            ON raw_materials.id =
               branch_stock.raw_material_id
         INNER JOIN branches
            ON branches.id =
               branch_stock.branch_id
         WHERE raw_materials.is_active = 1
           AND branches.is_active = 1'
    );

    $inventory = $inventoryQuery->fetch();

    $inventoryValue = (float) (
        $inventory['inventory_value'] ?? 0
    );

    $lowStockQuery = db()->query(
        'SELECT
            COUNT(*) AS low_stock_count
         FROM branch_stock
         INNER JOIN raw_materials
            ON raw_materials.id =
               branch_stock.raw_material_id
         INNER JOIN branches
            ON branches.id =
               branch_stock.branch_id
         WHERE raw_materials.is_active = 1
           AND branches.is_active = 1
           AND branch_stock.current_quantity
               <= raw_materials.reorder_level'
    );

    $lowStock = $lowStockQuery->fetch();

    $lowStockCount = (int) (
        $lowStock['low_stock_count'] ?? 0
    );

    $paymentQuery = db()->query(
        'SELECT
            LOWER(sp.payment_method) AS payment_method,
            COALESCE(SUM(sp.amount), 0) AS amount
         FROM sale_payments AS sp
         INNER JOIN sales AS s
            ON s.id = sp.sale_id
         WHERE DATE(s.sale_date) = CURDATE()
         GROUP BY LOWER(sp.payment_method)
         ORDER BY LOWER(sp.payment_method)'
    );

    $paymentTotals = $paymentQuery->fetchAll();

    $paymentGrandTotal = 0.00;

    foreach ($paymentTotals as $payment) {
        $paymentGrandTotal += (float) (
            $payment['amount'] ?? 0
        );
    }
} else {
    if ($branchId <= 0) {
        http_response_code(403);
        exit(
            'No valid branch is assigned to your account.'
        );
    }

    $branchQuery = db()->prepare(
        'SELECT
            id,
            name,
            code
         FROM branches
         WHERE id = ?
           AND is_active = 1
         LIMIT 1'
    );

    $branchQuery->execute([
        $branchId,
    ]);

    $branch = $branchQuery->fetch();

    if (!$branch) {
        http_response_code(403);
        exit(
            'Your assigned branch is inactive or unavailable.'
        );
    }

    $branchName = (string) $branch['name'];
    $dashboardScopeLabel = $branchName;

    $salesQuery = db()->prepare(
        'SELECT
            COUNT(*) AS order_count,
            COALESCE(
                SUM(grand_total),
                0
            ) AS sales_total
         FROM sales
         WHERE branch_id = ?
           AND DATE(sale_date) = CURDATE()'
    );

    $salesQuery->execute([
        $branchId,
    ]);

    $todaySales = $salesQuery->fetch();

    $orderCount = (int) (
        $todaySales['order_count'] ?? 0
    );

    $salesTotal = (float) (
        $todaySales['sales_total'] ?? 0
    );

    $inventoryQuery = db()->prepare(
        'SELECT
            COALESCE(
                SUM(
                    branch_stock.current_quantity
                    * raw_materials.unit_cost
                ),
                0
            ) AS inventory_value
         FROM branch_stock
         INNER JOIN raw_materials
            ON raw_materials.id =
               branch_stock.raw_material_id
         WHERE branch_stock.branch_id = ?
           AND raw_materials.is_active = 1'
    );

    $inventoryQuery->execute([
        $branchId,
    ]);

    $inventory = $inventoryQuery->fetch();

    $inventoryValue = (float) (
        $inventory['inventory_value'] ?? 0
    );

    $lowStockQuery = db()->prepare(
        'SELECT
            COUNT(*) AS low_stock_count
         FROM branch_stock
         INNER JOIN raw_materials
            ON raw_materials.id =
               branch_stock.raw_material_id
         WHERE branch_stock.branch_id = ?
           AND raw_materials.is_active = 1
           AND branch_stock.current_quantity
               <= raw_materials.reorder_level'
    );

    $lowStockQuery->execute([
        $branchId,
    ]);

    $lowStock = $lowStockQuery->fetch();

    $lowStockCount = (int) (
        $lowStock['low_stock_count'] ?? 0
    );

    $paymentQuery = db()->prepare(
        'SELECT
            LOWER(sp.payment_method) AS payment_method,
            COALESCE(SUM(sp.amount), 0) AS amount
         FROM sale_payments AS sp
         INNER JOIN sales AS s
            ON s.id = sp.sale_id
         WHERE s.branch_id = ?
           AND DATE(s.sale_date) = CURDATE()
         GROUP BY LOWER(sp.payment_method)
         ORDER BY LOWER(sp.payment_method)'
    );

    $paymentQuery->execute([
        $branchId,
    ]);

    $paymentTotals = $paymentQuery->fetchAll();

    $paymentGrandTotal = 0.00;

    foreach ($paymentTotals as $payment) {
        $paymentGrandTotal += (float) (
            $payment['amount'] ?? 0
        );
    }
}

$firstName = explode(
    ' ',
    trim($userName)
)[0];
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
        Dashboard · <?= e(APP_NAME) ?>
    </title>

    <link
        rel="stylesheet"
        href="<?= e(url('assets/css/dashboard.css')) ?>"
    >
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
            <a
                class="active"
                href="dashboard.php"
            >
                ▦ Dashboard
            </a>

            <?php if (has_permission('pos.view')): ?>
                <a href="pos.php">
                    ▣ POS Billing
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('sales.manage')
                || has_permission('pos.view')
            ): ?>
                <a href="sales.php">
                    ◴ Sales List
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('reports.view')
            ): ?>
                <a href="reports.php">
                    ◫ Reports
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('customers.manage')
            ): ?>
                <a href="customer.php">
                    ♙ Customers
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('products.manage')
            ): ?>
                <a href="products.php">
                    ▤ Products
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('inventory.view')
            ): ?>
                <a href="inventory.php">
                    ◫ Inventory
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('recipes.manage')
            ): ?>
                <a href="recipes.php">
                    ◉ Recipes
                </a>
            <?php endif; ?>

            <?php if (
                has_permission('products.manage')
            ): ?>
                <a href="branch_menu.php">
                    ☷ Branch Menu
                </a>
            <?php endif; ?>

            <?php if (is_admin_user()): ?>
                <a href="users.php">
                    ♙ Users
                    <small>Admin</small>
                </a>

                <a href="branches.php">
                    ⌘ Branches
                    <small>Admin</small>
                </a>
            <?php endif; ?>
        </nav>

        <a
            class="logout-link"
            href="logout.php"
        >
            ⇥ Sign out
        </a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">
                <?= e($dashboardScopeLabel) ?>
            </span>

            <div class="profile">
                <span class="avatar">
                    <?= e(
                        strtoupper(
                            substr(
                                $userName,
                                0,
                                1
                            )
                        )
                    ) ?>
                </span>

                <div>
                    <strong>
                        <?= e($userName) ?>
                    </strong>

                    <small>
                        <?= e(
                            ucfirst($userRole)
                        ) ?>
                    </small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>
                        BUSINESS OVERVIEW ·
                        <?= date('d M Y') ?>
                    </small>

                    <h1>
                        Welcome,
                        <?= e($firstName) ?>.
                    </h1>

                    <p>
                        Current overview for
                        <?= e($dashboardScopeLabel) ?>.
                    </p>
                </div>

                <?php if (has_permission('pos.view')): ?>
                    <button
                        class="primary-button"
                        type="button"
                        onclick="window.location.href='pos.php'"
                    >
                        ＋ New Sale
                    </button>
                <?php endif; ?>
            </div>

            <div class="stats">
                <article class="stat-card">
                    <span class="stat-icon">
                        ₹
                    </span>

                    <div>
                        <small>
                            Today's sales
                        </small>

                        <strong>
                            ₹<?= number_format(
                                $salesTotal,
                                2
                            ) ?>
                        </strong>

                        <em>
                            <?= e($dashboardScopeLabel) ?>
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        #
                    </span>

                    <div>
                        <small>
                            Orders today
                        </small>

                        <strong>
                            <?= $orderCount ?>
                        </strong>

                        <em>
                            <?= e($dashboardScopeLabel) ?>
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        ◫
                    </span>

                    <div>
                        <small>
                            Inventory value
                        </small>

                        <strong>
                            ₹<?= number_format(
                                $inventoryValue,
                                2
                            ) ?>
                        </strong>

                        <em>
                            <?= $lowStockCount > 0
                                ? $lowStockCount
                                . ' low-stock item(s)'
                                : 'Stock levels healthy' ?>
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        ♙
                    </span>

                    <div>
                        <small>
                            Your access
                        </small>

                        <strong>
                            <?= e(
                                ucfirst($userRole)
                            ) ?>
                        </strong>

                        <em>
                            <?= e($dashboardScopeLabel) ?>
                        </em>
                    </div>
                </article>
            </div>

            <div class="dashboard-grid">
                <article class="panel sales-panel">
                    <h2>
                        Sales overview
                    </h2>

                    <p>
                        Today's payment and sales performance
                        for <?= e($dashboardScopeLabel) ?>.
                    </p>

                    <div class="empty-chart">
                        <div>
                            <?php if ($orderCount > 0): ?>
                                <strong>
                                    <?= $orderCount ?>
                                    sale(s) today
                                </strong>

                                <span>
                                    Total collection:
                                    ₹<?= number_format(
                                        $salesTotal,
                                        2
                                    ) ?>
                                </span>
                            <?php else: ?>
                                <strong>
                                    No sales data yet
                                </strong>

                                <span>
                                    Start billing to see sales
                                    performance here.
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>

                <article class="panel">
                    <h2>
                        Today's payments
                    </h2>

                    <p>
                        Payment collections for
                        <?= e($dashboardScopeLabel) ?>.
                    </p>

                    <?php if (
                        count($paymentTotals) > 0
                    ): ?>

                        <?php foreach (
                            $paymentTotals
                            as $payment
                        ): ?>

                            <div class="quick-action">

                                <b>₹</b>

                                <span>
                                    <?= e(
                                        ucfirst(
                                            (string) (
                                                $payment[
                                                    'payment_method'
                                                ]
                                            )
                                        )
                                    ) ?>

                                    <small>
                                        ₹<?= number_format(
                                            (float) (
                                                $payment[
                                                    'amount'
                                                ]
                                            ),
                                            0
                                        ) ?>
                                    </small>
                                </span>

                            </div>

                        <?php endforeach; ?>

                        <div
                            class="summary-grand-total"
                            style="margin-top: 12px;"
                        >
                            <span>
                                Total payments
                            </span>

                            <strong>
                                ₹<?= number_format(
                                    $paymentGrandTotal,
                                    0
                                ) ?>
                            </strong>
                        </div>

                    <?php else: ?>

                        <div class="empty-chart">
                            <div>
                                <strong>
                                    No payments today
                                </strong>

                                <span>
                                    Payment collections will
                                    appear here after billing.
                                </span>
                            </div>
                        </div>

                    <?php endif; ?>
                </article>

                <article class="panel">
                    <h2>
                        Quick actions
                    </h2>

                    <p>
                        Actions available for your account.
                    </p>

                    <?php if (
                        has_permission('pos.view')
                    ): ?>
                        <a
                            class="quick-action"
                            href="pos.php"
                        >
                            <b>▣</b>

                            <span>
                                Open POS

                                <small>
                                    Create a new customer bill.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('sales.manage')
                        || has_permission('pos.view')
                    ): ?>
                        <a
                            class="quick-action"
                            href="sales.php"
                        >
                            <b>◴</b>

                            <span>
                                Sales list

                                <small>
                                    View completed sales for
                                    <?= e($branchName) ?>.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('reports.view')
                    ): ?>
                        <a
                            class="quick-action"
                            href="reports.php"
                        >
                            <b>◫</b>

                            <span>
                                Sales reports

                                <small>
                                    View
                                    <?= e($branchName) ?>
                                    performance.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('customers.manage')
                    ): ?>
                        <a
                            class="quick-action"
                            href="customer.php"
                        >
                            <b>♙</b>

                            <span>
                                Customers

                                <small>
                                    Manage customer details.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('products.manage')
                    ): ?>
                        <a
                            class="quick-action"
                            href="products.php"
                        >
                            <b>▤</b>

                            <span>
                                Manage products

                                <small>
                                    Manage the product catalogue.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('inventory.view')
                    ): ?>
                        <a
                            class="quick-action"
                            href="inventory.php"
                        >
                            <b>◫</b>

                            <span>
                                Manage inventory

                                <small>
                                    Manage
                                    <?= e($branchName) ?>
                                    stock.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (
                        has_permission('products.manage')
                    ): ?>
                        <a
                            class="quick-action"
                            href="branch_menu.php"
                        >
                            <b>☷</b>

                            <span>
                                Branch menu

                                <small>
                                    Manage pricing and availability
                                    for this branch.
                                </small>
                            </span>
                        </a>
                    <?php endif; ?>
                </article>
            </div>
        </section>
    </main>
</body>
</html>