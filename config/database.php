<?php
/**
 * Procedural MySQLi Database Layer with Prepared Statements & Transactions
 */
require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

function db(): mysqli
{
    static $conn = null;
    if ($conn instanceof mysqli) {
        return $conn;
    }

    try {
        $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
        $conn->set_charset('utf8mb4');
        return $conn;
    } catch (Throwable $e) {
        error_log('[BBMS DB Connect Error] ' . $e->getMessage());
        http_response_code(500);
        if (defined('IS_AJAX_REQUEST') && IS_AJAX_REQUEST) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Database service temporarily unavailable.']);
            exit;
        }
        echo '<!DOCTYPE html><html><head><title>System Unavailable</title></head><body style="font-family:sans-serif;padding:40px;"><h2>System Temporarily Unavailable</h2><p>Unable to connect to the database. Please contact the system administrator.</p></body></html>';
        exit;
    }
}

function db_infer_types(array $params): string
{
    $types = '';
    foreach ($params as $p) {
        if (is_int($p)) {
            $types .= 'i';
        } elseif (is_float($p)) {
            $types .= 'd';
        } else {
            $types .= 's';
        }
    }
    return $types;
}

function db_prepare_exec(string $sql, array $params = [], string $types = ''): mysqli_stmt
{
    $conn = db();
    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        if ($types === '') {
            $types = db_infer_types($params);
        }
        $refs = [];
        foreach ($params as $k => $v) {
            $refs[$k] = &$params[$k];
        }
        array_unshift($refs, $types);
        call_user_func_array([$stmt, 'bind_param'], $refs);
    }
    $stmt->execute();
    return $stmt;
}

function db_fetch_all(string $sql, array $params = [], string $types = ''): array
{
    $stmt = db_prepare_exec($sql, $params, $types);
    $res = $stmt->get_result();
    $rows = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
    $stmt->close();
    return $rows;
}

function db_fetch_one(string $sql, array $params = [], string $types = ''): ?array
{
    $stmt = db_prepare_exec($sql, $params, $types);
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

function db_fetch_val(string $sql, array $params = [], string $types = '')
{
    $row = db_fetch_one($sql, $params, $types);
    if (!$row) {
        return null;
    }
    return reset($row);
}

function db_insert(string $sql, array $params = [], string $types = ''): int
{
    $stmt = db_prepare_exec($sql, $params, $types);
    $id = (int)$stmt->insert_id;
    $stmt->close();
    return $id;
}

function db_exec(string $sql, array $params = [], string $types = ''): int
{
    $stmt = db_prepare_exec($sql, $params, $types);
    $affected = (int)$stmt->affected_rows;
    $stmt->close();
    return $affected;
}

function db_begin(): void
{
    db()->begin_transaction();
    $GLOBALS['__bbms_in_tx'] = true;
}

function db_commit(): void
{
    db()->commit();
    $GLOBALS['__bbms_in_tx'] = false;
}

function db_rollback(): void
{
    $GLOBALS['__bbms_in_tx'] = false;
    try {
        db()->rollback();
    } catch (Throwable $e) {
        error_log('[BBMS Rollback Warning] ' . $e->getMessage());
    }
}
