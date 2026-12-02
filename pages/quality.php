<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('quality.view');

$tab = $_GET['tab'] ?? 'incidents';
$incCategories = get_lookups('incident_category');
$staffUsers = db_fetch_all("SELECT id, full_name FROM users WHERE is_deleted = 0 AND status = 'active' ORDER BY full_name ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_incident') {
        require_perm('quality.create');
        $cat = trim((string)($_POST['category'] ?? 'Other'));
        $relRef = trim((string)($_POST['related_ref'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $imm = trim((string)($_POST['immediate_action'] ?? ''));
        $respUid = (int)($_POST['responsible_user_id'] ?? 0) ?: null;
        if ($desc !== '') {
            $code = next_document_number('incident');
            $incId = db_insert(
                "INSERT INTO incidents (incident_code, incident_datetime, category, related_ref, description, immediate_action, reported_by, responsible_user_id, status)
                 VALUES (?, NOW(), ?, ?, ?, ?, ?, ?, 'Open')",
                [$code, $cat, $relRef, $desc, $imm, (int)current_user()['id'], $respUid]
            );
            audit_log('INCIDENT_REPORTED', 'quality', $incId, $code, null, ['category' => $cat]);
            set_flash('success', "Incident {$code} logged.");
        }
        redirect('pages/quality.php?tab=incidents');
    } elseif ($action === 'update_incident') {
        require_perm('quality.approve');
        $incId = (int)($_POST['incident_id'] ?? 0);
        $inv = trim((string)($_POST['investigation'] ?? ''));
        $corr = trim((string)($_POST['corrective_action'] ?? ''));
        $status = in_array($_POST['status'] ?? '', ['Open', 'Investigating', 'Action Pending', 'Closed'], true) ? $_POST['status'] : 'Investigating';
        $closedAt = ($status === 'Closed') ? date('Y-m-d H:i:s') : null;
        $appBy = ($status === 'Closed') ? (int)current_user()['id'] : null;
        db_exec(
            "UPDATE incidents SET investigation=?, corrective_action=?, status=?, closed_at=COALESCE(?, closed_at), approved_by=COALESCE(?, approved_by) WHERE id=?",
            [$inv, $corr, $status, $closedAt, $appBy, $incId],
            'ssssii'
        );
        audit_log('INCIDENT_UPDATED', 'quality', $incId, null, null, ['status' => $status]);
        set_flash('success', 'Incident updated.');
        redirect('pages/quality.php?tab=incidents');
    } elseif ($action === 'escalate_reaction') {
        require_perm('quality.create');
        $rctId = (int)($_POST['reaction_id'] ?? 0);
        $rct = db_fetch_one("SELECT dr.*, d.donation_code FROM donor_reactions dr INNER JOIN donations d ON d.id = dr.donation_id WHERE dr.id = ?", [$rctId], 'i');
        if ($rct && empty($rct['escalated_incident_id'])) {
            $incCode = next_document_number('incident');
            $incId = db_insert(
                "INSERT INTO incidents (incident_code, incident_datetime, category, related_type, related_id, related_ref, description, immediate_action, reported_by, status)
                 VALUES (?, ?, 'Donor reaction', 'donor_reaction', ?, ?, ?, ?, ?, 'Open')",
                [$incCode, $rct['reaction_time'], $rctId, $rct['donation_code'], "Escalated {$rct['severity']}: {$rct['symptoms']}", $rct['intervention'], (int)current_user()['id']]
            );
            db_exec("UPDATE donor_reactions SET escalated_incident_id = ? WHERE id = ?", [$incId, $rctId], 'ii');
            audit_log('REACTION_ESCALATED_TO_INCIDENT', 'quality', $incId, $incCode);
            set_flash('warning', "Donor reaction {$rct['reaction_code']} escalated to Incident {$incCode}.");
        }
        redirect('pages/quality.php?tab=reactions');
    } elseif ($action === 'create_capa') {
        require_perm('quality.create');
        $type = $_POST['action_type'] ?? 'Corrective Action';
        $incId = (int)($_POST['incident_id'] ?? 0) ?: null;
        $title = trim((string)($_POST['title'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $root = trim((string)($_POST['root_cause'] ?? ''));
        $plan = trim((string)($_POST['action_plan'] ?? ''));
        $due = trim((string)($_POST['due_date'] ?? ''));
        $owner = (int)($_POST['owner_user_id'] ?? current_user()['id']);
        if ($title !== '' && $desc !== '') {
            $code = next_document_number('capa');
            $cid = db_insert(
                "INSERT INTO quality_actions (action_code, action_type, incident_id, title, description, root_cause, action_plan, owner_user_id, due_date, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Open')",
                [$code, $type, $incId, $title, $desc, $root, $plan, $owner, ($due ?: null)]
            );
            audit_log('CAPA_CREATED', 'quality', $cid, $code);
            set_flash('success', "Quality action {$code} created.");
        }
        redirect('pages/quality.php?tab=capa');
    } elseif ($action === 'close_capa') {
        require_perm('quality.approve');
        $cid = (int)($_POST['capa_id'] ?? 0);
        db_exec("UPDATE quality_actions SET status='Closed', completed_date=CURDATE(), verified_by=? WHERE id=?", [(int)current_user()['id'], $cid], 'ii');
        audit_log('CAPA_CLOSED', 'quality', $cid);
        set_flash('success', 'CAPA verified and closed.');
        redirect('pages/quality.php?tab=capa');
    } elseif ($action === 'save_sop') {
        require_perm('quality.create');
        $code = strtoupper(trim((string)($_POST['sop_code'] ?? '')));
        $title = trim((string)($_POST['title'] ?? ''));
        $cat = trim((string)($_POST['category'] ?? 'Laboratory'));
        $ver = trim((string)($_POST['version'] ?? '1.0'));
        $eff = trim((string)($_POST['effective_date'] ?? date('Y-m-d')));
        $rev = trim((string)($_POST['review_date'] ?? date('Y-m-d', strtotime('+1 year'))));
        $sum = trim((string)($_POST['summary'] ?? ''));
        if ($code !== '' && $title !== '') {
            db_insert(
                "INSERT INTO sop_documents (sop_code, title, category, version, effective_date, review_date, status, summary, owner_id)
                 VALUES (?, ?, ?, ?, ?, ?, 'Active', ?, ?) ON DUPLICATE KEY UPDATE title=VALUES(title), effective_date=VALUES(effective_date), review_date=VALUES(review_date), summary=VALUES(summary)",
                [$code, $title, $cat, $ver, $eff, $rev, $sum, (int)current_user()['id']]
            );
            audit_log('SOP_SAVED', 'quality', null, $code . ' v' . $ver);
            set_flash('success', "SOP {$code} v{$ver} saved.");
        }
        redirect('pages/quality.php?tab=sops');
    } elseif ($action === 'log_maintenance') {
        require_perm('quality.create');
        $eqId = (int)($_POST['equipment_id'] ?? 0);
        $recType = $_POST['record_type'] ?? 'Calibration';
        $pDate = $_POST['performed_date'] ?? date('Y-m-d');
        $pBy = trim((string)($_POST['performed_by'] ?? ''));
        $sum = trim((string)($_POST['summary'] ?? ''));
        $res = $_POST['result'] ?? 'Pass';
        $nextDue = trim((string)($_POST['next_due_date'] ?? ''));
        if ($eqId > 0 && $sum !== '') {
            db_insert(
                "INSERT INTO equipment_maintenance (equipment_id, record_type, performed_date, performed_by, summary, result, next_due_date, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$eqId, $recType, $pDate, $pBy, $sum, $res, ($nextDue ?: null), (int)current_user()['id']]
            );
            if ($recType === 'Calibration') {
                db_exec("UPDATE equipment SET last_calibration_date=?, next_calibration_date=? WHERE id=?", [$pDate, ($nextDue ?: null), $eqId], 'ssi');
            } else {
                db_exec("UPDATE equipment SET last_maintenance_date=?, next_maintenance_date=? WHERE id=?", [$pDate, ($nextDue ?: null), $eqId], 'ssi');
            }
            audit_log('EQUIPMENT_MAINTENANCE_LOGGED', 'quality', $eqId, $recType);
            set_flash('success', "{$recType} record saved.");
        }
        redirect('pages/quality.php?tab=equipment');
    } elseif ($action === 'save_training') {
        require_perm('quality.create');
        $uidTarget = (int)($_POST['user_id'] ?? 0);
        $topic = trim((string)($_POST['training_topic'] ?? ''));
        $tDate = $_POST['training_date'] ?? date('Y-m-d');
        $trainer = trim((string)($_POST['trainer_name'] ?? ''));
        $score = $_POST['score_status'] ?? 'Completed';
        if ($uidTarget > 0 && $topic !== '') {
            db_insert(
                "INSERT INTO staff_training (user_id, training_topic, trainer_name, training_date, score_status) VALUES (?, ?, ?, ?, ?)",
                [$uidTarget, $topic, $trainer, $tDate, $score]
            );
            audit_log('TRAINING_RECORDED', 'quality', $uidTarget, $topic);
            set_flash('success', 'Staff training recorded.');
        }
        redirect('pages/quality.php?tab=training');
    } elseif ($action === 'save_internal_audit') {
        require_perm('quality.create');
        $area = trim((string)($_POST['area'] ?? ''));
        $findings = trim((string)($_POST['findings'] ?? ''));
        $recs = trim((string)($_POST['recommendations'] ?? ''));
        if ($area !== '' && $findings !== '') {
            $code = next_document_number('audit');
            db_insert(
                "INSERT INTO internal_audits (audit_code, audit_date, area, auditor_id, findings, recommendations, status) VALUES (?, CURDATE(), ?, ?, ?, ?, 'Open')",
                [$code, $area, (int)current_user()['id'], $findings, $recs]
            );
            audit_log('INTERNAL_AUDIT_LOGGED', 'quality', null, $code);
            set_flash('success', "Internal audit {$code} recorded.");
        }
        redirect('pages/quality.php?tab=training');
    }
}

$incidents = db_fetch_all("SELECT i.*, u.full_name AS reporter_name FROM incidents i LEFT JOIN users u ON u.id = i.reported_by ORDER BY i.id DESC LIMIT 40");
$reactions = db_fetch_all("SELECT dr.*, d.donation_code, dnr.donor_code, dnr.full_name FROM donor_reactions dr INNER JOIN donations d ON d.id = dr.donation_id INNER JOIN donors dnr ON dnr.id = dr.donor_id ORDER BY dr.id DESC LIMIT 40");
$capas = db_fetch_all("SELECT qa.*, u.full_name AS owner_name FROM quality_actions qa LEFT JOIN users u ON u.id = qa.owner_user_id ORDER BY qa.id DESC LIMIT 40");
$sops = db_fetch_all("SELECT * FROM sop_documents ORDER BY id DESC");
$equipments = db_fetch_all("SELECT e.*, sl.location_code FROM equipment e LEFT JOIN storage_locations sl ON sl.id = e.storage_location_id WHERE e.is_deleted = 0 ORDER BY e.id ASC");
$maintLogs = db_fetch_all("SELECT em.*, eq.equipment_code, eq.name AS equip_name FROM equipment_maintenance em INNER JOIN equipment eq ON eq.id = em.equipment_id ORDER BY em.id DESC LIMIT 25");
$trainings = db_fetch_all("SELECT st.*, u.full_name FROM staff_training st INNER JOIN users u ON u.id = st.user_id ORDER BY st.id DESC LIMIT 25");
$internalAudits = db_fetch_all("SELECT ia.*, u.full_name AS auditor_name FROM internal_audits ia LEFT JOIN users u ON u.id = ia.auditor_id ORDER BY ia.id DESC LIMIT 20");

$page_title = 'Quality Control, Incidents & Compliance';
$page_subtitle = 'SOP registry, equipment calibration, donor reactions, incident investigation, CAPA, and training';
$breadcrumbs = [['label' => 'Quality & Compliance'], ['label' => 'QC & Incidents']];
include __DIR__ . '/../includes/layout_start.php';
?>

<ul class="nav nav-tabs mb-3 flex-wrap">
    <li class="nav-item"><a class="nav-link <?= $tab === 'incidents' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=incidents')) ?>">Incidents (<?= count($incidents) ?>)</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'reactions' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=reactions')) ?>">Donor Reactions</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'capa' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=capa')) ?>">CAPA &amp; Nonconformance</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'sops' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=sops')) ?>">SOP Registry</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'equipment' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=equipment')) ?>">Equipment &amp; Calibration</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'training' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/quality.php?tab=training')) ?>">Internal Audits &amp; Training</a></li>
</ul>

<?php if ($tab === 'incidents'): ?>
<div class="row g-3">
    <?php if (has_perm('quality.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Report Quality Incident</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_incident">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Category *</label>
                    <select name="category" class="form-select form-select-sm">
                        <?php foreach ($incCategories as $ic): ?>
                        <option value="<?= e($ic['item_label']) ?>"><?= e($ic['item_label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">Related Donor / Unit / Ref</label><input type="text" name="related_ref" class="form-control form-control-sm" placeholder="BB-26-... or DNR-..."></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Description *</label><textarea name="description" class="form-control form-control-sm" rows="2" required></textarea></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Immediate Action Taken</label><textarea name="immediate_action" class="form-control form-control-sm" rows="2"></textarea></div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Assign Investigator</label>
                    <select name="responsible_user_id" class="form-select form-select-sm">
                        <option value="">-- Unassigned --</option>
                        <?php foreach ($staffUsers as $su): ?><option value="<?= (int)$su['id'] ?>"><?= e($su['full_name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Submit Incident</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('quality.create') ? '8' : '12' ?>">
        <div class="bbms-card p-3">
            <?php if (empty($incidents)): ?>
                <p class="text-muted small mb-0">No incidents reported.</p>
            <?php else: foreach ($incidents as $inc): ?>
                <div class="border rounded p-3 mb-2">
                    <div class="d-flex justify-content-between align-items-start">
                        <div><strong><?= e($inc['incident_code']) ?></strong> &bull; <span class="badge bg-light text-dark border"><?= e($inc['category']) ?></span> <?= $inc['related_ref'] ? '<code>' . e($inc['related_ref']) . '</code>' : '' ?></div>
                        <?= status_badge($inc['status']) ?>
                    </div>
                    <p class="small mb-1 mt-1"><?= e($inc['description']) ?></p>
                    <?php if ($inc['immediate_action']): ?><div class="small text-muted"><strong>Immediate:</strong> <?= e($inc['immediate_action']) ?></div><?php endif; ?>
                    <?php if ($inc['status'] !== 'Closed' && has_perm('quality.approve')): ?>
                    <form method="post" class="row g-2 mt-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="update_incident">
                        <input type="hidden" name="incident_id" value="<?= (int)$inc['id'] ?>">
                        <div class="col-md-4"><input type="text" name="investigation" class="form-control form-control-sm" placeholder="Investigation notes" value="<?= e($inc['investigation']) ?>"></div>
                        <div class="col-md-4"><input type="text" name="corrective_action" class="form-control form-control-sm" placeholder="Corrective action" value="<?= e($inc['corrective_action']) ?>"></div>
                        <div class="col-md-2">
                            <select name="status" class="form-select form-select-sm">
                                <?php foreach (['Open','Investigating','Action Pending','Closed'] as $st): ?><option value="<?= $st ?>" <?= $inc['status'] === $st ? 'selected' : '' ?>><?= $st ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2"><button type="submit" class="btn btn-sm btn-dark w-100">Update</button></div>
                    </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>
</div>

<?php elseif ($tab === 'reactions'): ?>
<div class="bbms-card">
    <div class="bbms-card-header"><span>Donor Reaction Monitoring &amp; Escalation</span></div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead><tr><th>Reaction #</th><th>Donation &amp; Donor</th><th>Severity</th><th>Symptoms &amp; Intervention</th><th>Escalation</th></tr></thead>
            <tbody>
            <?php if (empty($reactions)): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">No donor reactions recorded yet.</td></tr>
            <?php else: foreach ($reactions as $rc): ?>
                <tr>
                    <td><code><?= e($rc['reaction_code']) ?></code><div class="text-muted"><?= format_datetime($rc['reaction_time']) ?></div></td>
                    <td><?= e($rc['donation_code']) ?><div class="text-muted"><?= e($rc['donor_code']) ?> &mdash; <?= e($rc['full_name']) ?></div></td>
                    <td><?= status_badge($rc['severity'] === 'No reaction' ? 'Normal' : ($rc['severity'] === 'Severe reaction' ? 'Critical' : 'Urgent')) ?> <?= e($rc['severity']) ?></td>
                    <td><?= e($rc['symptoms'] ?: 'None') ?><div class="text-muted"><?= e($rc['intervention']) ?></div></td>
                    <td>
                        <?php if ($rc['escalated_incident_id']): ?>
                            <span class="badge bg-info-subtle text-info">Escalated (Incident #<?= (int)$rc['escalated_incident_id'] ?>)</span>
                        <?php elseif ($rc['severity'] !== 'No reaction' && has_perm('quality.create')): ?>
                            <form method="post">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="escalate_reaction">
                                <input type="hidden" name="reaction_id" value="<?= (int)$rc['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Escalate to Incident</button>
                            </form>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php elseif ($tab === 'capa'): ?>
<div class="row g-3">
    <?php if (has_perm('quality.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Create CAPA / Nonconformance</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_capa">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Type</label>
                    <select name="action_type" class="form-select form-select-sm">
                        <option value="Corrective Action">Corrective Action</option>
                        <option value="Preventive Action">Preventive Action</option>
                        <option value="Nonconformance">Nonconformance</option>
                    </select>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">Title *</label><input type="text" name="title" class="form-control form-control-sm" required></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Description *</label><textarea name="description" class="form-control form-control-sm" rows="2" required></textarea></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Root Cause</label><input type="text" name="root_cause" class="form-control form-control-sm"></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Action Plan</label><input type="text" name="action_plan" class="form-control form-control-sm"></div>
                <div class="row g-2 mb-3">
                    <div class="col-6"><label class="form-label small fw-semibold">Owner</label><select name="owner_user_id" class="form-select form-select-sm"><?php foreach ($staffUsers as $su): ?><option value="<?= (int)$su['id'] ?>"><?= e($su['full_name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Due Date</label><input type="date" name="due_date" class="form-control form-control-sm"></div>
                </div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Create CAPA</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('quality.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>CAPA &amp; Nonconformance Register</span></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead><tr><th>Code</th><th>Type &amp; Title</th><th>Owner / Due</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($capas)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No CAPA records.</td></tr>
                    <?php else: foreach ($capas as $cp): ?>
                        <tr>
                            <td><code><?= e($cp['action_code']) ?></code></td>
                            <td><strong><?= e($cp['title']) ?></strong><div class="text-muted"><?= e($cp['action_type']) ?> &bull; <?= e($cp['description']) ?></div></td>
                            <td><?= e($cp['owner_name']) ?><div class="text-muted">Due: <?= format_date($cp['due_date']) ?></div></td>
                            <td><?= status_badge($cp['status']) ?></td>
                            <td>
                                <?php if ($cp['status'] !== 'Closed' && has_perm('quality.approve')): ?>
                                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="close_capa"><input type="hidden" name="capa_id" value="<?= (int)$cp['id'] ?>"><button class="btn btn-sm btn-success">Verify &amp; Close</button></form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'sops'): ?>
<div class="row g-3">
    <?php if (has_perm('quality.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Register / Version SOP</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_sop">
                <div class="row g-2 mb-2">
                    <div class="col-7"><label class="form-label small fw-semibold">SOP Code *</label><input type="text" name="sop_code" class="form-control form-control-sm" required placeholder="SOP-LAB-01"></div>
                    <div class="col-5"><label class="form-label small fw-semibold">Version *</label><input type="text" name="version" class="form-control form-control-sm" value="1.0" required></div>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">SOP Title *</label><input type="text" name="title" class="form-control form-control-sm" required></div>
                <div class="mb-2"><label class="form-label small fw-semibold">Category</label><input type="text" name="category" class="form-control form-control-sm" value="Laboratory"></div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Effective Date</label><input type="date" name="effective_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Review Date</label><input type="date" name="review_date" class="form-control form-control-sm" value="<?= date('Y-m-d', strtotime('+1 year')) ?>"></div>
                </div>
                <div class="mb-3"><label class="form-label small fw-semibold">Summary</label><textarea name="summary" class="form-control form-control-sm" rows="2"></textarea></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Save SOP</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('quality.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Standard Operating Procedures (SOPs)</span></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead><tr><th>SOP Code</th><th>Title</th><th>Version</th><th>Effective / Review</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php if (empty($sops)): ?><tr><td colspan="5" class="text-center text-muted py-4">No SOP documents registered yet.</td></tr>
                    <?php else: foreach ($sops as $sp): ?>
                        <tr>
                            <td><code><?= e($sp['sop_code']) ?></code></td>
                            <td><strong><?= e($sp['title']) ?></strong><div class="text-muted"><?= e($sp['category']) ?></div></td>
                            <td>v<?= e($sp['version']) ?></td>
                            <td><?= format_date($sp['effective_date']) ?> / <?= format_date($sp['review_date']) ?></td>
                            <td><?= status_badge($sp['status']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'equipment'): ?>
<div class="row g-3">
    <?php if (has_perm('quality.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Log Calibration / Maintenance / QC</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="log_maintenance">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Equipment *</label>
                    <select name="equipment_id" class="form-select form-select-sm" required>
                        <?php foreach ($equipments as $eq): ?><option value="<?= (int)$eq['id'] ?>"><?= e($eq['equipment_code']) ?> — <?= e($eq['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Record Type</label><select name="record_type" class="form-select form-select-sm"><option value="Calibration">Calibration</option><option value="Maintenance">Maintenance</option><option value="QC Check">QC Check</option><option value="Repair">Repair</option></select></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Result</label><select name="result" class="form-select form-select-sm"><option value="Pass">Pass</option><option value="Conditional">Conditional</option><option value="Fail">Fail</option></select></div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6"><label class="form-label small fw-semibold">Performed Date</label><input type="date" name="performed_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
                    <div class="col-6"><label class="form-label small fw-semibold">Next Due Date</label><input type="date" name="next_due_date" class="form-control form-control-sm" value="<?= date('Y-m-d', strtotime('+180 days')) ?>"></div>
                </div>
                <div class="mb-2"><label class="form-label small fw-semibold">Performed By *</label><input type="text" name="performed_by" class="form-control form-control-sm" required></div>
                <div class="mb-3"><label class="form-label small fw-semibold">Summary *</label><textarea name="summary" class="form-control form-control-sm" rows="2" required></textarea></div>
                <button type="submit" class="btn btn-sm btn-blood w-100">Save Record</button>
            </form>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-lg-<?= has_perm('quality.create') ? '8' : '12' ?>">
        <div class="bbms-card mb-3">
            <div class="bbms-card-header"><span>Registered Equipment</span></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead><tr><th>Code</th><th>Equipment</th><th>Location</th><th>Next Calibration</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($equipments as $eq): ?>
                        <tr><td><code><?= e($eq['equipment_code']) ?></code></td><td><strong><?= e($eq['name']) ?></strong> (<?= e($eq['equipment_type']) ?>)</td><td><?= e($eq['location_code'] ?: 'Lab') ?></td><td><?= format_date($eq['next_calibration_date']) ?></td><td><?= status_badge($eq['status']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Maintenance &amp; Calibration History</span></div>
            <div class="table-responsive">
                <table class="table table-sm mb-0 small">
                    <thead><tr><th>Date</th><th>Equipment</th><th>Type</th><th>Result</th><th>Summary</th></tr></thead>
                    <tbody>
                    <?php if (empty($maintLogs)): ?><tr><td colspan="5" class="text-center text-muted py-3">No logs yet.</td></tr>
                    <?php else: foreach ($maintLogs as $ml): ?>
                        <tr><td><?= format_date($ml['performed_date']) ?></td><td><?= e($ml['equip_name']) ?></td><td><?= e($ml['record_type']) ?></td><td><?= status_badge($ml['result'] === 'Pass' ? 'Approved' : 'Urgent') ?> <?= e($ml['result']) ?></td><td><?= e($ml['summary']) ?></td></tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php elseif ($tab === 'training'): ?>
<div class="row g-3">
    <div class="col-lg-6">
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-2">Staff Training Records</h2>
            <?php if (has_perm('quality.create')): ?>
            <form method="post" class="row g-2 mb-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_training">
                <div class="col-md-5"><select name="user_id" class="form-select form-select-sm"><?php foreach ($staffUsers as $su): ?><option value="<?= (int)$su['id'] ?>"><?= e($su['full_name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-7"><input type="text" name="training_topic" class="form-control form-control-sm" required placeholder="Training topic"></div>
                <div class="col-md-4"><input type="date" name="training_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>"></div>
                <div class="col-md-5"><input type="text" name="trainer_name" class="form-control form-control-sm" placeholder="Trainer"></div>
                <div class="col-md-3"><button type="submit" class="btn btn-sm btn-outline-primary w-100">Add</button></div>
            </form>
            <?php endif; ?>
            <div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Staff</th><th>Topic</th><th>Date</th><th>Status</th></tr></thead><tbody>
                <?php foreach ($trainings as $tr): ?><tr><td><?= e($tr['full_name']) ?></td><td><?= e($tr['training_topic']) ?></td><td><?= format_date($tr['training_date']) ?></td><td><?= status_badge($tr['score_status']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-2">Internal Quality Audits</h2>
            <?php if (has_perm('quality.create')): ?>
            <form method="post" class="row g-2 mb-3">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_internal_audit">
                <div class="col-md-5"><input type="text" name="area" class="form-control form-control-sm" required placeholder="Audit Area (e.g. Cold Chain)"></div>
                <div class="col-md-7"><input type="text" name="findings" class="form-control form-control-sm" required placeholder="Key findings"></div>
                <div class="col-md-9"><input type="text" name="recommendations" class="form-control form-control-sm" placeholder="Recommendations"></div>
                <div class="col-md-3"><button type="submit" class="btn btn-sm btn-outline-dark w-100">Log Audit</button></div>
            </form>
            <?php endif; ?>
            <div class="table-responsive"><table class="table table-sm small mb-0"><thead><tr><th>Audit #</th><th>Area</th><th>Findings</th><th>Status</th></tr></thead><tbody>
                <?php foreach ($internalAudits as $ia): ?><tr><td><code><?= e($ia['audit_code']) ?></code></td><td><?= e($ia['area']) ?></td><td><?= e($ia['findings']) ?></td><td><?= status_badge($ia['status']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
