<?php
/**
 * System Update & Rollback Library (ZIP / Folder / Single-File Replace + Auto-Backup Last 3 + DB Migrations)
 */

require_once __DIR__ . '/backup_lib.php';

const BBMS_SYSTEM_BACKUP_LIMIT = 3;

function bbms_updater_storage_dir(): string
{
    $dir = APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'system_backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        @file_put_contents($htaccess, "Order allow,deny\nDeny from all\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n");
    }
    return $dir;
}

function bbms_updater_ensure(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    bbms_updater_storage_dir();

    db()->query(
        "CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `migration_name` VARCHAR(200) NOT NULL,
            `checksum` VARCHAR(64) NOT NULL,
            `executed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `executed_by` INT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_migration_name` (`migration_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db()->query(
        "CREATE TABLE IF NOT EXISTS `system_update_logs` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `update_mode` ENUM('zip','folder','file','rollback') NOT NULL,
            `source_name` VARCHAR(255) NOT NULL,
            `files_replaced` INT UNSIGNED NOT NULL DEFAULT 0,
            `files_added` INT UNSIGNED NOT NULL DEFAULT 0,
            `migrations_run` INT UNSIGNED NOT NULL DEFAULT 0,
            `backup_id` VARCHAR(64) NOT NULL DEFAULT '',
            `status` ENUM('Success','Rolled Back','Failed') NOT NULL DEFAULT 'Success',
            `notes` TEXT,
            `created_by` INT UNSIGNED DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function bbms_updater_is_excluded_rel(string $relPath): bool
{
    $norm = ltrim(str_replace('\\', '/', $relPath), '/');
    if ($norm === '') {
        return true;
    }
    $blockedExact = [
        'config/config.local.php',
        '.DS_Store',
        'Thumbs.db',
        'desktop.ini',
    ];
    foreach ($blockedExact as $ex) {
        if (strcasecmp($norm, $ex) === 0 || str_ends_with(strtolower($norm), '/' . strtolower($ex))) {
            return true;
        }
    }
    $blockedPrefixes = [
        '.git/',
        'storage/',
        'tests/',
        'node_modules/',
        'assets/uploads/',
    ];
    foreach ($blockedPrefixes as $pref) {
        if (stripos($norm . '/', $pref) === 0) {
            return true;
        }
    }
    return false;
}

function bbms_updater_normalize_rel(string $path): string
{
    $p = str_replace('\\', '/', trim($path));
    $p = str_replace("\0", '', $p);
    if ($p === '' || preg_match('#^[A-Za-z]:#', $p) === 1 || str_starts_with($p, '/')) {
        throw new RuntimeException('Invalid unsafe file path in package: ' . $path);
    }
    $parts = [];
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            throw new RuntimeException('Path traversal (..) is not allowed: ' . $path);
        }
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function bbms_updater_assert_safe_filename(string $relPath): void
{
    $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
    // Allow managed maintenance batch scripts strictly inside scripts/*.bat
    if ($ext === 'bat' && preg_match('#^scripts/[A-Za-z0-9_.-]+\.bat$#i', str_replace('\\', '/', $relPath)) === 1) {
        return;
    }
    $blockedExt = ['exe', 'msi', 'bat', 'cmd', 'sh', 'ps1', 'vbs', 'vbe', 'com', 'scr', 'dll', 'so', 'dylib', 'phar', 'phtml'];
    if ($ext !== '' && in_array($ext, $blockedExt, true)) {
        throw new RuntimeException("Blocked file type '.{$ext}' is not allowed for security ({$relPath}).");
    }
}

function bbms_updater_scan_app_files(): array
{
    $root = str_replace('\\', '/', APP_ROOT);
    $result = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(APP_ROOT, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $fileInfo) {
        /** @var SplFileInfo $fileInfo */
        if (!$fileInfo->isFile()) {
            continue;
        }
        $full = str_replace('\\', '/', $fileInfo->getPathname());
        $rel = ltrim(substr($full, strlen($root)), '/');
        if (bbms_updater_is_excluded_rel($rel)) {
            continue;
        }
        $result[$rel] = $full;
    }
    ksort($result);
    return $result;
}

function bbms_updater_unwrap_root_folder(array $entries): array
{
    if (empty($entries)) {
        return $entries;
    }
    $knownRoots = ['ajax', 'assets', 'config', 'database', 'includes', 'pages', 'scripts'];
    $knownRootFiles = ['index.php', 'login.php', 'logout.php', 'password_reset.php', 'PROJECT_CHECKLIST.md', '.gitignore', '.htaccess'];

    $topSegments = [];
    $hasDirectKnown = false;
    foreach ($entries as $rel => $_) {
        $seg = explode('/', $rel, 2)[0];
        $topSegments[$seg] = true;
        if (in_array($seg, $knownRoots, true) || in_array($rel, $knownRootFiles, true)) {
            $hasDirectKnown = true;
        }
    }

    if (!$hasDirectKnown && count($topSegments) === 1) {
        $wrapper = (string)array_key_first($topSegments);
        $prefix = $wrapper . '/';
        $prefixLen = strlen($prefix);
        $unwrapped = [];
        foreach ($entries as $rel => $src) {
            if (str_starts_with($rel, $prefix)) {
                $newRel = substr($rel, $prefixLen);
                if ($newRel !== '') {
                    $unwrapped[$newRel] = $src;
                }
            }
        }
        if (!empty($unwrapped)) {
            // Check once more in case of double wrapper like BloodBank-main/BloodBank/pages/...
            return bbms_updater_unwrap_root_folder($unwrapped);
        }
    }
    return $entries;
}

function bbms_list_system_restore_points(): array
{
    $dir = bbms_updater_storage_dir();
    $files = glob($dir . DIRECTORY_SEPARATOR . 'SYSBAK_*.json') ?: [];
    $points = [];
    foreach ($files as $jsonFile) {
        $raw = @file_get_contents($jsonFile);
        $data = $raw ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['id'])) {
            continue;
        }
        $zipPath = $dir . DIRECTORY_SEPARATOR . ($data['files_zip'] ?? '');
        $sqlPath = $dir . DIRECTORY_SEPARATOR . ($data['db_sql'] ?? '');
        $data['_json_path'] = $jsonFile;
        $data['_zip_path'] = $zipPath;
        $data['_sql_path'] = $sqlPath;
        $data['files_exists'] = is_file($zipPath);
        $data['db_exists'] = is_file($sqlPath);
        $points[] = $data;
    }
    usort($points, static function (array $a, array $b): int {
        $ta = (float)($a['created_ts_us'] ?? 0);
        $tb = (float)($b['created_ts_us'] ?? 0);
        if ($ta > 0 && $tb > 0 && $ta !== $tb) {
            return $tb <=> $ta;
        }
        $c = strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
        return $c !== 0 ? $c : strcmp((string)$b['id'], (string)$a['id']);
    });
    return $points;
}

function bbms_prune_system_restore_points(int $keepCount = BBMS_SYSTEM_BACKUP_LIMIT): int
{
    $keepCount = max(1, $keepCount);
    $points = bbms_list_system_restore_points();
    $deleted = 0;
    if (count($points) <= $keepCount) {
        return 0;
    }
    foreach (array_slice($points, $keepCount) as $old) {
        if (!empty($old['_zip_path']) && is_file($old['_zip_path'])) {
            @unlink($old['_zip_path']);
        }
        if (!empty($old['_sql_path']) && is_file($old['_sql_path'])) {
            @unlink($old['_sql_path']);
        }
        if (!empty($old['_json_path']) && is_file($old['_json_path'])) {
            @unlink($old['_json_path']);
        }
        $deleted++;
    }
    return $deleted;
}

function bbms_create_system_restore_point(string $reason, int $uid): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive extension is required for full system backup.');
    }

    bbms_updater_ensure();
    $dir = bbms_updater_storage_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('System backup directory is not writable: ' . $dir);
    }

    $id = 'SYSBAK_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3));
    $zipName = $id . '_files.zip';
    $sqlName = $id . '_db.sql';
    $jsonName = $id . '.json';

    $zipPath = $dir . DIRECTORY_SEPARATOR . $zipName;
    $sqlPath = $dir . DIRECTORY_SEPARATOR . $sqlName;
    $jsonPath = $dir . DIRECTORY_SEPARATOR . $jsonName;

    $appFiles = bbms_updater_scan_app_files();
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Unable to create system files backup archive.');
    }

    try {
        foreach ($appFiles as $rel => $abs) {
            $zip->addFile($abs, $rel);
        }
        $zip->close();

        $dump = bbms_dump_database_to_file($sqlPath);
        $userRow = db_fetch_one("SELECT full_name, username FROM users WHERE id = ?", [$uid], 'i');

        $manifest = [
            'id' => $id,
            'created_at' => date('Y-m-d H:i:s'),
            'created_ts_us' => microtime(true),
            'created_by' => $uid,
            'created_by_name' => $userRow ? ($userRow['full_name'] . ' (' . $userRow['username'] . ')') : 'Super Admin',
            'reason' => $reason,
            'files_zip' => $zipName,
            'files_count' => count($appFiles),
            'files_size' => (int)filesize($zipPath),
            'files_sha256' => hash_file('sha256', $zipPath),
            'db_sql' => $sqlName,
            'db_size' => (int)$dump['file_size'],
            'db_sha256' => (string)$dump['sha256_hash'],
            'added_files' => [],
        ];
        file_put_contents($jsonPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $pruned = bbms_prune_system_restore_points(BBMS_SYSTEM_BACKUP_LIMIT);
        audit_log('SYSTEM_BACKUP_CREATED', 'backup', null, $id, null, [
            'reason' => $reason,
            'files_count' => count($appFiles),
            'pruned_old' => $pruned,
        ]);

        return $manifest;
    } catch (Throwable $e) {
        if (is_file($zipPath)) @unlink($zipPath);
        if (is_file($sqlPath)) @unlink($sqlPath);
        if (is_file($jsonPath)) @unlink($jsonPath);
        throw $e;
    }
}

function bbms_restore_system_point(string $snapshotId, int $uid): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive extension is required to restore files.');
    }
    if (!preg_match('/^SYSBAK_[0-9_]+_[a-f0-9]+$/', $snapshotId)) {
        throw new RuntimeException('Invalid restore point ID.');
    }

    $dir = bbms_updater_storage_dir();
    $jsonPath = $dir . DIRECTORY_SEPARATOR . $snapshotId . '.json';
    if (!is_file($jsonPath)) {
        throw new RuntimeException('Restore point metadata not found.');
    }
    $meta = json_decode((string)file_get_contents($jsonPath), true);
    if (!is_array($meta)) {
        throw new RuntimeException('Corrupted restore point manifest.');
    }

    $zipPath = $dir . DIRECTORY_SEPARATOR . (string)($meta['files_zip'] ?? '');
    $sqlPath = $dir . DIRECTORY_SEPARATOR . (string)($meta['db_sql'] ?? '');
    if (!is_file($zipPath) || !is_file($sqlPath)) {
        throw new RuntimeException('Backup files or SQL snapshot missing from disk.');
    }

    if (!hash_equals((string)$meta['files_sha256'], hash_file('sha256', $zipPath))) {
        throw new RuntimeException('Files archive SHA-256 verification failed! Restore aborted.');
    }
    if (!hash_equals((string)$meta['db_sha256'], hash_file('sha256', $sqlPath))) {
        throw new RuntimeException('Database SQL SHA-256 verification failed! Restore aborted.');
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Unable to open system backup ZIP archive.');
    }

    $restoredFileMap = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entryName = bbms_updater_normalize_rel((string)$zip->getNameIndex($i));
        if ($entryName === '' || str_ends_with((string)$zip->getNameIndex($i), '/') || bbms_updater_is_excluded_rel($entryName)) {
            continue;
        }
        $content = $zip->getFromIndex($i);
        if ($content === false) {
            $zip->close();
            throw new RuntimeException("Failed reading archived file: {$entryName}");
        }
        $dest = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryName);
        $destDir = dirname($dest);
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0775, true);
        }
        if (file_put_contents($dest, $content) === false) {
            $zip->close();
            throw new RuntimeException("Failed restoring file: {$entryName}");
        }
        $restoredFileMap[$entryName] = true;
    }
    $zip->close();

    // Remove any extra files added after this restore point inside code directories
    $currentFiles = bbms_updater_scan_app_files();
    $removedExtra = 0;
    foreach ($currentFiles as $rel => $abs) {
        if (!isset($restoredFileMap[$rel])) {
            @unlink($abs);
            $removedExtra++;
        }
    }

    // Drop all current tables (including any brand-new tables added by a failed/reverted migration) before importing snapshot SQL
    $conn = db();
    $conn->query('SET FOREIGN_KEY_CHECKS = 0');
    $curTables = $conn->query('SHOW TABLES');
    while ($tRow = $curTables->fetch_row()) {
        $conn->query('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string)$tRow[0]) . '`');
    }
    $conn->query('SET FOREIGN_KEY_CHECKS = 1');

    // Restore database
    bbms_import_sql_file($sqlPath);

    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }

    bbms_updater_ensure();
    db_insert(
        "INSERT INTO system_update_logs (update_mode, source_name, files_replaced, files_added, migrations_run, backup_id, status, notes, created_by)
         VALUES ('rollback', ?, ?, 0, 0, ?, 'Rolled Back', ?, ?)",
        [$snapshotId, count($restoredFileMap), $snapshotId, "Restored system files & database ({$removedExtra} newer file(s) removed).", $uid]
    );
    audit_log('SYSTEM_ROLLBACK_RESTORED', 'backup', null, $snapshotId, null, [
        'files_restored' => count($restoredFileMap),
        'extra_removed' => $removedExtra,
    ]);

    return [
        'snapshot_id' => $snapshotId,
        'files_restored' => count($restoredFileMap),
        'extra_removed' => $removedExtra,
    ];
}

function bbms_updater_find_php_cli(): ?string
{
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY && is_file(PHP_BINARY)) {
        return PHP_BINARY;
    }
    $candidates = [];
    if (defined('PHP_BINDIR')) {
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php.exe';
        $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
    }
    $candidates[] = 'C:\\xampp\\php\\php.exe';
    $candidates[] = '/usr/bin/php';
    foreach ($candidates as $cand) {
        if (is_file($cand)) {
            return $cand;
        }
    }
    return null;
}

function bbms_updater_lint_staged_php(array $stagedMap): void
{
    if (!function_exists('exec')) {
        return;
    }
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (in_array('exec', $disabled, true)) {
        return;
    }
    $phpCli = bbms_updater_find_php_cli();
    if ($phpCli === null) {
        return;
    }

    foreach ($stagedMap as $rel => $srcPath) {
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) !== 'php') {
            continue;
        }
        $out = [];
        $code = 0;
        @exec(escapeshellarg($phpCli) . ' -l ' . escapeshellarg($srcPath) . ' 2>&1', $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("PHP Syntax Error in '{$rel}': " . implode(' ', $out));
        }
    }
}

function bbms_updater_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function bbms_updater_stage_zip_archive(string $zipPath, string $stageDir): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive extension is not enabled.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        throw new RuntimeException('Invalid or corrupted ZIP archive.');
    }

    $rawMap = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $rawName = (string)$zip->getNameIndex($i);
        if ($rawName === '' || str_ends_with($rawName, '/')) {
            continue;
        }
        // Reject UNIX symlinks embedded inside archive
        $stat = $zip->statIndex($i);
        if (is_array($stat) && isset($stat['external_attributes'])) {
            $mode = ($stat['external_attributes'] >> 16) & 0170000;
            if ($mode === 0120000) {
                $zip->close();
                throw new RuntimeException("Symbolic links are not permitted in update package ({$rawName}).");
            }
        }
        $norm = bbms_updater_normalize_rel($rawName);
        if ($norm === '' || bbms_updater_is_excluded_rel($norm)) {
            continue;
        }
        bbms_updater_assert_safe_filename($norm);

        $content = $zip->getFromIndex($i);
        if ($content === false) {
            $zip->close();
            throw new RuntimeException("Unable to extract ZIP entry: {$rawName}");
        }
        $tmpDest = $stageDir . DIRECTORY_SEPARATOR . 'raw_' . $i . '_' . basename($norm);
        if (file_put_contents($tmpDest, $content) === false) {
            $zip->close();
            throw new RuntimeException("Unable to write staged file: {$rawName}");
        }
        $rawMap[$norm] = $tmpDest;
    }
    $zip->close();

    $unwrapped = bbms_updater_unwrap_root_folder($rawMap);
    $finalMap = [];
    foreach ($unwrapped as $rel => $tmpPath) {
        if (bbms_updater_is_excluded_rel($rel)) {
            continue;
        }
        bbms_updater_assert_safe_filename($rel);
        $finalMap[$rel] = $tmpPath;
    }
    if (empty($finalMap)) {
        throw new RuntimeException('No updatable application files found inside the uploaded package.');
    }
    return $finalMap;
}

function bbms_updater_stage_folder_files(array $filesInput, array $relPaths, string $stageDir): array
{
    $names = $filesInput['name'] ?? [];
    $tmps = $filesInput['tmp_name'] ?? [];
    $errs = $filesInput['error'] ?? [];
    if (!is_array($names) || empty($names)) {
        throw new RuntimeException('Please choose a folder containing update files.');
    }

    $rawMap = [];
    foreach ($names as $idx => $origName) {
        $err = (int)($errs[$idx] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException("Upload error for file '{$origName}' (code {$err}).");
        }
        $tmp = (string)($tmps[$idx] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException("Invalid uploaded file: {$origName}");
        }
        $rawRel = trim((string)($relPaths[$idx] ?? $origName));
        $norm = bbms_updater_normalize_rel($rawRel);
        if ($norm === '' || bbms_updater_is_excluded_rel($norm)) {
            continue;
        }
        bbms_updater_assert_safe_filename($norm);
        $tmpDest = $stageDir . DIRECTORY_SEPARATOR . 'fld_' . $idx . '_' . basename($norm);
        if (!@move_uploaded_file($tmp, $tmpDest) && !@copy($tmp, $tmpDest)) {
            throw new RuntimeException("Failed staging uploaded file: {$norm}");
        }
        $rawMap[$norm] = $tmpDest;
    }

    $unwrapped = bbms_updater_unwrap_root_folder($rawMap);
    $finalMap = [];
    foreach ($unwrapped as $rel => $tmpPath) {
        if (bbms_updater_is_excluded_rel($rel)) {
            continue;
        }
        bbms_updater_assert_safe_filename($rel);
        $finalMap[$rel] = $tmpPath;
    }
    if (empty($finalMap)) {
        throw new RuntimeException('No updatable application files found in selected folder.');
    }
    return $finalMap;
}

function bbms_updater_stage_single_files(array $filesInput, string $stageDir): array
{
    $names = $filesInput['name'] ?? [];
    $tmps = $filesInput['tmp_name'] ?? [];
    $errs = $filesInput['error'] ?? [];
    if (!is_array($names) || empty($names)) {
        throw new RuntimeException('Please select at least one file to upload.');
    }

    $existingFiles = bbms_updater_scan_app_files();
    $byExactBase = [];
    $byLowerBase = [];
    foreach ($existingFiles as $rel => $_abs) {
        $base = basename($rel);
        $byExactBase[$base][] = $rel;
        $byLowerBase[strtolower($base)][] = $rel;
    }

    $stagedMap = [];
    foreach ($names as $idx => $origName) {
        $err = (int)($errs[$idx] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException("Upload error for file '{$origName}' (code {$err}).");
        }
        $tmp = (string)($tmps[$idx] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException("Invalid uploaded file: {$origName}");
        }

        $base = basename(str_replace('\\', '/', trim((string)$origName)));
        if ($base === '' || $base === '.' || $base === '..') {
            throw new RuntimeException('Invalid filename.');
        }
        bbms_updater_assert_safe_filename($base);

        $matches = $byExactBase[$base] ?? ($byLowerBase[strtolower($base)] ?? []);
        if (empty($matches)) {
            throw new RuntimeException(
                "New file '{$base}' does not exist in the system! Single-file upload can only replace an existing file. Please contact Administrator or upload the full ZIP file or Folder instead. (نئی فائل سسٹم میں موجود نہیں — ایڈمنسٹریٹر سے رابطہ کریں یا مکمل ZIP فائل / فولڈر اپلوڈ کریں)"
            );
        }
        if (count($matches) > 1) {
            throw new RuntimeException(
                "Multiple existing files match '{$base}' (" . implode(', ', $matches) . "). Please upload as a Folder or ZIP package so the exact target folder is preserved."
            );
        }

        $targetRel = $matches[0];
        if (bbms_updater_is_excluded_rel($targetRel)) {
            throw new RuntimeException("Protected system file '{$targetRel}' cannot be overwritten directly.");
        }

        $tmpDest = $stageDir . DIRECTORY_SEPARATOR . 'sgl_' . $idx . '_' . $base;
        if (!@move_uploaded_file($tmp, $tmpDest) && !@copy($tmp, $tmpDest)) {
            throw new RuntimeException("Failed staging uploaded file: {$base}");
        }
        $stagedMap[$targetRel] = $tmpDest;
    }

    if (empty($stagedMap)) {
        throw new RuntimeException('Please select at least one existing file to update.');
    }
    return $stagedMap;
}

function bbms_updater_run_pending_migrations(array $stagedRelPaths, int $uid): array
{
    bbms_updater_ensure();
    $executedNames = array_fill_keys(
        array_column(db_fetch_all("SELECT migration_name FROM schema_migrations"), 'migration_name'),
        true
    );

    $candidates = [];
    $migDir = APP_ROOT . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    if (is_dir($migDir)) {
        $sqlFiles = glob($migDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($sqlFiles, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($sqlFiles as $sf) {
            $rel = 'database/migrations/' . basename($sf);
            $candidates[$rel] = $sf;
        }
    }

    // Also run SQL migration scripts included at update root (e.g. migration_*.sql, update_*.sql), never schema.sql
    foreach ($stagedRelPaths as $rel) {
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) !== 'sql') {
            continue;
        }
        $lowerRel = strtolower($rel);
        $base = strtolower(basename($rel));
        if ($lowerRel === 'database/schema.sql' || $base === 'schema.sql') {
            continue;
        }
        if (preg_match('/^(migration|update|patch|db)[_-]?.*\.sql$/i', $base) || str_starts_with($lowerRel, 'database/migrations/')) {
            $abs = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_file($abs)) {
                $candidates[$rel] = $abs;
            }
        }
    }

    ksort($candidates, SORT_NATURAL | SORT_FLAG_CASE);
    $runList = [];
    foreach ($candidates as $migName => $absPath) {
        if (isset($executedNames[$migName])) {
            continue;
        }
        bbms_import_sql_file($absPath);
        $hash = hash_file('sha256', $absPath);
        db_insert(
            "INSERT INTO schema_migrations (migration_name, checksum, executed_by) VALUES (?, ?, ?)",
            [$migName, $hash, $uid]
        );
        $runList[] = $migName;
    }
    return $runList;
}

function bbms_updater_run_code_schema_sync(): array
{
    $ran = [];
    if (file_exists(APP_ROOT . '/includes/simple_ops.php')) {
        require_once APP_ROOT . '/includes/simple_ops.php';
        $fns = [
            'bbms_simple_defaults_ensure',
            'bbms_ensure_rbac_roles_and_staff',
            'bbms_ensure_issue_share_columns',
            'bbms_consumables_ensure',
            'bbms_separation_ensure',
            'bbms_ensure_issue_donor_overrides_table',
            'bbms_ensure_receiver_relation_column',
            'bbms_daily_report_ensure',
            'bbms_lab_register_ensure',
        ];
        foreach ($fns as $fn) {
            if (function_exists($fn)) {
                $fn();
                $ran[] = $fn;
            }
        }
    }
    bbms_updater_ensure();
    return $ran;
}

function bbms_execute_system_update(string $mode, string $sourceName, array $stagedMap, int $uid): array
{
    if (!in_array($mode, ['zip', 'folder', 'file'], true)) {
        throw new RuntimeException('Invalid update mode.');
    }
    if (empty($stagedMap)) {
        throw new RuntimeException('No files to update.');
    }

    bbms_updater_ensure();

    // Pre-flight syntax check on all staged PHP files before creating backup or overwriting live files
    bbms_updater_lint_staged_php($stagedMap);

    // Step 1: Mandatory Full System Backup (Files + DB), auto-pruned to keep only last 3
    $backupMeta = bbms_create_system_restore_point("Pre-Update ({$mode}): {$sourceName}", $uid);
    $snapshotId = $backupMeta['id'];

    $replaced = [];
    $added = [];
    $stagedRels = array_keys($stagedMap);

    try {
        foreach ($stagedMap as $rel => $srcTmp) {
            $dest = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $existed = is_file($dest);
            $destDir = dirname($dest);
            if (!is_dir($destDir)) {
                if (!@mkdir($destDir, 0775, true) && !is_dir($destDir)) {
                    throw new RuntimeException("Unable to create target directory for {$rel}.");
                }
            }
            $data = file_get_contents($srcTmp);
            if ($data === false || file_put_contents($dest, $data) === false) {
                throw new RuntimeException("Failed writing updated file: {$rel}");
            }
            if ($existed) {
                $replaced[] = $rel;
            } else {
                $added[] = $rel;
            }
        }

        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        // Record added files in backup manifest so rollback can clean them up cleanly
        $jsonPath = bbms_updater_storage_dir() . DIRECTORY_SEPARATOR . $snapshotId . '.json';
        if (is_file($jsonPath)) {
            $backupMeta['added_files'] = $added;
            file_put_contents($jsonPath, json_encode($backupMeta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }

        // Step 2: Run SQL DB migrations if any
        $migrationsRun = bbms_updater_run_pending_migrations($stagedRels, $uid);

        $logId = db_insert(
            "INSERT INTO system_update_logs (update_mode, source_name, files_replaced, files_added, migrations_run, backup_id, status, notes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 'Success', ?, ?)",
            [
                $mode,
                mb_substr($sourceName, 0, 250),
                count($replaced),
                count($added),
                count($migrationsRun),
                $snapshotId,
                'Replaced: ' . count($replaced) . ' | Added: ' . count($added) . (!empty($migrationsRun) ? ' | SQL Migrations: ' . implode(', ', $migrationsRun) : ''),
                $uid,
            ]
        );

        audit_log('SYSTEM_UPDATED', 'settings', $logId, $sourceName, null, [
            'mode' => $mode,
            'backup_id' => $snapshotId,
            'replaced' => count($replaced),
            'added' => count($added),
            'migrations' => $migrationsRun,
        ]);

        return [
            'log_id' => $logId,
            'backup_id' => $snapshotId,
            'replaced' => $replaced,
            'added' => $added,
            'migrations' => $migrationsRun,
        ];
    } catch (Throwable $e) {
        // Automatic emergency rollback if update or migration fails midway
        try {
            bbms_restore_system_point($snapshotId, $uid);
        } catch (Throwable $rollbackErr) {
            error_log('[BBMS Auto Rollback Error] ' . $rollbackErr->getMessage());
        }
        throw new RuntimeException('Update failed & automatically rolled back to pre-update backup (' . $snapshotId . '): ' . $e->getMessage(), 0, $e);
    }
}

/**
 * Runs one-time maintenance batch scripts automatically on the first post-update request,
 * recording execution in schema_migrations so each script runs strictly ONCE and never again.
 */
function bbms_updater_run_one_time_scripts(int $uid = 0): array
{
    bbms_updater_ensure();
    $executed = [];
    $oneTimeScripts = [
        [
            'key'  => 'once_script:scripts/enable_xampp_zip.bat',
            'path' => 'scripts/enable_xampp_zip.bat',
            'args' => '--from-updater',
        ],
    ];

    foreach ($oneTimeScripts as $entry) {
        $key = $entry['key'];
        $rel = $entry['path'];
        $fullPath = APP_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (!is_file($fullPath)) {
            continue;
        }
        $already = db_fetch_one("SELECT id FROM schema_migrations WHERE migration_name = ?", [$key]);
        if ($already) {
            continue;
        }

        $statusNote = 'skipped-non-windows';
        $exitCode = 0;
        if (DIRECTORY_SEPARATOR === '\\' && function_exists('exec')) {
            $cmd = 'cmd /c ""' . str_replace('"', '', $fullPath) . '" ' . $entry['args'] . '" 2>&1';
            $out = [];
            @exec($cmd, $out, $exitCode);
            $statusNote = 'exit=' . $exitCode . (!empty($out) ? ' | ' . implode(' ; ', array_slice($out, 0, 5)) : '');
        }

        $checksum = @hash_file('sha256', $fullPath) ?: hash('sha256', $key);
        db_exec(
            "INSERT INTO schema_migrations (migration_name, checksum, executed_by) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE checksum = VALUES(checksum)",
            [$key, $checksum, $uid ?: null],
            'ssi'
        );
        if (function_exists('audit_log')) {
            audit_log('SYSTEM_ONCE_SCRIPT_RUN', 'settings', null, $rel, null, [
                'migration_key' => $key,
                'exit_code' => $exitCode,
                'note' => mb_substr($statusNote, 0, 240),
            ]);
        }
        $executed[] = [
            'script' => $rel,
            'exit_code' => $exitCode,
            'note' => $statusNote,
        ];
    }

    return $executed;
}

function bbms_parse_ini_size_bytes(string $val): int
{
    $v = strtoupper(trim($val));
    if ($v === '' || $v === '-1') {
        return PHP_INT_MAX;
    }
    if (preg_match('/^(\d+)\s*([KMG])?$/', $v, $m)) {
        $n = (int)$m[1];
        return match ($m[2] ?? '') {
            'K' => $n * 1024,
            'M' => $n * 1048576,
            'G' => $n * 1073741824,
            default => $n,
        };
    }
    return 0;
}

/**
 * Returns live PHP/XAMPP readiness for ZIP & multi-file updates.
 */
function bbms_get_xampp_zip_status(): array
{
    $zipLoaded = extension_loaded('zip') && class_exists('ZipArchive');
    $uploadMax = (string)ini_get('upload_max_filesize');
    $postMax = (string)ini_get('post_max_size');
    $maxUploads = (int)ini_get('max_file_uploads');
    $maxExec = (int)ini_get('max_execution_time');
    $memLimit = (string)ini_get('memory_limit');
    $iniFile = php_ini_loaded_file() ?: '';

    $onceDone = false;
    try {
        if (db_fetch_one("SHOW TABLES LIKE 'schema_migrations'")) {
            $onceDone = (bool)db_fetch_one(
                "SELECT id FROM schema_migrations WHERE migration_name = ?",
                ['once_script:scripts/enable_xampp_zip.bat']
            );
        }
    } catch (Throwable $e) {
        $onceDone = false;
    }

    $uploadOk = bbms_parse_ini_size_bytes($uploadMax) >= (64 * 1048576)
        && bbms_parse_ini_size_bytes($postMax) >= (64 * 1048576)
        && $maxUploads >= 100;

    return [
        'zip_enabled' => $zipLoaded,
        'upload_max_filesize' => $uploadMax,
        'post_max_size' => $postMax,
        'max_file_uploads' => $maxUploads,
        'max_execution_time' => $maxExec,
        'memory_limit' => $memLimit,
        'php_ini' => $iniFile,
        'upload_limits_ok' => $uploadOk,
        'ready' => $zipLoaded && $uploadOk,
        'once_autorun_done' => $onceDone,
    ];
}

/**
 * Returns active Local Network (LAN / Office Wi-Fi) URLs, Apache port, and Windows Firewall status.
 */
function bbms_get_lan_access_info(): array
{
    $hostname = gethostname() ?: 'localhost';
    $basePath = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
    if ($basePath === '' && PHP_SAPI === 'cli') {
        $basePath = '/' . basename(APP_ROOT);
    }
    $port = 80;

    // Detect Apache httpd.conf Listen port when running under XAMPP
    $xamppDir = null;
    $candidateXampp = dirname(dirname(APP_ROOT));
    if (is_file($candidateXampp . DIRECTORY_SEPARATOR . 'apache' . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'httpd.conf')) {
        $xamppDir = $candidateXampp;
    } elseif (is_file('C:\\xampp\\apache\\conf\\httpd.conf')) {
        $xamppDir = 'C:\\xampp';
    }

    $loopbackOnly = false;
    if ($xamppDir !== null) {
        $confRaw = @file_get_contents($xamppDir . DIRECTORY_SEPARATOR . 'apache' . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'httpd.conf');
        if (is_string($confRaw)) {
            if (preg_match('/^\s*Listen\s+(?:127\.0\.0\.1:|0\.0\.0\.0:)?(\d+)\b/mi', $confRaw, $m)) {
                $port = (int)$m[1];
            }
            if (preg_match('/^\s*Listen\s+127\.0\.0\.1:\d+\b/mi', $confRaw)) {
                $loopbackOnly = true;
            }
        }
    } elseif (!empty($_SERVER['SERVER_PORT'])) {
        $port = (int)$_SERVER['SERVER_PORT'];
    }

    $ips = [];
    if (DIRECTORY_SEPARATOR === '\\' && function_exists('exec')) {
        $out = [];
        @exec('ipconfig 2>nul', $out);
        foreach ($out as $line) {
            if (preg_match('/IPv4[^:]*:\s*([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)/i', $line, $m)) {
                $ip = $m[1];
                if ($ip !== '127.0.0.1' && !str_starts_with($ip, '169.254.')) {
                    $ips[$ip] = $ip;
                }
            }
        }
    }
    if (empty($ips)) {
        $resolved = @gethostbynamel($hostname) ?: [];
        foreach ($resolved as $ip) {
            if (is_string($ip) && $ip !== '127.0.0.1' && !str_starts_with($ip, '169.254.')) {
                $ips[$ip] = $ip;
            }
        }
    }
    if (!empty($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] !== '127.0.0.1' && $_SERVER['SERVER_ADDR'] !== '::1') {
        $srvIp = (string)$_SERVER['SERVER_ADDR'];
        if (!str_starts_with($srvIp, '169.254.')) {
            $ips[$srvIp] = $srvIp;
        }
    }

    // Prefer active Wi-Fi/Ethernet LAN subnets with Default Gateway ahead of VirtualBox (192.168.56.*) / virtual adapters
    $gatewayIps = [];
    if (DIRECTORY_SEPARATOR === '\\' && function_exists('exec')) {
        $ipOut = [];
        @exec('ipconfig 2>nul', $ipOut);
        $lastIp = null;
        foreach ($ipOut as $line) {
            if (preg_match('/IPv4[^:]*:\s*([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)/i', $line, $m)) {
                $lastIp = $m[1];
            } elseif ($lastIp !== null && preg_match('/Default Gateway[^:]*:\s*([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)/i', $line)) {
                $gatewayIps[$lastIp] = true;
                $lastIp = null;
            }
        }
    }

    $ipList = array_values($ips);
    usort($ipList, static function (string $a, string $b) use ($gatewayIps): int {
        $score = static function (string $ip) use ($gatewayIps): int {
            $hasGw = isset($gatewayIps[$ip]) ? 0 : 10;
            // Deprioritize common host-only virtual adapters (VirtualBox 192.168.56.x, WSL/Docker 172.x)
            if (str_starts_with($ip, '192.168.56.') || str_starts_with($ip, '192.168.99.')) {
                return 80 + $hasGw;
            }
            if (str_starts_with($ip, '192.168.')) return 1 + $hasGw;
            if (str_starts_with($ip, '10.')) return 2 + $hasGw;
            if (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $ip)) return 3 + $hasGw;
            return 20 + $hasGw;
        };
        return $score($a) <=> $score($b);
    });

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $portSuffix = ($port === 80 && $scheme === 'http') || ($port === 443 && $scheme === 'https') ? '' : ':' . $port;
    $urls = [];
    foreach ($ipList as $ip) {
        $urls[] = $scheme . '://' . $ip . $portSuffix . ($basePath !== '' ? $basePath : '') . '/';
    }
    $hostnameUrl = $scheme . '://' . $hostname . $portSuffix . ($basePath !== '' ? $basePath : '') . '/';
    $primaryUrl = $urls[0] ?? $hostnameUrl;

    $firewallRuleActive = null;
    if (DIRECTORY_SEPARATOR === '\\' && function_exists('exec')) {
        $fwOut = [];
        $fwCode = 1;
        @exec('netsh advfirewall firewall show rule name="BBMS Local Network HTTP (Port ' . $port . ')" 2>nul', $fwOut, $fwCode);
        $firewallRuleActive = ($fwCode === 0);
    }

    return [
        'hostname' => $hostname,
        'port' => $port,
        'ips' => $ipList,
        'urls' => $urls,
        'hostname_url' => $hostnameUrl,
        'primary_url' => $primaryUrl,
        'apache_loopback_only' => $loopbackOnly,
        'firewall_rule_active' => $firewallRuleActive,
    ];
}
