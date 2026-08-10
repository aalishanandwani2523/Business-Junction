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

$error = '';
$success = $_SESSION['flash_success'] ?? '';

unset($_SESSION['flash_success']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        try {
            if ($action === 'save_recipe') {
                $productId = (int) (
                    $_POST['product_id'] ?? 0
                );

                $recipeName = trim(
                    (string) (
                        $_POST['recipe_name'] ?? ''
                    )
                );

                $materialIds = $_POST['raw_material_id'] ?? [];
                $quantities = $_POST['quantity_required'] ?? [];

                if (
                    !is_array($materialIds)
                    || !is_array($quantities)
                ) {
                    throw new RuntimeException(
                        'Invalid recipe ingredients.'
                    );
                }

                if ($productId <= 0) {
                    throw new RuntimeException(
                        'Please select a product.'
                    );
                }

                if ($recipeName === '') {
                    throw new RuntimeException(
                        'Please enter a recipe name.'
                    );
                }

                if (
                    strlen($recipeName) < 2
                    || strlen($recipeName) > 150
                ) {
                    throw new RuntimeException(
                        'Recipe name must be between 2 and '
                        . '150 characters.'
                    );
                }

                $pdo = db();

                $productCheck = $pdo->prepare(
                    'SELECT
                        id,
                        name
                     FROM products
                     WHERE id = ?
                       AND is_active = 1
                     LIMIT 1'
                );

                $productCheck->execute([
                    $productId,
                ]);

                $product = $productCheck->fetch();

                if (!$product) {
                    throw new RuntimeException(
                        'The selected product was not found.'
                    );
                }

                $recipeItems = [];

                foreach ($materialIds as $index => $rawMaterialId) {
                    $materialId = (int) $rawMaterialId;

                    $quantityRaw = $quantities[$index] ?? null;

                    if (
                        $quantityRaw === null
                        || !is_numeric($quantityRaw)
                    ) {
                        continue;
                    }

                    $quantity = (float) $quantityRaw;

                    if ($materialId <= 0) {
                        continue;
                    }

                    if ($quantity <= 0) {
                        throw new RuntimeException(
                            'Ingredient quantities must be greater than zero.'
                        );
                    }

                    if ($quantity > 1000000) {
                        throw new RuntimeException(
                            'Ingredient quantity is too large.'
                        );
                    }

                    if (isset($recipeItems[$materialId])) {
                        throw new RuntimeException(
                            'The same raw material cannot be added '
                            . 'more than once to a recipe.'
                        );
                    }

                    $recipeItems[$materialId] = $quantity;
                }

                if (count($recipeItems) === 0) {
                    throw new RuntimeException(
                        'Add at least one raw material to this recipe.'
                    );
                }

                $pdo->beginTransaction();

                /*
                 * Lock an existing recipe before replacing its ingredients.
                 */
                $recipeLock = $pdo->prepare(
                    'SELECT
                        id
                     FROM recipes
                     WHERE product_id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $recipeLock->execute([
                    $productId,
                ]);

                $existingRecipe = $recipeLock->fetch();

                if ($existingRecipe) {
                    $recipeId = (int) $existingRecipe['id'];

                    $recipeSave = $pdo->prepare(
                        'UPDATE recipes
                         SET
                            recipe_name = ?,
                            is_active = 1
                         WHERE id = ?'
                    );

                    $recipeSave->execute([
                        $recipeName,
                        $recipeId,
                    ]);
                } else {
                    $recipeSave = $pdo->prepare(
                        'INSERT INTO recipes (
                            product_id,
                            recipe_name,
                            is_active
                         ) VALUES (?, ?, 1)'
                    );

                    $recipeSave->execute([
                        $productId,
                        $recipeName,
                    ]);

                    $recipeId = (int) $pdo->lastInsertId();
                }

                /*
                 * Validate every material before replacing the existing
                 * ingredient list.
                 */
                $materialCheck = $pdo->prepare(
                    'SELECT
                        id,
                        name,
                        unit
                     FROM raw_materials
                     WHERE id = ?
                       AND is_active = 1
                     LIMIT 1'
                );

                $validatedMaterials = [];

                foreach ($recipeItems as $materialId => $quantity) {
                    $materialCheck->execute([
                        $materialId,
                    ]);

                    $material = $materialCheck->fetch();

                    if (!$material) {
                        throw new RuntimeException(
                            'One selected raw material is not active.'
                        );
                    }

                    $validatedMaterials[] = [
                        'id' => (int) $material['id'],
                        'quantity' => $quantity,
                    ];
                }

                /*
                 * Replace the complete recipe atomically.
                 */
                $deleteItems = $pdo->prepare(
                    'DELETE FROM recipe_items
                     WHERE recipe_id = ?'
                );

                $deleteItems->execute([
                    $recipeId,
                ]);

                $saveItem = $pdo->prepare(
                    'INSERT INTO recipe_items (
                        recipe_id,
                        raw_material_id,
                        quantity_required
                     ) VALUES (?, ?, ?)'
                );

                foreach ($validatedMaterials as $material) {
                    $saveItem->execute([
                        $recipeId,
                        $material['id'],
                        $material['quantity'],
                    ]);
                }

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Recipe saved. Inventory will deduct automatically '
                    . 'after a sale.';

                redirect('recipes.php');
            }

            if ($action === 'delete_recipe') {
                $recipeId = (int) (
                    $_POST['recipe_id'] ?? 0
                );

                if ($recipeId <= 0) {
                    throw new RuntimeException(
                        'Invalid recipe selected.'
                    );
                }

                $pdo = db();

                $pdo->beginTransaction();

                /*
                 * Lock the recipe before checking/deleting it.
                 */
                $recipeQuery = $pdo->prepare(
                    'SELECT
                        recipes.id,
                        recipes.product_id,
                        recipes.recipe_name,
                        products.name AS product_name
                     FROM recipes
                     INNER JOIN products
                        ON products.id = recipes.product_id
                     WHERE recipes.id = ?
                     LIMIT 1
                     FOR UPDATE'
                );

                $recipeQuery->execute([
                    $recipeId,
                ]);

                $recipe = $recipeQuery->fetch();

                if (!$recipe) {
                    throw new RuntimeException(
                        'Recipe not found.'
                    );
                }

                /*
                 * Once a product has been sold, its recipe must not be
                 * destroyed because historical inventory transactions
                 * depend on that recipe's definition.
                 */
                $usageQuery = $pdo->prepare(
                    'SELECT 1
                     FROM stock_transactions
                     WHERE reference_number IN (
                         SELECT invoice_number
                         FROM sales
                         WHERE branch_id IS NOT NULL
                     )
                     LIMIT 1'
                );

                /*
                 * The schema does not currently store recipe_id on
                 * stock_transactions, so we cannot reliably determine
                 * historical recipe usage from this table alone.
                 *
                 * Keep the recipe as inactive instead of physically
                 * deleting it. This preserves historical integrity.
                 */
                $deactivateRecipe = $pdo->prepare(
                    'UPDATE recipes
                     SET is_active = 0
                     WHERE id = ?'
                );

                $deactivateRecipe->execute([
                    $recipeId,
                ]);

                $pdo->commit();

                $_SESSION['flash_success'] =
                    'Recipe deactivated successfully. '
                    . 'Historical recipe data was preserved.';

                redirect('recipes.php');
            }

            throw new RuntimeException(
                'Invalid recipe action.'
            );
        } catch (Throwable $exception) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }

            $error = $exception->getMessage();
        }
    }
}

$products = db()->query(
    'SELECT
        products.id,
        products.name,
        products.product_code,
        product_categories.name AS category_name
     FROM products
     LEFT JOIN product_categories
        ON product_categories.id = products.category_id
     WHERE products.is_active = 1
     ORDER BY products.name'
)->fetchAll();

$rawMaterials = db()->query(
    'SELECT
        id,
        name,
        unit
     FROM raw_materials
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

$recipes = db()->query(
    "SELECT
        recipes.id,
        recipes.recipe_name,
        products.name AS product_name,
        products.product_code,
        COUNT(recipe_items.id) AS material_count,
        GROUP_CONCAT(
            CONCAT(
                raw_materials.name,
                ' (',
                recipe_items.quantity_required,
                ' ',
                raw_materials.unit,
                ')'
            )
            ORDER BY raw_materials.name
            SEPARATOR ', '
        ) AS ingredients
     FROM recipes
     INNER JOIN products
        ON products.id = recipes.product_id
     LEFT JOIN recipe_items
        ON recipe_items.recipe_id = recipes.id
     LEFT JOIN raw_materials
        ON raw_materials.id = recipe_items.raw_material_id
     WHERE recipes.is_active = 1
     GROUP BY
        recipes.id,
        recipes.recipe_name,
        products.name,
        products.product_code
     ORDER BY products.name"
)->fetchAll();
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
        Recipes · <?= e(APP_NAME) ?>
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
                ▦ Dashboard
            </a>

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
                ◷ Reports
            </a>

            <a href="products.php">
                ▤ Products
            </a>

            <a href="inventory.php">
                ◫ Inventory
            </a>

            <a
                class="active"
                href="recipes.php"
            >
                ◉ Recipes
            </a>

            <a href="branch_menu.php">
                ☷ Branch Menu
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
                Recipe Management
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
                        INVENTORY AUTOMATION
                    </small>

                    <h1>
                        Product Recipes
                    </h1>

                    <p>
                        Define ingredients for one serving.
                        Stock is deducted when the product is sold.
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
                        Create or update recipe
                    </h2>

                    <p>
                        Saving a product again updates its existing recipe.
                    </p>

                    <?php if (count($products) === 0): ?>
                        <div class="message message-error">
                            Add products before creating recipes.
                        </div>
                    <?php elseif (count($rawMaterials) === 0): ?>
                        <div class="message message-error">
                            Add raw materials from Inventory before
                            creating recipes.
                        </div>
                    <?php else: ?>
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
                                value="save_recipe"
                            >

                            <label>
                                Product

                                <select
                                    name="product_id"
                                    required
                                >
                                    <option value="">
                                        Select product
                                    </option>

                                    <?php foreach ($products as $product): ?>
                                        <option
                                            value="<?= (int) $product['id'] ?>"
                                        >
                                            <?= e($product['name']) ?>

                                            <?php if (
                                                !empty(
                                                    $product['category_name']
                                                )
                                            ): ?>
                                                ·
                                                <?= e(
                                                    $product[
                                                        'category_name'
                                                    ]
                                                ) ?>
                                            <?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </label>

                            <label>
                                Recipe name

                                <input
                                    type="text"
                                    name="recipe_name"
                                    maxlength="150"
                                    required
                                    placeholder="Example: Mango Buba Standard Recipe"
                                >
                            </label>

                            <div class="recipe-material-section">
                                <div class="recipe-section-title">
                                    <strong>
                                        Ingredients for one serving
                                    </strong>

                                    <button
                                        class="secondary-button"
                                        type="button"
                                        id="addMaterialRow"
                                    >
                                        + Add ingredient
                                    </button>
                                </div>

                                <div id="recipeMaterialRows">
                                    <div class="recipe-material-row">
                                        <select
                                            name="raw_material_id[]"
                                            required
                                        >
                                            <option value="">
                                                Select raw material
                                            </option>

                                            <?php foreach (
                                                $rawMaterials
                                                as $material
                                            ): ?>
                                                <option
                                                    value="<?= (int) $material['id'] ?>"
                                                >
                                                    <?= e(
                                                        $material['name']
                                                    ) ?>

                                                    (
                                                    <?= e(
                                                        $material['unit']
                                                    ) ?>
                                                    )
                                                </option>
                                            <?php endforeach; ?>
                                        </select>

                                        <input
                                            type="number"
                                            name="quantity_required[]"
                                            min="0.001"
                                            step="0.001"
                                            required
                                            placeholder="Quantity"
                                        >

                                        <button
                                            class="remove-material-button"
                                            type="button"
                                        >
                                            ×
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <button
                                class="primary-button"
                                type="submit"
                            >
                                Save Recipe
                            </button>
                        </form>
                    <?php endif; ?>
                </article>

                <article class="panel">
                    <h2>
                        Automatic deduction
                    </h2>

                    <div class="role-list">
                        <div>
                            <strong>
                                1. Add raw materials
                            </strong>

                            <small>
                                Add cups, boba pearls, milk,
                                ice, syrups, and powders.
                            </small>
                        </div>

                        <div>
                            <strong>
                                2. Set recipe quantity
                            </strong>

                            <small>
                                Enter exactly how much material
                                one product uses.
                            </small>
                        </div>

                        <div>
                            <strong>
                                3. Complete a POS sale
                            </strong>

                            <small>
                                The system deducts material from
                                the sale branch automatically.
                            </small>
                        </div>

                        <div>
                            <strong>
                                4. Check branch stock
                            </strong>

                            <small>
                                Each branch keeps its own stock.
                            </small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>
                    Saved recipes
                </h2>

                <p>
                    Active recipes used during POS billing.
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Product</th>
                                <th>Recipe</th>
                                <th>Ingredients</th>
                                <th>Materials</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($recipes) === 0): ?>
                                <tr>
                                    <td colspan="5">
                                        No recipes created yet.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($recipes as $recipe): ?>
                                <tr>
                                    <td>
                                        <strong>
                                            <?= e(
                                                $recipe['product_name']
                                            ) ?>
                                        </strong>

                                        <small>
                                            <?= e(
                                                $recipe['product_code']
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <?= e(
                                            $recipe['recipe_name']
                                        ) ?>
                                    </td>

                                    <td class="recipe-ingredients">
                                        <?= e(
                                            $recipe['ingredients']
                                            ?? 'No ingredients'
                                        ) ?>
                                    </td>

                                    <td>
                                        <?= (int) $recipe[
                                            'material_count'
                                        ] ?>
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
                                                value="delete_recipe"
                                            >

                                            <input
                                                type="hidden"
                                                name="recipe_id"
                                                value="<?= (int) $recipe['id'] ?>"
                                            >

                                            <button
                                                class="danger-button"
                                                type="submit"
                                                onclick="return confirm('Deactivate this recipe? Historical data will be preserved.')"
                                            >
                                                Deactivate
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

    <template id="recipeMaterialTemplate">
        <div class="recipe-material-row">
            <select
                name="raw_material_id[]"
                required
            >
                <option value="">
                    Select raw material
                </option>

                <?php foreach ($rawMaterials as $material): ?>
                    <option
                        value="<?= (int) $material['id'] ?>"
                    >
                        <?= e($material['name']) ?>
                        (<?= e($material['unit']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <input
                type="number"
                name="quantity_required[]"
                min="0.001"
                step="0.001"
                required
                placeholder="Quantity"
            >

            <button
                class="remove-material-button"
                type="button"
            >
                ×
            </button>
        </div>
    </template>

    <script>
        const addMaterialRow =
            document.getElementById('addMaterialRow');

        const materialRows =
            document.getElementById('recipeMaterialRows');

        const materialTemplate =
            document.getElementById('recipeMaterialTemplate');

        function bindRemoveButton(button) {
            button.addEventListener('click', () => {
                const row = button.closest(
                    '.recipe-material-row'
                );

                if (!row) {
                    return;
                }

                const rows = materialRows.querySelectorAll(
                    '.recipe-material-row'
                );

                if (rows.length <= 1) {
                    row.querySelector(
                        'select'
                    ).value = '';

                    row.querySelector(
                        'input'
                    ).value = '';

                    return;
                }

                row.remove();
            });
        }

        document
            .querySelectorAll(
                '.remove-material-button'
            )
            .forEach(bindRemoveButton);

        addMaterialRow.addEventListener('click', () => {
            const row =
                materialTemplate.content
                    .firstElementChild
                    .cloneNode(true);

            materialRows.appendChild(row);

            const removeButton =
                row.querySelector(
                    '.remove-material-button'
                );

            bindRemoveButton(removeButton);
        });
    </script>
</body>
</html>