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
            // Restore needs the sealed backup, the private key file from the Punong Barangay's USB drive and its passphrase.
            // The key and passphrase are used for this request only and are not saved.
            if (($_POST['confirm_restore'] ?? '') !== 'RESTORE') {
                throw new RuntimeException('Type RESTORE to confirm. Nothing was changed.');
            }
            $keyUpload = $_FILES['private_key'] ?? null;
            if (!is_array($keyUpload) || (int)$keyUpload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$keyUpload['tmp_name'])
                || (int)$keyUpload['size'] > 20000) {
                throw new RuntimeException('Choose the private key file (.pem) from the Punong Barangay’s USB drive.');
            }
            $privatePem = (string)file_get_contents((string)$keyUpload['tmp_name']);
            @unlink((string)$keyUpload['tmp_name']);
            $passphrase = is_string($_POST['passphrase'] ?? null) ? $_POST['passphrase'] : '';
            $fileUpload = $_FILES['backup_file'] ?? null;
            $uploadError = is_array($fileUpload) ? (int)$fileUpload['error'] : UPLOAD_ERR_NO_FILE;
            if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
                throw new RuntimeException('The backup file is larger than the upload limit of this computer. Copy it into the backup folder ('
                    . local_backup_directory() . ') and choose it from the list instead. Nothing was changed.');
            } elseif ($uploadError !== UPLOAD_ERR_NO_FILE && $uploadError !== UPLOAD_ERR_OK) {
                throw new RuntimeException('The backup file could not be uploaded. Nothing was changed.');
            }
            if ($uploadError === UPLOAD_ERR_OK && is_uploaded_file((string)$fileUpload['tmp_name'])) {
                $sealedPath = (string)$fileUpload['tmp_name'];
                $label = basename((string)$fileUpload['name']) . ' (uploaded)';
            } else {
                $name = is_string($_POST['file'] ?? null) ? $_POST['file'] : '';
                $sealedPath = local_backup_path_of($name);
                $label = $name;
            }
            try {
                restore_local_backup($pdo, $sealedPath, $privatePem, $passphrase);
            } finally {
                $privatePem = str_repeat("\0", strlen($privatePem));
                unset($privatePem, $passphrase);
            }
            audit($pdo, 'Backup restored', $label);
            flash('Restored from ' . $label . '. A sealed safety copy of the previous data was saved first.');
        } elseif ($action === 'seal_old') {
            [$sealed, $failed] = local_backup_seal_old(is_string($_POST['old_passphrase'] ?? null) ? $_POST['old_passphrase'] : '');
            audit($pdo, 'Old backups sealed', $sealed . ' sealed with the backup key' . ($failed ? ', ' . $failed . ' not sealed' : ''));
            flash($sealed . ' old backup(s) sealed with the backup key.' . ($failed ? ' ' . $failed . ' could not be sealed: check the old passphrase.' : ''), $failed ? 'warning' : 'success');
        }
    } catch (RuntimeException | PDOException $ex) {
        flash('Backup action failed: ' . $ex->getMessage(), 'danger');
    }
    redirect('backup.php');
}

$files = local_backup_list();
$hasKey = local_backup_has_key();
$sealedFiles = array_values(array_filter($files, static fn($f) => strpos($f['type'], 'Old') !== 0));
// Two backups made in the same minute are told apart by their seconds.
$minuteCount = array_count_values(array_map(static fn($f) => $f['type'] . date('YmdHi', $f['time']), $sealedFiles));
$backupWhen = static fn(array $f): string => date($minuteCount[$f['type'] . date('YmdHi', $f['time'])] > 1 ? 'M j, Y, g:i:s A' : 'M j, Y, g:i A', $f['time']);
$oldFiles = array_values(array_filter($files, static fn($f) => strpos($f['type'], 'Old') === 0));
$oldLocked = count(array_filter($oldFiles, static fn($f) => $f['type'] === 'Old (passphrase)'));
$newestBackup = $files[0]['name'] ?? '';
$lastBackup = local_backup_last_time($pdo);
$time = app_setting($pdo, 'backup_time', '20:00');
$driveSet = trim(app_setting($pdo, 'backup_drive_folder', '')) !== '';
$driveStatus = local_backup_drive_status($pdo);
$unlistedRun = local_backup_unlisted_run($pdo);
$cloudStatus = app_setting($pdo, 'backup_cloud_status', 'Not set up');
$keep = local_backup_keep_daily($pdo);
$missed = json_decode(app_setting($pdo, 'backup_last_missed', ''), true);
$missed = is_array($missed) && $lastBackup !== '' && abs(strtotime((string)($missed['done'] ?? '')) - strtotime($lastBackup)) <= 120 ? $missed : null;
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
    <span><span class="bk-label">Last backup:</span> <span class="bk-value"><?= $lastBackup !== '' ? e(date('M j, Y, g:i A', strtotime($lastBackup))) : 'None yet' ?></span></span>
    <span class="pill <?= $lastBackup !== '' ? 'pill-green' : 'pill-amber' ?>"><?= $lastBackup !== '' ? 'Saved' : 'No backup yet' ?></span>
  </div>
  <div class="bk-chip" title="USB drive or synced folder. Works with no internet.">
    <svg class="ic" viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/></svg>
    <span><span class="bk-label">Second copy:</span> <?php if ($driveStatus === 'Saved'): ?><span class="bk-value">Saved</span><?php else: ?><span class="pill <?= e($driveClass) ?>"><?= e($driveStatus) ?></span><?php endif; ?></span>
    <?php if ($driveStatus === 'Not set up'): ?><a href="settings.php#backups">Set up</a><?php endif; ?>
  </div>
</div>

<?php if ($unlistedRun !== ''): ?>
<div class="notice notice-danger mt-3" role="alert"><?= notice_icon('danger') ?><div class="notice-body"><p class="notice-title">A backup was recorded at <?= e(date('M j, Y, g:i A', strtotime($unlistedRun))) ?>, but its file is not in the backup folder</p><p class="notice-text">Another copy of BrgyTrace on this computer may be using the same database. Use only one BrgyTrace folder, and remove the old copies.</p></div></div>
<?php endif; ?>
<?php if ($missed): ?>
<div class="notice notice-warning mt-3" role="status"><?= notice_icon('warning') ?><div class="notice-body"><p class="notice-title">Missed backup at <?= e(date('g:i A', strtotime($missed['scheduled']))) ?> (<?= e(date('M j, Y', strtotime($missed['scheduled']))) ?>), done at <?= e(date('M j, Y, g:i A', strtotime($missed['done']))) ?></p><p class="notice-text">The computer was off or asleep at backup time, so the backup ran when BrgyTrace was next opened.</p></div></div>
<?php endif; ?>
<?php if (!$hasKey): ?>
<div class="notice notice-warning mt-3" role="status"><?= notice_icon('warning') ?><div class="notice-body"><p class="notice-title">The backup key is not set up</p><p class="notice-text">No backup can be saved until the admin creates the backup key in Settings.</p></div><div class="notice-actions"><a class="notice-action" href="settings.php#backup-key">Set up</a></div></div>
<?php endif; ?>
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

  <div class="bk-count">Backup files <span>&middot; <?= count($sealedFiles) ?> file<?= count($sealedFiles) === 1 ? '' : 's' ?></span></div>
  <div class="table-responsive">
    <table class="table-b">
      <thead>
        <tr>
          <th style="text-align:left">Date</th>
          <th style="text-align:left">Type</th>
          <th style="text-align:left">Saved to</th>
          <th style="text-align:right">Download</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($sealedFiles as $file): ?>
        <tr>
          <td style="text-align:left" title="<?= e($file['name']) ?>"><?= e($backupWhen($file)) ?></td>
          <td style="text-align:left"><span class="pill pill-grey"><?= e($file['type']) ?></span></td>
          <td style="text-align:left"><?= $driveSet ? 'Computer and drive' : 'Computer' ?><span class="d-block small text-secondary">Sealed: database, logos and templates</span></td>
          <td>
            <div class="backup-row-actions">
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="download">
                <input type="hidden" name="file" value="<?= e($file['name']) ?>">
                <button class="btn btn-sm btn-outline-teal" type="submit">Download</button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; if (!$sealedFiles): ?>
        <tr><td colspan="4" class="text-center text-secondary py-4">No backups yet. Press Back up now.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card-box mt-3" id="restore">
  <h2>Restore a backup<?= help_link('restore-backup', 'Restoring a backup') ?></h2>
  <p class="small text-secondary">All current records are replaced with the backup; anything recorded after it is lost. A sealed safety copy of the current data is saved first. You need the <b>private key file</b> from the Punong Barangay&rsquo;s USB drive and its passphrase. They are used only for this restore and are not kept.</p>
  <form method="post" enctype="multipart/form-data" class="settings-form-grid" id="restore-form" data-confirm-title="Restore this backup?" data-confirm-ok="Restore" data-confirm-tone="danger"
        data-confirm="All current records will be replaced with the backup. Anything recorded after it will be lost. A safety copy of the current data is saved first.">
    <?= csrf_field() ?><input type="hidden" name="action" value="restore">
    <div>
      <label class="form-label" for="restore-file">Backup from the list</label>
      <select class="form-select" id="restore-file" name="file">
        <?php foreach ($sealedFiles as $file): ?><option value="<?= e($file['name']) ?>"><?= e($backupWhen($file) . ' · ' . $file['type']) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="form-label" for="backup-file">or a backup file from a drive <span class="fw-normal text-secondary">(.backup.enc)</span></label>
      <input class="form-control" type="file" id="backup-file" name="backup_file" accept=".enc">
    </div>
    <div>
      <label class="form-label" for="private-key">Private key file <span class="fw-normal text-secondary">(.pem)</span></label>
      <input class="form-control" type="file" id="private-key" name="private_key" accept=".pem" required>
    </div>
    <div>
      <label class="form-label" for="key-pass">Passphrase of the private key</label>
      <input class="form-control" type="password" id="key-pass" name="passphrase" autocomplete="off" required>
    </div>
    <div>
      <label class="form-label" for="confirm-restore">Type RESTORE</label>
      <input class="form-control" id="confirm-restore" name="confirm_restore" autocomplete="off" required>
    </div>
    <div class="d-flex align-items-end"><button class="btn btn-outline-teal" type="submit">Restore</button></div>
  </form>
</div>

<?php if ($oldFiles): ?>
<div class="card-box mt-3" id="old-backups">
  <h2>Old backups (<?= count($oldFiles) ?>)</h2>
  <p class="small text-secondary">These were made before the backup key: <?= count($oldFiles) - $oldLocked ?> not sealed, <?= $oldLocked ?> locked with the old backup passphrase. Seal them with the backup key so they can be restored with the private key; the old files are then deleted.<?= $oldLocked ? ' Type the old passphrase for the locked ones.' : '' ?> Copies already on the drive keep the old passphrase: keep it written on paper with the Punong Barangay until those copies are replaced.</p>
  <?php if (!$hasKey): ?><div class="alert alert-warning py-2 small">Set up the backup key in Settings first.</div><?php else: ?>
  <form method="post" class="t-filter">
    <?= csrf_field() ?><input type="hidden" name="action" value="seal_old">
    <?php if ($oldLocked): ?><div><label class="form-label small mb-1" for="old-pass">Old backup passphrase</label><input class="form-control" type="password" id="old-pass" name="old_passphrase" autocomplete="off" required></div><?php endif; ?>
    <button class="btn btn-teal">Seal old backups</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
