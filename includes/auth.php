<?php
/**
 * Authentication, Session Security, & Login Attempt Protection
 */

function current_user(bool $refresh = false): ?array
{
    static $cachedUser = false;
    if ($cachedUser !== false && !$refresh) {
        return $cachedUser;
    }

    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        $cachedUser = null;
        return null;
    }

    $user = db_fetch_one(
        "SELECT id, username, full_name, email, phone, designation, department, status, last_login_at
         FROM users WHERE id = ? AND is_deleted = 0 LIMIT 1",
        [$uid],
        'i'
    );

    if (!$user || $user['status'] !== 'active') {
        $cachedUser = null;
        $_SESSION = [];
        return null;
    }

    $roles = db_fetch_all(
        "SELECT r.id, r.role_key, r.role_name
         FROM roles r
         INNER JOIN user_roles ur ON ur.role_id = r.id
         WHERE ur.user_id = ? AND r.is_active = 1",
        [$uid],
        'i'
    );

    $user['roles'] = $roles;
    $user['role_keys'] = array_column($roles, 'role_key');
    $user['role_names'] = array_column($roles, 'role_name');
    $cachedUser = $user;
    return $cachedUser;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function require_login(): void
{
    if (!is_logged_in()) {
        if (defined('IS_AJAX_REQUEST') && IS_AJAX_REQUEST) {
            json_response(['ok' => false, 'error' => 'Authentication required.'], 401);
        }
        set_flash('warning', 'Please sign in to continue.');
        redirect('login.php');
    }
}

function attempt_login(string $username, string $password): array
{
    $username = trim($username);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    if ($username === '' || $password === '') {
        return ['ok' => false, 'error' => 'Username and password are required.'];
    }

    $user = db_fetch_one(
        "SELECT * FROM users WHERE username = ? AND is_deleted = 0 LIMIT 1",
        [$username]
    );

    if (!$user) {
        db_insert("INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, 0)", [$username, $ip]);
        audit_log('LOGIN_FAILED', 'auth', null, $username, null, ['reason' => 'Unknown username']);
        return ['ok' => false, 'error' => 'Invalid username or password.'];
    }

    if ($user['status'] === 'inactive') {
        audit_log('LOGIN_BLOCKED', 'auth', $user['id'], $username, null, ['reason' => 'Inactive account']);
        return ['ok' => false, 'error' => 'This user account is inactive. Contact administrator.'];
    }

    if (!empty($user['locked_until']) && strtotime($user['locked_until']) > time()) {
        $minsLeft = max(1, (int)ceil((strtotime($user['locked_until']) - time()) / 60));
        return ['ok' => false, 'error' => "Account temporarily locked due to repeated failed attempts. Try again in {$minsLeft} minute(s)."];
    }

    if (!password_verify($password, $user['password_hash'])) {
        $attempts = (int)$user['failed_login_attempts'] + 1;
        $maxAttempts = max(3, (int)setting('max_login_attempts', 5));
        $lockMinutes = max(5, (int)setting('lockout_minutes', 15));
        $lockedUntil = null;
        if ($attempts >= $maxAttempts) {
            $lockedUntil = date('Y-m-d H:i:s', time() + ($lockMinutes * 60));
        }

        db_exec(
            "UPDATE users SET failed_login_attempts = ?, locked_until = ? WHERE id = ?",
            [$attempts, $lockedUntil, (int)$user['id']],
            'isi'
        );
        db_insert("INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, 0)", [$username, $ip]);
        audit_log('LOGIN_FAILED', 'auth', $user['id'], $username, null, ['attempts' => $attempts]);

        if ($lockedUntil !== null) {
            return ['ok' => false, 'error' => "Too many failed attempts. Account locked for {$lockMinutes} minutes."];
        }
        return ['ok' => false, 'error' => 'Invalid username or password.'];
    }

    // Success: reset failure counters, regenerate session ID
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    db_exec(
        "UPDATE users SET failed_login_attempts = 0, locked_until = NULL, status = 'active', last_login_at = NOW(), last_login_ip = ? WHERE id = ?",
        [$ip, (int)$user['id']],
        'si'
    );
    db_insert("INSERT INTO login_attempts (username, ip_address, success) VALUES (?, ?, 1)", [$username, $ip]);
    current_user(true);
    audit_log('LOGIN_SUCCESS', 'auth', $user['id'], $username);

    return ['ok' => true, 'user' => current_user()];
}

function logout_user(): void
{
    $user = current_user();
    if ($user) {
        audit_log('LOGOUT', 'auth', $user['id'], $user['username']);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', $params['secure'], $params['httponly']);
    }
    session_destroy();
}
