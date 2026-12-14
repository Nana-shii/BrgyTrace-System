<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

$error = '';
$editingId = (int)($_GET['edit'] ?? 0);
$isEditing = $editingId > 0;
$form = ['id' => '', 'username' => '', 'full_name' => '', 'role' => 'secretary'];

if ($isEditing) {
    $st = $pdo->prepare('SELECT id, username, full_name, role FROM users WHERE id = ?');
    $st->execute([$editingId]);
    $editingUser = $st->fetch();
    if (!$editingUser) {
        http_response_code(404);
        exit('User not found.');
    }
    $form = $editingUser;
}

// End an account's session on another device (one active session per account, Section 5.7.4).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'end_session' && devices_enabled($pdo)) {
    csrf_check();
    $st = $pdo->prepare('SELECT id, username, session_device, session_token FROM users WHERE id = ?');
    $st->execute([(int)($_POST['id'] ?? 0)]);
    $target = $st->fetch();
    if (!$target || empty($target['session_token'])) {
        flash('That account has no open session.', 'warning');
    } elseif ((int)$target['id'] === (int)current_user()['id']) {
        flash('To end your own session, sign out.', 'warning');
    } else {
        account_session_end($pdo, (int)$target['id']);
        audit($pdo, 'Session ended by administrator', $target['username'] . ' · ' . $target['session_device']);
        flash('Session ended. ' . $target['username'] . ' can now sign in on any approved device.');
    }
    redirect('users.php');
}

// Disable, enable or unlock an account. Accounts are never deleted: certificates, receipts and the
// audit log keep pointing to the user who made them.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['disable', 'enable', 'unlock'], true)) {
    csrf_check();
    $action = $_POST['action'];
    $st = $pdo->prepare('SELECT id, username, role, is_active FROM users WHERE id = ?');
    $st->execute([(int)($_POST['id'] ?? 0)]);
    $target = $st->fetch();
    if (!$target) {
        flash('User not found.', 'warning');
    } elseif ($action === 'disable' && (int)$target['id'] === (int)current_user()['id']) {
        flash('You cannot disable your own account.', 'warning');
    } elseif ($action === 'disable' && $target['role'] === 'admin'
        && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn() <= 1) {
        flash('At least one active administrator account must remain.', 'warning');
    } else {
        if ($action === 'disable') {
            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$target['id']]);
            audit($pdo, 'User disabled', $target['username'] . ' (' . $target['role'] . ')');
            flash('Account disabled. ' . $target['username'] . ' can no longer sign in; their records are kept.');
        } elseif ($action === 'enable') {
            $pdo->prepare('UPDATE users SET is_active = 1, failed_attempts = 0, failed_attempt_at = NULL, locked_until = NULL WHERE id = ?')->execute([$target['id']]);
            audit($pdo, 'User enabled', $target['username'] . ' (' . $target['role'] . ')');
            flash('Account enabled.');
        } else {
            $pdo->prepare('UPDATE users SET failed_attempts = 0, failed_attempt_at = NULL, locked_until = NULL WHERE id = ?')->execute([$target['id']]);
            audit($pdo, 'User unlocked', $target['username']);
            flash('Account unlocked.');
        }
    }
    redirect('users.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $isEditing = $action === 'update';
    $editingId = $isEditing ? (int)($_POST['id'] ?? 0) : 0;
    $usernameInput = $_POST['username'] ?? '';
    $fullNameInput = $_POST['full_name'] ?? '';
    $roleInput = $_POST['role'] ?? '';
    $passwordInput = $_POST['password'] ?? '';
    $form = [
        'id' => $editingId,
        'username' => is_string($usernameInput) ? trim($usernameInput) : '',
        'full_name' => is_string($fullNameInput) ? trim($fullNameInput) : '',
        'role' => is_string($roleInput) ? $roleInput : '',
    ];
    $newPassword = is_string($passwordInput) ? $passwordInput : '';
    $targetUser = null;

    if (!in_array($action, ['create', 'update'], true)) {
        $error = 'Invalid user action.';
    } elseif ($isEditing) {
        $st = $pdo->prepare('SELECT id, username, role FROM users WHERE id = ?');
        $st->execute([$editingId]);
        $targetUser = $st->fetch();
        if (!$targetUser) {
            http_response_code(404);
            exit('User not found.');
        }
    }

    if (!$error && !preg_match('/\A[A-Za-z0-9._-]{3,50}\z/', $form['username'])) {
        $error = 'Username must be 3–50 characters and use only letters, numbers, dots, dashes, or underscores.';
    } elseif (!$error && ($form['full_name'] === '' || strlen($form['full_name']) > 100)) {
        $error = 'Full name is required and must be 100 characters or fewer.';
    } elseif (!$error && !in_array($form['role'], ['admin', 'secretary', 'treasurer'], true)) {
        $error = 'Choose a valid user role.';
    } elseif (!$error && (!$isEditing || $newPassword !== '')
        && (strlen($newPassword) < 8 || !preg_match('/[A-Za-z]/', $newPassword) || !preg_match('/\d/', $newPassword))) {
        $error = 'Password must be at least 8 characters and contain letters and numbers.';
    } elseif (!$error && $isEditing && (int)$targetUser['id'] === (int)current_user()['id']
        && $form['role'] !== 'admin') {
        $error = 'You cannot change your own administrator role.';
    } elseif (!$error && $isEditing && $targetUser['role'] === 'admin' && $form['role'] !== 'admin'
        && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn() <= 1) {
        $error = 'At least one active administrator account must remain.';
    }

    if (!$error) {
        $duplicate = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
        $duplicate->execute([$form['username'], $editingId]);
        if ($duplicate->fetchColumn()) {
            $error = 'That username is already in use.';
        }
    }

    if (!$error) {
        try {
            if ($isEditing) {
                if ($newPassword !== '') {
                    $st = $pdo->prepare('UPDATE users SET username = ?, full_name = ?, role = ?, password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?');
                    $st->execute([$form['username'], $form['full_name'], $form['role'], password_hash($newPassword, PASSWORD_DEFAULT), $editingId]);
                } else {
                    $st = $pdo->prepare('UPDATE users SET username = ?, full_name = ?, role = ? WHERE id = ?');
                    $st->execute([$form['username'], $form['full_name'], $form['role'], $editingId]);
                }
                audit($pdo, 'User updated', $form['username'] . ' (' . $form['role'] . ')');
                if ($editingId === (int)current_user()['id']) {
                    $_SESSION['user']['username'] = $form['username'];
                    $_SESSION['user']['full_name'] = $form['full_name'];
                }
                flash('User account updated.');
            } else {
                $st = $pdo->prepare('INSERT INTO users (username, full_name, role, password_hash) VALUES (?, ?, ?, ?)');
                $st->execute([$form['username'], $form['full_name'], $form['role'], password_hash($newPassword, PASSWORD_DEFAULT)]);
                audit($pdo, 'User created', $form['username'] . ' (' . $form['role'] . ')');
                flash('User account created.');
            }
            redirect('users.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $error = 'That username is already in use.';
        }
    }
}

$users = $pdo->query('SELECT id, username, full_name, role, is_active, failed_attempts, locked_until, last_login, session_token, session_device, session_started_at, session_seen_at, session_active_at FROM users ORDER BY is_active DESC, full_name, username')->fetchAll();
$showForm = $isEditing || isset($_GET['add']) || $error !== '';
$devicesOn = devices_enabled($pdo);   // "Signed in now" and End session only with "Allow other devices" on
$page_title = 'Users'; $page_sub = 'Admin'; $active = 'users';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box mb-3">
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <h2 class="mb-0">User accounts<?= help_link('accounts', 'User accounts') ?></h2>
    <?php if (!$showForm || $isEditing): ?>
      <a class="btn btn-teal px-3" href="users.php?add=1#user-form">+ Add user</a>
    <?php endif; ?>
  </div>
  <p class="text-secondary small mb-3">One account per person, under the person’s real name.</p>
  <div class="table-responsive">
    <table class="table-b users-table">
      <thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Last sign-in</th><?php if ($devicesOn): ?><th>Signed in now</th><?php endif; ?><th>Status</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($users as $account): ?>
        <?php
          $isLocked = $account['locked_until'] && strtotime($account['locked_until']) > time();
          $isSelf = (int)$account['id'] === (int)current_user()['id'];
          $isRowEditing = $isEditing && (int)$account['id'] === (int)$editingId;
        ?>
        <tr class="<?= $isRowEditing ? 'row-editing' : '' ?><?= !(int)$account['is_active'] ? ' row-disabled' : '' ?>">
          <td class="fw-semibold"><?= e($account['full_name']) ?><?= $isSelf ? ' <span class="text-secondary small fw-normal">(you)</span>' : '' ?></td>
          <td><?= e($account['username']) ?></td>
          <td><?= e(['admin' => 'Administrator', 'secretary' => 'Secretary', 'treasurer' => 'Treasurer'][$account['role']] ?? ucfirst($account['role'])) ?></td>
          <td><?= $account['last_login'] ? e(date('M j, Y, g:i A', strtotime($account['last_login']))) : 'Never' ?></td>
          <?php if ($devicesOn): ?><td class="small"><?php if (account_session_active($pdo, $account)): ?>
              <strong><?= e($account['session_device']) ?></strong><br>
              <span class="text-secondary">since <?= e(date('M j, g:i A', strtotime($account['session_started_at']))) ?> · last activity <?= e(date('g:i A', strtotime($account['session_active_at']))) ?></span>
              <?php if (!$isSelf): ?>
              <form method="post" class="mt-1" data-confirm-title="End this session?" data-confirm-ok="End session" data-confirm-tone="warning" data-confirm="<?= e($account['full_name']) ?> will be signed out on <?= e($account['session_device']) ?>. Anything not yet saved there is lost."><?= csrf_field() ?><input type="hidden" name="action" value="end_session"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                <button class="btn btn-sm btn-outline-teal">End session</button></form>
              <?php endif; ?>
            <?php else: ?><span class="text-secondary">—</span><?php endif; ?></td><?php endif; ?>
          <td><?php if (!(int)$account['is_active']): ?><span class="pill pill-grey">Disabled</span>
              <?php elseif ($isLocked): ?><span class="pill pill-red">Locked</span>
              <?php else: ?><span class="pill pill-green">Active</span><?php endif; ?></td>
          <td>
            <div class="user-actions">
              <a class="btn btn-sm btn-outline-teal" href="users.php?edit=<?= (int)$account['id'] ?>#user-form">Edit</a>
              <?php if ($isLocked && (int)$account['is_active']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                  <button class="btn btn-sm btn-outline-teal">Unlock</button></form>
              <?php endif; ?>
              <?php if (!(int)$account['is_active']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="enable"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                  <button class="btn btn-sm btn-teal">Enable</button></form>
              <?php elseif (!$isSelf): ?>
                <form method="post" data-confirm-title="Disable this account?" data-confirm-ok="Disable" data-confirm-tone="danger" data-confirm="<?= e($account['full_name'] . ' (' . $account['username'] . ')') ?> will not be able to sign in. Their records and audit-log entries stay in the system. You can enable the account again later."><?= csrf_field() ?><input type="hidden" name="action" value="disable"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger">Disable</button></form>
              <?php else: ?>
                <span class="btn btn-sm invisible" aria-hidden="true">Disable</span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; if (!$users): ?>
        <tr><td colspan="<?= $devicesOn ? 7 : 6 ?>" class="text-center text-secondary py-4">No user accounts found.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($showForm): ?>
<form method="post" class="card-box" id="user-form">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>">
  <?php if ($isEditing): ?><input type="hidden" name="id" value="<?= (int)$editingId ?>"><?php endif; ?>
  <h2><?= $isEditing ? 'Edit user: ' . e($form['username']) : 'Add user' ?></h2>
  <?php if ($error): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
  <div class="row g-3 mb-3">
    <div class="col-md-6">
      <label class="form-label" for="full_name">Full name</label>
      <input class="form-control" id="full_name" name="full_name" maxlength="100" value="<?= e($form['full_name']) ?>" placeholder="e.g. Maria Santos" required>
    </div>
    <div class="col-md-6">
      <label class="form-label" for="username">Username</label>
      <input class="form-control" id="username" name="username" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" value="<?= e($form['username']) ?>" required>
    </div>
    <div class="col-md-6">
      <label class="form-label" for="role">Role</label>
      <select class="form-select" id="role" name="role" required>
        <?php foreach (['secretary' => 'Secretary (main user)', 'treasurer' => 'Treasurer (confirms receipts, read-only)', 'admin' => 'Administrator (setup and accounts)'] as $roleValue => $roleLabel): ?>
          <option value="<?= e($roleValue) ?>" <?= $form['role'] === $roleValue ? 'selected' : '' ?>><?= e($roleLabel) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-6">
      <label class="form-label" for="password"><?= $isEditing ? 'New password (optional)' : 'Initial password' ?></label>
      <input class="form-control" type="password" id="password" name="password" minlength="8" <?= $isEditing ? '' : 'required' ?> autocomplete="new-password">
      <div class="form-text">At least 8 characters, including letters and numbers.<?= $isEditing ? ' Leave blank to keep the current password.' : '' ?></div>
    </div>
  </div>
  <div class="d-flex gap-2">
    <button class="btn btn-teal px-4"><?= $isEditing ? 'Save changes' : 'Create user' ?></button>
    <a class="btn btn-outline-teal" href="users.php">Cancel</a>
  </div>
</form>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
