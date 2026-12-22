<?php
/**
 * One-Time User Role & Permission Migration (v1)
 *
 * Ensures client staff accounts match the required access split:
 *   - sneha   -> lab_operator        (Lab Only)
 *   - fatima  -> blood_bank_operator (Blood Bank Only)
 *   - samar   -> dual_operator       (Blood Bank + Lab)
 *   - owner   -> admin               (Admin — operational controls, excludes system settings/backups)
 *   - admin   -> super_admin         (Super Admin — full access)
 *
 * Tracks completion in system_settings (`migration_user_roles_v1 = '1'`) so it runs
 * only ONCE and will not overwrite future manual changes made in Staff & Users.
 *
 * Usage:
 *   CLI: php scripts/migrate_user_roles.php
 *   (Optional --force flag re-applies the mapping.)
 */

require_once __DIR__ . '/../includes/init.php';

$isCli = (PHP_SAPI === 'cli');
$force = $isCli && in_array('--force', $argv ?? [], true);

if (!$isCli) {
    if (!is_logged_in() || !has_role('super_admin')) {
        http_response_code(403);
        exit('Forbidden: Super Admin only.');
    }
    $force = !empty($_GET['force']);
}

$alreadyRan = (string)db_fetch_val("SELECT setting_value FROM system_settings WHERE setting_key = 'migration_user_roles_v1' AND is_deleted = 0 LIMIT 1");
if ($alreadyRan === '1' && !$force) {
    $msg = "Skipped: migration_user_roles_v1 already completed earlier. Use --force to re-run.\n";
    if ($isCli) {
        echo $msg;
    } else {
        echo nl2br(htmlspecialchars($msg, ENT_QUOTES, 'UTF-8'));
    }
    exit(0);
}

$roleMap = [
    'sneha'  => 'lab_operator',
    'fatima' => 'blood_bank_operator',
    'samar'  => 'dual_operator',
    'owner'  => 'admin',
    'admin'  => 'super_admin',
];

$roleIds = [];
foreach (db_fetch_all("SELECT id, role_key FROM roles WHERE is_active = 1") as $r) {
    $roleIds[$r['role_key']] = (int)$r['id'];
}

$report = [];
db_begin();
try {
    // Ensure lab_operator always has dashboard.view + core laboratory.* permissions
    if (!empty($roleIds['lab_operator'])) {
        $labRoleId = $roleIds['lab_operator'];
        $labPerms = ['dashboard.view', 'laboratory.view', 'laboratory.view_restricted', 'laboratory.create', 'laboratory.edit', 'laboratory.approve', 'laboratory.reject'];
        foreach ($labPerms as $pk) {
            $pid = (int)db_fetch_val("SELECT id FROM permissions WHERE permission_key = ? LIMIT 1", [$pk], 's');
            if ($pid > 0) {
                $has = (int)db_fetch_val("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id = ?", [$labRoleId, $pid], 'ii');
                if ($has === 0) {
                    db_exec("INSERT INTO role_permissions (role_id, permission_id, record_scope) VALUES (?, ?, 'all')", [$labRoleId, $pid], 'ii');
                    $report[] = "Added {$pk} to lab_operator";
                }
            }
        }
    }

    // Ensure blood_bank_operator does NOT have any laboratory.* permission
    if (!empty($roleIds['blood_bank_operator'])) {
        $bbRoleId = $roleIds['blood_bank_operator'];
        $removed = db_exec(
            "DELETE rp FROM role_permissions rp
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ? AND p.permission_key LIKE 'laboratory.%'",
            [$bbRoleId],
            'i'
        );
        if ($removed > 0) {
            $report[] = "Removed {$removed} laboratory.* permission(s) from blood_bank_operator";
        }
    }

    // Ensure dual_operator has laboratory.* permissions
    if (!empty($roleIds['dual_operator'])) {
        $dualRoleId = $roleIds['dual_operator'];
        $labPerms = ['laboratory.view', 'laboratory.view_restricted', 'laboratory.create', 'laboratory.edit', 'laboratory.approve', 'laboratory.reject'];
        foreach ($labPerms as $pk) {
            $pid = (int)db_fetch_val("SELECT id FROM permissions WHERE permission_key = ? LIMIT 1", [$pk], 's');
            if ($pid > 0) {
                $has = (int)db_fetch_val("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission_id = ?", [$dualRoleId, $pid], 'ii');
                if ($has === 0) {
                    db_exec("INSERT INTO role_permissions (role_id, permission_id, record_scope) VALUES (?, ?, 'all')", [$dualRoleId, $pid], 'ii');
                    $report[] = "Added {$pk} to dual_operator";
                }
            }
        }
    }

    // Enforce exact role assignment for known users if present
    foreach ($roleMap as $username => $targetRoleKey) {
        if (empty($roleIds[$targetRoleKey])) {
            $report[] = "WARN: Role '{$targetRoleKey}' not found in roles table (skipped '{$username}')";
            continue;
        }
        $user = db_fetch_one("SELECT id, username, full_name FROM users WHERE LOWER(username) = ? AND is_deleted = 0 LIMIT 1", [strtolower($username)], 's');
        if (!$user) {
            $report[] = "INFO: User '{$username}' not present (no change)";
            continue;
        }
        $uid = (int)$user['id'];
        $targetRoleId = $roleIds[$targetRoleKey];
        $currentRoles = array_column(
            db_fetch_all("SELECT r.role_key FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?", [$uid], 'i'),
            'role_key'
        );
        if (count($currentRoles) === 1 && $currentRoles[0] === $targetRoleKey) {
            $report[] = "OK: '{$user['username']}' already has [{$targetRoleKey}]";
            continue;
        }
        db_exec("DELETE FROM user_roles WHERE user_id = ?", [$uid], 'i');
        db_exec("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)", [$uid, $targetRoleId], 'ii');
        $oldList = implode(', ', $currentRoles) ?: 'none';
        $report[] = "UPDATED: '{$user['username']}' [{$oldList}] -> [{$targetRoleKey}]";
    }

    // Mark migration complete (one-time)
    $flagExists = db_fetch_val("SELECT id FROM system_settings WHERE setting_key = 'migration_user_roles_v1' LIMIT 1");
    if ($flagExists) {
        db_exec("UPDATE system_settings SET setting_value = '1', value_type = 'text', is_deleted = 0 WHERE setting_key = 'migration_user_roles_v1'");
    } else {
        db_exec(
            "INSERT INTO system_settings (setting_group, setting_key, setting_value, value_type, label, description)
             VALUES ('system', 'migration_user_roles_v1', '1', 'text', 'User Roles Migration v1', 'One-time migration flag for staff role & permission split')"
        );
    }

    db_commit();
    load_settings(true);

    $out = "=== User Roles Migration v1 COMPLETE ===\n" . implode("\n", $report) . "\n";
    if ($isCli) {
        echo $out;
    } else {
        echo '<pre>' . htmlspecialchars($out, ENT_QUOTES, 'UTF-8') . '</pre>';
    }
} catch (Throwable $e) {
    db_rollback();
    $err = "FAILED: " . $e->getMessage() . "\n";
    if ($isCli) {
        fwrite(STDERR, $err);
        exit(1);
    }
    http_response_code(500);
    echo '<pre>' . htmlspecialchars($err, ENT_QUOTES, 'UTF-8') . '</pre>';
}
