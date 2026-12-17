<?php
/**
 * Database Backup & Recovery Library (Protected Directory + SHA-256 Integrity Verification)
 */

function bbms_resolve_backup_dir(): string
{
    $cfg = trim((string)setting('backup_directory', 'storage/backups'));
    if ($cfg === '') {
        $cfg = 'storage/backups';
    }
    $isAbs = (preg_match('/^[A-Za-z]:[\\\\\\/]/', $cfg) === 1) || str_starts_with($cfg, '/');
    $dir = $isAbs ? $cfg : (APP_ROOT . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $cfg));
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return rtrim($dir, '/\\');
}

function bbms_dump_database_to_file(string $filePath): array
{
    $conn = db();
    $fh = fopen($filePath, 'wb');
    if (!$fh) {
        throw new RuntimeException('Unable to open backup file for writing.');
    }

    try {
        fwrite($fh, "-- Blood Bank Management System SQL Backup\n");
        fwrite($fh, "-- Generated: " . date('c') . "\n");
        fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

        $tablesRes = $conn->query("SHOW TABLES");
        $tables = [];
        while ($row = $tablesRes->fetch_row()) {
            $tables[] = $row[0];
        }

        foreach ($tables as $tbl) {
            $createRes = $conn->query("SHOW CREATE TABLE `{$tbl}`");
            $createRow = $createRes->fetch_assoc();
            fwrite($fh, "DROP TABLE IF EXISTS `{$tbl}`;\n");
            fwrite($fh, $createRow['Create Table'] . ";\n\n");

            $dataRes = $conn->query("SELECT * FROM `{$tbl}`");
            while ($dRow = $dataRes->fetch_assoc()) {
                $cols = array_map(fn($c) => "`{$c}`", array_keys($dRow));
                $vals = array_map(function ($v) use ($conn) {
                    if ($v === null) return 'NULL';
                    return "'" . $conn->real_escape_string((string)$v) . "'";
                }, array_values($dRow));
                fwrite($fh, "INSERT INTO `{$tbl}` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");
            }
            fwrite($fh, "\n");
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
        fclose($fh);

        return [
            'file_path' => $filePath,
            'file_size' => (int)filesize($filePath),
            'sha256_hash' => hash_file('sha256', $filePath),
        ];
    } catch (Throwable $e) {
        if (is_resource($fh)) {
            fclose($fh);
        }
        @unlink($filePath);
        throw $e;
    }
}

function bbms_import_sql_file(string $filePath): int
{
    if (!is_file($filePath)) {
        throw new RuntimeException('SQL file not found: ' . basename($filePath));
    }
    $fh = fopen($filePath, 'rb');
    if (!$fh) {
        throw new RuntimeException('Unable to open SQL file.');
    }

    $conn = db();
    $executedStatements = 0;
    $flushBatch = static function (string $batch) use ($conn): void {
        if (trim($batch) === '') {
            return;
        }
        if (!$conn->multi_query($batch)) {
            throw new RuntimeException('SQL error: ' . $conn->error);
        }
        do {
            if ($res = $conn->store_result()) {
                $res->free();
            }
            if ($conn->errno) {
                throw new RuntimeException('SQL error: ' . $conn->error);
            }
        } while ($conn->more_results() && $conn->next_result());
        if ($conn->errno) {
            throw new RuntimeException('SQL error: ' . $conn->error);
        }
    };

    try {
        $stmt = '';
        $batch = '';
        $hasData = false;
        while (($line = fgets($fh)) !== false) {
            $trimmed = trim($line);
            if ($trimmed !== '') {
                $hasData = true;
            }
            if ($stmt === '' && ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#'))) {
                continue;
            }
            $stmt .= $line;
            if (str_ends_with(rtrim($line), ';')) {
                $batch .= $stmt;
                $stmt = '';
                $executedStatements++;
                if (strlen($batch) >= 200000) {
                    $flushBatch($batch);
                    $batch = '';
                }
            }
        }
        if (!$hasData) {
            throw new RuntimeException('SQL file is empty.');
        }
        $batch .= $stmt;
        $flushBatch($batch);
    } finally {
        fclose($fh);
    }
    return $executedStatements;
}

function bbms_create_backup(string $backupType = 'Manual', string $notes = ''): array
{
    $dir = bbms_resolve_backup_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException("Backup directory is not writable: {$dir}");
    }

    $filename = 'bbms_backup_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.sql';
    $filePath = $dir . DIRECTORY_SEPARATOR . $filename;

    $dump = bbms_dump_database_to_file($filePath);
    $size = $dump['file_size'];
    $hash = $dump['sha256_hash'];
    $uid = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;

    $bid = db_insert(
        "INSERT INTO backup_history (filename, file_path, file_size, sha256_hash, backup_type, status, notes, created_by) VALUES (?, ?, ?, ?, ?, 'Completed', ?, ?)",
        [$filename, $filePath, $size, $hash, $backupType, $notes, $uid]
    );
    audit_log('DATABASE_BACKUP_CREATED', 'backup', $bid, $filename, null, ['size' => $size, 'sha256' => $hash, 'type' => $backupType]);

    return ['id' => $bid, 'filename' => $filename, 'file_path' => $filePath, 'file_size' => $size, 'sha256_hash' => $hash];
}

function bbms_verify_backup(int $backupId): array
{
    $rec = db_fetch_one("SELECT * FROM backup_history WHERE id = ?", [$backupId], 'i');
    if (!$rec || !is_file($rec['file_path'])) {
        return ['ok' => false, 'error' => 'Backup file not found on disk.'];
    }
    $actualHash = hash_file('sha256', $rec['file_path']);
    $ok = ($rec['sha256_hash'] && hash_equals($rec['sha256_hash'], $actualHash));
    if ($ok) {
        db_exec("UPDATE backup_history SET status = 'Verified' WHERE id = ?", [$backupId], 'i');
    }
    return ['ok' => $ok, 'expected' => $rec['sha256_hash'], 'actual' => $actualHash];
}

function bbms_restore_backup(int $backupId): void
{
    $rec = db_fetch_one("SELECT * FROM backup_history WHERE id = ?", [$backupId], 'i');
    if (!$rec || !is_file($rec['file_path'])) {
        throw new RuntimeException('Backup file missing from storage.');
    }
    $verify = bbms_verify_backup($backupId);
    if (!$verify['ok']) {
        throw new RuntimeException('Backup integrity checksum failed! Restore aborted.');
    }

    // Create a Pre-Restore Safety snapshot before overwriting
    bbms_create_backup('Pre-Restore Safety', 'Auto snapshot before restoring ' . $rec['filename']);

    bbms_import_sql_file($rec['file_path']);
    audit_log('DATABASE_RESTORED', 'backup', $backupId, $rec['filename']);
}
