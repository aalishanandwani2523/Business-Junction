<?php
declare(strict_types=1);

function user_branch_id(): int
{
    return (int) ($_SESSION['branch_id'] ?? 0);
}

function current_user_role(): string
{
    return (string) ($_SESSION['user_role'] ?? '');
}

function is_admin_user(): bool
{
    return in_array(
        current_user_role(),
        ['super_admin', 'admin'],
        true
    );
}

function is_manager_user(): bool
{
    return current_user_role() === 'manager';
}

function is_branch_staff(): bool
{
    return in_array(
        current_user_role(),
        ['staff', 'cashier'],
        true
    );
}

function is_branch_limited_user(): bool
{
    return is_branch_staff();
}

function has_permission(string $permission): bool
{
    $permissions = [
        'super_admin' => [
            '*',
        ],

        'admin' => [
            'dashboard.view',
            'pos.view',
            'sales.view',
            'sales.manage',
            'inventory.view',
            'reports.view',
            'users.manage',
            'branches.manage',
            'products.manage',
            'recipes.manage',
            'customers.manage',
            'settings.manage',
        ],

        'manager' => [
            'dashboard.view',
            'pos.view',
            'sales.view',
            'sales.manage',
            'inventory.view',
            'reports.view',
            'products.manage',
            'recipes.manage',
            'customers.manage',
        ],

        /*
         * Branch staff have deliberately limited access.
         *
         * They can operate POS and manage sales belonging to
         * their own branch. They cannot access reporting,
         * inventory, products, customers, or administration.
         */
        'staff' => [
            'pos.view',
            'sales.view',
            'sales.manage',
        ],

        'cashier' => [
            'pos.view',
            'sales.view',
            'sales.manage',
        ],
    ];

    $role = current_user_role();

    $allowed = $permissions[$role] ?? [];

    return in_array('*', $allowed, true)
        || in_array($permission, $allowed, true);
}

function require_permission(string $permission): void
{
    if (!has_permission($permission)) {
        http_response_code(403);
        exit('You do not have permission to perform this action.');
    }
}

function require_admin(): void
{
    if (!is_admin_user()) {
        http_response_code(403);
        exit('Administrator access required.');
    }
}

function require_manager_or_admin(): void
{
    if (
        !is_admin_user()
        && !is_manager_user()
    ) {
        http_response_code(403);
        exit('Manager or administrator access required.');
    }
}

function require_branch_staff_or_above(): void
{
    if (
        !is_admin_user()
        && !is_manager_user()
        && !is_branch_staff()
    ) {
        http_response_code(403);
        exit('Branch access required.');
    }
}