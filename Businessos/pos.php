<?php
// File: pos.php

declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

require_permission('pos.view');

$userRole = current_user_role();
$isAdmin = is_admin_user();
$isBranchStaff = is_branch_staff();

$branches = [];
$branchId = user_branch_id();
$branchName = (string) (
    $_SESSION['branch_name'] ?? 'Branch'
);

if ($branchId <= 0) {
    http_response_code(403);
    exit('No valid branch is assigned to your account.');
}

if ($isAdmin) {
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
        $_GET['branch_id'] ?? $branchId
    );

    $requestedBranch = null;

    foreach ($branches as $branch) {
        if (
            (int) $branch['id']
            === $requestedBranchId
        ) {
            $requestedBranch = $branch;
            break;
        }
    }

    if ($requestedBranch) {
        $branchId = (int) $requestedBranch['id'];
        $branchName = (string) $requestedBranch['name'];
    } else {
        foreach ($branches as $branch) {
            if (
                (int) $branch['id']
                === user_branch_id()
            ) {
                $branchId = (int) $branch['id'];
                $branchName = (string) $branch['name'];
                break;
            }
        }
    }
} else {
    $branchId = user_branch_id();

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
}

$productQuery = db()->prepare(
    'SELECT
        products.id,
        products.name,
        products.product_code,
        branch_products.selling_price,
        product_categories.name AS category_name
     FROM branch_products
     INNER JOIN products
        ON products.id = branch_products.product_id
     INNER JOIN product_categories
        ON product_categories.id = products.category_id
     WHERE branch_products.branch_id = ?
       AND branch_products.is_active = 1
       AND products.is_active = 1
     ORDER BY
        product_categories.sort_order,
        products.name'
);

$productQuery->execute([
    $branchId,
]);

$products = $productQuery->fetchAll();

$categories = [];

foreach ($products as $product) {
    $categoryName = (string) (
        $product['category_name'] ?? 'Other'
    );

    $categories[$categoryName][] = $product;
}

$customers = db()->query(
    'SELECT
        id,
        full_name,
        phone
     FROM customers
     WHERE is_active = 1
     ORDER BY full_name'
)->fetchAll();

$error = $_SESSION['flash_error'] ?? '';
$success = $_SESSION['flash_success'] ?? '';

unset(
    $_SESSION['flash_error'],
    $_SESSION['flash_success']
);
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
        POS Billing · <?= e(APP_NAME) ?>
    </title>

    <link
        rel="stylesheet"
        href="<?= e(
            url('assets/css/dashboard.css')
        ) ?>"
    >

    <link
        rel="stylesheet"
        href="<?= e(
            url('assets/css/pos.css')
        ) ?>"
    >

    <style>

        .checkout-section {
            margin-top: 18px;
        }

        .checkout-card {
            background: #ffffff;
            border: 1px solid #e4edf5;
            border-radius: 16px;
            padding: 18px;
            box-shadow: 0 6px 18px rgba(20, 60, 100, 0.06);
        }

        .checkout-card + .checkout-card {
            margin-top: 14px;
        }

        .checkout-card-title {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .checkout-card-title h3 {
            margin: 0;
            font-size: 16px;
            color: #18324b;
        }

        .checkout-card-title span {
            color: #718096;
            font-size: 12px;
        }

        .discount-switch {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            background: #f1f6fb;
            padding: 5px;
            border-radius: 10px;
            margin-bottom: 12px;
        }

        .discount-switch button {
            border: 0;
            background: transparent;
            padding: 9px 10px;
            border-radius: 8px;
            font-weight: 600;
            color: #64748b;
            cursor: pointer;
        }

        .discount-switch button.active {
            background: #ffffff;
            color: #1674c8;
            box-shadow: 0 2px 7px rgba(0, 0, 0, .08);
        }

        .discount-input-wrap {
            position: relative;
        }

        .discount-input-wrap .currency-symbol {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #64748b;
            font-weight: 600;
            pointer-events: none;
        }

        .discount-input-wrap .percent-symbol {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #64748b;
            font-weight: 600;
            pointer-events: none;
        }

        .discount-input-wrap input {
            width: 100%;
            box-sizing: border-box;
            padding: 11px 40px 11px 34px;
            border: 1px solid #d7e2ec;
            border-radius: 10px;
            font-size: 15px;
            outline: none;
        }

        .discount-input-wrap input:focus {
            border-color: #1674c8;
            box-shadow: 0 0 0 3px rgba(22, 116, 200, .10);
        }

        .discount-result {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 10px;
            padding: 10px 12px;
            border-radius: 10px;
            background: #f7fbff;
            color: #53677a;
            font-size: 13px;
        }

        .discount-result strong {
            color: #1674c8;
            font-size: 15px;
        }

        .split-payment-card {
            border: 1px solid #dbe9f6;
            background: linear-gradient(
                145deg,
                #f8fcff,
                #eef7ff
            );
        }

        .split-payment-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }

        .split-field {
            background: #ffffff;
            border: 1px solid #dce8f2;
            border-radius: 12px;
            padding: 12px;
        }

        .split-field label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: #64748b;
            margin-bottom: 7px;
        }

        .split-field input {
            width: 100%;
            box-sizing: border-box;
            border: 0;
            outline: none;
            background: transparent;
            font-size: 20px;
            font-weight: 700;
            color: #18324b;
        }

        .split-field.upi-field {
            border-color: #cfe4f8;
        }

        .split-summary {
            margin-top: 12px;
            background: #ffffff;
            border-radius: 12px;
            padding: 12px;
        }

        .split-summary-row {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 5px 0;
            color: #617487;
            font-size: 13px;
        }

        .split-summary-row strong {
            color: #18324b;
        }

        .split-status {
            margin-top: 10px;
            padding: 9px 11px;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 600;
            text-align: center;
        }

        .split-status.valid {
            background: #eaf8f0;
            color: #1d7a46;
        }

        .split-status.invalid {
            background: #fff1f1;
            color: #b42318;
        }

        .payment-label {
            display: block;
            margin-top: 14px;
            color: #52677a;
            font-size: 13px;
            font-weight: 600;
        }

        .payment-label select {
            width: 100%;
            margin-top: 7px;
            box-sizing: border-box;
            padding: 11px 12px;
            border: 1px solid #d7e2ec;
            border-radius: 10px;
            background: #fff;
            color: #18324b;
        }

        .summary-line {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            padding: 7px 0;
            color: #65788a;
            font-size: 13px;
        }

        .summary-line strong {
            color: #18324b;
        }

        .summary-line.discount-line strong {
            color: #d34b4b;
        }

        .summary-grand-total {
            display: flex;
            justify-content: space-between;
            gap: 10px;
            margin-top: 8px;
            padding-top: 12px;
            border-top: 1px solid #e5edf4;
            font-size: 18px;
            font-weight: 800;
            color: #18324b;
        }

        .checkout-button:disabled {
            opacity: .55;
            cursor: not-allowed;
        }

        @media (max-width: 650px) {
            .split-payment-grid {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body>

<aside class="sidebar">

    <div class="brand">

        <div class="brand-icon">B</div>

        <div>

            <strong>
                BusinessOS
            </strong>

            <small>
                Buba Junction
            </small>

        </div>

    </div>

    <nav>

        <?php if (!$isBranchStaff): ?>

            <a href="dashboard.php">
                Dashboard
            </a>

        <?php endif; ?>

        <a
            class="active"
            href="pos.php"
        >
            POS Billing
        </a>

        <a href="sales.php">
            Sales List
        </a>

        <?php if (!$isBranchStaff): ?>

            <?php if (
                has_permission('reports.view')
            ): ?>

                <a href="reports.php">
                    Reports
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('customers.manage')
            ): ?>

                <a href="customer.php">
                    Customers
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('products.manage')
            ): ?>

                <a href="products.php">
                    Products
                </a>

                <a href="recipes.php">
                    Recipes
                </a>

                <a href="branch_menu.php">
                    Branch Menu
                </a>

            <?php endif; ?>

            <?php if (
                has_permission('inventory.view')
            ): ?>

                <a href="inventory.php">
                    Inventory
                </a>

            <?php endif; ?>

            <?php if ($isAdmin): ?>

                <a href="users.php">
                    Users
                    <small>Admin</small>
                </a>

                <a href="branches.php">
                    Branches
                    <small>Admin</small>
                </a>

            <?php endif; ?>

        <?php endif; ?>

    </nav>

    <a
        class="logout-link"
        href="logout.php"
    >
        Sign out
    </a>

</aside>

<main class="main-content">

    <header class="topbar">

        <div class="pos-branch-area">

            <strong>
                POS Billing
            </strong>

            <?php if ($isAdmin): ?>

                <form method="get">

                    <select
                        class="branch-select pos-branch-select"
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

                </form>

            <?php else: ?>

                <span class="branch-badge">
                    <?= e($branchName) ?>
                </span>

            <?php endif; ?>

        </div>

        <div class="profile">

            <span class="avatar">

                <?= e(
                    strtoupper(
                        substr(
                            (string) (
                                $_SESSION['user_name']
                                ?? 'U'
                            ),
                            0,
                            1
                        )
                    )
                ) ?>

            </span>

            <div>

                <strong>
                    <?= e(
                        $_SESSION['user_name']
                        ?? 'User'
                    ) ?>
                </strong>

                <small>
                    <?= e(
                        ucfirst($userRole)
                    ) ?>
                </small>

            </div>

        </div>

    </header>

    <section class="pos-layout">

        <div class="pos-menu">

            <div class="pos-heading">

                <div>

                    <small>
                        BRANCH MENU
                    </small>

                    <h1>
                        New Sale
                    </h1>

                    <p>
                        <?= e($branchName) ?>
                        — select products to add them
                        to the bill.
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

            <?php if (
                count($products) === 0
            ): ?>

                <div class="panel empty-pos-menu">

                    <strong>
                        No products available for this branch.
                    </strong>

                    <p>
                        The branch currently has no active
                        products available for POS.
                    </p>

                </div>

            <?php else: ?>

                <div class="category-tabs">

                    <button
                        class="category-tab active"
                        type="button"
                        data-category="all"
                    >
                        All items
                    </button>

                    <?php foreach (
                        array_keys($categories)
                        as $categoryName
                    ): ?>

                        <button
                            class="category-tab"
                            type="button"
                            data-category="<?= e(
                                $categoryName
                            ) ?>"
                        >
                            <?= e(
                                $categoryName
                            ) ?>
                        </button>

                    <?php endforeach; ?>

                </div>

                <div class="product-grid">

                    <?php foreach (
                        $products
                        as $product
                    ): ?>

                        <button
                            type="button"
                            class="product-card"
                            data-product-id="<?= (int) $product['id'] ?>"
                            data-product-name="<?= e(
                                $product['name']
                            ) ?>"
                            data-product-price="<?= e(
                                (string) $product['selling_price']
                            ) ?>"
                            data-category="<?= e(
                                $product['category_name']
                            ) ?>"
                        >

                            <span class="product-category">
                                <?= e(
                                    $product['category_name']
                                ) ?>
                            </span>

                            <strong>
                                <?= e(
                                    $product['name']
                                ) ?>
                            </strong>

                            <span class="product-price">
                                ₹<?= number_format(
                                    (float) (
                                        $product[
                                            'selling_price'
                                        ]
                                    ),
                                    0
                                ) ?>
                            </span>

                        </button>

                    <?php endforeach; ?>

                </div>

            <?php endif; ?>

        </div>

        <aside class="cart-panel">

            <div class="cart-heading">

                <div>

                    <h2>
                        Current Bill
                    </h2>

                    <p>
                        <?= e($branchName) ?>
                    </p>

                </div>

                <button
                    type="button"
                    class="clear-cart"
                    id="clearCart"
                >
                    Clear
                </button>

            </div>

            <div
                class="cart-items"
                id="cartItems"
            >

                <div class="empty-cart">

                    <strong>
                        Your cart is empty
                    </strong>

                    <span>
                        Select products from the menu
                        to begin.
                    </span>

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
                    value="<?= e(
                        csrf_token()
                    ) ?>"
                >

                <input
                    type="hidden"
                    name="branch_id"
                    value="<?= $branchId ?>"
                >

                <input
                    type="hidden"
                    name="cart_json"
                    id="cartJson"
                >

                <input
                    type="hidden"
                    name="discount_amount"
                    id="discountAmount"
                    value="0"
                >

                <input
                    type="hidden"
                    name="discount_percent"
                    id="discountPercent"
                    value="0"
                >

                <input
                    type="hidden"
                    name="discount_mode"
                    id="discountMode"
                    value="percent"
                >

                <div class="checkout-section">

                    <div class="checkout-card">

                        <div class="checkout-card-title">

                            <h3>
                                Discount
                            </h3>

                            <span>
                                Optional
                            </span>

                        </div>

                        <div class="discount-switch">

                            <button
                                type="button"
                                class="active"
                                id="discountPercentMode"
                            >
                                Percentage %
                            </button>

                            <button
                                type="button"
                                id="discountAmountMode"
                            >
                                Amount ₹
                            </button>

                        </div>

                        <div
                            class="discount-input-wrap"
                            id="discountPercentWrap"
                        >

                            <span class="percent-symbol">
                                %
                            </span>

                            <input
                                type="number"
                                id="discountPercentInput"
                                min="0"
                                max="100"
                                step="1"
                                value="0"
                                inputmode="numeric"
                                placeholder="0"
                            >

                        </div>

                        <div
                            class="discount-input-wrap"
                            id="discountAmountWrap"
                            hidden
                        >

                            <span class="currency-symbol">
                                ₹
                            </span>

                            <input
                                type="number"
                                id="discountAmountInput"
                                min="0"
                                step="1"
                                value="0"
                                inputmode="numeric"
                                placeholder="0"
                            >

                        </div>

                        <div class="discount-result">

                            <span>
                                Discount applied
                            </span>

                            <strong id="discountDisplay">
                                ₹0
                            </strong>

                        </div>

                    </div>

                    <div
                        class="checkout-card split-payment-card"
                        id="splitPaymentCard"
                        hidden
                    >

                        <div class="checkout-card-title">

                            <h3>
                                Split Payment
                            </h3>

                            <span>
                                Cash + UPI
                            </span>

                        </div>

                        <div class="split-payment-grid">

                            <div class="split-field">

                                <label for="cashAmount">
                                    Cash
                                </label>

                                <input
                                    type="number"
                                    id="cashAmount"
                                    name="cash_amount"
                                    min="0"
                                    step="1"
                                    value="0"
                                    inputmode="numeric"
                                    placeholder="0"
                                >

                            </div>

                            <div class="split-field upi-field">

                                <label for="upiAmount">
                                    UPI
                                </label>

                                <input
                                    type="number"
                                    id="upiAmount"
                                    name="upi_amount"
                                    min="0"
                                    step="1"
                                    value="0"
                                    inputmode="numeric"
                                    placeholder="0"
                                >

                            </div>

                        </div>

                        <div class="split-summary">

                            <div class="split-summary-row">

                                <span>
                                    Total due
                                </span>

                                <strong id="splitDue">
                                    ₹0
                                </strong>

                            </div>

                            <div class="split-summary-row">

                                <span>
                                    Total received
                                </span>

                                <strong id="splitReceived">
                                    ₹0
                                </strong>

                            </div>

                            <div class="split-summary-row">

                                <span>
                                    Remaining
                                </span>

                                <strong id="splitRemaining">
                                    ₹0
                                </strong>

                            </div>

                            <div
                                class="split-status valid"
                                id="splitStatus"
                            >
                                ✓ Payment balanced
                            </div>

                        </div>

                    </div>

                    <label class="payment-label">

                        Customer

                        <select name="customer_id">

                            <option value="">
                                Walk-in Customer
                            </option>

                            <?php foreach (
                                $customers
                                as $customer
                            ): ?>

                                <option
                                    value="<?= (int) $customer['id'] ?>"
                                >
                                    <?= e(
                                        $customer['full_name']
                                    ) ?>

                                    —
                                    <?= e(
                                        $customer['phone']
                                    ) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </label>

                    <label class="payment-label">

                        Payment method

                        <select
                            name="payment_method"
                            id="paymentMethod"
                        >

                            <option value="cash">
                                Cash
                            </option>

                            <option value="upi">
                                UPI
                            </option>

                            <option value="card">
                                Card
                            </option>

                            <option value="credit">
                                Credit
                            </option>

                            <option value="split">
                                Split Cash + UPI
                            </option>

                        </select>

                    </label>

                </div>

                <div class="checkout-section">

                    <div class="summary-line">

                        <span>
                            Subtotal
                        </span>

                        <strong id="subtotal">
                            ₹0
                        </strong>

                    </div>

                    <div class="summary-line discount-line">

                        <span>
                            Discount
                        </span>

                        <strong id="summaryDiscount">
                            -₹0
                        </strong>

                    </div>

                    <div class="summary-grand-total">

                        <span>
                            Total
                        </span>

                        <strong id="grandTotal">
                            ₹0
                        </strong>

                    </div>

                    <button
                        type="submit"
                        class="checkout-button"
                        id="checkoutButton"
                    >
                        Complete Sale
                    </button>

                </div>

            </form>

        </aside>

    </section>

</main>

<script src="<?= e(
    url('assets/js/pos.js')
) ?>"></script>

<script>
(function () {
    'use strict';

    const paymentMethod =
        document.getElementById(
            'paymentMethod'
        );

    const splitPaymentCard =
        document.getElementById(
            'splitPaymentCard'
        );

    const cashAmount =
        document.getElementById(
            'cashAmount'
        );

    const upiAmount =
        document.getElementById(
            'upiAmount'
        );

    const splitDue =
        document.getElementById(
            'splitDue'
        );

    const splitReceived =
        document.getElementById(
            'splitReceived'
        );

    const splitRemaining =
        document.getElementById(
            'splitRemaining'
        );

    const splitStatus =
        document.getElementById(
            'splitStatus'
        );

    const checkoutButton =
        document.getElementById(
            'checkoutButton'
        );

    const subtotalElement =
        document.getElementById(
            'subtotal'
        );

    const grandTotalElement =
        document.getElementById(
            'grandTotal'
        );

    const summaryDiscount =
        document.getElementById(
            'summaryDiscount'
        );

    const discountDisplay =
        document.getElementById(
            'discountDisplay'
        );

    const discountPercentMode =
        document.getElementById(
            'discountPercentMode'
        );

    const discountAmountMode =
        document.getElementById(
            'discountAmountMode'
        );

    const discountPercentWrap =
        document.getElementById(
            'discountPercentWrap'
        );

    const discountAmountWrap =
        document.getElementById(
            'discountAmountWrap'
        );

    const discountPercentInput =
        document.getElementById(
            'discountPercentInput'
        );

    const discountAmountInput =
        document.getElementById(
            'discountAmountInput'
        );

    const hiddenDiscountAmount =
        document.getElementById(
            'discountAmount'
        );

    const hiddenDiscountPercent =
        document.getElementById(
            'discountPercent'
        );

    const discountModeInput =
        document.getElementById(
            'discountMode'
        );

    let discountMode = 'percent';

    function money(value) {
        return String(
            Math.round(
                Number(value) || 0
            )
        );
    }

    function readMoney(element) {
        if (!element) {
            return 0;
        }

        const value = Number(
            element.textContent
                .replace(/[^\d.-]/g, '')
        );

        return Number.isFinite(value)
            ? value
            : 0;
    }

    function getSubtotal() {
        return readMoney(
            subtotalElement
        );
    }

    function getGrandTotal() {
        return readMoney(
            grandTotalElement
        );
    }

    function setDiscountValues(
        amount,
        percent
    ) {
        amount = Math.max(
            0,
            Number(amount) || 0
        );

        percent = Math.max(
            0,
            Number(percent) || 0
        );

        hiddenDiscountAmount.value =
            String(Math.round(amount));

        hiddenDiscountPercent.value =
            String(
                Math.round(percent * 100) / 100
            );

        if (discountModeInput) {
            discountModeInput.value =
                discountMode;
        }

        discountDisplay.textContent =
            '₹' + money(amount);

        summaryDiscount.textContent =
            '-₹' + money(amount);
    }

    function calculateDiscountFromPercent() {
        const subtotal =
            getSubtotal();

        let percent =
            Number(
                discountPercentInput.value
            );

        if (!Number.isFinite(percent)) {
            percent = 0;
        }

        percent = Math.max(
            0,
            Math.min(100, percent)
        );

        discountPercentInput.value =
            String(Math.round(percent));

        const amount =
            subtotal * percent / 100;

        discountAmountInput.value =
            String(Math.round(amount));

        setDiscountValues(
            amount,
            percent
        );
    }

    function calculateDiscountFromAmount() {
        const subtotal =
            getSubtotal();

        let amount =
            Number(
                discountAmountInput.value
            );

        if (!Number.isFinite(amount)) {
            amount = 0;
        }

        amount = Math.max(
            0,
            Math.min(subtotal, amount)
        );

        amount =
            Math.round(amount);

        discountAmountInput.value =
            String(amount);

        const percent =
            subtotal > 0
                ? amount / subtotal * 100
                : 0;

        discountPercentInput.value =
            String(
                Math.round(percent * 100) / 100
            );

        setDiscountValues(
            amount,
            percent
        );
    }

    function activateDiscountMode(
        mode
    ) {
        discountMode = mode;

        const percentMode =
            mode === 'percent';

        discountPercentMode.classList.toggle(
            'active',
            percentMode
        );

        discountAmountMode.classList.toggle(
            'active',
            !percentMode
        );

        discountPercentWrap.hidden =
            !percentMode;

        discountAmountWrap.hidden =
            percentMode;

        if (discountModeInput) {
            discountModeInput.value =
                discountMode;
        }

        if (percentMode) {
            calculateDiscountFromPercent();
        } else {
            calculateDiscountFromAmount();
        }
    }

    function calculateTotals() {
        const subtotal =
            getSubtotal();

        if (discountMode === 'percent') {
            calculateDiscountFromPercent();
        } else {
            calculateDiscountFromAmount();
        }

        const discount =
            Number(
                hiddenDiscountAmount.value
            ) || 0;

        const total =
            Math.max(
                0,
                subtotal - discount
            );

        grandTotalElement.textContent =
            '₹' + money(total);

        updateSplitPayment();
    }

    function updateSplitPayment() {
        const total =
            getGrandTotal();

        splitDue.textContent =
            '₹' + money(total);

        let cash =
            Number(
                cashAmount.value
            );

        let upi =
            Number(
                upiAmount.value
            );

        if (!Number.isFinite(cash)) {
            cash = 0;
        }

        if (!Number.isFinite(upi)) {
            upi = 0;
        }

        cash = Math.max(
            0,
            Math.round(cash)
        );

        upi = Math.max(
            0,
            Math.round(upi)
        );

        cashAmount.value =
            String(cash);

        upiAmount.value =
            String(upi);

        const received =
            cash + upi;

        const remaining =
            Math.max(
                0,
                total - received
            );

        splitReceived.textContent =
            '₹' + money(received);

        splitRemaining.textContent =
            '₹' + money(remaining);

        const balanced =
            Math.abs(
                received - total
            ) <= 0.01;

        splitStatus.classList.toggle(
            'valid',
            balanced
        );

        splitStatus.classList.toggle(
            'invalid',
            !balanced
        );

        if (balanced) {
            splitStatus.textContent =
                '✓ Payment balanced';
        } else if (received < total) {
            splitStatus.textContent =
                '₹'
                + money(total - received)
                + ' remaining';
        } else {
            splitStatus.textContent =
                'Payment is ₹'
                + money(received - total)
                + ' over the total';
        }

        if (
            paymentMethod.value === 'split'
        ) {
            checkoutButton.disabled =
                !balanced
                || total <= 0;
        } else {
            checkoutButton.disabled =
                total <= 0;
        }
    }

    function calculateUpiFromCash() {
        const total =
            getGrandTotal();

        let cash =
            Number(
                cashAmount.value
            );

        if (!Number.isFinite(cash)) {
            cash = 0;
        }

        cash = Math.max(
            0,
            Math.min(
                total,
                Math.round(cash)
            )
        );

        cashAmount.value =
            String(cash);

        upiAmount.value =
            String(
                Math.round(
                    Math.max(
                        0,
                        total - cash
                    )
                )
            );

        updateSplitPayment();
    }

    function calculateCashFromUpi() {
        const total =
            getGrandTotal();

        let upi =
            Number(
                upiAmount.value
            );

        if (!Number.isFinite(upi)) {
            upi = 0;
        }

        upi = Math.max(
            0,
            Math.min(
                total,
                Math.round(upi)
            )
        );

        upiAmount.value =
            String(upi);

        cashAmount.value =
            String(
                Math.round(
                    Math.max(
                        0,
                        total - upi
                    )
                )
            );

        updateSplitPayment();
    }

    paymentMethod.addEventListener(
        'change',
        function () {
            const split =
                paymentMethod.value === 'split';

            splitPaymentCard.hidden =
                !split;

            if (split) {
                calculateUpiFromCash();
            }

            updateSplitPayment();
        }
    );

    discountPercentMode.addEventListener(
        'click',
        function () {
            activateDiscountMode(
                'percent'
            );
        }
    );

    discountAmountMode.addEventListener(
        'click',
        function () {
            activateDiscountMode(
                'amount'
            );
        }
    );

    discountPercentInput.addEventListener(
        'input',
        calculateTotals
    );

    discountAmountInput.addEventListener(
        'input',
        calculateTotals
    );

    cashAmount.addEventListener(
        'input',
        calculateUpiFromCash
    );

    upiAmount.addEventListener(
        'input',
        calculateCashFromUpi
    );

    new MutationObserver(
        calculateTotals
    ).observe(
        subtotalElement,
        {
            childList: true,
            characterData: true,
            subtree: true
        }
    );

    document
        .getElementById('saleForm')
        .addEventListener(
            'submit',
            function (event) {
                calculateTotals();

                const total =
                    getGrandTotal();

                const discount =
                    Number(
                        hiddenDiscountAmount.value
                    ) || 0;

                if (discount < 0) {
                    event.preventDefault();

                    alert(
                        'Discount cannot be negative.'
                    );

                    return;
                }

                if (
                    discount > getSubtotal()
                ) {
                    event.preventDefault();

                    alert(
                        'Discount cannot be greater than the subtotal.'
                    );

                    return;
                }

                if (
                    paymentMethod.value ===
                    'split'
                ) {
                    updateSplitPayment();

                    const cash =
                        Number(
                            cashAmount.value
                        ) || 0;

                    const upi =
                        Number(
                            upiAmount.value
                        ) || 0;

                    if (
                        Math.abs(
                            cash + upi - total
                        ) > 0.01
                    ) {
                        event.preventDefault();

                        alert(
                            'Cash + UPI must equal the final bill total.'
                        );
                    }
                }
            }
        );

    /*
     * pos.js owns the cart and subtotal.
     * Run once after it initializes, then keep the totals
     * synchronized through the subtotal observer above.
     */
    activateDiscountMode(
        'percent'
    );

    calculateTotals();
})();
</script>

</body>

</html>