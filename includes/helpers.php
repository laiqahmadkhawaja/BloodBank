<?php
/**
 * Shared UI, Formatting, Pagination, Export & Inventory Ledger Helpers
 */

function e($val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bbms_center_title(): string
{
    foreach (['report_center_title', 'blood_bank_short_name', 'blood_bank_name'] as $k) {
        $v = trim((string)setting($k, ''));
        if ($v !== '') {
            return $v;
        }
    }
    return 'Blood Bank';
}

function bbms_center_address_line(): string
{
    $custom = trim((string)setting('report_footer_address', ''));
    if ($custom !== '') {
        return $custom;
    }
    $parts = [];
    $addr = trim((string)setting('blood_bank_address', ''));
    $phone = trim((string)setting('blood_bank_phone', ''));
    if ($addr !== '') {
        $parts[] = $addr;
    }
    if ($phone !== '') {
        $parts[] = 'Ph: ' . $phone;
    }
    return implode(' | ', $parts);
}

function bbms_logo_url(): string
{
    $val = trim((string)setting('blood_bank_logo_path', ''));
    if ($val === '') {
        return '';
    }
    if (preg_match('#^data:image/(png|jpeg|jpg|gif|webp|svg\+xml);base64,[A-Za-z0-9+/=\s]+$#i', $val)) {
        return preg_replace('/\s+/', '', $val);
    }
    $rel = ltrim($val, '/');
    if (str_contains($rel, '..')) {
        return '';
    }
    $full = APP_ROOT . '/' . $rel;
    if (!is_file($full)) {
        return '';
    }
    if (str_starts_with($rel, 'storage/uploads/')) {
        return url('ajax/logo.php') . '?v=' . (@filemtime($full) ?: time());
    }
    return url($rel) . '?v=' . (@filemtime($full) ?: time());
}

function bbms_display_bag_no(?string $barcode): string
{
    $b = trim((string)$barcode);
    if ($b === '' || stripos($b, 'NOBAG-') === 0) {
        return '';
    }
    return $b;
}

function bbms_format_bags_list(?string $rawList): string
{
    $rawList = trim((string)$rawList);
    if ($rawList === '') {
        return '—';
    }
    $parts = array_map('trim', explode(',', $rawList));
    $clean = [];
    foreach ($parts as $p) {
        if (preg_match('/^NOBAG-[A-Za-z0-9-]+\s*\(([^)]+)\)$/i', $p, $m)) {
            $clean[] = 'No Bag # (' . $m[1] . ')';
        } elseif (stripos($p, 'NOBAG-') === 0) {
            $clean[] = '—';
        } else {
            $clean[] = $p;
        }
    }
    return implode(', ', $clean);
}

function bbms_parse_date(?string $input, ?string $fallback = null): ?string
{
    $s = trim((string)$input);
    if ($s === '') {
        return $fallback;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $s, $m)) {
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $s : $fallback;
    }
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{2,4})$/', $s, $m)) {
        $d = (int)$m[1];
        $mo = (int)$m[2];
        $y = (int)$m[3];
        if ($y < 100) {
            $y += 2000;
        }
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
    }
    $ts = strtotime($s);
    return $ts !== false ? date('Y-m-d', $ts) : $fallback;
}

function format_date(?string $dateStr): string
{
    if (!$dateStr || $dateStr === '0000-00-00') {
        return '—';
    }
    $ts = strtotime($dateStr);
    if ($ts === false) {
        return e($dateStr);
    }
    return date((string)setting('date_format', 'd/m/Y'), $ts);
}

function format_datetime(?string $dtStr): string
{
    if (!$dtStr || $dtStr === '0000-00-00 00:00:00') {
        return '—';
    }
    $ts = strtotime($dtStr);
    if ($ts === false) {
        return e($dtStr);
    }
    return date((string)setting('datetime_format', 'd/m/Y h:i A'), $ts);
}

function format_money($amount): string
{
    $cur = (string)setting('currency_symbol', 'PKR');
    return $cur . ' ' . number_format((float)$amount, 2);
}

function calculate_age(?string $dob): ?int
{
    if (!$dob) {
        return null;
    }
    try {
        $d = new DateTime($dob);
        $now = new DateTime();
        return (int)$now->diff($d)->y;
    } catch (Throwable $e) {
        return null;
    }
}

function format_blood_group(?string $bg, ?string $mode = null): string
{
    $bg = trim((string)$bg);
    if ($bg === '') {
        return 'Unknown';
    }
    if (strcasecmp($bg, 'FFP') === 0) {
        return 'FFP';
    }
    $fmt = $mode ?? (string)setting('blood_group_display_format', 've');
    if ($fmt === 'symbol') {
        return $bg;
    }
    $isPos = str_ends_with($bg, '+');
    $isNeg = str_ends_with($bg, '-');
    if (!$isPos && !$isNeg) {
        return $bg;
    }
    $abo = rtrim($bg, '+-');
    if ($fmt === 'pos_neg') {
        return $abo . ($isPos ? ' Pos' : ' Neg');
    }
    return $abo . ($isPos ? ' +ve' : ' -ve');
}

function blood_group_badge(?string $bg): string
{
    if (!$bg) {
        return '<span class="badge bg-secondary-subtle text-secondary border">Unknown</span>';
    }
    if (strcasecmp(trim($bg), 'FFP') === 0) {
        return '<span class="badge bg-info-subtle text-info-emphasis border border-info-subtle fw-bold px-2 py-1 text-nowrap">FFP</span>';
    }
    $isNeg = str_ends_with($bg, '-');
    $cls = $isNeg ? 'bg-danger text-white' : 'bg-danger-subtle text-danger border border-danger-subtle';
    return '<span class="badge ' . $cls . ' fw-bold px-2 py-1 text-nowrap">' . e(format_blood_group($bg)) . '</span>';
}

function status_badge(?string $status): string
{
    $s = (string)$status;
    $map = [
        'Active' => 'success',
        'Eligible' => 'success',
        'Available' => 'success',
        'Approved' => 'success',
        'Confirmed' => 'success',
        'Non-Reactive' => 'success',
        'Compatible' => 'success',
        'Fulfilled' => 'success',
        'Paid' => 'success',
        'Completed' => 'success',
        'Normal' => 'success',
        'Operational' => 'success',
        'Resolved' => 'success',
        'Closed' => 'success',
        'Collected' => 'success',
        'Screening Approved' => 'success',
        'Approved for Re-entry' => 'success',
        'Issued' => 'primary',
        'Reserved' => 'info',
        'Partially Fulfilled' => 'info',
        'Partially Paid' => 'info',
        'In Progress' => 'info',
        'Collection In Progress' => 'info',
        'Processing' => 'info',
        'Preliminary' => 'info',
        'Separated' => 'info',
        'Pending' => 'warning',
        'Pending Screening' => 'warning',
        'Screening Pending' => 'warning',
        'Testing Pending' => 'warning',
        'Pending Approval' => 'warning',
        'Quarantine' => 'warning',
        'Quarantined' => 'warning',
        'Returned Pending Inspection' => 'warning',
        'Discard Pending' => 'warning',
        'Repeat Required' => 'warning',
        'Temporarily Deferred' => 'warning',
        'Deferred' => 'warning',
        'Unpaid' => 'warning',
        'Urgent' => 'warning',
        'Reactive' => 'danger',
        'Incompatible' => 'danger',
        'Discrepancy' => 'danger',
        'Rejected' => 'danger',
        'Expired' => 'danger',
        'Discarded' => 'danger',
        'Permanently Deferred' => 'danger',
        'Emergency' => 'danger',
        'Critical' => 'danger',
        'Excursion' => 'danger',
        'Out of Range' => 'danger',
        'Invalid' => 'danger',
        'Blocked' => 'danger',
        'Collection Failed' => 'danger',
        'Cancelled' => 'secondary',
        'Voided' => 'secondary',
        'Released' => 'secondary',
        'Draft' => 'secondary',
        'Inactive' => 'secondary',
    ];
    $color = $map[$s] ?? 'secondary';
    return '<span class="badge bg-' . $color . '-subtle text-' . $color . ' border border-' . $color . '-subtle">' . e($s) . '</span>';
}

function priority_badge(?string $priority): string
{
    $p = (string)$priority;
    $cls = match ($p) {
        'Emergency' => 'bg-danger text-white',
        'Urgent' => 'bg-warning text-dark',
        default => 'bg-secondary-subtle text-secondary border',
    };
    return '<span class="badge ' . $cls . '">' . e($p) . '</span>';
}

function paginate_params(int $totalRows, int $perPage = 20): array
{
    $page = max(1, (int)($_GET['page'] ?? 1));
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;
    return [
        'total' => $totalRows,
        'per_page' => $perPage,
        'page' => $page,
        'total_pages' => $totalPages,
        'offset' => $offset,
    ];
}

function render_pagination(array $pg, string $basePath): string
{
    if ($pg['total_pages'] <= 1) {
        return '';
    }
    $query = $_GET;
    $html = '<nav aria-label="Pagination" class="mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2">';
    $html .= '<small class="text-muted">Showing page ' . $pg['page'] . ' of ' . $pg['total_pages'] . ' (' . $pg['total'] . ' records)</small>';
    $html .= '<ul class="pagination pagination-sm mb-0">';

    $buildUrl = function (int $p) use ($basePath, $query): string {
        $query['page'] = $p;
        return url($basePath) . '?' . http_build_query($query);
    };

    $prevDisabled = $pg['page'] <= 1 ? ' disabled' : '';
    $html .= '<li class="page-item' . $prevDisabled . '"><a class="page-link" href="' . e($buildUrl(max(1, $pg['page'] - 1))) . '">&laquo;</a></li>';

    $start = max(1, $pg['page'] - 2);
    $end = min($pg['total_pages'], $pg['page'] + 2);
    for ($i = $start; $i <= $end; $i++) {
        $active = $i === $pg['page'] ? ' active' : '';
        $html .= '<li class="page-item' . $active . '"><a class="page-link" href="' . e($buildUrl($i)) . '">' . $i . '</a></li>';
    }

    $nextDisabled = $pg['page'] >= $pg['total_pages'] ? ' disabled' : '';
    $html .= '<li class="page-item' . $nextDisabled . '"><a class="page-link" href="' . e($buildUrl(min($pg['total_pages'], $pg['page'] + 1))) . '">&raquo;</a></li>';
    $html .= '</ul></nav>';
    return $html;
}

function stream_csv(string $filename, array $headers, array $rows, string $auditModule = 'reports'): void
{
    audit_log('EXPORT_CSV', $auditModule, null, $filename, null, ['row_count' => count($rows)]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    // UTF-8 BOM for Excel compatibility
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

/**
 * Mandatory Inventory Movement Ledger Writer
 */
function record_inventory_movement(array $data): int
{
    $movCode = next_document_number('movement');
    $uid = !empty($data['user_id']) ? (int)$data['user_id'] : ((int)($_SESSION['user_id'] ?? 0) ?: null);
    $approvedBy = !empty($data['approved_by']) ? (int)$data['approved_by'] : null;
    $fromLoc = !empty($data['from_location_id']) ? (int)$data['from_location_id'] : null;
    $toLoc = !empty($data['to_location_id']) ? (int)$data['to_location_id'] : null;
    $refId = !empty($data['reference_id']) ? (int)$data['reference_id'] : null;
    $qty = (int)($data['quantity'] ?? 1);

    return db_insert(
        "INSERT INTO inventory_movements
         (movement_code, blood_unit_id, from_status, to_status, from_location_id, to_location_id, transaction_type, quantity, transaction_at, user_id, approved_by, reference_type, reference_id, reference_code, reason)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?)",
        [
            $movCode,
            (int)$data['blood_unit_id'],
            $data['from_status'] ?? null,
            $data['to_status'],
            $fromLoc,
            $toLoc,
            $data['transaction_type'],
            $qty,
            $uid,
            $approvedBy,
            $data['reference_type'] ?? null,
            $refId,
            $data['reference_code'] ?? null,
            $data['reason'] ?? null,
        ]
    );
}

function get_blood_groups(): array
{
    $rows = get_lookups('blood_group');
    return array_column($rows, 'item_code');
}

function get_compatible_donor_groups(string $recipientGroup): array
{
    $rows = get_lookups('blood_group');
    foreach ($rows as $r) {
        if ($r['item_code'] === $recipientGroup) {
            return $r['meta']['compatible_donor_groups'] ?? [$recipientGroup];
        }
    }
    return [$recipientGroup];
}
