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

$userName = $_SESSION['user_name'] ?? 'User';
$userRole = $_SESSION['user_role'] ?? 'staff';
$branchName = $_SESSION['branch_name'] ?? 'Branch';
$branchId = (int) ($_SESSION['branch_id'] ?? 0);

$salesQuery = db()->prepare(
    'SELECT
        COUNT(*) AS order_count,
        COALESCE(SUM(grand_total), 0) AS sales_total
     FROM sales
     WHERE branch_id = ?
       AND DATE(sale_date) = CURDATE()'
);

$salesQuery->execute([$branchId]);
$todaySales = $salesQuery->fetch();

$orderCount = (int) ($todaySales['order_count'] ?? 0);
$salesTotal = (float) ($todaySales['sales_total'] ?? 0);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard · <?= e(APP_NAME) ?></title>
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
            <a class="active" href="dashboard.php">▦ Dashboard</a>

            <?php if (has_permission('pos.view')): ?>
                <a href="pos.php">▣ POS Billing</a>
                <a href="sales.php">◴ Sales List</a>
                <a href="customers.php">♙ Customers</a>
            <?php endif; ?>

            <?php if (is_admin_user()): ?>
                <a href="reports.php">◷ Reports <small>Admin</small></a>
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
            <span class="branch-badge"><?= e($branchName) ?></span>

            <div class="profile">
                <span class="avatar">
                    <?= e(strtoupper(substr($userName, 0, 1))) ?>
                </span>

                <div>
                    <strong><?= e($userName) ?></strong>
                    <small><?= e(ucfirst($userRole)) ?></small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>BUSINESS OVERVIEW · <?= date('d M Y') ?></small>
                    <h1>Welcome, <?= e(explode(' ', $userName)[0]) ?>.</h1>
                    <p>Here is the current overview for <?= e($branchName) ?>.</p>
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
                    <span class="stat-icon">₹</span>
                    <div>
                        <small>Today's sales</small>
                        <strong>₹<?= number_format($salesTotal, 2) ?></strong>
                        <em><?= e($branchName) ?></em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">#</span>
                    <div>
                        <small>Orders today</small>
                        <strong><?= $orderCount ?></strong>
                        <em><?= e($branchName) ?></em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">◫</span>
                    <div>
                        <small>Inventory value</small>
                        <strong>₹0.00</strong>
                        <em>Branch stock management</em>
                    </div>
                </article>

                <article class="stat-card">
                    <span class="stat-icon">♙</span>
                    <div>
                        <small>Your access</small>
                        <strong><?= e(ucfirst($userRole)) ?></strong>
                        <em><?= e($branchName) ?></em>
                    </div>
                </article>
            </div>

            <div class="dashboard-grid">
                <article class="panel sales-panel">
                    <h2>Sales overview</h2>
                    <p>Daily performance for <?= e($branchName) ?>.</p>

                    <div class="empty-chart">
                        <div>
                            <?php if ($orderCount > 0): ?>
                                <strong><?= $orderCount ?> sale(s) today</strong>
                                <span>
                                    Total collection:
                                    ₹<?= number_format($salesTotal, 2) ?>
                                </span>
                            <?php else: ?>
                                <strong>No sales data yet</strong>
                                <span>
                                    Start billing to see sales performance here.
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                </article>

                <article class="panel">
                    <h2>Quick actions</h2>
                    <p>Actions available for your account.</p>

                    <?php if (has_permission('pos.view')): ?>
                        <a class="quick-action" href="pos.php">
                            <b>▣</b>
                            <span>
                                Open POS
                                <small>Create a new customer bill.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="sales.php">
                            <b>◴</b>
                            <span>
                                Sales List
                                <small>View, edit, delete, and print invoices.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="customers.php">
                            <b>♙</b>
                            <span>
                                Customers
                                <small>Manage customer credit and loyalty.</small>
                            </span>
                        </a>
                    <?php endif; ?>

                    <?php if (is_admin_user()): ?>
                        <a class="quick-action" href="reports.php">
                            <b>◷</b>
                            <span>
                                View Reports
                                <small>Review branch sales and top products.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="products.php">
                            <b>▤</b>
                            <span>
                                Manage Products
                                <small>Manage menu items and selling prices.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="inventory.php">
                            <b>◫</b>
                            <span>
                                Manage Inventory
                                <small>Add raw materials and branch stock.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="branch_menu.php">
                            <b>☷</b>
                            <span>
                                Branch Menu
                                <small>Set different menus and prices per branch.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="users.php">
                            <b>♙</b>
                            <span>
                                Manage Users
                                <small>Add staff and assign branches.</small>
                            </span>
                        </a>

                        <a class="quick-action" href="branches.php">
                            <b>⌘</b>
                            <span>
                                Manage Branches
                                <small>Manage Nashik Road and College Road.</small>
                            </span>
                        </a>
                    <?php endif; ?>
                </article>
            </div>
        </section>
    </main>
</body>
</html>