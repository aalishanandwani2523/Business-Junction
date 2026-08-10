<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (
    !is_admin_user()
    && !is_manager_user()
) {
    http_response_code(403);
    exit('Manager or administrator access required.');
}

$materialId = (int) (
    $_GET['id']
    ?? $_POST['material_id']
    ?? 0
);

if ($materialId <= 0) {
    http_response_code(400);
    exit('Invalid raw material.');
}

$error = '';
$success = '';

$pdo = db();

$materialQuery = $pdo->prepare(
    'SELECT
        raw_materials.id,
        raw_materials.category_id,
        raw_materials.vendor_id,
        raw_materials.name,
        raw_materials.unit,
        raw_materials.unit_cost,
        raw_materials.reorder_level,
        raw_materials.is_active
     FROM raw_materials
     WHERE raw_materials.id = ?
     LIMIT 1'
);

$materialQuery->execute([$materialId]);
$material = $materialQuery->fetch();

if (!$material) {
    http_response_code(404);
    exit('Raw material not found.');
}

$branchId = (int) (
    $_GET['branch_id']
    ?? $_POST['branch_id']
    ?? $_SESSION['branch_id']
    ?? 0
);

if ($branchId <= 0) {
    http_response_code(400);
    exit('Invalid branch.');
}

/*
 * Managers may only edit materials used by their assigned branch.
 * Admins may edit materials from any branch.
 */
if (!is_admin_user()) {
    $branchId = (int) $_SESSION['branch_id'];

    $branchMaterialQuery = $pdo->prepare(
        'SELECT 1
         FROM branch_stock
         WHERE branch_id = ?
           AND raw_material_id = ?
         LIMIT 1'
    );

    $branchMaterialQuery->execute([
        $branchId,
        $materialId,
    ]);

    if (!$branchMaterialQuery->fetch()) {
        http_response_code(403);
        exit(
            'This raw material is not assigned to your branch.'
        );
    }
}

$branchQuery = $pdo->prepare(
    'SELECT
        id,
        name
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

$categories = $pdo->query(
    'SELECT
        id,
        name
     FROM categories
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$vendors = $pdo->query(
    'SELECT
        id,
        name
     FROM vendors
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $categoryId = (int) (
            $_POST['category_id'] ?? 0
        );

        $vendorId = (int) (
            $_POST['vendor_id'] ?? 0
        );

        $name = trim(
            (string) (
                $_POST['material_name'] ?? ''
            )
        );

        $unit = trim(
            (string) (
                $_POST['unit'] ?? ''
            )
        );

        $unitCostRaw = trim(
            (string) (
                $_POST['unit_cost'] ?? ''
            )
        );

        $reorderLevelRaw = trim(
            (string) (
                $_POST['reorder_level'] ?? ''
            )
        );

        $isActive = isset($_POST['is_active'])
            ? 1
            : 0;

        $allowedUnits = [
            'g',
            'kg',
            'ml',
            'litre',
            'piece',
            'cup',
            'packet',
            'box',
            'bottle',
            'sachet',
            'scoop',
        ];

        if ($categoryId <= 0) {
            $error = 'Please select a category.';
        } elseif ($name === '') {
            $error = 'Material name is required.';
        } elseif (
            strlen($name) < 2
            || strlen($name) > 150
        ) {
            $error = 'Material name must be between 2 and 150 characters.';
        } elseif (!in_array($unit, $allowedUnits, true)) {
            $error = 'Please select a valid unit.';
        } elseif (
            $unitCostRaw === ''
            || !is_numeric($unitCostRaw)
        ) {
            $error = 'Please enter a valid unit cost.';
        } elseif (
            $reorderLevelRaw === ''
            || !is_numeric($reorderLevelRaw)
        ) {
            $error = 'Please enter a valid reorder level.';
        } else {
            $unitCost = (float) $unitCostRaw;
            $reorderLevel = (float) $reorderLevelRaw;

            if ($unitCost < 0) {
                $error = 'Unit cost cannot be negative.';
            } elseif ($reorderLevel < 0) {
                $error = 'Reorder level cannot be negative.';
            }
        }

        if ($error === '') {
            try {
                $pdo->beginTransaction();

                /*
                 * Lock the material while editing it.
                 */
                $lockedMaterialQuery = $pdo->prepare(
                    'SELECT
                        id
                     FROM raw_materials
                     WHERE id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $lockedMaterialQuery->execute([
                    $materialId,
                ]);

                if (!$lockedMaterialQuery->fetch()) {
                    throw new RuntimeException(
                        'Raw material no longer exists.'
                    );
                }

                /*
                 * Validate the selected category.
                 */
                $categoryQuery = $pdo->prepare(
                    'SELECT id
                     FROM categories
                     WHERE id = ?
                       AND is_active = 1
                     LIMIT 1'
                );

                $categoryQuery->execute([
                    $categoryId,
                ]);

                if (!$categoryQuery->fetch()) {
                    throw new RuntimeException(
                        'Selected category is invalid.'
                    );
                }

                /*
                 * Validate vendor when one is selected.
                 */
                if ($vendorId > 0) {
                    $vendorQuery = $pdo->prepare(
                        'SELECT id
                         FROM vendors
                         WHERE id = ?
                           AND is_active = 1
                         LIMIT 1'
                    );

                    $vendorQuery->execute([
                        $vendorId,
                    ]);

                    if (!$vendorQuery->fetch()) {
                        throw new RuntimeException(
                            'Selected vendor is invalid.'
                        );
                    }
                } else {
                    $vendorId = 0;
                }

                /*
                 * Prevent duplicate material names.
                 */
                $duplicateQuery = $pdo->prepare(
                    'SELECT id
                     FROM raw_materials
                     WHERE LOWER(name) = LOWER(?)
                       AND id <> ?
                     LIMIT 1'
                );

                $duplicateQuery->execute([
                    $name,
                    $materialId,
                ]);

                if ($duplicateQuery->fetch()) {
                    throw new RuntimeException(
                        'Another raw material already uses this name.'
                    );
                }

                /*
                 * Managers cannot deactivate a material that is used by
                 * another branch. Admins can manage the global material.
                 */
                if (
                    $isActive === 0
                    && !is_admin_user()
                ) {
                    $activeRecipeQuery = $pdo->prepare(
                        'SELECT 1
                         FROM recipe_items
                         WHERE raw_material_id = ?
                         LIMIT 1'
                    );

                    $activeRecipeQuery->execute([
                        $materialId,
                    ]);

                    if ($activeRecipeQuery->fetch()) {
                        throw new RuntimeException(
                            'This material is used in a recipe and '
                            . 'cannot be deactivated by a manager.'
                        );
                    }
                }

                $update = $pdo->prepare(
                    'UPDATE raw_materials
                     SET
                        category_id = ?,
                        vendor_id = ?,
                        name = ?,
                        unit = ?,
                        unit_cost = ?,
                        reorder_level = ?,
                        is_active = ?
                     WHERE id = ?'
                );

                $update->execute([
                    $categoryId,
                    $vendorId > 0
                        ? $vendorId
                        : null,
                    $name,
                    $unit,
                    $unitCost,
                    $reorderLevel,
                    $isActive,
                    $materialId,
                ]);

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Raw material updated successfully.';

                redirect(
                    'inventory.php?branch_id=' . $branchId
                );
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                $error = $exception->getMessage();

                /*
                 * Preserve submitted values so the user doesn't lose
                 * their changes after a validation/database error.
                 */
                $material['category_id'] = $categoryId;
                $material['vendor_id'] = $vendorId;
                $material['name'] = $name;
                $material['unit'] = $unit;
                $material['unit_cost'] = $unitCostRaw;
                $material['reorder_level'] = $reorderLevelRaw;
                $material['is_active'] = $isActive;
            }
        }
    }
}

$currentStockQuery = $pdo->prepare(
    'SELECT
        current_quantity
     FROM branch_stock
     WHERE branch_id = ?
       AND raw_material_id = ?
     LIMIT 1'
);

$currentStockQuery->execute([
    $branchId,
    $materialId,
]);

$currentStock = $currentStockQuery->fetch();

$currentQuantity = $currentStock
    ? (float) $currentStock['current_quantity']
    : 0.00;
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
        Edit Material · <?= e(APP_NAME) ?>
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
            <a href="dashboard.php">
                Dashboard
            </a>

            <a href="pos.php">
                POS Billing
            </a>

            <a href="sales.php">
                Sales List
            </a>

            <a href="customer.php">
                Customers
            </a>

            <a href="reports.php">
                Reports
            </a>

            <a href="products.php">
                Products
            </a>

            <a
                class="active"
                href="inventory.php?branch_id=<?= $branchId ?>"
            >
                Inventory
            </a>

            <a href="recipes.php">
                Recipes
            </a>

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
                <?= e($branch['name']) ?>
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
                        INVENTORY MANAGEMENT
                    </small>

                    <h1>
                        Edit Raw Material
                    </h1>

                    <p>
                        Update material information for
                        <?= e($branch['name']) ?>.
                    </p>
                </div>

                <a
                    class="secondary-button"
                    href="inventory.php?branch_id=<?= $branchId ?>"
                >
                    Back to Inventory
                </a>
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
                        <?= e($material['name']) ?>
                    </h2>

                    <p>
                        Update the basic information below.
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
                            name="material_id"
                            value="<?= $materialId ?>"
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
                                        <?= (int) $material['category_id']
                                            === (int) $category['id']
                                            ? 'selected'
                                            : '' ?>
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
                                    No vendor
                                </option>

                                <?php foreach ($vendors as $vendor): ?>
                                    <option
                                        value="<?= (int) $vendor['id'] ?>"
                                        <?= (int) $material['vendor_id']
                                            === (int) $vendor['id']
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        <?= e($vendor['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Material name

                            <input
                                type="text"
                                name="material_name"
                                maxlength="150"
                                required
                                value="<?= e(
                                    $material['name']
                                ) ?>"
                            >
                        </label>

                        <label>
                            Unit

                            <select
                                name="unit"
                                required
                            >
                                <?php
                                $units = [
                                    'g' => 'Gram (g)',
                                    'kg' => 'Kilogram (kg)',
                                    'ml' => 'Millilitre (ml)',
                                    'litre' => 'Litre (L)',
                                    'piece' => 'Piece',
                                    'cup' => 'Cup',
                                    'packet' => 'Packet',
                                    'box' => 'Box',
                                    'bottle' => 'Bottle',
                                    'sachet' => 'Sachet',
                                    'scoop' => 'Scoop',
                                ];
                                ?>

                                <?php foreach ($units as $value => $label): ?>
                                    <option
                                        value="<?= e($value) ?>"
                                        <?= $material['unit'] === $value
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        <?= e($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Unit cost (₹)

                            <input
                                type="number"
                                name="unit_cost"
                                min="0"
                                step="0.01"
                                required
                                value="<?= e(
                                    (string) $material['unit_cost']
                                ) ?>"
                            >
                        </label>

                        <label>
                            Reorder level

                            <input
                                type="number"
                                name="reorder_level"
                                min="0"
                                step="0.001"
                                required
                                value="<?= e(
                                    (string) $material['reorder_level']
                                ) ?>"
                            >
                        </label>

                        <label class="checkbox-label">
                            <input
                                type="checkbox"
                                name="is_active"
                                value="1"
                                <?= (int) $material['is_active'] === 1
                                    ? 'checked'
                                    : '' ?>
                            >

                            Material is active
                        </label>

                        <button
                            class="primary-button"
                            type="submit"
                        >
                            Save Changes
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Current stock</h2>

                    <p>
                        Stock quantity is not changed from this page.
                        Use Stock Adjustment from Inventory.
                    </p>

                    <div class="edit-total">
                        <?= number_format(
                            $currentQuantity,
                            3
                        ) ?>

                        <?= e($material['unit']) ?>
                    </div>

                    <div class="role-list">
                        <div>
                            <strong>Unit cost</strong>

                            <small>
                                ₹<?= number_format(
                                    (float) $material['unit_cost'],
                                    2
                                ) ?>
                            </small>
                        </div>

                        <div>
                            <strong>Reorder level</strong>

                            <small>
                                <?= number_format(
                                    (float) $material['reorder_level'],
                                    3
                                ) ?>

                                <?= e($material['unit']) ?>
                            </small>
                        </div>

                        <div>
                            <strong>Status</strong>

                            <small>
                                <?= (int) $material['is_active'] === 1
                                    ? 'Active'
                                    : 'Inactive' ?>
                            </small>
                        </div>
                    </div>
                </article>
            </div>
        </section>
    </main>
</body>
</html>