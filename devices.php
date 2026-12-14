<?php
// Approved devices (Section 5.7.4): other barangay computers that may open BrgyTrace over the hall network.
require_once __DIR__ . '/includes/auth.php';
require_admin();
if (!devices_enabled($pdo)) { redirect('dashboard.php'); }   // "Allow other devices" is off

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $hash = (string)($_POST['hash'] ?? '');
    $name = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['name'] ?? '')));
    $approved = devices_approved($pdo);
    $waiting = devices_waiting($pdo);
    $ai = device_find($approved, $hash);
    $wi = device_find($waiting, $hash);
    if (in_array($action, ['approve', 'rename'], true) && ($name === '' || mb_strlen($name) > 60)) {
        flash('Give the device a name of 1 to 60 characters, for example "Treasurer laptop".', 'warning');
    } elseif ($action === 'approve' && $wi !== null && $ai === null) {
        $approved[] = ['hash' => $hash, 'code' => device_code($hash), 'name' => $name, 'approved_at' => now(),
                       'approved_by' => current_user()['full_name'], 'last_seen' => $waiting[$wi]['last_seen'] ?? null];
        array_splice($waiting, $wi, 1);
        device_json_save($pdo, 'approved_devices', $approved);
        device_json_save($pdo, 'device_requests', $waiting);
        audit($pdo, 'Device approved', $name . ' · device ' . device_code($hash));
        flash('Device approved. ' . $name . ' can now open BrgyTrace; reload the page there.');
    } elseif ($action === 'rename' && $ai !== null) {
        $old = (string)$approved[$ai]['name'];
        $approved[$ai]['name'] = $name;
        device_json_save($pdo, 'approved_devices', $approved);
        $pdo->prepare('UPDATE users SET session_device = ? WHERE session_device_hash = ?')->execute([$name, $hash]);
        audit($pdo, 'Device renamed', $old . ' → ' . $name . ' · device ' . device_code($hash));
        flash('Device renamed.');
    } elseif ($action === 'revoke' && $ai !== null) {
        $old = (string)$approved[$ai]['name'];
        array_splice($approved, $ai, 1);
        device_json_save($pdo, 'approved_devices', $approved);
        // Anyone signed in on that device is signed out at once.
        $pdo->prepare('UPDATE users SET session_token = NULL, session_device_hash = NULL, session_device = NULL, session_started_at = NULL, session_seen_at = NULL, session_active_at = NULL WHERE session_device_hash = ?')->execute([$hash]);
        audit($pdo, 'Device revoked', $old . ' · device ' . device_code($hash));
        flash('Approval revoked. ' . $old . ' can no longer open BrgyTrace.');
    } elseif ($action === 'dismiss' && $wi !== null) {
        $code = device_code($hash);
        array_splice($waiting, $wi, 1);
        device_json_save($pdo, 'device_requests', $waiting);
        audit($pdo, 'Device request dismissed', 'Device ' . $code);
        flash('Request removed. If that device opens BrgyTrace again, it appears here again.');
    } else {
        flash('That device is no longer in the list. Reload the page.', 'warning');
    }
    redirect('devices.php');
}

$approved = devices_approved($pdo);
$waiting = array_reverse(devices_waiting($pdo));
$addresses = server_addresses();
$page_title = 'Devices'; $page_sub = 'Admin'; $active = 'devices';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box mb-3">
  <h2>Approved devices<?= help_link('devices', 'Devices') ?></h2>
  <ul class="hint-list">
    <li>Only these computers, and the server itself, can open BrgyTrace. Phones are not supported.</li>
    <li>On another computer, open <?= $addresses ? '<strong>' . e($addresses[0]) . '</strong>' : 'the server&rsquo;s address' ?> in Chrome. It then appears under <em>Waiting for approval</em>.</li>
  </ul>
  <div class="table-responsive">
    <table class="table-b devices-table">
      <thead><tr><th>Name</th><th>Device code</th><th>Approved</th><th>Approved by</th><th>Last seen</th><th class="text-end">Actions</th></tr></thead>
      <tbody>
        <tr>
          <td class="fw-semibold">Server computer</td><td class="text-secondary">—</td><td colspan="3" class="text-secondary">Always approved (this is the computer BrgyTrace runs on)</td><td></td>
        </tr>
        <?php foreach ($approved as $d): ?>
        <tr>
          <td class="fw-semibold"><?= e($d['name']) ?></td>
          <td><code><?= e($d['code'] ?? device_code((string)$d['hash'])) ?></code></td>
          <td><?= e(date('M j, Y, g:i A', strtotime((string)$d['approved_at']))) ?></td>
          <td><?= e($d['approved_by'] ?? '') ?></td>
          <td><?= !empty($d['last_seen']) ? e(date('M j, Y, g:i A', strtotime((string)$d['last_seen']))) : '—' ?></td>
          <td>
            <div class="user-actions">
              <form method="post" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="hash" value="<?= e($d['hash']) ?>">
                <input class="form-control form-control-sm" style="width:170px" name="name" value="<?= e($d['name']) ?>" maxlength="60" required aria-label="Device name">
                <button class="btn btn-sm btn-outline-teal">Rename</button></form>
              <form method="post" data-confirm-title="Revoke this device?" data-confirm-ok="Revoke" data-confirm-tone="danger" data-confirm="<?= e($d['name']) ?> will no longer open BrgyTrace. Anyone signed in there is signed out at once."><?= csrf_field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="hash" value="<?= e($d['hash']) ?>">
                <button class="btn btn-sm btn-outline-danger">Revoke</button></form>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card-box">
  <h2>Waiting for approval</h2>
  <p class="text-secondary small">Approve a device only when its screen shows the same device code. Name it after its user or place, for example “Treasurer laptop”.</p>
  <?php if (!$waiting): ?>
    <p class="text-secondary mb-0">No device is waiting.</p>
  <?php else: ?>
  <div class="table-responsive">
    <table class="table-b devices-table">
      <thead><tr><th>Device code</th><th>Browser</th><th>Address</th><th>First seen</th><th>Last seen</th><th class="text-end">Approve as</th></tr></thead>
      <tbody>
      <?php foreach ($waiting as $d): ?>
        <tr>
          <td><code class="fw-semibold"><?= e($d['code']) ?></code></td>
          <td><?= e($d['browser'] ?? '') ?></td>
          <td><?= e($d['ip'] ?? '') ?></td>
          <td><?= e(date('M j, Y, g:i A', strtotime((string)$d['first_seen']))) ?></td>
          <td><?= e(date('M j, Y, g:i A', strtotime((string)$d['last_seen']))) ?></td>
          <td>
            <div class="user-actions">
              <form method="post" class="d-flex gap-1"><?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="hash" value="<?= e($d['hash']) ?>">
                <input class="form-control form-control-sm" style="width:170px" name="name" placeholder="e.g. Treasurer laptop" maxlength="60" required aria-label="Device name">
                <button class="btn btn-sm btn-teal">Approve</button></form>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="dismiss"><input type="hidden" name="hash" value="<?= e($d['hash']) ?>">
                <button class="btn btn-sm btn-outline-teal">Dismiss</button></form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
