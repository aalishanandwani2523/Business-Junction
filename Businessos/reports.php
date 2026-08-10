<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (
    !is_admin_user()
    && !is_manager_user()
    && current_user_role() !== 'staff'
    && current_user_role() !== 'cashier'
) {
    http_response_code(403);
    exit('You do not have permission to view reports.');
}

$branches = [];
$selectedBranch = null;

/*
 * Administrators may choose any active branch.
 */
if (is_admin_user()) {
    $branches = db()->query(
        'SELECT
            id,
            name
         FROM branches
         WHERE is_active = 1
         ORDER BY name'
    )->fetchAll();

    if (count($branches) === 0) {
        exit('No active branches found.');
    }

    $requestedBranchId = (int) (
        $_GET['branch_id'] ?? 0
    );

    foreach ($branches as $branch) {
        if (
            (int) $branch['id']
            === $requestedBranchId
        ) {
            $selectedBranch = $branch;
            break;
        }
    }

    if (!$selectedBranch) {
        $selectedBranch = $branches[0];
    }
} else {
    /*
     * Non-admin users are permanently locked to their assigned branch.
     * Never use branch_id from GET/POST for these users.
     */
    $userBranchId = (int) (
        $_SESSION['branch_id'] ?? 0
    );

    if ($userBranchId <= 0) {
        http_response_code(403);
        exit(
            'No valid branch is assigned to your account.'
        );
    }

    $branchQuery = db()->prepare(
        'SELECT
            id,
            name
         FROM branches
         WHERE id = ?
           AND is_active = 1
         LIMIT 1'
    );

    $branchQuery->execute([
        $userBranchId,
    ]);

    $selectedBranch = $branchQuery->fetch();

    if (!$selectedBranch) {
        http_response_code(403);
        exit(
            'Your assigned branch is inactive or unavailable.'
        );
    }
}

$branchId = (int) $selectedBranch['id'];
$selectedBranchName = (string) $selectedBranch['name'];

$dateFrom = trim(
    (string) (
        $_GET['date_from']
        ?? date('Y-m-01')
    )
);

$dateTo = trim(
    (string) (
        $_GET['date_to']
        ?? date('Y-m-d')
    )
);

/*
 * Validate dates before using them in report queries.
 */
$dateFromObject = DateTimeImmutable::createFromFormat(
    'Y-m-d',
    $dateFrom
);

$dateToObject = DateTimeImmutable::createFromFormat(
    'Y-m-d',
    $dateTo
);

$dateFromValid = $dateFromObject
    && $dateFromObject->format('Y-m-d') === $dateFrom;

$dateToValid = $dateToObject
    && $dateToObject->format('Y-m-d') === $dateTo;

if (!$dateFromValid) {
    $dateFrom = date('Y-m-01');
}

if (!$dateToValid) {
    $dateTo = date('Y-m-d');
}

if ($dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [
        $dateTo,
        $dateFrom,
    ];
}

/*
 * Every report query below includes branch_id.
 *
 * For branch users, $branchId can ONLY come from their session.
 */
$summaryQuery = db()->prepare(
    'SELECT
        COUNT(*) AS total_orders,
        COALESCE(
            SUM(grand_total),
            0
        ) AS total_sales,
        COALESCE(
            AVG(grand_total),
            0
        ) AS average_bill
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?'
);

$summaryQuery->execute([
    $branchId,
    $dateFrom,
    $dateTo,
]);

$summary = $summaryQuery->fetch();

$paymentQuery = db()->prepare(
    'SELECT
        payment_method,
        COUNT(*) AS order_count,
        COALESCE(
            SUM(grand_total),
            0
        ) AS total_amount
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?
     GROUP BY payment_method
     ORDER BY total_amount DESC'
);

$paymentQuery->execute([
    $branchId,
    $dateFrom,
    $dateTo,
]);

$payments = $paymentQuery->fetchAll();

$productQuery = db()->prepare(
    'SELECT
        sale_items.product_name,
        SUM(
            sale_items.quantity
        ) AS total_quantity,
        COALESCE(
            SUM(sale_items.line_total),
            0
        ) AS total_amount
     FROM sale_items
     INNER JOIN sales
        ON sales.id = sale_items.sale_id
     WHERE sales.branch_id = ?
       AND DATE(sales.sale_date) BETWEEN ? AND ?
     GROUP BY sale_items.product_name
     ORDER BY
        total_quantity DESC,
        total_amount DESC
     LIMIT 10'
);

$productQuery->execute([
    $branchId,
    $dateFrom,
    $dateTo,
]);

$topProducts = $productQuery->fetchAll();

$dailyQuery = db()->prepare(
    'SELECT
        DATE(sale_date) AS sale_day,
        COUNT(*) AS order_count,
        COALESCE(
            SUM(grand_total),
            0
        ) AS total_sales
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) BETWEEN ? AND ?
     GROUP BY DATE(sale_date)
     ORDER BY sale_day DESC'
);

$dailyQuery->execute([
    $branchId,
    $dateFrom,
    $dateTo,
]);

$dailySales = $dailyQuery->fetchAll();

$userRole = current_user_role();

$isBranchUser = !is_admin_user();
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
        Reports · <?= e(APP_NAME) ?>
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
            <a href="dashboard.php">
                ▦ Dashboard
            </a>

            <a href="pos.php">
                ▣ POS Billing
            </a>

            <a href="sales.php">
                ◴ Sales List
            </a>

            <a href="customer.php">
                ♙ Customers
            </a>

            <a
                class="active"
                href="reports.php"
            >
                ◷ Reports
            </a>

            <a href="products.php">
                ▤ Products
            </a>

            <a href="inventory.php">
                ◫ Inventory
            </a>

            <a href="recipes.php">
                ◉ Recipes
            </a>

            <a href="branch_menu.php">
                ☷ Branch Menu
            </a>

            <?php if (is_admin_user()): ?>
                <a href="users.php">
                    ♙ Users <small>Admin</small>
                </a>

                <a href="branches.php">
                    ⌘ Branches <small>Admin</small>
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
                <?= e($selectedBranchName) ?>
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
                        SALES & PERFORMANCE
                    </small>

                    <h1>
                        Reports
                    </h1>

                    <p>
                        Review
                        <?= e($selectedBranchName) ?>
                        sales performance.
                    </p>
                </div>
            </div>

            <?php if (is_admin_user()): ?>
                <form
                    method="get"
                    class="report-filter panel"
                >
                    <label>
                        Branch

                        <select
                            name="branch_id"
                            onchange="this.form.submit()"
                        >
                            <?php foreach (
                                $branches
                                as $branch
                            ): ?>
                                <option
                                    value="<?= (int) $branch['id'] ?>"
                                    <?= (int) $branch['id']
                                        === $branchId
                                        ? 'selected'
                                        : '' ?>
                                >
                                    <?= e(
                                        $branch['name']
                                    ) ?>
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

                    <button
                        class="primary-button"
                        type="submit"
                    >
                        Apply Report
                    </button>
                </form>
            <?php else: ?>
                <form
                    method="get"
                    class="report-filter panel"
                >
                    <input
                        type="hidden"
                        name="branch_id"
                        value="<?= $branchId ?>"
                    >

                    <label>
                        Branch

                        <input
                            type="text"
                            value="<?= e(
                                $selectedBranchName
                            ) ?>"
                            readonly
                        >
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

                    <button
                        class="primary-button"
                        type="submit"
                    >
                        Apply Report
                    </button>
                </form>
            <?php endif; ?>

            <div class="stats">
                <article class="stat-card">
                    <span class="stat-icon">
                        ₹
                    </span>

                    <div>
                        <small>
                            Total sales
                        </small>

                        <strong>
                            ₹<?= number_format(
                                (float) (
                                    $summary['total_sales']
                                    ?? 0
                                ),
                                2
                            ) ?>
                        </strong>

                        <em>
                            <?= e($dateFrom) ?>
                            to
                            <?= e($dateTo) ?>
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        #
                    </span>

                    <div>
                        <small>
                            Total orders
                        </small>

                        <strong>
                            <?= (int) (
                                $summary['total_orders']
                                ?? 0
                            ) ?>
                        </strong>

                        <em>
                            <?= e($selectedBranchName) ?>
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        ₹
                    </span>

                    <div>
                        <small>
                            Average bill
                        </small>

                        <strong>
                            ₹<?= number_format(
                                (float) (
                                    $summary['average_bill']
                                    ?? 0
                                ),
                                2
                            ) ?>
                        </strong>

                        <em>
                            Per completed sale
                        </em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">
                        ◴
                    </span>

                    <div>
                        <small>
                            Report branch
                        </small>

                        <strong>
                            <?= e($selectedBranchName) ?>
                        </strong>

                        <em>
                            Branch-only reporting
                        </em>
                    </div>
                </article>
            </div>

            <div class="dashboard-grid">
                <article class="panel user-table-panel">
                    <h2>
                        Top-selling products
                    </h2>

                    <p>
                        Most ordered products in the selected
                        date range for this branch.
                    </p>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>
                                        Product
                                    </th>

                                    <th>
                                        Quantity Sold
                                    </th>

                                    <th>
                                        Sales Amount
                                    </th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (
                                    count($topProducts) === 0
                                ): ?>
                                    <tr>
                                        <td colspan="3">
                                            No product sales found.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach (
                                    $topProducts
                                    as $product
                                ): ?>
                                    <tr>
                                        <td>
                                            <strong>
                                                <?= e(
                                                    $product[
                                                        'product_name'
                                                    ]
                                                ) ?>
                                            </strong>
                                        </td>

                                        <td>
                                            <?= (int) (
                                                $product[
                                                    'total_quantity'
                                                ]
                                            ) ?>
                                        </td>

                                        <td class="price-cell">
                                            ₹<?= number_format(
                                                (float) (
                                                    $product[
                                                        'total_amount'
                                                    ]
                                                ),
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
                    <h2>
                        Payment collection
                    </h2>

                    <p>
                        Payment totals for
                        <?= e($selectedBranchName) ?>.
                    </p>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>
                                        Payment
                                    </th>

                                    <th>
                                        Orders
                                    </th>

                                    <th>
                                        Amount
                                    </th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php if (
                                    count($payments) === 0
                                ): ?>
                                    <tr>
                                        <td colspan="3">
                                            No payment data found.
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach (
                                    $payments
                                    as $payment
                                ): ?>
                                    <tr>
                                        <td>
                                            <span class="role-badge">
                                                <?= e(
                                                    ucfirst(
                                                        $payment[
                                                            'payment_method'
                                                        ]
                                                    )
                                                ) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <?= (int) (
                                                $payment[
                                                    'order_count'
                                                ]
                                            ) ?>
                                        </td>

                                        <td class="price-cell">
                                            ₹<?= number_format(
                                                (float) (
                                                    $payment[
                                                        'total_amount'
                                                    ]
                                                ),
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
                <h2>
                    Daily sales summary
                </h2>

                <p>
                    Completed sales grouped by day for
                    <?= e($selectedBranchName) ?>.
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>
                                    Date
                                </th>

                                <th>
                                    Orders
                                </th>

                                <th>
                                    Total Sales
                                </th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (
                                count($dailySales) === 0
                            ): ?>
                                <tr>
                                    <td colspan="3">
                                        No sales found for this
                                        date range.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach (
                                $dailySales
                                as $daily
                            ): ?>
                                <tr>
                                    <td>
                                        <?= date(
                                            'd M Y',
                                            strtotime(
                                                $daily['sale_day']
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= (int) (
                                            $daily['order_count']
                                        ) ?>
                                    </td>

                                    <td class="price-cell">
                                        ₹<?= number_format(
                                            (float) (
                                                $daily[
                                                    'total_sales'
                                                ]
                                            ),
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