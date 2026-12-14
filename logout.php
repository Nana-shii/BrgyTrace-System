<?php
require_once __DIR__ . '/includes/auth.php';
if (current_user()) {
    if (devices_enabled($pdo)) { account_session_end($pdo, (int)current_user()['id'], session_token_hash()); }   // frees the account for another device
    audit($pdo, 'Signed out', devices_enabled($pdo) ? 'Device: ' . device_name($pdo) : '');
}
$_SESSION = [];
session_destroy();
header('Location: login.php?out=1');
