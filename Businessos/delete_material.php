<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only administrators can delete inventory materials.');
}

$branchId = (int) ($_POST['branch_id'] ?? 0);
$materialId = (int) ($_POST['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !valid_csrf_token()) {
    $_SESSION['flash_error'] = 'Invalid delete request.';
    redirect('inventory.php?branch_id=' . $branchId);
}

if ($materialId <= 0) {
    $_SESSION['flash_error'] = 'Invalid raw material selected.';
    redirect('inventory.php?branch_id=' . $branchId);
}

try {
    db()->beginTransaction();

    db()->prepare(
        'DELETE FROM stock_transactions WHERE raw_material_id = ?'
    )->execute([$materialId]);

    db()->prepare(
        'DELETE FROM branch_stock WHERE raw_material_id = ?'
    )->execute([$materialId]);

    db()->prepare(
        'DELETE FROM recipe_items WHERE raw_material_id = ?'
    )->execute([$materialId]);

    db()->prepare(
        'DELETE FROM raw_materials WHERE id = ?'
    )->execute([$materialId]);

    db()->commit();

    $_SESSION['flash_success'] = 'Raw material deleted successfully.';
} catch (Throwable $exception) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }

    $_SESSION['flash_error'] =
        'Material could not be deleted: ' . $exception->getMessage();
}

redirect('inventory.php?branch_id=' . $branchId);