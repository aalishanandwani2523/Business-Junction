<?php
declare(strict_types=1);

require __DIR__ . '/config/config.php';
require __DIR__ . '/config/database.php';
require __DIR__ . '/includes/helpers.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf_token()) {
        $error = 'Your session expired. Please try again.';
    } else {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');

        $query = db()->prepare(
            'SELECT
                users.id,
                users.full_name,
                users.email,
                users.user_password,
                users.role,
                users.branch_id,
                branches.name AS branch_name
             FROM users
             INNER JOIN branches
                ON branches.id = users.branch_id
             WHERE users.email = ?
               AND users.is_active = 1
             LIMIT 1'
        );

        $query->execute([$email]);
        $user = $query->fetch();

        if ($user && $password === $user['user_password']) {
            session_regenerate_id(true);

            $_SESSION['user_id'] = (int) $user['id'];
            $_SESSION['user_name'] = $user['full_name'];
            $_SESSION['user_role'] = $user['role'];
            $_SESSION['branch_id'] = (int) $user['branch_id'];
            $_SESSION['branch_name'] = $user['branch_name'];

            redirect('dashboard.php');
        }

        $error = 'Invalid email or password.';
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · <?= e(APP_NAME) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body class="auth-page">
    <main class="auth-card">
        <div class="brand">
            <div class="brand-icon">B</div>
            <div>
                <strong>BusinessOS</strong>
                <small>Buba Junction</small>
            </div>
        </div>

        <h1>Welcome back</h1>
        <p>Sign in to manage your business operations.</p>

        <?php if ($error): ?>
            <div class="alert alert-error"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" novalidate>
            <input
                type="hidden"
                name="csrf_token"
                value="<?= e(csrf_token()) ?>"
            >

            <div class="form-group">
                <label for="email">Email address</label>
                <input
                    id="email"
                    name="email"
                    type="email"
                    required
                    autocomplete="email"
                    placeholder="you@example.com"
                    value="<?= e($_POST['email'] ?? '') ?>"
                >
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    required
                    autocomplete="current-password"
                    placeholder="Enter your password"
                >
            </div>

            <button class="submit-button" type="submit">
                Sign in to BusinessOS
            </button>
        </form>

        <div class="login-note">
            Admin access:
            <strong>admin@bubajunction.com</strong> /
            <strong>admin123</strong>
        </div>
    </main>
</body>
</html>