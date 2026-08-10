<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (is_branch_staff()) {
    http_response_code(403);
    exit('Product management is not available for branch staff.');
}

if (
    !is_admin_user()
    && !is_manager_user()
) {
    http_response_code(403);
    exit('Manager or administrator access required.');
}

$error = '';
$success = '';

$categories = db()->query(
    'SELECT
        id,
        name
     FROM product_categories
     WHERE is_active = 1
     ORDER BY sort_order, name'
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (is_branch_staff()) {
        http_response_code(403);
        exit('Product management is not available for branch staff.');
    }

    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'create') {
            $categoryId = (int) (
                $_POST['category_id'] ?? 0
            );

            $name = trim(
                (string) (
                    $_POST['name'] ?? ''
                )
            );

            $productCode = strtoupper(
                trim(
                    (string) (
                        $_POST['product_code'] ?? ''
                    )
                )
            );

            $sellingPriceRaw = trim(
                (string) (
                    $_POST['selling_price'] ?? ''
                )
            );

            if (
                $categoryId <= 0
                || $name === ''
                || $sellingPriceRaw === ''
                || !is_numeric($sellingPriceRaw)
            ) {
                $error =
                    'Category, product name, and a valid '
                    . 'selling price are required.';
            } else {
                $sellingPrice = (float) $sellingPriceRaw;

                if ($sellingPrice <= 0) {
                    $error =
                        'Selling price must be greater than zero.';
                } elseif (
                    strlen($name) < 2
                    || strlen($name) > 150
                ) {
                    $error =
                        'Product name must be between 2 and '
                        . '150 characters.';
                } elseif (
                    strlen($productCode) > 50
                ) {
                    $error =
                        'Product code cannot exceed 50 characters.';
                } else {
                    $checkCategory = db()->prepare(
                        'SELECT id
                         FROM product_categories
                         WHERE id = ?
                           AND is_active = 1
                         LIMIT 1'
                    );

                    $checkCategory->execute([
                        $categoryId,
                    ]);

                    if (!$checkCategory->fetch()) {
                        $error =
                            'Please select a valid active category.';
                    } else {
                        try {
                            $insert = db()->prepare(
                                'INSERT INTO products (
                                    category_id,
                                    name,
                                    product_code,
                                    selling_price,
                                    is_active
                                 ) VALUES (?, ?, ?, ?, 1)'
                            );

                            $insert->execute([
                                $categoryId,
                                $name,
                                $productCode !== ''
                                    ? $productCode
                                    : null,
                                $sellingPrice,
                            ]);

                            $success =
                                'Product added successfully.';
                        } catch (PDOException $exception) {
                            $error =
                                'This product code already exists '
                                . 'or the product could not be created.';
                        }
                    }
                }
            }
        }

        if ($action === 'toggle_status') {
            $productId = (int) (
                $_POST['product_id'] ?? 0
            );

            if ($productId <= 0) {
                $error = 'Invalid product.';
            } else {
                $productQuery = db()->prepare(
                    'SELECT
                        id,
                        is_active
                     FROM products
                     WHERE id = ?
                     LIMIT 1'
                );

                $productQuery->execute([
                    $productId,
                ]);

                $product = $productQuery->fetch();

                if (!$product) {
                    $error = 'Product not found.';
                } else {
                    $toggle = db()->prepare(
                        'UPDATE products
                         SET is_active = CASE
                            WHEN is_active = 1 THEN 0
                            ELSE 1
                         END
                         WHERE id = ?'
                    );

                    $toggle->execute([
                        $productId,
                    ]);

                    $success =
                        'Product status updated successfully.';
                }
            }
        }
    }
}

$products = db()->query(
    'SELECT
        products.id,
        products.name,
        products.product_code,
        products.selling_price,
        products.is_active,
        product_categories.name AS category_name
     FROM products
     INNER JOIN product_categories
        ON product_categories.id = products.category_id
     ORDER BY
        product_categories.sort_order,
        product_categories.name,
        products.name'
)->fetchAll();

$activeProductCount = 0;
$inactiveProductCount = 0;

foreach ($products as $product) {
    if ((int) $product['is_active'] === 1) {
        $activeProductCount++;
    } else {
        $inactiveProductCount++;
    }
}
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
        Products · <?= e(APP_NAME) ?>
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
            <?php if (!is_branch_staff()): ?>
                <a href="dashboard.php">
                    ▦ Dashboard
                </a>
            <?php endif; ?>

            <a href="pos.php">
                ▣ POS Billing
            </a>

            <a href="sales.php">
                ◴ Sales List
            </a>

            <a href="customer.php">
                ♙ Customers
            </a>

            <a href="reports.php">
                ▥ Reports
            </a>

            <a
                class="active"
                href="products.php"
            >
                ▤ Products
            </a>

            <a href="inventory.php">
                ◫ Inventory
            </a>

            <a href="recipes.php">
                ☷ Recipes
            </a>

            <a href="branch_menu.php">
                ◈ Branch Menu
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
                Product Catalogue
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
                    <small>
                        MENU MANAGEMENT
                    </small>

                    <h1>
                        Products
                    </h1>

                    <p>
                        Manage products available in the POS catalogue.
                    </p>
                </div>
            </div>

            <?php if ($error !== ''): ?>
                <div class="message message-error">
                    <?= e($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($success !== ''): ?>
                <div class="message message-success">
                    <?= e($success) ?>
                </div>
            <?php endif; ?>

            <div class="admin-grid">
                <article class="panel">
                    <h2>
                        Add menu product
                    </h2>

                    <p>
                        Add an item that can be sold through POS.
                    </p>

                    <form
                        method="post"
                        class="admin-form"
                    >
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="create"
                        >

                        <label>
                            Product category

                            <select
                                name="category_id"
                                required
                            >
                                <option value="">
                                    Select category
                                </option>

                                <?php foreach ($categories as $category): ?>
                                    <option
                                        value="<?= (int) $category['id'] ?>"
                                    >
                                        <?= e($category['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Product name

                            <input
                                name="name"
                                maxlength="150"
                                required
                                placeholder="Example: Brownie Shake"
                            >
                        </label>

                        <label>
                            Product code
                            <small>(optional)</small>

                            <input
                                name="product_code"
                                maxlength="50"
                                placeholder="Example: SHAKE-BROWNIE"
                            >
                        </label>

                        <label>
                            Selling price (₹)

                            <input
                                name="selling_price"
                                type="number"
                                min="1"
                                step="1"
                                required
                                placeholder="0"
                            >
                        </label>

                        <button
                            class="primary-button"
                            type="submit"
                        >
                            Add Product
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>
                        Catalogue summary
                    </h2>

                    <p>
                        Current products available in the system.
                    </p>

                    <div class="role-list">
                        <div>
                            <strong>
                                <?= count($categories) ?>
                                Categories
                            </strong>

                            <small>
                                Active product categories.
                            </small>
                        </div>

                        <div>
                            <strong>
                                <?= $activeProductCount ?>
                                Active Products
                            </strong>

                            <small>
                                Products currently available for POS.
                            </small>
                        </div>

                        <div>
                            <strong>
                                <?= $inactiveProductCount ?>
                                Inactive Products
                            </strong>

                            <small>
                                Products hidden from normal POS use.
                            </small>
                        </div>

                        <div>
                            <strong>
                                Global Catalogue
                            </strong>

                            <small>
                                Product prices currently apply across branches.
                            </small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>
                    Menu product list
                </h2>

                <p>
                    Disable a product when it should no longer
                    appear in POS.
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>
                                    Product
                                </th>

                                <th>
                                    Category
                                </th>

                                <th>
                                    Price
                                </th>

                                <th>
                                    Status
                                </th>

                                <th>
                                    Action
                                </th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($products) === 0): ?>
                                <tr>
                                    <td colspan="5">
                                        No products found.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($products as $product): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= e(
                                                $product['name']
                                            ) ?>
                                        </strong>

                                        <small>
                                            <?= e(
                                                $product['product_code']
                                                ?: 'No product code'
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <span class="role-badge">
                                            <?= e(
                                                $product['category_name']
                                            ) ?>
                                        </span>
                                    </td>

                                    <td class="price-cell">
                                        ₹<?= number_format(
                                            (float) $product[
                                                'selling_price'
                                            ],
                                            0
                                        ) ?>
                                    </td>

                                    <td>
                                        <?php if (
                                            (int) $product['is_active'] === 1
                                        ): ?>
                                            <span
                                                class="status active-status"
                                            >
                                                Active
                                            </span>
                                        <?php else: ?>
                                            <span
                                                class="status inactive-status"
                                            >
                                                Inactive
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <form method="post">
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e(
                                                    csrf_token()
                                                ) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="product_id"
                                                value="<?= (int) $product['id'] ?>"
                                            >

                                            <button
                                                class="status-button"
                                                type="submit"
                                            >
                                                <?= (int) $product[
                                                    'is_active'
                                                ] === 1
                                                    ? 'Disable'
                                                    : 'Enable' ?>
                                            </button>
                                        </form>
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