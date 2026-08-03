<?php
declare(strict_types=1);

function user_branch_id(): int
{
    return (int) ($_SESSION['branch_id'] ?? 0);
}

function is_admin_user(): bool
{
    return in_array(
        $_SESSION['user_role'] ?? '',
        ['super_admin', 'admin'],
        true
    );
}

function has_permission(string $permission): bool
{
    $permissions = [
        'super_admin' => ['*'],
        'admin' => [
            'dashboard.view',
            'pos.view',
            'inventory.view',
            'reports.view',
            'users.manage',
        ],
        'staff' => [
            'dashboard.view',
            'pos.view',
        ],
        'cashier' => [
            'dashboard.view',
            'pos.view',
        ],
    ];

    $role = $_SESSION['user_role'] ?? 'staff';
    $allowed = $permissions[$role] ?? [];

    return in_array('*', $allowed, true)
        || in_array($permission, $allowed, true);
}