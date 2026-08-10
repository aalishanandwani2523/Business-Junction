<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only the admin account can view Branch Management.');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'create') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
            $address = trim((string) ($_POST['address'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));

            if ($name === '' || $code === '') {
                $error = 'Branch name and branch code are required.';
            } else {
                $check = db()->prepare(
                    'SELECT id FROM branches WHERE code = ? LIMIT 1'
                );

                $check->execute([$code]);

                if ($check->fetch()) {
                    $error = 'A branch already exists with this code.';
                } else {
                    $addBranch = db()->prepare(
                        'INSERT INTO branches (
                            name,
                            code,
                            address,
                            phone,
                            is_active
                        ) VALUES (?, ?, ?, ?, 1)'
                    );

                    $addBranch->execute([
                        $name,
                        $code,
                        $address,
                        $phone,
                    ]);

                    $success = 'Branch added successfully.';
                }
            }
        }

        if ($action === 'toggle_status') {
            $branchId = (int) ($_POST['branch_id'] ?? 0);

            if ($branchId > 0) {
                $toggleBranch = db()->prepare(
                    'UPDATE branches
                     SET is_active = CASE
                        WHEN is_active = 1 THEN 0
                        ELSE 1
                     END
                     WHERE id = ?'
                );

                $toggleBranch->execute([$branchId]);
                $success = 'Branch status updated.';
            }
        }
    }
}

$branchQuery = db()->query(
    'SELECT
        branches.id,
        branches.name,
        branches.code,
        branches.address,
        branches.phone,
        branches.is_active,
        COUNT(users.id) AS staff_count
     FROM branches
     LEFT JOIN users
        ON users.branch_id = branches.id
     GROUP BY
        branches.id,
        branches.name,
        branches.code,
        branches.address,
        branches.phone,
        branches.is_active
     ORDER BY branches.name'
);

$branches = $branchQuery->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Branches · <?= e(APP_NAME) ?></title>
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
            <a href="users.php">♙ Users <small>Admin</small></a>
            <a class="active" href="branches.php">⌘ Branches <small>Admin</small></a>
        </nav>

        <a class="logout-link" href="logout.php">⇥ Sign out</a>
    </aside>

    <main class="main-content">
        <header class="topbar">
            <span class="branch-badge">Administration</span>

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
                    <small>ADMINISTRATION</small>
                    <h1>Branch Management</h1>
                    <p>Manage Buba Junction branches and their staff access.</p>
                </div>
            </div>

            <?php if ($error): ?>
                <div class="message message-error"><?= e($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="message message-success"><?= e($success) ?></div>
            <?php endif; ?>

            <div class="admin-grid">
                <article class="panel">
                    <h2>Add branch</h2>
                    <p>Create a new branch for separate billing and menus.</p>

                    <form method="post" class="admin-form">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >
                        <input type="hidden" name="action" value="create">

                        <label>
                            Branch name
                            <input
                                name="name"
                                required
                                placeholder="Buba Junction - Nashik Road"
                            >
                        </label>

                        <label>
                            Branch code
                            <input
                                name="code"
                                required
                                placeholder="NASHIK_ROAD"
                            >
                        </label>

                        <label>
                            Address
                            <input
                                name="address"
                                placeholder="Nashik Road, Nashik"
                            >
                        </label>

                        <label>
                            Phone number
                            <input
                                name="phone"
                                placeholder="+91 00000 00000"
                            >
                        </label>

                        <button class="primary-button" type="submit">
                            Add Branch
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Your branch setup</h2>
                    <p>BusinessOS keeps operations separate for each branch.</p>

                    <div class="role-list">
                        <div>
                            <strong>Nashik Road</strong>
                            <small>Own staff, branch menu, POS sales, and reports.</small>
                        </div>

                        <div>
                            <strong>College Road</strong>
                            <small>Own staff, branch menu, POS sales, and reports.</small>
                        </div>

                        <div>
                            <strong>Admin account</strong>
                            <small>Can manage both branches and their products.</small>
                        </div>

                        <div>
                            <strong>Staff account</strong>
                            <small>Can bill only through their assigned branch.</small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>All branches</h2>
                <p>Active branches can be assigned to staff and used for POS billing.</p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Branch</th>
                                <th>Code</th>
                                <th>Phone</th>
                                <th>Staff</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (count($branches) === 0): ?>
                                <tr>
                                    <td colspan="6">
                                        No branches found. Add Nashik Road and College Road above.
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php foreach ($branches as $branch): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($branch['name']) ?></strong>
                                        <small>
                                            <?= e(
                                                $branch['address']
                                                ?: 'No address added'
                                            ) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <span class="role-badge">
                                            <?= e($branch['code']) ?>
                                        </span>
                                    </td>

                                    <td><?= e($branch['phone'] ?: '—') ?></td>

                                    <td><?= (int) $branch['staff_count'] ?></td>

                                    <td>
                                        <?php if ((int) $branch['is_active'] === 1): ?>
                                            <span class="status active-status">Active</span>
                                        <?php else: ?>
                                            <span class="status inactive-status">Inactive</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <form method="post">
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e(csrf_token()) ?>"
                                            >
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input
                                                type="hidden"
                                                name="branch_id"
                                                value="<?= (int) $branch['id'] ?>"
                                            >

                                            <button class="status-button" type="submit">
                                                <?= (int) $branch['is_active'] === 1
                                                    ? 'Deactivate'
                                                    : 'Activate' ?>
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