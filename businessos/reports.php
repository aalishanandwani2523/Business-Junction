<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only administrators can view reports.');
}

$branches = db()->query(
    'SELECT id, name
     FROM branches
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$branchId = (int) ($_GET['branch_id'] ?? $branches[0]['id'] ?? 0);
$dateFrom = $_GET['date_from'] ?? date('Y-m-01');
$dateTo = $_GET['date_to'] ?? date('Y-m-d');

$summaryQuery = db()->prepare(
    'SELECT
        COUNT(*) AS total_orders,
        COALESCE(SUM(grand_total), 0) AS total_sales,
        COALESCE(AVG(grand_total), 0) AS average_bill
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?'
);

$summaryQuery->execute([$branchId, $dateFrom, $dateTo]);
$summary = $summaryQuery->fetch();

$paymentQuery = db()->prepare(
    'SELECT
        payment_method,
        COUNT(*) AS order_count,
        COALESCE(SUM(grand_total), 0) AS total_amount
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?
     GROUP BY payment_method
     ORDER BY total_amount DESC'
);

$paymentQuery->execute([$branchId, $dateFrom, $dateTo]);
$payments = $paymentQuery->fetchAll();

$productQuery = db()->prepare(
    'SELECT
        sale_items.product_name,
        SUM(sale_items.quantity) AS total_quantity,
        SUM(sale_items.line_total) AS total_amount
     FROM sale_items
     INNER JOIN sales
        ON sales.id = sale_items.sale_id
     WHERE sales.branch_id = ?
       AND DATE(sales.sale_date) BETWEEN ? AND ?
     GROUP BY sale_items.product_name
     ORDER BY total_quantity DESC, total_amount DESC
     LIMIT 10'
);

$productQuery->execute([$branchId, $dateFrom, $dateTo]);
$topProducts = $productQuery->fetchAll();

$dailyQuery = db()->prepare(
    'SELECT
        DATE(sale_date) AS sale_day,
        COUNT(*) AS order_count,
        SUM(grand_total) AS total_sales
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?
     GROUP BY DATE(sale_date)
     ORDER BY sale_day DESC'
);

$dailyQuery->execute([$branchId, $dateFrom, $dateTo]);
$dailySales = $dailyQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reports · <?= e(APP_NAME) ?></title>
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
            <a href="dashboard.php">▦ Dashboard</a>
            <a href="pos.php">▣ POS Billing</a>
            <a href="sales.php">◴ Sales List</a>
            <a href="customers.php">♙ Customers</a>
            <a class="active" href="reports.php">◷ Reports <small>Admin</small></a>
            <a href="products.php">▤ Products <small>Admin</small></a>
            <a href="inventory.php">◫ Inventory <small>Admin</small></a>
            <a href="branch_menu.php">☷ Branch Menu <small>Admin</small></a>
            <a href="users.php">♙ Users <small>Admin</small></a>
            <a href="branches.php">⌘ Branches <small>Admin</small></a>
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">Business Reports</span>

            <div class="profile">
                <span class="avatar">
                    <?= e(strtoupper(substr($_SESSION['user_name'], 0, 1))) ?>
                </span>
                <div>
                    <strong><?= e($_SESSION['user_name']) ?></strong>
                    <small>Administrator</small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>SALES & PERFORMANCE</small>
                    <h1>Reports</h1>
                    <p>Review sales performance by branch and date range.</p>
                </div>
            </div>

            <form method="get" class="report-filter panel">
                <label>
                    Branch
                    <select name="branch_id">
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
                </label>

                <label>
                    From date
                    <input
                        type="date"
                        name="date_from"
                        value="<?= e($dateFrom) ?>"
                    >
                </label>

                <label>
                    To date
                    <input
                        type="date"
                        name="date_to"
                        value="<?= e($dateTo) ?>"
                    >
                </label>

                <button class="primary-button" type="submit">
                    Apply Report
                </button>
            </form>

            <div class="stats">
                <article class="stat-card">
                    <span class="stat-icon">₹</span>
                    <div>
                        <small>Total sales</small>
                        <strong>
                            ₹<?= number_format(
                                (float) $summary['total_sales'],
                                2
                            ) ?>
                        </strong>
                        <em><?= e($dateFrom) ?> to <?= e($dateTo) ?></em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">#</span>
                    <div>
                        <small>Total orders</small>
                        <strong><?= (int) $summary['total_orders'] ?></strong>
                        <em>Selected branch</em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">₹</span>
                    <div>
                        <small>Average bill</small>
                        <strong>
                            ₹<?= number_format(
                                (float) $summary['average_bill'],
                                2
                            ) ?>
                        </strong>
                        <em>Per completed sale</em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">◴</span>
                    <div>
                        <small>Report branch</small>
                        <strong>
                            <?= e(
                                array_column($branches, 'name')[
                                    array_search(
                                        $branchId,
                                        array_column($branches, 'id')
                                    )
                                ] ?? 'Branch'
                            ) ?>
                        </strong>
                        <em>Branch-wise reporting</em>
                    </div>
                </article>
            </div>

            <div class="dashboard-grid">
                <article class="panel user-table-panel">
                    <h2>Top-selling products</h2>
                    <p>Most ordered products in the selected date range.</p>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Quantity Sold</th>
                                    <th>Sales Amount</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (count($topProducts) === 0): ?>
                                    <tr>
                                        <td colspan="3">No product sales found.</td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($topProducts as $product): ?>
                                    <tr>
                                        <td><strong><?= e($product['product_name']) ?></strong></td>
                                        <td><?= (int) $product['total_quantity'] ?></td>
                                        <td class="price-cell">
                                            ₹<?= number_format(
                                                (float) $product['total_amount'],
                                                2
                                            ) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </article>

                <article class="panel user-table-panel">
                    <h2>Payment collection</h2>
                    <p>Amount collected by payment method.</p>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Payment</th>
                                    <th>Orders</th>
                                    <th>Amount</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (count($payments) === 0): ?>
                                    <tr>
                                        <td colspan="3">No payment data found.</td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($payments as $payment): ?>
                                    <tr>
                                        <td>
                                            <span class="role-badge">
                                                <?= e(
                                                    ucfirst($payment['payment_method'])
                                                ) ?>
                                            </span>
                                        </td>
                                        <td><?= (int) $payment['order_count'] ?></td>
                                        <td class="price-cell">
                                            ₹<?= number_format(
                                                (float) $payment['total_amount'],
                                                2
                                            ) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>Daily sales summary</h2>
                <p>Completed sales grouped by day.</p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Orders</th>
                                <th>Total Sales</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($dailySales) === 0): ?>
                                <tr>
                                    <td colspan="3">No sales found for this date range.</td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($dailySales as $daily): ?>
                                <tr>
                                    <td>
                                        <?= date(
                                            'd M Y',
                                            strtotime($daily['sale_day'])
                                        ) ?>
                                    </td>
                                    <td><?= (int) $daily['order_count'] ?></td>
                                    <td class="price-cell">
                                        ₹<?= number_format(
                                            (float) $daily['total_sales'],
                                            2
                                        ) ?>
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