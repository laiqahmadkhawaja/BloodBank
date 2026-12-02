<?php
require_once __DIR__ . '/includes/init.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    logout_user();
    session_start();
    set_flash('info', 'You have been signed out safely.');
}
redirect('login.php');
