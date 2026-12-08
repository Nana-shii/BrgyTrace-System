<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/local_backup.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'backup_now') {
            $path = create_local_backup($pdo);
            finish_local_backup($pdo, $path);
            save_app_setting($pdo, 'backup_last_run', date('Y-m-d H:i:s'));
            audit($pdo, 'Manual backup created', basename($path));
            flash('Backup saved: ' . basename($path));
        } elseif ($action === 'download') {
            $name = is_string($_POST['file'] ?? null) ? $_POST['file'] : '';
            local_backup_send_download($pdo, $name);   // sends the .zip and stops here
        } elseif ($action === 'restore') {
            $name = is_string($_POST['file'] ?? null) ? $_POST['file'] : '';
            if (($_POST['confirm_restore'] ?? '') !== 'RESTORE') {
                throw new RuntimeException('Type RESTORE to confirm. Nothing was changed.');
            }
            restore_local_backup($pdo, $name, is_string($_POST['passphrase'] ?? null) ? $_POST['passphrase'] : '');
            audit($pdo, 'Backup restored', $name);
            flash('Restored from ' . $name . '. A safety copy of the previous data was saved first.');
        }
    } catch (RuntimeException | PDOException $ex) {
        flash('Backup action failed: ' . $ex->getMessage(), 'danger');
    }
    redirect('backup.php');
}

$files = local_backup_list();
$newestBackup = $files[0]['name'] ?? '';
$lastBackup = local_backup_last_time($pdo);
$time = app_setting($pdo, 'backup_time', '20:00');
$driveSet = trim(app_setting($pdo, 'backup_drive_folder', '')) !== '';
$driveStatus = app_setting($pdo, 'backup_drive_status', 'Not set up');
$cloudStatus = app_setting($pdo, 'backup_cloud_status', 'Not set up');
$keep = local_backup_keep_daily($pdo);
$driveClass = str_starts_with($driveStatus, 'Saved') ? 'pill-green' : ($driveStatus === 'Not set up' ? 'pill-grey' : 'pill-amber');
$page_title = 'Backup and download'; $page_sub = 'System'; $active = 'backup';
include __DIR__ . '/includes/layout_top.php';
?>
<style>
/* ---------- Backup page: compact status chips + one card ---------- */
.bk-chips{display:flex;flex-wrap:wrap;gap:12px}
.bk-chip{display:inline-flex;align-items:center;gap:8px;padding:8px 14px;background:#fff;border:2px solid #0F5A54;border-radius:12px;color:#0F5A54;font-size:13px;font-weight:600;line-height:1.3}
.bk-chip .ic{width:18px;height:18px}
.bk-chip .bk-label{color:#5c6b69;font-weight:500}
.bk-chip .bk-value{color:#0F5A54;font-weight:700}
.bk-chip .pill{padding:2px 9px;font-size:11px}
.bk-chip a{color:#0F5A54;font-weight:700;text-decoration:underline}
.bk-head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px 20px}
.bk-head h2{margin:0 0 2px;font-size:16px}
.bk-schedule{display:flex;align-items:center;gap:6px;margin:0;font-size:13px;color:#5c6b69}
.bk-schedule .ic{width:16px;height:16px;color:#0F5A54}
.bk-count{margin:14px 0 6px;font-size:13px;font-weight:600;color:#1c2b29}
.bk-count span{font-weight:500;color:#5c6b69}
.bk-help{margin:10px 0 0;padding:10px 12px;background:#f7f9f8;border:1px solid #e3e9e7;border-radius:10px}
.bk-now{display:inline-flex;align-items:center;gap:8px}
@media (max-width:600px){.bk-chip{width:100%}}
</style>

<!-- STATUS: two small chips (same look as the dashboard buttons) -->
<div class="bk-chips">
  <div class="bk-chip" title="The most recent backup that finished">
    <?= icon('backup') ?>
    <span><span class="bk-label">Last backup:</span> <span class="bk-value"><?= $lastBackup !== '' ? e(date('M j, g:i A', strtotime($lastBackup))) : 'None yet' ?></span></span>
    <span class="pill <?= $lastBackup !== '' ? 'pill-green' : 'pill-amber' ?>"><?= $lastBackup !== '' ? 'Saved' : 'No backup yet' ?></span>
  </div>
  <div class="bk-chip" title="USB drive or synced folder. Works with no internet.">
    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/></svg>
    <span><span class="bk-label">Second copy:</span> <?php if ($driveStatus === 'Saved'): ?><span class="bk-value">Saved</span><?php else: ?><span class="pill <?= e($driveClass) ?>"><?= e($driveStatus) ?></span><?php endif; ?></span>
    <?php if ($driveStatus === 'Not set up'): ?><a href="settings.php#backups">Set up</a><?php endif; ?>
  </div>
</div>

<!-- ONE CARD: automatic backup + backup files -->
<div class="card-box">
  <div class="bk-head">
    <div>
      <h2>Backups</h2>
      <p class="bk-schedule"><?= icon('audit') ?><span>Automatic: every day at <?= e(date('g:i A', strtotime($time))) ?> &middot; keeps <?= (int)$keep ?> daily backups and 1 per month &middot; <a href="settings.php#backups">Change in Settings</a></span></p>
    </div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="backup_now">
      <button class="btn btn-teal px-4 bk-now" type="submit"><?= icon('backup') ?>Back up now</button>
    </form>
  </div>
 <p class="small text-secondary bk-help"><a href="help.php#set-backup">How backups and restore work</a></p>

  <div class="bk-count">Backup files <span>&middot; <?= count($files) ?> file<?= count($files) === 1 ? '' : 's' ?></span></div>
  <div class="table-responsive">
    <table class="table-b">
      <thead>
        <tr>
          <th style="text-align:left">Date</th>
          <th style="text-align:left">Type</th>
          <th style="text-align:left">Saved to</th>
          <th style="text-align:right">Download and restore</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($files as $file): ?>
        <tr>
          <td style="text-align:left"><?= e(date('M j, Y, g:i A', $file['time'])) ?></td>
          <td style="text-align:left"><span class="pill pill-grey"><?= e($file['type']) ?></span></td>
          <td style="text-align:left"><?= $driveSet ? 'Computer and drive' : 'Computer' ?><?php if (!empty($file['has_files'])): ?><span class="d-block small text-secondary">Includes logos and templates</span><?php else: ?><span class="d-block small text-secondary">Database only</span><?php endif; ?></td>
          <td>
            <div class="backup-row-actions">
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="download">
                <input type="hidden" name="file" value="<?= e($file['name']) ?>">
                <button class="btn btn-sm btn-outline-teal" type="submit">Download</button>
              </form>
              <form method="post" class="backup-restore-form" data-confirm-title="Restore this backup?" data-confirm-ok="Restore" data-confirm-tone="danger"
                    data-confirm="All current records will be replaced with the backup from <?= e(date('M j, Y, g:i A', $file['time'])) ?>. Anything recorded after that time will be lost. A safety copy of the current data is saved first.">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="file" value="<?= e($file['name']) ?>">
                <?php if ($file['type'] === 'Encrypted'): ?><input class="form-control form-control-sm" type="password" name="passphrase" placeholder="Passphrase" aria-label="Backup passphrase" style="min-width:130px" autocomplete="off" required><?php endif; ?>
                <input class="form-control form-control-sm" name="confirm_restore" placeholder="Type RESTORE" autocomplete="off" required>
                <button class="btn btn-sm btn-outline-teal" type="submit">Restore</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; if (!$files): ?>
        <tr><td colspan="4" class="text-center text-secondary py-4">No backups yet. Press Back up now.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
