<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (is_branch_staff()) {
    http_response_code(403);
    exit(
        'Inventory management is not available for branch staff.'
    );
}

if (
    !is_admin_user()
    && !is_manager_user()
) {
    http_response_code(403);
    exit('Manager or administrator access required.');
}

$error = '';
$success = $_SESSION['flash_success'] ?? '';

unset($_SESSION['flash_success']);

$branches = [];

if (is_admin_user()) {
    $branches = db()->query(
        'SELECT
            id,
            name
         FROM branches
         WHERE is_active = 1
         ORDER BY name'
    )->fetchAll();
}

if (is_admin_user()) {
    $branchId = (int) (
        $_GET['branch_id']
        ?? $_POST['branch_id']
        ?? 0
    );

    if ($branchId <= 0 && count($branches) > 0) {
        $branchId = (int) $branches[0]['id'];
    }

    if ($branchId > 0) {
        $branchExists = db()->prepare(
            'SELECT id
             FROM branches
             WHERE id = ?
               AND is_active = 1
             LIMIT 1'
        );

        $branchExists->execute([$branchId]);

        if (!$branchExists->fetch()) {
            $branchId = count($branches) > 0
                ? (int) $branches[0]['id']
                : 0;
        }
    }
} else {
    /*
     * Managers are permanently restricted to their assigned branch.
     */
    $branchId = (int) ($_SESSION['branch_id'] ?? 0);

    if ($branchId <= 0) {
        http_response_code(403);
        exit('No valid branch is assigned to your account.');
    }
}

$branchName = 'Selected Branch';

$branchQuery = db()->prepare(
    'SELECT name
     FROM branches
     WHERE id = ?
       AND is_active = 1
     LIMIT 1'
);

$branchQuery->execute([$branchId]);

$branch = $branchQuery->fetch();

if (!$branch) {
    http_response_code(404);
    exit('Branch not found.');
}

$branchName = (string) $branch['name'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (is_branch_staff()) {
        http_response_code(403);
        exit(
            'Inventory management is not available for branch staff.'
        );
    }

    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        /*
         * Never trust a posted branch ID for managers.
         */
        if (is_admin_user()) {
            $postedBranchId = (int) (
                $_POST['branch_id'] ?? $branchId
            );

            if ($postedBranchId > 0) {
                $branchId = $postedBranchId;
            }
        } else {
            $branchId = (int) $_SESSION['branch_id'];
        }

        try {
            if ($branchId <= 0) {
                throw new RuntimeException(
                    'A valid branch is required.'
                );
            }

            if ($action === 'delete_material') {
                if (!is_admin_user()) {
                    throw new RuntimeException(
                        'Only administrators can delete raw materials.'
                    );
                }

                $materialId = (int) (
                    $_POST['material_id'] ?? 0
                );

                if ($materialId <= 0) {
                    throw new RuntimeException(
                        'Invalid raw material selected.'
                    );
                }

                $pdo = db();

                $pdo->beginTransaction();

                /*
                 * Do not allow deletion of a material that has ever been
                 * used in a sale. Removing that history would corrupt
                 * inventory/accounting records.
                 */
                $salesUsage = $pdo->prepare(
                    'SELECT 1
                     FROM stock_transactions
                     WHERE raw_material_id = ?
                     LIMIT 1'
                );

                $salesUsage->execute([$materialId]);

                if ($salesUsage->fetch()) {
                    throw new RuntimeException(
                        'This material has stock history and cannot be '
                        . 'deleted. Deactivate it instead.'
                    );
                }

                $materialQuery = $pdo->prepare(
                    'SELECT id
                     FROM raw_materials
                     WHERE id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $materialQuery->execute([$materialId]);

                if (!$materialQuery->fetch()) {
                    throw new RuntimeException(
                        'Raw material not found.'
                    );
                }

                $pdo->prepare(
                    'DELETE FROM recipe_items
                     WHERE raw_material_id = ?'
                )->execute([$materialId]);

                $pdo->prepare(
                    'DELETE FROM branch_stock
                     WHERE raw_material_id = ?'
                )->execute([$materialId]);

                $pdo->prepare(
                    'DELETE FROM raw_materials
                     WHERE id = ?'
                )->execute([$materialId]);

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Raw material deleted successfully.';

                redirect(
                    'inventory.php?branch_id=' . $branchId
                );
            }

            if ($action === 'add_material') {
                $categoryId = (int) (
                    $_POST['category_id'] ?? 0
                );

                $vendorId = (int) (
                    $_POST['vendor_id'] ?? 0
                );

                $materialName = trim(
                    (string) (
                        $_POST['material_name'] ?? ''
                    )
                );

                $unit = trim(
                    (string) (
                        $_POST['unit'] ?? 'piece'
                    )
                );

                $unitCost = (float) (
                    $_POST['unit_cost'] ?? 0
                );

                $reorderLevel = (float) (
                    $_POST['reorder_level'] ?? 0
                );

                $openingStock = (float) (
                    $_POST['opening_stock'] ?? 0
                );

                if (
                    $categoryId <= 0
                    || $materialName === ''
                ) {
                    throw new RuntimeException(
                        'Please select a category and enter '
                        . 'a material name.'
                    );
                }

                if ($unitCost < 0) {
                    throw new RuntimeException(
                        'Unit cost cannot be negative.'
                    );
                }

                if ($reorderLevel < 0) {
                    throw new RuntimeException(
                        'Reorder level cannot be negative.'
                    );
                }

                if ($openingStock < 0) {
                    throw new RuntimeException(
                        'Opening stock cannot be negative.'
                    );
                }

                $pdo = db();

                $pdo->beginTransaction();

                $materialInsert = $pdo->prepare(
                    'INSERT INTO raw_materials (
                        category_id,
                        vendor_id,
                        name,
                        unit,
                        unit_cost,
                        reorder_level,
                        is_active
                     ) VALUES (?, ?, ?, ?, ?, ?, 1)'
                );

                $materialInsert->execute([
                    $categoryId,
                    $vendorId > 0
                        ? $vendorId
                        : null,
                    $materialName,
                    $unit,
                    $unitCost,
                    $reorderLevel,
                ]);

                $materialId = (int) $pdo->lastInsertId();

                $stockInsert = $pdo->prepare(
                    'INSERT INTO branch_stock (
                        branch_id,
                        raw_material_id,
                        current_quantity
                     ) VALUES (?, ?, ?)'
                );

                $stockInsert->execute([
                    $branchId,
                    $materialId,
                    $openingStock,
                ]);

                if ($openingStock > 0) {
                    $stockTransaction = $pdo->prepare(
                        'INSERT INTO stock_transactions (
                            branch_id,
                            raw_material_id,
                            transaction_type,
                            quantity,
                            unit_cost,
                            reference_number,
                            notes,
                            user_id
                         ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );

                    $stockTransaction->execute([
                        $branchId,
                        $materialId,
                        'opening_stock',
                        $openingStock,
                        $unitCost,
                        'OPENING-STOCK',
                        'Opening stock added while creating material.',
                        (int) $_SESSION['user_id'],
                    ]);
                }

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Raw material added successfully.';

                redirect(
                    'inventory.php?branch_id=' . $branchId
                );
            }

            if ($action === 'adjust_stock') {
                $materialId = (int) (
                    $_POST['raw_material_id'] ?? 0
                );

                $movementType = (string) (
                    $_POST['movement_type']
                    ?? 'purchase'
                );

                $quantity = (float) (
                    $_POST['quantity'] ?? 0
                );

                $unitCost = (float) (
                    $_POST['unit_cost'] ?? 0
                );

                $reference = trim(
                    (string) (
                        $_POST['reference_number'] ?? ''
                    )
                );

                $notes = trim(
                    (string) (
                        $_POST['notes'] ?? ''
                    )
                );

                $allowedMovementTypes = [
                    'purchase',
                    'adjustment_add',
                    'adjustment_remove',
                    'wastage',
                    'return',
                ];

                if (
                    !in_array(
                        $movementType,
                        $allowedMovementTypes,
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'Invalid stock movement type.'
                    );
                }

                if (
                    $materialId <= 0
                    || $quantity <= 0
                ) {
                    throw new RuntimeException(
                        'Select a material and enter a valid quantity.'
                    );
                }

                if ($unitCost < 0) {
                    throw new RuntimeException(
                        'Unit cost cannot be negative.'
                    );
                }

                $removeTypes = [
                    'adjustment_remove',
                    'wastage',
                    'return',
                ];

                $isRemoval = in_array(
                    $movementType,
                    $removeTypes,
                    true
                );

                $pdo = db();

                $pdo->beginTransaction();

                /*
                 * Verify the material exists before changing branch stock.
                 */
                $materialQuery = $pdo->prepare(
                    'SELECT id
                     FROM raw_materials
                     WHERE id = ?
                       AND is_active = 1
                     LIMIT 1'
                );

                $materialQuery->execute([$materialId]);

                if (!$materialQuery->fetch()) {
                    throw new RuntimeException(
                        'The selected raw material does not exist.'
                    );
                }

                $stockQuery = $pdo->prepare(
                    'SELECT current_quantity
                     FROM branch_stock
                     WHERE branch_id = ?
                       AND raw_material_id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $stockQuery->execute([
                    $branchId,
                    $materialId,
                ]);

                $stock = $stockQuery->fetch();

                $current = $stock
                    ? (float) $stock['current_quantity']
                    : 0.00;

                if (
                    $isRemoval
                    && $quantity > $current
                ) {
                    throw new RuntimeException(
                        'Stock cannot go below zero.'
                    );
                }

                $change = $isRemoval
                    ? -$quantity
                    : $quantity;

                if ($stock) {
                    $updateStock = $pdo->prepare(
                        'UPDATE branch_stock
                         SET current_quantity =
                             current_quantity + ?
                         WHERE branch_id = ?
                           AND raw_material_id = ?'
                    );

                    $updateStock->execute([
                        $change,
                        $branchId,
                        $materialId,
                    ]);
                } else {
                    if ($isRemoval) {
                        throw new RuntimeException(
                            'No stock exists for this material.'
                        );
                    }

                    $insertStock = $pdo->prepare(
                        'INSERT INTO branch_stock (
                            branch_id,
                            raw_material_id,
                            current_quantity
                         ) VALUES (?, ?, ?)'
                    );

                    $insertStock->execute([
                        $branchId,
                        $materialId,
                        $quantity,
                    ]);
                }

                $stockTransaction = $pdo->prepare(
                    'INSERT INTO stock_transactions (
                        branch_id,
                        raw_material_id,
                        transaction_type,
                        quantity,
                        unit_cost,
                        reference_number,
                        notes,
                        user_id
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );

                $stockTransaction->execute([
                    $branchId,
                    $materialId,
                    $movementType,
                    $quantity,
                    $unitCost,
                    $reference !== ''
                        ? $reference
                        : null,
                    $notes !== ''
                        ? $notes
                        : null,
                    (int) $_SESSION['user_id'],
                ]);

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Stock movement saved.';

                redirect(
                    'inventory.php?branch_id=' . $branchId
                );
            }

            throw new RuntimeException(
                'Invalid inventory action.'
            );
        } catch (Throwable $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }

            $error = $exception->getMessage();
        }
    }
}

$categories = db()->query(
    'SELECT
        id,
        name
     FROM categories
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$vendors = db()->query(
    'SELECT
        id,
        name
     FROM vendors
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$materialQuery = db()->prepare(
    'SELECT
        raw_materials.id,
        raw_materials.name,
        raw_materials.unit,
        raw_materials.unit_cost,
        raw_materials.reorder_level,
        categories.name AS category_name,
        vendors.name AS vendor_name,
        COALESCE(
            branch_stock.current_quantity,
            0
        ) AS current_quantity
     FROM raw_materials
     LEFT JOIN categories
        ON categories.id = raw_materials.category_id
     LEFT JOIN vendors
        ON vendors.id = raw_materials.vendor_id
     LEFT JOIN branch_stock
        ON branch_stock.raw_material_id = raw_materials.id
       AND branch_stock.branch_id = ?
     WHERE raw_materials.is_active = 1
     ORDER BY
        categories.name,
        raw_materials.name'
);

$materialQuery->execute([$branchId]);
$materials = $materialQuery->fetchAll();

$historyQuery = db()->prepare(
    'SELECT
        stock_transactions.transaction_type,
        stock_transactions.quantity,
        stock_transactions.reference_number,
        stock_transactions.created_at,
        raw_materials.name AS material_name,
        raw_materials.unit,
        users.full_name AS user_name
     FROM stock_transactions
     INNER JOIN raw_materials
        ON raw_materials.id =
           stock_transactions.raw_material_id
     LEFT JOIN users
        ON users.id = stock_transactions.user_id
     WHERE stock_transactions.branch_id = ?
     ORDER BY stock_transactions.id DESC
     LIMIT 20'
);

$historyQuery->execute([$branchId]);
$history = $historyQuery->fetchAll();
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
        Inventory · <?= e(APP_NAME) ?>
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
                <a href="dashboard.php">Dashboard</a>
            <?php endif; ?>
            <a href="pos.php">POS Billing</a>
            <a href="sales.php">Sales List</a>
            <a href="customer.php">Customers</a>
            <a href="reports.php">Reports</a>
            <a href="products.php">Products</a>
            <a class="active" href="inventory.php">
                Inventory
            </a>
            <a href="recipes.php">Recipes</a>
            <a href="branch_menu.php">
                Branch Menu
            </a>

            <?php if (is_admin_user()): ?>
                <a href="users.php">
                    Users <small>Admin</small>
                </a>

                <a href="branches.php">
                    Branches <small>Admin</small>
                </a>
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
            <span class="branch-badge">
                <?= e($branchName) ?>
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
                        RAW MATERIAL INVENTORY
                    </small>

                    <h1>Stock Management</h1>

                    <p>
                        Manage stock for
                        <?= e($branchName) ?>.
                    </p>
                </div>

                <?php if (is_admin_user()): ?>
                    <form method="get">
                        <select
                            name="branch_id"
                            onchange="this.form.submit()"
                        >
                            <?php foreach ($branches as $branch): ?>
                                <option
                                    value="<?= (int) $branch['id'] ?>"
                                    <?= (int) $branch['id']
                                        === $branchId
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
                    <h2>Add raw material</h2>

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
                            value="add_material"
                        >

                        <input
                            type="hidden"
                            name="branch_id"
                            value="<?= $branchId ?>"
                        >

                        <label>
                            Category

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
                            Vendor

                            <select name="vendor_id">
                                <option value="">
                                    Select vendor
                                </option>

                                <?php foreach ($vendors as $vendor): ?>
                                    <option
                                        value="<?= (int) $vendor['id'] ?>"
                                    >
                                        <?= e($vendor['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Raw material name

                            <input
                                type="text"
                                name="material_name"
                                required
                                placeholder="Example: Tapioca Pearls"
                            >
                        </label>

                        <label>
                            Unit

                            <select
                                name="unit"
                                required
                            >
                                <option value="g">
                                    Gram (g)
                                </option>

                                <option value="kg">
                                    Kilogram (kg)
                                </option>

                                <option value="ml">
                                    Millilitre (ml)
                                </option>

                                <option value="litre">
                                    Litre (L)
                                </option>

                                <option value="piece">
                                    Piece
                                </option>

                                <option value="cup">
                                    Cup
                                </option>

                                <option value="packet">
                                    Packet
                                </option>

                                <option value="box">
                                    Box
                                </option>

                                <option value="bottle">
                                    Bottle
                                </option>

                                <option value="sachet">
                                    Sachet
                                </option>

                                <option value="scoop">
                                    Scoop
                                </option>
                            </select>
                        </label>

                        <label>
                            Purchase price (₹)

                            <input
                                type="number"
                                name="unit_cost"
                                min="0"
                                step="1"
                                value="0"
                                required
                            >
                        </label>

                        <label>
                            Low-stock alert level

                            <input
                                type="number"
                                name="reorder_level"
                                min="0"
                                step="0.001"
                                value="0"
                                required
                            >
                        </label>

                        <label>
                            Opening stock

                            <input
                                type="number"
                                name="opening_stock"
                                min="0"
                                step="0.001"
                                value="0"
                                required
                            >
                        </label>

                        <button
                            class="primary-button"
                            type="submit"
                        >
                            Add Material
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Stock adjustment</h2>

                    <p>
                        Record purchases, wastage,
                        returns, or corrections.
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
                            value="adjust_stock"
                        >

                        <input
                            type="hidden"
                            name="branch_id"
                            value="<?= $branchId ?>"
                        >

                        <label>
                            Raw material

                            <select
                                name="raw_material_id"
                                required
                            >
                                <option value="">
                                    Select material
                                </option>

                                <?php foreach ($materials as $material): ?>
                                    <option
                                        value="<?= (int) $material['id'] ?>"
                                    >
                                        <?= e($material['name']) ?>
                                        (<?= e($material['unit']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Movement type

                            <select name="movement_type">
                                <option value="purchase">
                                    Purchase / Stock In
                                </option>

                                <option value="adjustment_add">
                                    Stock Correction +
                                </option>

                                <option value="adjustment_remove">
                                    Stock Correction -
                                </option>

                                <option value="wastage">
                                    Wastage
                                </option>

                                <option value="return">
                                    Return / Stock Out
                                </option>
                            </select>
                        </label>

                        <label>
                            Quantity

                            <input
                                type="number"
                                name="quantity"
                                min="0.001"
                                step="0.001"
                                required
                            >
                        </label>

                        <label>
                            Unit cost (₹)

                            <input
                                type="number"
                                name="unit_cost"
                                min="0"
                                step="1"
                                value="0"
                                required
                            >
                        </label>

                        <label>
                            Reference number

                            <input
                                type="text"
                                name="reference_number"
                            >
                        </label>

                        <label>
                            Notes

                            <input
                                type="text"
                                name="notes"
                            >
                        </label>

                        <button
                            class="primary-button"
                            type="submit"
                        >
                            Save Stock Movement
                        </button>
                    </form>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>Current branch stock</h2>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Material</th>
                                <th>Category</th>
                                <th>Vendor</th>
                                <th>Available</th>
                                <th>Unit Cost</th>
                                <th>Low-stock Level</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($materials) === 0): ?>
                                <tr>
                                    <td colspan="7">
                                        No raw materials added yet.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($materials as $material): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= e(
                                                $material['name']
                                            ) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?= e(
                                            $material['category_name']
                                            ?? '-'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $material['vendor_name']
                                            ?? '-'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= number_format(
                                            (float) $material[
                                                'current_quantity'
                                            ],
                                            3
                                        ) ?>

                                        <?= e(
                                            $material['unit']
                                        ) ?>
                                    </td>

                                    <td>
                                        ₹<?= number_format(
                                            (float) $material[
                                                'unit_cost'
                                            ],
                                            0
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= number_format(
                                            (float) $material[
                                                'reorder_level'
                                            ],
                                            3
                                        ) ?>

                                        <?= e(
                                            $material['unit']
                                        ) ?>
                                    </td>

                                    <td class="material-actions">
                                        <a
                                            class="secondary-button"
                                            href="edit_material.php?id=<?= (int) $material['id'] ?>&branch_id=<?= $branchId ?>"
                                        >
                                            Edit
                                        </a>

                                        <?php if (is_admin_user()): ?>
                                            <form
                                                method="post"
                                                style="display:inline"
                                                onsubmit="return confirm('This material has no stock history and will be permanently deleted. Continue?')"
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
                                                    name="action"
                                                    value="delete_material"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="branch_id"
                                                    value="<?= $branchId ?>"
                                                >

                                                <input
                                                    type="hidden"
                                                    name="material_id"
                                                    value="<?= (int) $material['id'] ?>"
                                                >

                                                <button
                                                    class="danger-button"
                                                    type="submit"
                                                >
                                                    Delete
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </article>

            <article class="panel user-table-panel">
                <h2>Recent stock movements</h2>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Material</th>
                                <th>Movement</th>
                                <th>Quantity</th>
                                <th>Reference</th>
                                <th>By</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($history) === 0): ?>
                                <tr>
                                    <td colspan="6">
                                        No stock movements found.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($history as $movement): ?>
                                <tr>
                                    <td>
                                        <?= date(
                                            'd M Y, h:i A',
                                            strtotime(
                                                $movement['created_at']
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= e(
                                                $movement['material_name']
                                            ) ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <span class="role-badge">
                                            <?= e(
                                                ucwords(
                                                    str_replace(
                                                        '_',
                                                        ' ',
                                                        $movement[
                                                            'transaction_type'
                                                        ]
                                                    )
                                                )
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= number_format(
                                            (float) $movement[
                                                'quantity'
                                            ],
                                            3
                                        ) ?>

                                        <?= e(
                                            $movement['unit']
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $movement[
                                                'reference_number'
                                            ] ?? '-'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= e(
                                            $movement['user_name']
                                            ?? '-'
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