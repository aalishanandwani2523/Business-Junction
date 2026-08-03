<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!has_permission('pos.view')) {
    exit('Access denied.');
}

$error = '';
$success = '';

$branchId = (int) $_SESSION['branch_id'];
$branches = [];

if (is_admin_user()) {
    $branches = db()->query(
        'SELECT id, name
         FROM branches
         WHERE is_active = 1
         ORDER BY name'
    )->fetchAll();

    $branchId = (int) (
        $_GET['branch_id']
        ?? $_POST['branch_id']
        ?? $_SESSION['branch_id']
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $creditLimit = (float) ($_POST['credit_limit'] ?? 0);

        if ($fullName === '' || $phone === '') {
            $error = 'Customer name and phone number are required.';
        } else {
            $check = db()->prepare(
                'SELECT id
                 FROM customers
                 WHERE branch_id = ? AND phone = ?
                 LIMIT 1'
            );

            $check->execute([$branchId, $phone]);

            if ($check->fetch()) {
                $error = 'A customer with this phone number already exists in this branch.';
            } else {
                $addCustomer = db()->prepare(
                    'INSERT INTO customers (
                        branch_id,
                        full_name,
                        phone,
                        email,
                        address,
                        credit_limit,
                        credit_balance,
                        loyalty_points,
                        is_active
                    ) VALUES (?, ?, ?, ?, ?, ?, 0, 0, 1)'
                );

                $addCustomer->execute([
                    $branchId,
                    $fullName,
                    $phone,
                    $email ?: null,
                    $address ?: null,
                    $creditLimit,
                ]);

                $success = 'Customer added successfully.';
            }
        }
    }
}

$customerQuery = db()->prepare(
    'SELECT
        customers.id,
        customers.full_name,
        customers.phone,
        customers.email,
        customers.credit_limit,
        customers.credit_balance,
        customers.loyalty_points,
        customers.is_active,
        branches.name AS branch_name
     FROM customers
     INNER JOIN branches
        ON branches.id = customers.branch_id
     WHERE customers.branch_id = ?
     ORDER BY customers.id DESC'
);

$customerQuery->execute([$branchId]);
$customers = $customerQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Customers · <?= e(APP_NAME) ?></title>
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
            <a class="active" href="customers.php">♙ Customers</a>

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
            <span class="branch-badge">Customer Management</span>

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
                    <small>BRANCH-WISE CUSTOMERS</small>
                    <h1>Customers</h1>
                    <p>Manage customer details, credit, and loyalty points.</p>
                </div>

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

            <?php if ($error): ?>
                <div class="message message-error"><?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="message message-success"><?= e($success) ?></div>
            <?php endif; ?>

            <div class="admin-grid">
                <article class="panel">
                    <h2>Add customer</h2>
                    <p>Add a customer for this branch.</p>

                    <form method="post" class="admin-form">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >
                        <input
                            type="hidden"
                            name="branch_id"
                            value="<?= $branchId ?>"
                        >

                        <label>
                            Customer name
                            <input
                                name="full_name"
                                required
                                placeholder="Customer full name"
                            >
                        </label>

                        <label>
                            Phone number
                            <input
                                name="phone"
                                required
                                placeholder="9876543210"
                            >
                        </label>

                        <label>
                            Email <small>(optional)</small>
                            <input
                                name="email"
                                type="email"
                                placeholder="customer@example.com"
                            >
                        </label>

                        <label>
                            Address <small>(optional)</small>
                            <input
                                name="address"
                                placeholder="Customer address"
                            >
                        </label>

                        <label>
                            Credit limit (₹)
                            <input
                                name="credit_limit"
                                type="number"
                                min="0"
                                step="0.01"
                                value="0"
                            >
                        </label>

                        <button class="primary-button" type="submit">
                            Add Customer
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Customer benefits</h2>
                    <p>Customer data will connect directly to POS billing.</p>

                    <div class="role-list">
                        <div>
                            <strong>Credit sales</strong>
                            <small>Track pending payment against each customer.</small>
                        </div>

                        <div>
                            <strong>Loyalty points</strong>
                            <small>Award points automatically after completed sales.</small>
                        </div>

                        <div>
                            <strong>Branch history</strong>
                            <small>Customers stay separated by Nashik Road and College Road.</small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>Customer list</h2>
                <p>Customers registered in the selected branch.</p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Customer</th>
                                <th>Phone</th>
                                <th>Credit Limit</th>
                                <th>Outstanding</th>
                                <th>Loyalty Points</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($customers) === 0): ?>
                                <tr>
                                    <td colspan="5">
                                        No customers added for this branch yet.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($customers as $customer): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($customer['full_name']) ?></strong>
                                        <small><?= e($customer['email'] ?: 'No email') ?></small>
                                    </td>

                                    <td><?= e($customer['phone']) ?></td>

                                    <td class="price-cell">
                                        ₹<?= number_format(
                                            (float) $customer['credit_limit'],
                                            2
                                        ) ?>
                                    </td>

                                    <td>
                                        ₹<?= number_format(
                                            (float) $customer['credit_balance'],
                                            2
                                        ) ?>
                                    </td>

                                    <td><?= (int) $customer['loyalty_points'] ?></td>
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