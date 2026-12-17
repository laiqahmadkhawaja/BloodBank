<?php
/**
 * Core Bootstrap (Zero Output Before Headers/Redirects)
 */
require_once __DIR__ . '/../config/database.php';

// Initialize secure session once
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') == 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);
    session_name('BBMS_SESSID');
    session_start();
}

/**
 * Load all dynamic system settings into a request cache
 */
function load_settings(bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }
    $cache = [];
    try {
        $rows = db_fetch_all("SELECT setting_key, setting_value, value_type FROM system_settings WHERE is_deleted = 0");
        foreach ($rows as $r) {
            $val = $r['setting_value'];
            if ($r['value_type'] === 'int') {
                $val = (int)$val;
            } elseif ($r['value_type'] === 'float') {
                $val = (float)$val;
            } elseif ($r['value_type'] === 'bool') {
                $val = ($val === '1' || $val === 'true');
            } elseif ($r['value_type'] === 'json') {
                $val = json_decode((string)$val, true) ?: [];
            }
            $cache[$r['setting_key']] = $val;
        }
    } catch (Throwable $e) {
        error_log('[BBMS Settings Load] ' . $e->getMessage());
    }
    return $cache;
}

function setting(string $key, $default = null)
{
    $all = load_settings();
    return array_key_exists($key, $all) ? $all[$key] : $default;
}

// Apply configured timezone
$tz = (string)setting('timezone', 'Asia/Karachi');
if ($tz !== '') {
    @date_default_timezone_set($tz);
}

// Enforce session idle timeout
$timeoutMinutes = max(5, (int)setting('session_timeout_minutes', 45));
if (!empty($_SESSION['user_id'])) {
    $lastActivity = (int)($_SESSION['last_activity'] ?? time());
    if ((time() - $lastActivity) > ($timeoutMinutes * 60)) {
        $_SESSION = [];
        session_destroy();
        session_start();
        $_SESSION['flash'][] = ['type' => 'warning', 'message' => 'Your session expired due to inactivity. Please sign in again.'];
    } else {
        $_SESSION['last_activity'] = time();
    }
}

/**
 * URL Builder & Safe Redirect
 */
function url(string $path = ''): string
{
    $path = ltrim($path, '/');
    return BASE_URL . ($path !== '' ? '/' . $path : '/');
}

function redirect(string $path): void
{
    if (headers_sent($file, $line)) {
        error_log("[BBMS Redirect Error] Headers already sent at {$file}:{$line}");
        exit;
    }
    $target = preg_match('#^https?://#i', $path) ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

/**
 * Flash Toast Notifications
 */
function set_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function pull_flashes(): array
{
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flashes;
}

/**
 * CSRF Protection & Double-Submit Guard
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf(): void
{
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals(csrf_token(), $token)) {
        if (defined('IS_AJAX_REQUEST') && IS_AJAX_REQUEST) {
            json_response(['ok' => false, 'error' => 'Invalid or expired security token. Please refresh and try again.'], 403);
        }
        set_flash('danger', 'Invalid or expired security token. Please submit the form again.');
        $ref = $_SERVER['HTTP_REFERER'] ?? url('index.php');
        header('Location: ' . $ref);
        exit;
    }
}

function issue_submission_token(string $formKey): string
{
    $token = bin2hex(random_bytes(16));
    $_SESSION['sub_tokens'][$formKey][$token] = time();
    // Keep only latest 10 tokens per form
    if (count($_SESSION['sub_tokens'][$formKey]) > 10) {
        array_shift($_SESSION['sub_tokens'][$formKey]);
    }
    return $token;
}

function consume_submission_token(string $formKey, ?string $token): bool
{
    if (!$token || empty($_SESSION['sub_tokens'][$formKey][$token])) {
        return false;
    }
    unset($_SESSION['sub_tokens'][$formKey][$token]);
    return true;
}

/**
 * Dynamic Lookup Items Loader
 */
function get_lookups(string $group, bool $onlyActive = true): array
{
    $sql = "SELECT * FROM dynamic_lookup_items WHERE lookup_group = ? AND is_deleted = 0";
    if ($onlyActive) {
        $sql .= " AND is_active = 1";
    }
    $sql .= " ORDER BY sort_order ASC, item_label ASC";
    $rows = db_fetch_all($sql, [$group]);
    foreach ($rows as &$row) {
        $row['meta'] = $row['meta_json'] ? (json_decode($row['meta_json'], true) ?: []) : [];
    }
    unset($row);
    if ($group === 'blood_group') {
        $orderMap = ['A+' => 1, 'B+' => 2, 'O+' => 3, 'AB+' => 4, 'A-' => 5, 'B-' => 6, 'O-' => 7, 'AB-' => 8];
        usort($rows, static function (array $a, array $b) use ($orderMap): int {
            $oa = $orderMap[$a['item_code']] ?? (99 + (int)$a['sort_order']);
            $ob = $orderMap[$b['item_code']] ?? (99 + (int)$b['sort_order']);
            return $oa <=> $ob;
        });
    }
    return $rows;
}

function bbms_doc_seq_target(string $docType): ?array
{
    static $map = [
        'donor'       => ['donors', ['donor_code']],
        'donation'    => ['donations', ['donation_code']],
        'blood_bag'   => ['blood_units', ['unit_code', 'barcode']],
        'patient'     => ['patients', ['patient_code']],
        'hospital'    => ['hospitals', ['hospital_code']],
        'request'     => ['blood_requests', ['request_code']],
        'crossmatch'  => ['crossmatch_records', ['crossmatch_code']],
        'reservation' => ['blood_reservations', ['reservation_code']],
        'issue'       => ['blood_issues', ['issue_code']],
        'voucher'     => ['blood_issues', ['voucher_number']],
        'return'      => ['blood_returns', ['return_code']],
        'discard'     => ['blood_discards', ['discard_code']],
        'reaction'    => ['donor_reactions', ['reaction_code']],
        'processing'  => ['component_processing', ['process_code']],
        'movement'    => ['inventory_movements', ['movement_code']],
        'temp_alert'  => ['temperature_alerts', ['alert_code']],
        'incident'    => ['incidents', ['incident_code']],
        'capa'        => ['quality_actions', ['action_code']],
        'audit'       => ['internal_audits', ['audit_code']],
        'equipment'   => ['equipment', ['equipment_code']],
        'invoice'     => ['invoices', ['invoice_number']],
        'receipt'     => ['payments', ['receipt_number']],
        'expense'     => ['expenses', ['expense_code']],
        'certificate' => ['donor_certificates', ['certificate_number']],
    ];
    return $map[$docType] ?? null;
}

function bbms_compute_next_seq(array $seq, string $docType): array
{
    $yearNow = date($seq['year_format']);
    $nextSeq = ($seq['current_year'] === $yearNow) ? ((int)$seq['last_seq'] + 1) : 1;
    $target = bbms_doc_seq_target($docType);

    if ($target) {
        [$tbl, $cols] = $target;
        $likePat = $seq['prefix'] . '-' . $yearNow . '-%';
        $safeStem = preg_replace('/[^A-Za-z0-9_-]/', '', $seq['prefix'] . '-' . $yearNow . '-');
        foreach ($cols as $col) {
            $maxVal = (int)db_fetch_val(
                "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(`{$col}`, '-', -1) AS UNSIGNED)), 0)
                 FROM `{$tbl}`
                 WHERE `{$col}` LIKE ? AND `{$col}` REGEXP ?",
                [$likePat, '^' . $safeStem . '[0-9]+$']
            );
            if ($maxVal >= $nextSeq) {
                $nextSeq = $maxVal + 1;
            }
        }
        // Extra collision-proof loop in case of non-numeric suffixes or race/custom entries
        $guard = 0;
        while ($guard < 50) {
            $candidate = $seq['prefix'] . '-' . $yearNow . '-' . str_pad((string)$nextSeq, (int)$seq['pad_length'], '0', STR_PAD_LEFT);
            $checks = implode(' OR ', array_map(fn($c) => "`{$c}` = ?", $cols));
            $params = array_fill(0, count($cols), $candidate);
            $exists = db_fetch_val("SELECT 1 FROM `{$tbl}` WHERE {$checks} LIMIT 1", $params);
            if (!$exists) {
                break;
            }
            $nextSeq++;
            $guard++;
        }
    }

    $code = $seq['prefix'] . '-' . $yearNow . '-' . str_pad((string)$nextSeq, (int)$seq['pad_length'], '0', STR_PAD_LEFT);
    return [$yearNow, $nextSeq, $code];
}

function preview_next_document_number(string $docType): string
{
    $seq = db_fetch_one("SELECT * FROM document_sequences WHERE doc_type = ?", [$docType]);
    if (!$seq) {
        return strtoupper($docType) . '-' . date('y') . '-000001';
    }
    [, , $code] = bbms_compute_next_seq($seq, $docType);
    return $code;
}

/**
 * Atomic Document Sequence Number Generator (Transaction-Safe & Collision-Proof)
 * Must be called inside a DB transaction or standalone (auto-wraps if not in tx).
 */
function next_document_number(string $docType): string
{
    $conn = db();
    $inTx = false;
    // Detect if caller already started a transaction via helper flag
    if (empty($GLOBALS['__bbms_in_tx'])) {
        $conn->begin_transaction();
        $inTx = true;
    }

    try {
        $seq = db_fetch_one("SELECT * FROM document_sequences WHERE doc_type = ? FOR UPDATE", [$docType]);
        if (!$seq) {
            throw new RuntimeException("Unknown document sequence type: {$docType}");
        }
        [$yearNow, $nextSeq, $code] = bbms_compute_next_seq($seq, $docType);

        db_exec(
            "UPDATE document_sequences SET current_year = ?, last_seq = ? WHERE id = ?",
            [$yearNow, $nextSeq, (int)$seq['id']],
            'sii'
        );

        if ($inTx) {
            $conn->commit();
        }
        return $code;
    } catch (Throwable $e) {
        if ($inTx) {
            $conn->rollback();
        }
        throw $e;
    }
}

/**
 * Immutable Operational & Security Audit Logger
 */
function audit_log(string $action, string $module, $recordId = null, ?string $recordRef = null, $oldValues = null, $newValues = null, ?string $reason = null): void
{
    try {
        $uid = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $uname = $_SESSION['username'] ?? 'system';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250);
        $oldJson = $oldValues !== null ? (is_string($oldValues) ? $oldValues : json_encode($oldValues, JSON_UNESCAPED_UNICODE)) : null;
        $newJson = $newValues !== null ? (is_string($newValues) ? $newValues : json_encode($newValues, JSON_UNESCAPED_UNICODE)) : null;
        $recIdStr = $recordId !== null ? (string)$recordId : null;

        db_insert(
            "INSERT INTO audit_logs (user_id, username, action, module, record_id, record_ref, old_values, new_values, reason, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$uid, $uname, $action, $module, $recIdStr, $recordRef, $oldJson, $newJson, $reason, $ip, $ua]
        );
    } catch (Throwable $e) {
        error_log('[BBMS Audit Error] ' . $e->getMessage());
    }
}

function json_response(array $payload, int $statusCode = 200): void
{
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/helpers.php';

// Simple Mode (default for everyday users) vs Full ERP Mode toggle (Admin / Super Admin only)
if (isset($_GET['ui_mode']) && in_array($_GET['ui_mode'], ['simple', 'full'], true)) {
    $_SESSION['ui_mode'] = ($_GET['ui_mode'] === 'full' && can_use_full_mode()) ? 'full' : 'simple';
}
function is_simple_mode(): bool
{
    if (!can_use_full_mode()) {
        return true;
    }
    return ($_SESSION['ui_mode'] ?? 'simple') === 'simple';
}

