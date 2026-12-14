<?php
require_once __DIR__ . '/includes/auth.php';
if (current_user()) { redirect('dashboard.php'); }

$error = ''; $info = ''; $attemptsLeft = null;
$barangayName = app_setting($pdo, 'barangay_name', BRGY_NAME);
$municipality = app_setting($pdo, 'barangay_municipality', BRGY_MUNI);
$province = app_setting($pdo, 'barangay_province', BRGY_PROVINCE);
$maxFailedLogins = (int)app_setting($pdo, 'max_failed_logins', (string)MAX_FAILED_LOGINS);
$lockMinutes = (int)app_setting($pdo, 'lock_minutes', (string)LOCK_MINUTES);
if (!in_array($maxFailedLogins, [3, 5, 7, 10], true)) { $maxFailedLogins = MAX_FAILED_LOGINS; }
if (!in_array($lockMinutes, [1, 5, 10, 15, 30, 60], true)) { $lockMinutes = LOCK_MINUTES; }
if (isset($_GET['out']) && $_SERVER['REQUEST_METHOD'] !== 'POST') { $info = 'You have been signed out.'; }
$sessionTimeout = (int)app_setting($pdo, 'session_timeout_minutes', '10');
if (!in_array($sessionTimeout, [5, 10, 15, 30, 60], true)) { $sessionTimeout = 10; }
if (isset($_GET['expired']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {$info = 'You were signed out after ' . $sessionTimeout . ' minutes of inactivity.'; }
$forgot = isset($_GET['forgot']);
if (isset($_GET['disabled']) && $_SERVER['REQUEST_METHOD'] !== 'POST') { $info = 'Your account was disabled by the admin. You have been signed out.'; }
if (isset($_GET['ended']) && $_SERVER['REQUEST_METHOD'] !== 'POST') { $info = 'Your session has ended: the administrator ended it, or the account is now signed in on another device. Sign in again.'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $st = $pdo->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch();

    if ($u && !(int)($u['is_active'] ?? 1)) {
        audit($pdo, 'Failed sign-in', 'Disabled account: ' . $u['username'], (int)$u['id']);
        $error = 'This account is disabled. Ask the admin if you still need access.';
    } elseif ($u && $u['locked_until'] && strtotime($u['locked_until']) > time()) {
        audit($pdo, 'Failed sign-in');
               $minutesLeft = max(1, (int)ceil((strtotime($u['locked_until']) - time()) / 60));
        $error = 'Too many wrong tries. This account is locked. Try again in ' . $minutesLeft . ' minute' . ($minutesLeft === 1 ? '' : 's') . '. If you cannot wait, ask the admin to reset your password.';
    } elseif ($u && password_verify($password, $u['password_hash']) && devices_enabled($pdo) && ($inUse = account_session_refusal($pdo, $u)) !== null) {
        // One active session per account: the first session is left as it is.
        audit($pdo, 'Sign-in refused: account in use on ' . $u['session_device'], $u['username'] . ' · tried from ' . device_name($pdo), (int)$u['id']);
        $error = $inUse;
    } elseif ($u && password_verify($password, $u['password_hash'])) {
        $pdo->prepare('UPDATE users SET failed_attempts = 0, failed_attempt_at = NULL, locked_until = NULL, last_login = ? WHERE id = ?')->execute([now(), $u['id']]);
        session_regenerate_id(true);
        $_SESSION['user'] = ['id' => $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role']];
        $_SESSION['last_activity'] = time();
        if (devices_enabled($pdo)) { account_session_start($pdo, (int)$u['id']); }
        audit($pdo, 'Signed in', devices_enabled($pdo) ? 'Device: ' . device_name($pdo) : '');
        redirect('dashboard.php');
    } else {
        if ($u) {
            $lastFailedAt = $u['failed_attempt_at'] ?? null;
            $lastFailedTimestamp = $lastFailedAt ? strtotime($lastFailedAt) : false;
            $withinAttemptWindow = $lastFailedTimestamp !== false && time() - $lastFailedTimestamp < $lockMinutes * 60;
              $fails = $withinAttemptWindow ? (int)$u['failed_attempts'] + 1 : 1;
            $attemptsLeft = $maxFailedLogins - $fails;
            $lock = null;
            $failedAt = now();
            if ($fails >= $maxFailedLogins) {
                $lock = date('Y-m-d H:i:s', time() + $lockMinutes * 60);
                $fails = 0;
                $failedAt = null;
            }
            $pdo->prepare('UPDATE users SET failed_attempts = ?, failed_attempt_at = ?, locked_until = ? WHERE id = ?')->execute([$fails, $failedAt, $lock, $u['id']]);
            if ($lock) { $error = 'Too many wrong tries. This account is locked for ' . $lockMinutes . ' minutes.'; }
        }
               audit($pdo, 'Failed sign-in');
        if (!$error) {
            if ($attemptsLeft === null) {
                $error = 'Username not found. Please check the spelling and try again.';
            } else {
                $error = 'Wrong password. ' . $attemptsLeft . ' attempt' . ($attemptsLeft === 1 ? '' : 's')
                    . ' left before this account is locked for ' . $lockMinutes . ' minutes.';
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · BrgyTrace</title>
<link rel="stylesheet" href="assets/vendor/bootstrap.min.css">
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<div class="login-wrap">
  <section class="login-left">
    <img src="assets/img/finallogo.png" alt="BrgyTrace">
    <div class="tag">Secure. Track. Serve.</div>
    <div class="rule"></div>
    <p>A smarter barangay for a more organized community.</p>
    <div class="loc"><img src="assets/img/location-pin-new.png" alt=""><span>Barangay <?= e($barangayName) ?><?= $municipality !== '' ? ', ' . e($municipality) : '' ?><?= $province !== '' ? ',<br>' . e($province) : '' ?></span></div>
  </section>

  <section class="login-right">
    <div class="login-card">
    <?php if ($forgot): ?>
      <h1>Forgot <span>password?</span></h1>
      <p class="text-secondary mt-2">Ask the admin to reset it for you.</p>
      <ol class="small">
        <li>The admin gives you a temporary password.</li>
        <li>Sign in with it.</li>
        <li>Choose a new password.</li>
      </ol>
      <a href="login.php" class="btn btn-amber w-100 py-2">Back to sign in</a>
      <p class="text-center text-secondary small mt-3 mb-0">Password resets are saved in the audit log.</p>
    <?php else: ?>
      <h1>Welcome <span>Back!</span></h1>
      <p class="text-secondary mt-2 mb-3">Log in to your barangay account</p>
      <?php if ($error): ?><div class="alert alert-danger py-2 small"><?= e($error) ?></div><?php endif; ?>
      <?php if ($info): ?><div class="alert alert-success py-2 small"><?= e($info) ?></div><?php endif; ?>
      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <div class="mb-3"><label class="form-label" for="u">Username</label>
          <input class="form-control" id="u" name="username" placeholder="Enter your username" required autofocus></div>
            <div class="mb-2"><label class="form-label" for="p">Password</label>
          <div class="password-field">
            <input class="form-control" id="p" name="password" type="password" placeholder="Enter your password" required>
            <button type="button" class="password-toggle" id="password-toggle" aria-label="Show password" aria-pressed="false">
              <svg id="eye-open" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
              <svg id="eye-closed" style="display:none" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
            </button>
          </div>
        </div>
        <a class="small fw-semibold" href="login.php?forgot=1">Forgot password?</a>
        <button class="btn btn-amber w-100 py-2 mt-3" type="submit">Sign In</button>
      </form>
           <p class="text-center text-secondary small mt-3 mb-0">Every sign-in is saved in the audit log.</p>
      <p class="text-center text-secondary small mt-1 mb-0">After <?= (int)$maxFailedLogins ?> wrong tries the account is locked for <?= (int)$lockMinutes ?> minutes.</p>
    <?php endif; ?>
    </div>
  </section>
</div>
<script>
(() => {
  const input = document.getElementById('p');
  const toggle = document.getElementById('password-toggle');
  if (!input || !toggle) return;
  const eyeOpen = document.getElementById('eye-open');
  const eyeClosed = document.getElementById('eye-closed');
  toggle.addEventListener('click', () => {
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    eyeOpen.style.display = show ? 'none' : '';
    eyeClosed.style.display = show ? '' : 'none';
    toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    toggle.setAttribute('aria-pressed', String(show));
  });
})();
</script>
</body>
</html>
