<?php
require_once __DIR__ . '/../includes/init.php';

$rel = ltrim(trim((string)setting('blood_bank_logo_path', '')), '/');
if ($rel === '' || str_contains($rel, '..') || !preg_match('#^(assets|storage)/uploads/bbms_logo_[a-f0-9]+\.(png|jpg|gif|webp)$#', $rel)) {
    http_response_code(404);
    exit;
}

$full = APP_ROOT . '/' . $rel;
if (!is_file($full)) {
    http_response_code(404);
    exit;
}

$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
$mimeMap = [
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'gif' => 'image/gif',
    'webp' => 'image/webp',
];
header('Content-Type: ' . ($mimeMap[$ext] ?? 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-cache, must-revalidate');
header('Content-Length: ' . filesize($full));
readfile($full);
exit;
