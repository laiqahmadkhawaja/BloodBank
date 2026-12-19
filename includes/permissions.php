<?php
/**
 * Dynamic Role-Based Access Control (RBAC)
 */

function user_permissions(bool $refresh = false): array
{
    static $perms = null;
    if ($perms !== null && !$refresh) {
        return $perms;
    }

    $user = current_user();
    if (!$user) {
        $perms = [];
        return $perms;
    }

    $rows = db_fetch_all(
        "SELECT DISTINCT p.permission_key
         FROM permissions p
         INNER JOIN role_permissions rp ON rp.permission_id = p.id
         INNER JOIN user_roles ur ON ur.role_id = rp.role_id
         INNER JOIN roles r ON r.id = ur.role_id
         WHERE ur.user_id = ? AND r.is_active = 1",
        [(int)$user['id']],
        'i'
    );

    $perms = array_fill_keys(array_column($rows, 'permission_key'), true);
    return $perms;
}

function has_role(string $roleKey): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }
    return in_array($roleKey, $user['role_keys'] ?? [], true);
}

function is_super_admin(): bool
{
    return has_role('super_admin');
}

function is_admin(): bool
{
    return has_role('super_admin') || has_role('admin');
}

function can_use_full_mode(): bool
{
    return is_admin();
}

function has_perm(string $permKey): bool
{
    if (!is_logged_in()) {
        return false;
    }
    if (is_super_admin()) {
        return true;
    }
    $perms = user_permissions();
    return isset($perms[$permKey]);
}

function has_any_perm(array $permKeys): bool
{
    foreach ($permKeys as $k) {
        if (has_perm($k)) {
            return true;
        }
    }
    return false;
}

function require_perm(string $permKey): void
{
    require_login();
    if (!has_perm($permKey)) {
        audit_log('ACCESS_DENIED', 'security', null, $permKey);
        if (defined('IS_AJAX_REQUEST') && IS_AJAX_REQUEST) {
            json_response(['ok' => false, 'error' => 'Permission denied: ' . $permKey], 403);
        }
        set_flash('danger', 'You do not have permission to access this resource (' . $permKey . ').');
        redirect('pages/dashboard.php');
    }
}

function require_any_perm(array $permKeys): void
{
    require_login();
    if (!has_any_perm($permKeys)) {
        audit_log('ACCESS_DENIED', 'security', null, implode(',', $permKeys));
        if (defined('IS_AJAX_REQUEST') && IS_AJAX_REQUEST) {
            json_response(['ok' => false, 'error' => 'Permission denied.'], 403);
        }
        set_flash('danger', 'You do not have permission to access this page.');
        redirect('pages/dashboard.php');
    }
}
