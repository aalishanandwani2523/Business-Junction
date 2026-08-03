<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only administrators can manage branch menus.');
}

$error = '';
$success = '';

$branches = db()->query(
    'SELECT id, name, code
     FROM branches
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

if (count($branches) === 0) {
    exit('Create at least one active branch first.');
}

$branchId = (int) ($_GET['branch_id'] ?? $branches[0]['id']);
$selectedBranch = null;

foreach ($branches as $branch) {
    if ((int) $branch['id'] === $branchId) {
        $selectedBranch = $branch;
        break;
    }
}

if (!$selectedBranch) {
    $selectedBranch = $branches[0];
    $branchId = (int) $selectedBranch['id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $branchId = (int) ($_POST['branch_id'] ?? 0);
        $productId = (int) ($_POST['product_id'] ?? 0);
        $price = (float) ($_POST['selling_price'] ?? 0);
        $isActive = isset($_POST['is_active']) ? 1 : 0;

        if ($branchId <= 0 || $productId <= 0 || $price <= 0) {
            $error = 'Please enter a valid selling price.';
        } else {
            $save = db()->prepare(
                'INSERT INTO branch_products (
                    branch_id,
                    product_id,
                    selling_price,
                    is_active
                ) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    selling_price = VALUES(selling_price),
                    is_active = VALUES(is_active)'
            );

            $save->execute([
                $branchId,
                $productId,
                $price,
                $isActive,
            ]);

            $success = 'Branch menu item updated successfully.';
        }
    }
}

$productQuery = db()->prepare(
    'SELECT
        products.id,
        products.name,
        products.product_code,
        products.selling_price AS default_price,
        product_categories.name AS category_name,
        COALESCE(
            branch_products.selling_price,
            products.selling_price
        ) AS branch_price,
        COALESCE(branch_products.is_active, 1) AS branch_active
     FROM products
     INNER JOIN product_categories
        ON product_categories.id = products.category_id
     LEFT JOIN branch_products
        ON branch_products.product_id = products.id
        AND branch_products.branch_id = ?
     ORDER BY
        product_categories.sort_order,
        product_categories.name,
        products.name'
);

$productQuery->execute([$branchId]);
$products = $productQuery->fetchAll();

$groupedProducts = [];

foreach ($products as $product) {
    $groupedProducts[$product['category_name']][] = $product;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Branch Menu · <?= e(APP_NAME) ?></title>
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
            <a href="products.php">▤ Products <small>Admin</small></a>
            <a class="active" href="branch_menu.php">☷ Branch Menu <small>Admin</small></a>
            <a href="users.php">♙ Users <small>Admin</small></a>
            <a href="branches.php">⌘ Branches <small>Admin</small></a>
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">Menu Management</span>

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
                    <small>BRANCH-WISE MENU</small>
                    <h1>Branch Menu & Pricing</h1>
                    <p>
                        Manage product availability and prices independently
                        for Nashik Road and College Road.
                    </p>
                </div>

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
            </div>

            <?php if ($error): ?>
                <div class="message message-error"><?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="message message-success"><?= e($success) ?></div>
            <?php endif; ?>

            <article class="panel">
                <h2><?= e($selectedBranch['name']) ?> Menu</h2>
                <p>
                    Uncheck Available to hide the item from that branch’s POS.
                    Prices here affect only the selected branch.
                </p>

                <?php foreach ($groupedProducts as $categoryName => $categoryProducts): ?>
                    <div class="menu-category">
                        <h3><?= e($categoryName) ?></h3>

                        <div class="table-wrap">
                            <table class="branch-menu-table">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Default Price</th>
                                        <th>Branch Price</th>
                                        <th>Available</th>
                                        <th>Save</th>
                                    </tr>
                                </thead>

                                <tbody>
                                    <?php foreach ($categoryProducts as $product): ?>
                                        <?php
                                        $formId = 'branch-product-' . (int) $product['id'];
                                        ?>

                                        <tr>
                                            <td>
                                                <strong><?= e($product['name']) ?></strong>
                                                <small>
                                                    <?= e(
                                                        $product['product_code']
                                                        ?: 'No product code'
                                                    ) ?>
                                                </small>

                                                <form
                                                    id="<?= e($formId) ?>"
                                                    method="post"
                                                >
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
                                                    <input
                                                        type="hidden"
                                                        name="product_id"
                                                        value="<?= (int) $product['id'] ?>"
                                                    >
                                                </form>
                                            </td>

                                            <td>
                                                ₹<?= number_format(
                                                    (float) $product['default_price'],
                                                    2
                                                ) ?>
                                            </td>

                                            <td>
                                                <input
                                                    form="<?= e($formId) ?>"
                                                    class="branch-price-input"
                                                    type="number"
                                                    name="selling_price"
                                                    min="1"
                                                    step="0.01"
                                                    value="<?= e($product['branch_price']) ?>"
                                                >
                                            </td>

                                            <td>
                                                <label class="availability-check">
                                                    <input
                                                        form="<?= e($formId) ?>"
                                                        type="checkbox"
                                                        name="is_active"
                                                        value="1"
                                                        <?= (int) $product['branch_active'] === 1
                                                            ? 'checked'
                                                            : '' ?>
                                                    >
                                                    Available
                                                </label>
                                            </td>

                                            <td>
                                                <button
                                                    form="<?= e($formId) ?>"
                                                    class="status-button branch-save-button"
                                                    type="submit"
                                                >
                                                    Save
                                                </button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            </article>
        </section>
    </main>
</body>
</html>