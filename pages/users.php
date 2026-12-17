<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/simple_ops.php';
require_any_perm(['users.view', 'roles.view']);
bbms_simple_defaults_ensure();

$tab = $_GET['tab'] ?? 'users';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_user') {
        $editId = (int)($_POST['user_id'] ?? 0);
        require_perm($editId > 0 ? 'users.edit' : 'users.create');
        $username = trim((string)($_POST['username'] ?? ''));
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $phone = trim((string)($_POST['phone'] ?? ''));
        $designation = trim((string)($_POST['designation'] ?? ''));
        $department = trim((string)($_POST['department'] ?? ''));
        $status = in_array($_POST['status'] ?? '', ['active','inactive','locked'], true) ? $_POST['status'] : 'active';
        $roleIds = array_map('intval', $_POST['role_ids'] ?? []);
        $password = (string)($_POST['password'] ?? '');

        if ($editId > 0) {
            $targetIsSuper = (int)db_fetch_val(
                "SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.role_key = 'super_admin'",
                [$editId],
                'i'
            ) > 0;
            if ($targetIsSuper && !is_super_admin()) {
                set_flash('danger', 'Only Super Admin can modify a Super Admin account.');
                redirect('pages/users.php?tab=users');
            }
        }
        if (!is_super_admin() && !empty($roleIds)) {
            $superRoleId = (int)(db_fetch_val("SELECT id FROM roles WHERE role_key = 'super_admin' LIMIT 1") ?: 0);
            if ($superRoleId > 0 && in_array($superRoleId, $roleIds, true)) {
                set_flash('danger', 'Only Super Admin can assign the Super Admin role.');
                redirect('pages/users.php?tab=users');
            }
        }

        if ($username === '' || $fullName === '' || empty($roleIds)) {
            set_flash('danger', 'Username, full name, and at least one role are required.');
            redirect('pages/users.php?tab=users');
        }

        db_begin();
        try {
            if ($editId > 0) {
                $old = db_fetch_one("SELECT username, full_name, email, status FROM users WHERE id = ? AND is_deleted = 0", [$editId], 'i');
                if (!$old) {
                    throw new RuntimeException('User not found.');
                }
                db_exec(
                    "UPDATE users SET full_name=?, email=?, phone=?, designation=?, department=?, status=?, locked_until=IF(?='active', NULL, locked_until), failed_login_attempts=IF(?='active', 0, failed_login_attempts) WHERE id=?",
                    [$fullName, $email, $phone, $designation, $department, $status, $status, $status, $editId],
                    'ssssssssi'
                );
                if ($password !== '') {
                    if (strlen($password) < 8) {
                        throw new RuntimeException('Password must be at least 8 characters.');
                    }
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    db_exec("UPDATE users SET password_hash = ? WHERE id = ?", [$hash, $editId], 'si');
                }
                db_exec("DELETE FROM user_roles WHERE user_id = ?", [$editId], 'i');
                foreach ($roleIds as $rid) {
                    db_insert("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)", [$editId, $rid], 'ii');
                }
                audit_log('USER_UPDATED', 'users', $editId, $username, $old, ['full_name' => $fullName, 'status' => $status, 'roles' => $roleIds]);
                set_flash('success', 'User updated successfully.');
            } else {
                if (strlen($password) < 8) {
                    throw new RuntimeException('Initial password must be at least 8 characters.');
                }
                $dup = db_fetch_one("SELECT id FROM users WHERE username = ?", [$username]);
                if ($dup) {
                    throw new RuntimeException('Username already exists.');
                }
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $newId = db_insert(
                    "INSERT INTO users (username, full_name, email, phone, designation, department, password_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [$username, $fullName, $email, $phone, $designation, $department, $hash, $status]
                );
                foreach ($roleIds as $rid) {
                    db_insert("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)", [$newId, $rid], 'ii');
                }
                audit_log('USER_CREATED', 'users', $newId, $username, null, ['full_name' => $fullName, 'roles' => $roleIds]);
                set_flash('success', 'User created successfully.');
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/users.php?tab=users');
    } elseif ($action === 'soft_delete_user') {
        require_perm('users.delete');
        $uid = (int)($_POST['user_id'] ?? 0);
        $targetIsSuper = $uid > 0 && (int)db_fetch_val(
            "SELECT COUNT(*) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.role_key = 'super_admin'",
            [$uid],
            'i'
        ) > 0;
        if ($targetIsSuper && !is_super_admin()) {
            set_flash('danger', 'Only Super Admin can deactivate a Super Admin account.');
        } elseif ($uid === (int)(current_user()['id'] ?? 0)) {
            set_flash('danger', 'You cannot delete your own active session account.');
        } elseif ($uid > 0) {
            $u = db_fetch_one("SELECT username FROM users WHERE id = ?", [$uid], 'i');
            db_exec("UPDATE users SET is_deleted = 1, status = 'inactive', deleted_at = NOW(), deleted_by = ? WHERE id = ?", [(int)current_user()['id'], $uid], 'ii');
            audit_log('USER_SOFT_DELETED', 'users', $uid, $u['username'] ?? '');
            set_flash('success', 'User deactivated and soft-deleted.');
        }
        redirect('pages/users.php?tab=users');
    } elseif ($action === 'save_role_perms') {
        require_perm('roles.edit');
        $roleId = (int)($_POST['role_id'] ?? 0);
        $permIds = array_map('intval', $_POST['perm_ids'] ?? []);
        $role = db_fetch_one("SELECT * FROM roles WHERE id = ?", [$roleId], 'i');
        if ($role) {
            db_begin();
            try {
                $oldPerms = array_column(db_fetch_all("SELECT permission_id FROM role_permissions WHERE role_id = ?", [$roleId], 'i'), 'permission_id');
                db_exec("DELETE FROM role_permissions WHERE role_id = ?", [$roleId], 'i');
                foreach ($permIds as $pid) {
                    db_insert("INSERT INTO role_permissions (role_id, permission_id, record_scope) VALUES (?, ?, 'all')", [$roleId, $pid], 'ii');
                }
                audit_log('ROLE_PERMISSIONS_UPDATED', 'roles', $roleId, $role['role_key'], ['perm_count' => count($oldPerms)], ['perm_count' => count($permIds)]);
                db_commit();
                set_flash('success', 'Permissions updated for role: ' . $role['role_name']);
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Failed to update role permissions.');
            }
        }
        redirect('pages/users.php?tab=roles&role_id=' . $roleId);
    } elseif ($action === 'create_role') {
        require_perm('roles.create');
        $roleName = trim((string)($_POST['role_name'] ?? ''));
        $roleKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', trim((string)($_POST['role_key'] ?? ''))));
        $desc = trim((string)($_POST['description'] ?? ''));
        if ($roleName !== '' && $roleKey !== '') {
            $dup = db_fetch_one("SELECT id FROM roles WHERE role_key = ?", [$roleKey]);
            if ($dup) {
                set_flash('danger', 'Role key already exists.');
            } else {
                $rid = db_insert("INSERT INTO roles (role_key, role_name, description, is_system) VALUES (?, ?, ?, 0)", [$roleKey, $roleName, $desc]);
                audit_log('ROLE_CREATED', 'roles', $rid, $roleKey);
                set_flash('success', 'Role created. Assign permissions below.');
                redirect('pages/users.php?tab=roles&role_id=' . $rid);
            }
        }
        redirect('pages/users.php?tab=roles');
    }
}

$roles = db_fetch_all("SELECT * FROM roles ORDER BY id ASC");
$users = db_fetch_all(
    "SELECT u.*,
            (SELECT GROUP_CONCAT(r.role_name ORDER BY r.id SEPARATOR ', ') FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS role_names,
            (SELECT GROUP_CONCAT(r.id ORDER BY r.id) FROM user_roles ur INNER JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = u.id) AS role_id_list
     FROM users u
     WHERE u.is_deleted = 0
     ORDER BY u.id ASC"
);

$editUser = null;
if (isset($_GET['edit_user'])) {
    $editUser = db_fetch_one("SELECT * FROM users WHERE id = ? AND is_deleted = 0", [(int)$_GET['edit_user']], 'i');
    if ($editUser) {
        $editUser['role_ids'] = array_column(db_fetch_all("SELECT role_id FROM user_roles WHERE user_id = ?", [(int)$editUser['id']], 'i'), 'role_id');
    }
}

$selectedRoleId = (int)($_GET['role_id'] ?? ($roles[0]['id'] ?? 0));
$allPerms = db_fetch_all("SELECT * FROM permissions ORDER BY module_key ASC, id ASC");
$permsByModule = [];
foreach ($allPerms as $p) {
    $permsByModule[$p['module_key']][] = $p;
}
$assignedPermMap = [];
if ($selectedRoleId > 0) {
    $rows = db_fetch_all("SELECT permission_id FROM role_permissions WHERE role_id = ?", [$selectedRoleId], 'i');
    $assignedPermMap = array_fill_keys(array_column($rows, 'permission_id'), true);
}

$page_title = 'Users, Roles & RBAC Permissions';
$page_subtitle = 'Dynamic module/action access control and staff account lifecycle';
$breadcrumbs = [['label' => 'Administration'], ['label' => 'Users & Roles']];
include __DIR__ . '/../includes/layout_start.php';
?>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'users' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/users.php?tab=users')) ?>"><i class="bi bi-people me-1"></i>Staff Accounts (<?= count($users) ?>)</a>
    </li>
    <?php if (has_perm('roles.view')): ?>
    <li class="nav-item">
        <a class="nav-link <?= $tab === 'roles' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/users.php?tab=roles')) ?>"><i class="bi bi-shield-lock me-1"></i>Roles &amp; Permission Matrix</a>
    </li>
    <?php endif; ?>
</ul>

<?php if ($tab === 'users'): ?>
<div class="row g-3">
    <?php if (has_any_perm(['users.create', 'users.edit'])): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3"><?= $editUser ? 'Edit Staff User' : 'Create Staff User' ?></h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_user">
                <input type="hidden" name="user_id" value="<?= (int)($editUser['id'] ?? 0) ?>">

                <div class="mb-2">
                    <label class="form-label small fw-semibold">Username *</label>
                    <input type="text" name="username" class="form-control form-control-sm" required <?= $editUser ? 'readonly' : '' ?> value="<?= e($editUser['username'] ?? '') ?>">
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Full Name *</label>
                    <input type="text" name="full_name" class="form-control form-control-sm" required value="<?= e($editUser['full_name'] ?? '') ?>">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Email</label>
                        <input type="email" name="email" class="form-control form-control-sm" value="<?= e($editUser['email'] ?? '') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Phone</label>
                        <input type="text" name="phone" class="form-control form-control-sm" value="<?= e($editUser['phone'] ?? '') ?>">
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Designation</label>
                        <input type="text" name="designation" class="form-control form-control-sm" value="<?= e($editUser['designation'] ?? '') ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Department</label>
                        <input type="text" name="department" class="form-control form-control-sm" value="<?= e($editUser['department'] ?? '') ?>">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <?php foreach (['active', 'inactive', 'locked'] as $st): ?>
                            <option value="<?= $st ?>" <?= ($editUser['status'] ?? 'active') === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Assigned Roles *</label>
                    <div class="border rounded p-2 bg-light" style="max-height:175px;overflow-y:auto;">
                        <?php foreach ($roles as $r):
                            if (($r['role_key'] ?? '') === 'super_admin' && !is_super_admin()) continue;
                        ?>
                            <div class="form-check form-check-sm">
                                <input class="form-check-input" type="checkbox" name="role_ids[]" value="<?= (int)$r['id'] ?>" id="role_<?= (int)$r['id'] ?>"
                                    <?= in_array((int)$r['id'], array_map('intval', $editUser['role_ids'] ?? []), true) ? 'checked' : '' ?>>
                                <label class="form-check-label small" for="role_<?= (int)$r['id'] ?>"><?= e($r['role_name']) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold"><?= $editUser ? 'Reset Password (leave blank to keep)' : 'Initial Password (min 8 chars) *' ?></label>
                    <input type="password" name="password" class="form-control form-control-sm" <?= $editUser ? '' : 'required' ?> minlength="8">
                </div>
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-blood flex-fill"><?= $editUser ? 'Save Changes' : 'Create User' ?></button>
                    <?php if ($editUser): ?>
                        <a href="<?= e(url('pages/users.php?tab=users')) ?>" class="btn btn-sm btn-outline-secondary">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_any_perm(['users.create', 'users.edit']) ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Active Staff Directory</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead>
                        <tr>
                            <th>User</th>
                            <th>Roles</th>
                            <th>Contact</th>
                            <th>Status</th>
                            <th>Last Login</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($users as $u): ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e($u['full_name']) ?></div>
                                <div class="text-muted"><code><?= e($u['username']) ?></code> &bull; <?= e($u['designation'] ?: '') ?></div>
                            </td>
                            <td><?= e($u['role_names'] ?: 'None') ?></td>
                            <td><?= e($u['phone'] ?: '—') ?><br><span class="text-muted"><?= e($u['email'] ?: '') ?></span></td>
                            <td><?= status_badge(ucfirst($u['status'])) ?></td>
                            <td><?= format_datetime($u['last_login_at']) ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <?php $rowIsSuper = str_contains((string)($u['role_names'] ?? ''), 'Super Admin'); ?>
                                    <?php if (has_perm('users.edit') && (!$rowIsSuper || is_super_admin())): ?>
                                    <a href="<?= e(url('pages/users.php?tab=users&edit_user=' . $u['id'])) ?>" class="btn btn-sm btn-outline-primary">Edit</a>
                                    <?php endif; ?>
                                    <?php if (has_perm('users.delete') && (int)$u['id'] !== (int)(current_user()['id'] ?? 0) && (!$rowIsSuper || is_super_admin())): ?>
                                    <form method="post" onsubmit="return confirm('Soft-delete user <?= e($u['username']) ?>?');">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="soft_delete_user">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Deactivate</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'roles' && has_perm('roles.view')): ?>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-2">Select Role to Configure</h2>
            <div class="list-group list-group-flush">
                <?php foreach ($roles as $r): ?>
                <a href="<?= e(url('pages/users.php?tab=roles&role_id=' . $r['id'])) ?>"
                   class="list-group-item list-group-item-action <?= (int)$r['id'] === $selectedRoleId ? 'active' : '' ?>">
                    <div class="fw-semibold small"><?= e($r['role_name']) ?></div>
                    <div style="font-size:0.75rem;opacity:0.85;"><?= e($r['description']) ?></div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if (has_perm('roles.create')): ?>
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-2">Add Custom Role</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_role">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Role Key *</label>
                    <input type="text" name="role_key" class="form-control form-control-sm" placeholder="e.g. qa_supervisor" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Role Name *</label>
                    <input type="text" name="role_name" class="form-control form-control-sm" placeholder="e.g. QA Supervisor" required>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Description</label>
                    <input type="text" name="description" class="form-control form-control-sm">
                </div>
                <button type="submit" class="btn btn-sm btn-outline-dark w-100">Create Role</button>
            </form>
        </div>
        <?php endif; ?>
    </div>

    <div class="col-lg-8">
        <div class="bbms-card p-3">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_role_perms">
                <input type="hidden" name="role_id" value="<?= $selectedRoleId ?>">
                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                    <h2 class="h6 fw-bold mb-0">Module &amp; Action Permissions Matrix</h2>
                    <?php if (has_perm('roles.edit')): ?>
                    <button type="submit" class="btn btn-sm btn-blood"><i class="bi bi-check2-circle me-1"></i>Save Permission Matrix</button>
                    <?php endif; ?>
                </div>
                <div class="row g-2">
                    <?php foreach ($permsByModule as $mod => $plist): ?>
                    <div class="col-md-6">
                        <div class="border rounded p-2 h-100 bg-light-subtle">
                            <div class="fw-semibold small text-uppercase text-primary mb-1"><?= e(str_replace('_', ' ', $mod)) ?></div>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($plist as $p): ?>
                                <div class="form-check form-check-inline mb-0">
                                    <input class="form-check-input" type="checkbox" name="perm_ids[]" value="<?= (int)$p['id'] ?>" id="perm_<?= (int)$p['id'] ?>"
                                        <?= isset($assignedPermMap[(int)$p['id']]) ? 'checked' : '' ?>>
                                    <label class="form-check-label small" for="perm_<?= (int)$p['id'] ?>"><?= e($p['action_key']) ?></label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
