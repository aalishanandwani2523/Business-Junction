<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only administrators can manage inventory.');
}

$error = '';
$success = '';

$branches = db()->query(
    'SELECT id, name
     FROM branches
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$branchId = (int) ($_GET['branch_id'] ?? $_POST['branch_id'] ?? 0);

if ($branchId <= 0 && count($branches) > 0) {
    $branchId = (int) $branches[0]['id'];
}

$categories = db()->query(
    'SELECT id, name
     FROM categories
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$vendors = db()->query(
    'SELECT id, name
     FROM vendors
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add_material') {
            $categoryId = (int) ($_POST['category_id'] ?? 0);
            $vendorId = (int) ($_POST['vendor_id'] ?? 0);
            $name = trim((string) ($_POST['name'] ?? ''));
            $unit = (string) ($_POST['unit'] ?? 'piece');
            $purchasePrice = (float) ($_POST['purchase_price'] ?? 0);
            $reorderLevel = (float) ($_POST['reorder_level'] ?? 0);
            $openingStock = (float) ($_POST['opening_stock'] ?? 0);

            $units = ['kg', 'g', 'litre', 'ml', 'piece', 'pack', 'box'];

            if (
                $branchId <= 0 ||
                $categoryId <= 0 ||
                $name === '' ||
                !in_array($unit, $units, true)
            ) {
                $error = 'Please complete all required material details.';
            } else {
                $pdo = db();
                $pdo->beginTransaction();

                try {
                    $materialInsert = $pdo->prepare(
                        'INSERT INTO raw_materials (
                            category_id,
                            vendor_id,
                            name,
                            unit,
                            purchase_price,
                            reorder_level,
                            is_active
                        ) VALUES (?, ?, ?, ?, ?, ?, 1)'
                    );

                    $materialInsert->execute([
                        $categoryId,
                        $vendorId > 0 ? $vendorId : null,
                        $name,
                        $unit,
                        $purchasePrice,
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
                        $movementInsert = $pdo->prepare(
                            'INSERT INTO stock_transactions (
                                branch_id,
                                raw_material_id,
                                user_id,
                                transaction_type,
                                quantity,
                                unit_cost,
                                reference_number,
                                notes
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                        );

                        $movementInsert->execute([
                            $branchId,
                            $materialId,
                            $_SESSION['user_id'],
                            'opening_stock',
                            $openingStock,
                            $purchasePrice,
                            'OPENING-STOCK',
                            'Opening stock entered by admin',
                        ]);
                    }

                    $pdo->commit();
                    $success = 'Raw material added successfully.';
                } catch (Throwable $exception) {
                    $pdo->rollBack();
                    $error = 'Material could not be saved.';
                }
            }
        }
    }
}

$stockQuery = db()->prepare(
    'SELECT
        raw_materials.id,
        raw_materials.name,
        raw_materials.unit,
        raw_materials.purchase_price,
        raw_materials.reorder_level,
        categories.name AS category_name,
        vendors.name AS vendor_name,
        COALESCE(branch_stock.current_quantity, 0) AS current_quantity
     FROM raw_materials
     INNER JOIN categories
        ON categories.id = raw_materials.category_id
     LEFT JOIN vendors
        ON vendors.id = raw_materials.vendor_id
     LEFT JOIN branch_stock
        ON branch_stock.raw_material_id = raw_materials.id
        AND branch_stock.branch_id = ?
     WHERE raw_materials.is_active = 1
     ORDER BY categories.name, raw_materials.name'
);

$stockQuery->execute([$branchId]);
$materials = $stockQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inventory · <?= e(APP_NAME) ?></title>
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
            <a class="active" href="inventory.php">◫ Inventory <small>Admin</small></a>
            <a href="branch_menu.php">☷ Branch Menu <small>Admin</small></a>
            <a href="users.php">♙ Users <small>Admin</small></a>
            <a href="branches.php">⌘ Branches <small>Admin</small></a>
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">Inventory Management</span>

            <div class="profile">
                <span class="avatar">
                    <?= e(strtoupper(substr($_SESSION['user_name'], 0, 1))) ?>
                </span>
                <div>
                    <strong><?= e($_SESSION['user_name']) ?></strong>
                    <small>Administrator</small>
                </div>
            </div>
        </header>

        <section class="content">
            <div class="page-header">
                <div>
                    <small>RAW MATERIAL INVENTORY</small>
                    <h1>Stock Management</h1>
                    <p>Manage raw materials and opening stock by branch.</p>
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

            <div class="admin-grid">
                <article class="panel">
                    <h2>Add raw material</h2>
                    <p>Add an ingredient and its opening stock for this branch.</p>

                    <form method="post" class="admin-form">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >
                        <input type="hidden" name="action" value="add_material">
                        <input
                            type="hidden"
                            name="branch_id"
                            value="<?= $branchId ?>"
                        >

                        <label>
                            Material category
                            <select name="category_id" required>
                                <option value="">Select category</option>
                                <?php foreach ($categories as $category): ?>
                                    <option value="<?= (int) $category['id'] ?>">
                                        <?= e($category['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Material name
                            <input
                                name="name"
                                required
                                placeholder="Example: Tapioca Pearls"
                            >
                        </label>

                        <label>
                            Unit
                            <select name="unit">
                                <option value="kg">Kilogram (kg)</option>
                                <option value="g">Gram (g)</option>
                                <option value="litre">Litre</option>
                                <option value="ml">Millilitre (ml)</option>
                                <option value="piece">Piece</option>
                                <option value="pack">Pack</option>
                                <option value="box">Box</option>
                            </select>
                        </label>

                        <label>
                            Purchase price (₹)
                            <input
                                name="purchase_price"
                                type="number"
                                min="0"
                                step="0.01"
                                value="0"
                            >
                        </label>

                        <label>
                            Opening stock
                            <input
                                name="opening_stock"
                                type="number"
                                min="0"
                                step="0.001"
                                value="0"
                            >
                        </label>

                        <label>
                            Reorder level
                            <input
                                name="reorder_level"
                                type="number"
                                min="0"
                                step="0.001"
                                value="0"
                            >
                        </label>

                        <label>
                            Vendor <small>(optional)</small>
                            <select name="vendor_id">
                                <option value="0">No vendor selected</option>
                                <?php foreach ($vendors as $vendor): ?>
                                    <option value="<?= (int) $vendor['id'] ?>">
                                        <?= e($vendor['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <button class="primary-button" type="submit">
                            Add material
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Selected branch</h2>
                    <p>Stock shown below belongs only to this branch.</p>

                    <div class="role-list">
                        <div>
                            <strong>
                                <?= e(
                                    array_column($branches, 'name')[
                                        array_search(
                                            $branchId,
                                            array_column($branches, 'id')
                                        )
                                    ] ?? 'Selected Branch'
                                ) ?>
                            </strong>
                            <small>Branch-specific stock quantity and usage.</small>
                        </div>

                        <div>
                            <strong>Low stock alerts</strong>
                            <small>Materials below their reorder level will be highlighted next.</small>
                        </div>

                        <div>
                            <strong>Recipe ready</strong>
                            <small>Recipes will deduct materials automatically after each sale.</small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>Current raw-material stock</h2>
                <p>Inventory values are shown for the selected branch only.</p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Material</th>
                                <th>Category</th>
                                <th>Current Stock</th>
                                <th>Reorder Level</th>
                                <th>Purchase Price</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($materials as $material): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($material['name']) ?></strong>
                                        <small><?= e($material['vendor_name'] ?: 'No vendor') ?></small>
                                    </td>
                                    <td><?= e($material['category_name']) ?></td>
                                    <td>
                                        <?= number_format(
                                            (float) $material['current_quantity'],
                                            3
                                        ) ?>
                                        <?= e($material['unit']) ?>
                                    </td>
                                    <td>
                                        <?= number_format(
                                            (float) $material['reorder_level'],
                                            3
                                        ) ?>
                                        <?= e($material['unit']) ?>
                                    </td>
                                    <td>
                                        ₹<?= number_format(
                                            (float) $material['purchase_price'],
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