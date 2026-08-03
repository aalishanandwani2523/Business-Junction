<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!has_permission('pos.view')) {
    http_response_code(403);
    exit('Access denied.');
}

$branchId = (int) ($_SESSION['branch_id'] ?? 0);

if ($branchId <= 0) {
    exit('Your branch session is missing. Log out and log in again.');
}

$productQuery = db()->prepare(
    'SELECT
        products.id,
        products.name,
        branch_products.selling_price,
        product_categories.name AS category_name
     FROM branch_products
     INNER JOIN products ON products.id = branch_products.product_id
     INNER JOIN product_categories
        ON product_categories.id = products.category_id
     WHERE branch_products.branch_id = ?
       AND branch_products.is_active = 1
       AND products.is_active = 1
     ORDER BY product_categories.sort_order, products.name'
);

$productQuery->execute([$branchId]);
$products = $productQuery->fetchAll();

$categories = [];

foreach ($products as $product) {
    $categories[$product['category_name']][] = $product;
}

$customerQuery = db()->prepare(
    'SELECT id, full_name, phone
     FROM customers
     WHERE branch_id = ?
       AND is_active = 1
     ORDER BY full_name'
);

$customerQuery->execute([$branchId]);
$customers = $customerQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>POS Billing · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/dashboard.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/pos.css')) ?>">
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
            <a class="active" href="pos.php">▣ POS Billing</a>
            <a href="sales.php">◴ Sales List</a>
            <a href="customers.php">♙ Customers</a>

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
            <div>
                <strong>POS Billing</strong>
                <span class="branch-badge">
                    <?= e($_SESSION['branch_name']) ?>
                </span>
            </div>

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

        <section class="pos-layout">
            <div class="pos-menu">
                <div class="pos-heading">
                    <small>BRANCH MENU</small>
                    <h1>New Sale</h1>
                    <p>Select items to add them to the current bill.</p>
                </div>

                <div class="category-tabs">
                    <button
                        class="category-tab active"
                        type="button"
                        data-category="all"
                    >
                        All Items
                    </button>

                    <?php foreach (array_keys($categories) as $categoryName): ?>
                        <button
                            class="category-tab"
                            type="button"
                            data-category="<?= e($categoryName) ?>"
                        >
                            <?= e($categoryName) ?>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="product-grid">
                    <?php if (count($products) === 0): ?>
                        <div class="empty-pos-menu">
                            <strong>No products available</strong>
                            <span>
                                Enable products for this branch in Branch Menu.
                            </span>
                        </div>
                    <?php endif; ?>

                    <?php foreach ($products as $product): ?>
                        <button
                            type="button"
                            class="product-card"
                            data-product-id="<?= (int) $product['id'] ?>"
                            data-product-name="<?= e($product['name']) ?>"
                            data-product-price="<?= e($product['selling_price']) ?>"
                            data-category="<?= e($product['category_name']) ?>"
                        >
                            <span class="product-category">
                                <?= e($product['category_name']) ?>
                            </span>

                            <strong><?= e($product['name']) ?></strong>

                            <span class="product-price">
                                ₹<?= number_format(
                                    (float) $product['selling_price'],
                                    2
                                ) ?>
                            </span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <aside class="cart-panel">
                <div class="cart-heading">
                    <div>
                        <h2>Current Bill</h2>
                        <p><?= e($_SESSION['branch_name']) ?></p>
                    </div>

                    <button type="button" class="clear-cart" id="clearCart">
                        Clear
                    </button>
                </div>

                <div class="cart-items" id="cartItems">
                    <div class="empty-cart">
                        <strong>Your cart is empty</strong>
                        <span>Select products from the menu to begin.</span>
                    </div>
                </div>

                <form
                    method="post"
                    action="save_sale.php"
                    id="saleForm"
                    class="cart-summary"
                >
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrf_token()) ?>"
                    >

                    <input
                        type="hidden"
                        name="cart_json"
                        id="cartJson"
                    >

                    <div class="total-row">
                        <span>Subtotal</span>
                        <strong id="subtotal">₹0.00</strong>
                    </div>

                    <div class="total-row grand-total">
                        <span>Total</span>
                        <strong id="grandTotal">₹0.00</strong>
                    </div>

                    <label class="payment-label">
                        Customer
                        <select name="customer_id">
                            <option value="">Walk-in Customer</option>

                            <?php foreach ($customers as $customer): ?>
                                <option value="<?= (int) $customer['id'] ?>">
                                    <?= e($customer['full_name']) ?>
                                    — <?= e($customer['phone']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>

                    <label class="payment-label">
                        Payment method
                        <select
                            name="payment_method"
                            id="paymentMethod"
                            onchange="
                                document.getElementById('splitPaymentFields').style.display =
                                this.value === 'split' ? 'grid' : 'none';
                            "
                        >
                            <option value="cash">Cash</option>
                            <option value="upi">UPI</option>
                            <option value="card">Card</option>
                            <option value="credit">Credit</option>
                            <option value="split">
                                Split Payment: Cash + UPI
                            </option>
                        </select>
                    </label>

                    <div
                        class="split-payment-fields"
                        id="splitPaymentFields"
                        style="display: none;"
                    >
                        <label class="payment-label">
                            Cash amount (₹)
                            <input
                                type="number"
                                name="cash_amount"
                                id="cashAmount"
                                min="0"
                                step="0.01"
                                value="0"
                                placeholder="Cash amount"
                            >
                        </label>

                        <label class="payment-label">
                            UPI amount (₹)
                            <input
                                type="number"
                                name="upi_amount"
                                id="upiAmount"
                                min="0"
                                step="0.01"
                                value="0"
                                placeholder="UPI amount"
                            >
                        </label>
                    </div>

                    <button type="submit" class="checkout-button">
                        Complete Sale
                    </button>
                </form>
            </aside>
        </section>
    </main>

    <script src="<?= e(url('assets/js/pos.js')) ?>"></script>
</body>
</html>