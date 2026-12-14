<?php
// The open page answers every minute (one active session per account, Section 5.7.4). It keeps the
// session marked as open but does not count as activity, so the inactivity timeout still applies.
require_once __DIR__ . '/includes/auth.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!devices_enabled($pdo)) {   // "Allow other devices" is off: nothing to keep open
    echo json_encode(['state' => 'off']);
    exit;
}
$u = current_user();
$tokenHash = session_token_hash();
if (!$u || $tokenHash === null) { echo json_encode(['state' => 'signed-out']); exit; }
$st = $pdo->prepare('SELECT session_token, is_active FROM users WHERE id = ?');
$st->execute([(int)$u['id']]);
$row = $st->fetch();
if (!$row || !(int)$row['is_active'] || !hash_equals((string)$row['session_token'], $tokenHash)) {
    unset($_SESSION['user'], $_SESSION['last_activity'], $_SESSION['session_token']);
    echo json_encode(['state' => 'ended']);
    exit;
}
$last = $_SESSION['last_activity'] ?? 0;
if (!is_numeric($last) || time() - (int)$last >= session_timeout_minutes($pdo) * 60) {
    account_session_end($pdo, (int)$u['id'], $tokenHash);
    unset($_SESSION['user'], $_SESSION['last_activity'], $_SESSION['session_token']);
    audit($pdo, 'Signed out', 'Session expired after inactivity', (int)$u['id']);
    echo json_encode(['state' => 'expired']);
    exit;
}
$pdo->prepare('UPDATE users SET session_seen_at = ? WHERE id = ? AND session_token = ?')->execute([now(), (int)$u['id'], $tokenHash]);
echo json_encode(['state' => 'ok']);
