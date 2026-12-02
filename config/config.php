<?php
/**
 * Application Configuration (Online / Local Server Configurable)
 */
define('APP_ROOT', dirname(__DIR__));
define('APP_ENV', getenv('BBMS_ENV') ?: 'production'); // 'development' or 'production'

// Base URL auto-detection (works on localhost/Blood or domain root)
if (!defined('BASE_URL')) {
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $docRoot = str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT'] ?? '');
    $appRootNorm = str_replace('\\', '/', APP_ROOT);
    $baseUrl = '';
    if ($docRoot !== '' && stripos($appRootNorm, $docRoot) === 0) {
        $baseUrl = substr($appRootNorm, strlen($docRoot));
    }
    $baseUrl = '/' . trim($baseUrl, '/');
    if ($baseUrl === '/') {
        $baseUrl = '';
    }
    define('BASE_URL', $baseUrl);
}

// Optional local/server override file (git-ignored)
if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// Database configuration
if (!defined('DB_HOST')) define('DB_HOST', getenv('BBMS_DB_HOST') ?: '127.0.0.1');
if (!defined('DB_USER')) define('DB_USER', getenv('BBMS_DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('BBMS_DB_PASS') !== false ? getenv('BBMS_DB_PASS') : '');
if (!defined('DB_NAME')) define('DB_NAME', getenv('BBMS_DB_NAME') ?: 'blood_bank_db');
if (!defined('DB_PORT')) define('DB_PORT', (int)(getenv('BBMS_DB_PORT') ?: 3306));

// Error handling & logging
ini_set('log_errors', '1');
ini_set('error_log', APP_ROOT . '/storage/logs/php_errors.log');
if (APP_ENV === 'development') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
}
