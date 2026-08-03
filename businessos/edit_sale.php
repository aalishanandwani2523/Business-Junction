<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

$saleId = (int) ($_GET['id'] ?? $_POST['sale_id'] ?? 0);

if ($saleId <= 0) {
    exit('Sale not found.');
}

$saleQuery = db()->prepare(
    'SELECT
        sales.id,
        sales.branch_id,
        sales.invoice_number,
        sales.payment_method,
        sales.payment_status,
        sales.grand_total,
        sales.sale_date,
        branches.name AS branch_name
     FROM sales
     INNER JOIN branches
        ON branches.id = sales.branch_id
     WHERE sales.id = ?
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
    http_response_code(403);
    exit('You cannot edit another branch sale.');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $quantities = $_POST['quantity'] ?? [];
        $removeItems = $_POST['remove'] ?? [];
        $paymentMethod = $_POST['payment_method'] ?? 'cash';

        $allowedPayments = ['cash', 'upi', 'card', 'credit'];

        if (!in_array($paymentMethod, $allowedPayments, true)) {
            $paymentMethod = 'cash';
        }

        $pdo = db();
        $pdo->beginTransaction();

        try {
            $itemQuery = $pdo->prepare(
                'SELECT id, quantity, unit_price
                 FROM sale_items
                 WHERE sale_id = ?'
            );

            $itemQuery->execute([$saleId]);
            $currentItems = $itemQuery->fetchAll();

            $updateItem = $pdo->prepare(
                'UPDATE sale_items
                 SET quantity = ?, line_total = ?
                 WHERE id = ? AND sale_id = ?'
            );

            $deleteItem = $pdo->prepare(
                'DELETE FROM sale_items
                 WHERE id = ? AND sale_id = ?'
            );

            $newTotal = 0;
            $remainingItems = 0;

            foreach ($currentItems as $item) {
                $itemId = (int) $item['id'];
                $quantity = (int) ($quantities[$itemId] ?? $item['quantity']);

                if (isset($removeItems[$itemId]) || $quantity <= 0) {
                    $deleteItem->execute([$itemId, $saleId]);
                    continue;
                }

                $lineTotal = (float) $item['unit_price'] * $quantity;

                $updateItem->execute([
                    $quantity,
                    $lineTotal,
                    $itemId,
                    $saleId,
                ]);

                $newTotal += $lineTotal;
                $remainingItems++;
            }

            if ($remainingItems === 0) {
                throw new RuntimeException(
                    'A sale must contain at least one product.'
                );
            }

            $updateSale = $pdo->prepare(
                'UPDATE sales
                 SET
                    subtotal = ?,
                    grand_total = ?,
                    payment_method = ?,
                    payment_status = ?
                 WHERE id = ?'
            );

            $updateSale->execute([
                $newTotal,
                $newTotal,
                $paymentMethod,
                $paymentMethod === 'credit' ? 'unpaid' : 'paid',
                $saleId,
            ]);

            $pdo->commit();

            $_SESSION['flash_success'] = 'Sale updated successfully.';
            redirect('invoice.php?id=' . $saleId);
        } catch (Throwable $exception) {
            $pdo->rollBack();
            $error = $exception->getMessage();
        }
    }
}

$itemQuery = db()->prepare(
    'SELECT
        id,
        product_name,
        quantity,
        unit_price,
        line_total
     FROM sale_items
     WHERE sale_id = ?
     ORDER BY id'
);

$itemQuery->execute([$saleId]);
$items = $itemQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Sale · <?= e(APP_NAME) ?></title>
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
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge"><?= e($sale['branch_name']) ?></span>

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
                    <small>EDIT COMPLETED SALE</small>
                    <h1><?= e($sale['invoice_number']) ?></h1>
                    <p>
                        <?= date('d M Y, h:i A', strtotime($sale['sale_date'])) ?>
                    </p>
                </div>

                <button
                    class="primary-button"
                    type="button"
                    onclick="window.location.href='invoice.php?id=<?= $saleId ?>'"
                >
                    View Invoice
                </button>
            </div>

            <?php if ($error): ?>
                <div class="message message-error"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="post">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrf_token()) ?>"
                >
                <input type="hidden" name="sale_id" value="<?= $saleId ?>">

                <article class="panel user-table-panel">
                    <h2>Sale items</h2>
                    <p>Change quantities or remove an item, then save changes.</p>

                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Product</th>
                                    <th>Unit Price</th>
                                    <th>Quantity</th>
                                    <th>Line Total</th>
                                    <th>Remove</th>
                                </tr>
                            </thead>

                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($item['product_name']) ?></strong>
                                        </td>

                                        <td>
                                            ₹<?= number_format(
                                                (float) $item['unit_price'],
                                                2
                                            ) ?>
                                        </td>

                                        <td>
                                            <input
                                                class="edit-quantity"
                                                type="number"
                                                name="quantity[<?= (int) $item['id'] ?>]"
                                                min="0"
                                                value="<?= (int) $item['quantity'] ?>"
                                            >
                                        </td>

                                        <td>
                                            ₹<?= number_format(
                                                (float) $item['line_total'],
                                                2
                                            ) ?>
                                        </td>

                                        <td>
                                            <label class="remove-item-check">
                                                <input
                                                    type="checkbox"
                                                    name="remove[<?= (int) $item['id'] ?>]"
                                                    value="1"
                                                >
                                                Remove
                                            </label>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </article>

                <div class="admin-grid edit-sale-grid">
                    <article class="panel">
                        <h2>Payment details</h2>
                        <p>Update the payment method for this sale.</p>

                        <div class="admin-form">
                            <label>
                                Payment method
                                <select name="payment_method">
                                    <option
                                        value="cash"
                                        <?= $sale['payment_method'] === 'cash'
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        Cash
                                    </option>

                                    <option
                                        value="upi"
                                        <?= $sale['payment_method'] === 'upi'
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        UPI
                                    </option>

                                    <option
                                        value="card"
                                        <?= $sale['payment_method'] === 'card'
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        Card
                                    </option>

                                    <option
                                        value="credit"
                                        <?= $sale['payment_method'] === 'credit'
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        Credit
                                    </option>
                                </select>
                            </label>
                        </div>
                    </article>

                    <article class="panel">
                        <h2>Current total</h2>
                        <p>The total recalculates after saving edits.</p>

                        <div class="edit-total">
                            ₹<?= number_format((float) $sale['grand_total'], 2) ?>
                        </div>

                        <button class="primary-button" type="submit">
                            Save Sale Changes
                        </button>
                    </article>
                </div>
            </form>
        </section>
    </main>
</body>
</html>