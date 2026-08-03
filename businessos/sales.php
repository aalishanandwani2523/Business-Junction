<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

$branches = [];
$branchId = (int) ($_SESSION['branch_id'] ?? 0);

if (is_admin_user()) {
    $branches = db()->query(
        'SELECT id, name
         FROM branches
         WHERE is_active = 1
         ORDER BY name'
    )->fetchAll();

    if (isset($_GET['branch_id'])) {
        $branchId = (int) $_GET['branch_id'];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        exit('Session expired. Please try again.');
    }

    $saleId = (int) ($_POST['sale_id'] ?? 0);

    $saleQuery = db()->prepare(
        'SELECT branch_id
         FROM sales
         WHERE id = ?
         LIMIT 1'
    );

    $saleQuery->execute([$saleId]);
    $sale = $saleQuery->fetch();

    if (!$sale) {
        exit('Sale not found.');
    }

    if (
        !is_admin_user()
        && (int) $sale['branch_id'] !== (int) $_SESSION['branch_id']
    ) {
        exit('You cannot delete another branch sale.');
    }

    $delete = db()->prepare('DELETE FROM sales WHERE id = ?');
    $delete->execute([$saleId]);

    $_SESSION['flash_success'] = 'Sale deleted successfully.';

    redirect(
        'sales.php?branch_id=' . (int) $sale['branch_id']
    );
}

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

$salesQuery->execute([$branchId]);
$sales = $salesQuery->fetchAll();

$success = $_SESSION['flash_success'] ?? '';
unset($_SESSION['flash_success']);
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
            <a href="dashboard.php">▦ Dashboard</a>
            <a href="pos.php">▣ POS Billing</a>
            <a class="active" href="sales.php">◴ Sales List</a>

            <?php if (is_admin_user()): ?>
                <a href="products.php">▤ Products <small>Admin</small></a>
                <a href="inventory.php">◫ Inventory <small>Admin</small></a>
                <a href="branch_menu.php">☷ Branch Menu <small>Admin</small></a>
                <a href="users.php">♙ Users <small>Admin</small></a>
                <a href="branches.php">⌘ Branches <small>Admin</small></a>
            <?php endif; ?>
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">Sales Management</span>

            <div class="profile">
                <span class="avatar">
                    <?= e(strtoupper(substr($_SESSION['user_name'], 0, 1))) ?>
                </span>
                <div>
                    <strong><?= e($_SESSION['user_name']) ?></strong>
                    <small><?= e(ucfirst($_SESSION['user_role'])) ?></small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>BRANCH-WISE SALES</small>
                    <h1>Sales List</h1>
                    <p>View invoices and manage completed sales.</p>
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
                <div class="message message-success"><?= e($success) ?></div>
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
                                <th>Total</th>
                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($sales) === 0): ?>
                                <tr>
                                    <td colspan="7">
                                        No sales have been completed for this branch.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($sales as $sale): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($sale['invoice_number']) ?></strong>
                                        <small><?= e($sale['branch_name']) ?></small>
                                    </td>

                                    <td>
                                        <?= date(
                                            'd M Y, h:i A',
                                            strtotime($sale['sale_date'])
                                        ) ?>
                                    </td>

                                    <td><?= e($sale['cashier_name']) ?></td>

                                    <td><?= (int) $sale['item_count'] ?></td>

                                    <td>
                                        <span class="role-badge">
                                            <?= e(ucfirst($sale['payment_method'])) ?>
                                        </span>
                                    </td>

                                    <td class="price-cell">
                                        ₹<?= number_format(
                                            (float) $sale['grand_total'],
                                            2
                                        ) ?>
                                    </td>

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
                                                onsubmit="return confirm('Delete this sale permanently?');"
                                            >
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e(csrf_token()) ?>"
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