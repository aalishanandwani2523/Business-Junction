<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';
require __DIR__ . '/includes/access.php';

require_login();

if (!is_admin_user()) {
    http_response_code(403);
    exit('Only administrators can manage users.');
}

$error = '';
$success = '';

$branches = db()->query(
    'SELECT id, name
     FROM branches
     WHERE is_active = 1
     ORDER BY name'
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['user_password'] ?? '');
        $branchId = (int) ($_POST['branch_id'] ?? 0);
        $role = (string) ($_POST['role'] ?? 'staff');

        $allowedRoles = ['admin', 'manager', 'staff', 'cashier'];

        if (
            $fullName === '' ||
            !filter_var($email, FILTER_VALIDATE_EMAIL) ||
            $password === '' ||
            $branchId <= 0 ||
            !in_array($role, $allowedRoles, true)
        ) {
            $error = 'Please complete all required fields correctly.';
        } elseif (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } else {
            $existing = db()->prepare(
                'SELECT id
                 FROM users
                 WHERE email = ?
                 LIMIT 1'
            );

            $existing->execute([$email]);

            if ($existing->fetch()) {
                $error = 'A user already exists with this email address.';
            } else {
                $passwordHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                $insert = db()->prepare(
                    'INSERT INTO users (
                        branch_id,
                        full_name,
                        email,
                        user_password,
                        role,
                        is_active
                    ) VALUES (?, ?, ?, ?, ?, 1)'
                );

                $insert->execute([
                    $branchId,
                    $fullName,
                    $email,
                    $passwordHash,
                    $role,
                ]);

                $success = 'User created successfully.';
            }
        }
    }
}

$users = db()->query(
    'SELECT
        users.id,
        users.full_name,
        users.email,
        users.role,
        users.is_active,
        branches.name AS branch_name
     FROM users
     INNER JOIN branches
        ON branches.id = users.branch_id
     ORDER BY users.id DESC'
)->fetchAll();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Users · <?= e(APP_NAME) ?></title>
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
            <a href="#">▣ POS Billing <small>Coming soon</small></a>
            <a href="#">◫ Inventory <small>Coming soon</small></a>
            <a class="active" href="users.php">♙ Users <small>Admin</small></a>
            <a href="branches.php">⌘ Branches <small>Admin</small></a>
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
                    <h1>User Management</h1>
                    <p>Create staff accounts and control their branch access.</p>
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
                    <h2>Add new user</h2>
                    <p>Create an employee account for a specific branch.</p>

                    <form method="post" class="admin-form">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <label>
                            Full name
                            <input name="full_name" required>
                        </label>

                        <label>
                            Email address
                            <input name="email" type="email" required>
                        </label>

                        <label>
                            Password
                            <input
                                name="user_password"
                                type="password"
                                minlength="8"
                                autocomplete="new-password"
                                required
                            >
                        </label>

                        <label>
                            Assigned branch
                            <select name="branch_id" required>
                                <option value="">Select branch</option>

                                <?php foreach ($branches as $branch): ?>
                                    <option value="<?= (int) $branch['id'] ?>">
                                        <?= e($branch['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>

                        <label>
                            Role
                            <select name="role" required>
                                <option value="staff">Staff</option>
                                <option value="cashier">Cashier</option>
                                <option value="manager">Manager</option>
                                <option value="admin">Admin</option>
                            </select>
                        </label>

                        <button class="primary-button" type="submit">
                            Create user
                        </button>
                    </form>
                </article>

                <article class="panel">
                    <h2>Access levels</h2>
                    <p>Roles determine what each user can see and do.</p>

                    <div class="role-list">
                        <div>
                            <strong>Admin</strong>
                            <small>All branches, users, reports, and settings.</small>
                        </div>

                        <div>
                            <strong>Manager</strong>
                            <small>Own branch operations, stock, and reports.</small>
                        </div>

                        <div>
                            <strong>Staff</strong>
                            <small>Own branch dashboard and POS billing.</small>
                        </div>

                        <div>
                            <strong>Cashier</strong>
                            <small>POS billing for their assigned branch.</small>
                        </div>
                    </div>
                </article>
            </div>

            <article class="panel user-table-panel">
                <h2>All users</h2>
                <p>Users and branch assignments in BusinessOS.</p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Branch</th>
                                <th>Role</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($users as $user): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($user['full_name']) ?></strong>
                                        <small><?= e($user['email']) ?></small>
                                    </td>
                                    <td><?= e($user['branch_name']) ?></td>
                                    <td>
                                        <span class="role-badge">
                                            <?= e(ucfirst($user['role'])) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ((int) $user['is_active'] === 1): ?>
                                            <span class="status active-status">
                                                Active
                                            </span>
                                        <?php else: ?>
                                            <span class="status inactive-status">
                                                Inactive
                                            </span>
                                        <?php endif; ?>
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
