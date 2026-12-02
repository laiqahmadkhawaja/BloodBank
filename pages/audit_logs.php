<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('audit.view');

$moduleFilter = trim((string)($_GET['module'] ?? ''));
$userFilter = trim((string)($_GET['username'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));
$dateFrom = trim((string)($_GET['from'] ?? ''));
$dateTo = trim((string)($_GET['to'] ?? ''));

$where = ["1=1"];
$params = [];
if ($moduleFilter !== '') {
    $where[] = "module = ?";
    $params[] = $moduleFilter;
}
if ($userFilter !== '') {
    $where[] = "username = ?";
    $params[] = $userFilter;
}
if ($search !== '') {
    $where[] = "(action LIKE ? OR record_ref LIKE ? OR reason LIKE ? OR new_values LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like);
}
if ($dateFrom !== '') {
    $where[] = "DATE(created_at) >= ?";
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = "DATE(created_at) <= ?";
    $params[] = $dateTo;
}
$whereSql = implode(' AND ', $where);

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_perm('audit.export');
    $rows = db_fetch_all("SELECT id, created_at, username, action, module, record_id, record_ref, reason, ip_address, old_values, new_values FROM audit_logs WHERE {$whereSql} ORDER BY id DESC LIMIT 5000", $params);
    stream_csv('audit_logs_' . date('Ymd_His') . '.csv', ['ID', 'Timestamp', 'User', 'Action', 'Module', 'Record ID', 'Reference', 'Reason', 'IP', 'Old Values', 'New Values'], $rows, 'audit');
}

$total = (int)db_fetch_val("SELECT COUNT(*) FROM audit_logs WHERE {$whereSql}", $params);
$pg = paginate_params($total, 25);
$logs = db_fetch_all("SELECT * FROM audit_logs WHERE {$whereSql} ORDER BY id DESC LIMIT {$pg['per_page']} OFFSET {$pg['offset']}", $params);
$modulesList = array_column(db_fetch_all("SELECT DISTINCT module FROM audit_logs ORDER BY module ASC"), 'module');

$page_title = 'System & Operational Audit Trail';
$page_subtitle = 'Immutable, read-only security and operational event ledger';
$breadcrumbs = [['label' => 'Quality & Compliance'], ['label' => 'Audit Trail']];
$page_actions = has_perm('audit.export') ? '<a href="' . e(url('pages/audit_logs.php?' . http_build_query(array_merge($_GET, ['export' => 'csv'])))) . '" class="btn btn-sm btn-outline-success"><i class="bi bi-download me-1"></i>Export CSV</a>' : '';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="bbms-card p-3 mb-3">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small fw-semibold">Search</label>
            <input type="text" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Action, ref, reason...">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">Module</label>
            <select name="module" class="form-select form-select-sm">
                <option value="">All Modules</option>
                <?php foreach ($modulesList as $m): ?>
                <option value="<?= e($m) ?>" <?= $moduleFilter === $m ? 'selected' : '' ?>><?= e($m) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">Username</label>
            <input type="text" name="username" class="form-control form-control-sm" value="<?= e($userFilter) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">From</label>
            <input type="date" name="from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">To</label>
            <input type="date" name="to" class="form-control form-control-sm" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-md-1">
            <button type="submit" class="btn btn-sm btn-blood w-100">Filter</button>
        </div>
    </form>
</div>

<div class="bbms-card">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Timestamp</th>
                    <th>User / IP</th>
                    <th>Module</th>
                    <th>Action</th>
                    <th>Reference</th>
                    <th>Details / Changes</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($logs)): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No audit entries match the current filters.</td></tr>
            <?php else: ?>
                <?php foreach ($logs as $lg): ?>
                <tr>
                    <td class="text-muted"><?= (int)$lg['id'] ?></td>
                    <td class="text-nowrap"><?= format_datetime($lg['created_at']) ?></td>
                    <td><strong><?= e($lg['username'] ?: 'system') ?></strong><br><span class="text-muted"><?= e($lg['ip_address']) ?></span></td>
                    <td><span class="badge bg-light text-dark border"><?= e($lg['module']) ?></span></td>
                    <td><code><?= e($lg['action']) ?></code></td>
                    <td><?= e($lg['record_ref'] ?: ($lg['record_id'] ? '#' . $lg['record_id'] : '—')) ?></td>
                    <td style="max-width:340px;">
                        <?php if ($lg['reason']): ?><div class="text-muted">Reason: <?= e($lg['reason']) ?></div><?php endif; ?>
                        <?php if ($lg['old_values']): ?><div class="text-truncate" title="<?= e($lg['old_values']) ?>"><span class="text-danger">Old:</span> <code><?= e($lg['old_values']) ?></code></div><?php endif; ?>
                        <?php if ($lg['new_values']): ?><div class="text-truncate" title="<?= e($lg['new_values']) ?>"><span class="text-success">New:</span> <code><?= e($lg['new_values']) ?></code></div><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="p-3 pt-0"><?= render_pagination($pg, 'pages/audit_logs.php') ?></div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
