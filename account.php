<?php
require_once __DIR__ . '/includes/auth.php';
require_login();
$u = current_user(); $err = '';
$barangayName = app_setting($pdo, 'barangay_name', BRGY_NAME); $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $cur = $_POST['current'] ?? ''; $new = $_POST['new'] ?? ''; $con = $_POST['confirm'] ?? '';
    $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?'); $st->execute([$u['id']]); $hash = $st->fetchColumn();
    if (!password_verify($cur, $hash)) { $err = 'Your current password is not correct.'; }
    elseif (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/\d/', $new)) { $err = 'The new password needs at least 8 characters, with letters and numbers.'; }
    elseif ($new !== $con) { $err = 'The two new passwords are not the same.'; }
    else {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $u['id']]);
        audit($pdo, 'Password changed', $u['username']);
        flash('Password changed.'); redirect('account.php');
    }
}
$page_title = 'My Account'; $page_sub = 'Account'; $active = 'account';
include __DIR__ . '/includes/layout_top.php';
?>
<style>
/* ---------- My account: one card (profile on top, password below) ---------- */
.ac-card{width:100%;max-width:640px;margin:16px auto 0;padding:0;overflow:hidden}
.ac-profile{display:flex;flex-direction:column;align-items:center;gap:12px;padding:24px 24px 16px;text-align:center}
.ac-card .ac-avatar{display:flex;flex:none;align-items:center;justify-content:center;width:64px;height:64px;font-size:26px}
.ac-id{display:grid;justify-items:center;gap:4px;min-width:0}
.ac-eyebrow{font-size:10px;font-weight:700;letter-spacing:.8px;text-transform:uppercase;color:var(--muted)}
.ac-id h2{margin:0;font-size:20px;overflow-wrap:anywhere}
.ac-meta{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:0;padding:0 24px 22px}
.ac-meta > div{padding:10px 14px;background:#f7f9f8;border:1px solid #e3e9e7;border-radius:10px;min-width:0}
.ac-meta dt{margin:0 0 2px;font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:var(--muted)}
.ac-meta dd{margin:0;font-size:14px;font-weight:600;color:var(--ink);overflow-wrap:anywhere}
.ac-password{padding:20px 24px 24px;border-top:1px solid var(--line)}
.ac-password h3{margin:0 0 2px;font-size:16px;font-weight:700}
.ac-password > p{margin:0 0 14px;font-size:13px;color:var(--muted)}
.ac-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.ac-note{margin:0 0 14px;font-size:12.5px;color:var(--muted)}
@media (max-width:560px){.ac-meta,.ac-fields{grid-template-columns:minmax(0,1fr)}.ac-profile{padding:18px 18px 12px}.ac-meta{padding:0 18px 18px}.ac-password{padding:18px}}
</style>
<section class="card-box ac-card">
  <div class="ac-profile">
    <div class="avatar avatar-teal ac-avatar"><?= e(strtoupper($u['full_name'][0])) ?></div>
    <div class="ac-id">
      <span class="ac-eyebrow">Account profile</span>
      <h2><?= e($u['full_name']) ?></h2>
    </div>
  </div>
  <dl class="ac-meta">
    <div><dt>Username</dt><dd><?= e($u['username']) ?></dd></div>
    <div><dt>Role</dt><dd><?= e(ucfirst($u['role'])) ?></dd></div>
    <div><dt>Barangay</dt><dd><?= e($barangayName) ?></dd></div>
  </dl>

  <div class="ac-password">
    <h3>Change password</h3>
    <p>Update your password to keep your account secure.</p>
    <form method="post">
      <?= csrf_field() ?>
      <?php if ($err): ?><div class="alert alert-warning py-2 small"><?= e($err) ?></div><?php endif; ?>
      <div class="mb-3">
        <label class="form-label" for="account_current_password">Current password</label>
        <input class="form-control" type="password" id="account_current_password" name="current" autocomplete="current-password" required>
      </div>
      <div class="ac-fields mb-3">
        <div>
          <label class="form-label" for="account_new_password">New password</label>
          <input class="form-control" type="password" id="account_new_password" name="new" autocomplete="new-password" required>
        </div>
        <div>
          <label class="form-label" for="account_confirm_password">Confirm new password</label>
          <input class="form-control" type="password" id="account_confirm_password" name="confirm" autocomplete="new-password" required>
        </div>
      </div>
      <p class="ac-note">Use at least 8 characters, including letters and numbers. Both new password fields must match.</p>
      <button class="btn btn-teal px-4" type="submit">Save password</button>
    </form>
  </div>
</section>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
