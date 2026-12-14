<?php
require_once __DIR__ . '/includes/auth.php';
require_login();

$user = current_user();
if ($user['role'] === 'treasurer') {
    include __DIR__ . '/includes/dashboard_treasurer.php';
    exit;
}
$isAdmin = $user['role'] === 'admin';
if ($isAdmin) {
    $activeUserCount = (int)$pdo->query('SELECT COUNT(*) FROM users WHERE locked_until IS NULL OR locked_until <= NOW()')->fetchColumn();
    $auditCount = (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
    $activeAdmins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();

    // The treasurer's check of the receipts the secretary recorded (the admin views it; only the treasurer decides).
    $receiptCounts = ['Pending' => 0, 'Flagged' => 0, 'Confirmed' => 0];
    foreach ($pdo->query('SELECT treasurer_status, COUNT(*) n FROM payments GROUP BY treasurer_status') as $row) {
        $receiptCounts[$row['treasurer_status']] = (int)$row['n'];
    }
    $receiptChecks = $pdo->query(
        "SELECT p.*, r.first_name, r.last_name, cu.full_name AS confirmed_by_name
         FROM payments p JOIN residents r ON r.id = p.resident_id LEFT JOIN users cu ON cu.id = p.confirmed_by
         WHERE p.treasurer_status <> 'Pending'
         ORDER BY (p.treasurer_status = 'Flagged') DESC, p.confirmed_at IS NULL, p.confirmed_at DESC, p.id DESC
         LIMIT 5"
    )->fetchAll();

    $todayStart = date('Y-m-d 00:00:00');
    $tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
    $signInsTodayStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = 'Signed in' AND created_at >= ? AND created_at < ?"
    );
    $signInsTodayStmt->execute([$todayStart, $tomorrowStart]);
    $signInsToday = (int)$signInsTodayStmt->fetchColumn();

    $failedSignInsTodayStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM audit_log
         WHERE action = 'Failed sign-in' AND created_at >= ? AND created_at < ?"
    );
    $failedSignInsTodayStmt->execute([$todayStart, $tomorrowStart]);
    $failedSignInsToday = (int)$failedSignInsTodayStmt->fetchColumn();

    $recentSignInsStmt = $pdo->query(
        "SELECT a.created_at,
                COALESCE(NULLIF(u.full_name, ''), u.username, 'Unknown') AS actor
         FROM audit_log a
         LEFT JOIN users u ON u.id = a.user_id
         WHERE a.action = 'Signed in'
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT 5"
    );
    $recentSignIns = $recentSignInsStmt->fetchAll();

    $weekStart = new DateTimeImmutable('monday this week');
    $weekEnd = $weekStart->modify('+7 days');
    $signInWeekStmt = $pdo->prepare(
        "SELECT DATE(created_at) AS activity_day, COUNT(*) AS total
         FROM audit_log
         WHERE action = 'Signed in' AND created_at >= ? AND created_at < ?
         GROUP BY DATE(created_at)"
    );
    $signInWeekStmt->execute([$weekStart->format('Y-m-d H:i:s'), $weekEnd->format('Y-m-d H:i:s')]);
    $signInCounts = [];
    foreach ($signInWeekStmt->fetchAll() as $row) {
        $signInCounts[$row['activity_day']] = (int)$row['total'];
    }

    $weekDays = [];
    $maxSignIns = 0;
    for ($dayOffset = 0; $dayOffset < 7; $dayOffset++) {
        $day = $weekStart->modify("+{$dayOffset} days");
        $dayKey = $day->format('Y-m-d');
        $signIns = $signInCounts[$dayKey] ?? 0;
        $weekDays[] = [
            'date' => $dayKey,
            'label' => $day->format('D'),
            'sign_ins' => $signIns,
        ];
        $maxSignIns = max($maxSignIns, $signIns);
    }
    $maxSignIns = max(1, $maxSignIns);

    $maxAttempts = max(3, min(10, (int)app_setting($pdo, 'max_failed_logins', (string)MAX_FAILED_LOGINS)));
    $lockMinutes = max(1, min(60, (int)app_setting($pdo, 'lock_minutes', (string)LOCK_MINUTES)));
    $systemChecks = [
        ['label' => 'Database connection', 'ok' => true, 'status' => 'Connected'],
        ['label' => 'Audit log', 'ok' => true, 'status' => $auditCount > 0 ? 'Recording' : 'Ready'],
        ['label' => 'Active administrator', 'ok' => $activeAdmins > 0, 'status' => $activeAdmins > 0 ? 'Enabled' : 'Missing'],
        ['label' => 'Login protection', 'ok' => $maxAttempts >= 3 && $lockMinutes >= 1, 'status' => 'Enabled'],
    ];
    // Things the admin should act on, shown only when there is a problem
    $lastBackup = local_backup_last_time($pdo);
    $lastBackupTs = $lastBackup !== '' ? strtotime($lastBackup) : false;
    $backupAgeDays = $lastBackupTs ? (int)(new DateTimeImmutable('today'))->diff(new DateTimeImmutable(date('Y-m-d', $lastBackupTs)))->days : null;
    $backupStale = $lastBackupTs === false || time() - $lastBackupTs > 36 * 3600;
    $attention = [];
    if ($backupStale) {
        $attention[] = ['href' => 'backup.php', 'title' => $lastBackupTs ? 'Last backup was ' . $backupAgeDays . ' day' . ($backupAgeDays === 1 ? '' : 's') . ' ago' : 'No backup yet',
                        'text' => 'Backups run every day. Press Backup now, then check that the backup drive is plugged in.'];
    }
    if ($failedSignInsToday > 0) {
        $attention[] = ['href' => 'audit.php', 'title' => $failedSignInsToday . ' failed sign-in' . ($failedSignInsToday === 1 ? '' : 's') . ' today',
                        'text' => 'Check the audit log for wrong passwords or locked accounts.'];
    }
    if ($receiptCounts['Flagged'] > 0) {
        $attention[] = ['href' => 'treasurer.php?status=Flagged', 'title' => $receiptCounts['Flagged'] . ' receipt' . ($receiptCounts['Flagged'] === 1 ? '' : 's') . ' flagged by the treasurer',
                        'text' => 'The secretary and the treasurer should check these against the OR or cash-ticket stub.'];
    }
    // Closed blotter cases older than the retention period in Settings (they are removed only when the admin confirms)
    $retentionYears = max(0, (int)app_setting($pdo, 'blotter_retention_years', '0'));   // 0 = keep every case
    $oldCases = 0;
    if ($retentionYears > 0) {
        $openStages = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
        $oldCases = $pdo->prepare("SELECT COUNT(*) FROM blotters WHERE stage NOT IN ($openStages) AND incident_date < ?");
        $oldCases->execute([date('Y-m-d', strtotime('-' . $retentionYears . ' years'))]);
        $oldCases = (int)$oldCases->fetchColumn();
    }
    if ($oldCases > 0) {
        $attention[] = ['href' => 'settings.php#retention', 'title' => $oldCases . ' closed blotter case' . ($oldCases === 1 ? ' is' : 's are') . ' older than ' . $retentionYears . ' year' . ($retentionYears === 1 ? '' : 's'),
                        'text' => 'Review them in Settings, Old blotter records. They are removed only when you confirm.'];
    }
    if ($activeAdmins === 0) {
        $attention[] = ['href' => 'users.php', 'title' => 'No active administrator', 'text' => 'Enable an administrator account in Users and roles.'];
    }

    // Admin dashboard layout (AH): the same problems feed the "Needs attention" chips and the System checks.
    $auditCheck = audit_verify($pdo);
    $auditBroken = count($auditCheck['broken']);
    $driveStatus = local_backup_drive_status($pdo);
    $driveOk = $driveStatus === 'Saved (encrypted)';
    $hasBackupKey = local_backup_has_key();
    $loginProtected = $maxAttempts >= 3 && $lockMinutes >= 1;
    $chips = [];
    if ($auditBroken > 0) {
        $chips[] = ['href' => 'audit.php', 'label' => 'Audit chain broken at entry ' . $auditCheck['broken'][0], 'tone' => 'red'];
    }
    if ($receiptCounts['Flagged'] > 0) {
        $chips[] = ['href' => 'treasurer.php?status=Flagged', 'label' => $receiptCounts['Flagged'] . ' flagged receipt' . ($receiptCounts['Flagged'] === 1 ? '' : 's'), 'tone' => 'amber'];
    }
    if ($backupStale) {
        $chips[] = ['href' => 'backup.php', 'label' => $lastBackupTs ? 'Backup missed — last ' . $backupAgeDays . ' day' . ($backupAgeDays === 1 ? '' : 's') . ' ago' : 'No backup yet', 'tone' => 'amber'];
    }
    if (!$driveOk) {
        $chips[] = ['href' => 'backup.php', 'label' => $driveStatus === 'Not set up' ? 'Second copy not set up — choose the USB folder' : 'Second copy not saved — plug in the USB', 'tone' => 'amber'];
    }
    if (!$hasBackupKey) {
        $chips[] = ['href' => 'settings.php#backups', 'label' => 'Backup key missing', 'tone' => 'amber'];
    }
    if ($failedSignInsToday > 0) {
        $chips[] = ['href' => 'audit.php', 'label' => $failedSignInsToday . ' failed sign-in' . ($failedSignInsToday === 1 ? '' : 's') . ' today', 'tone' => 'amber'];
    }
    if ($oldCases > 0) {
        $chips[] = ['href' => 'settings.php#retention', 'label' => $oldCases . ' old closed blotter case' . ($oldCases === 1 ? '' : 's'), 'tone' => 'amber'];
    }
    if ($activeAdmins === 0) {
        $chips[] = ['href' => 'users.php', 'label' => 'No active administrator', 'tone' => 'red'];
    }
    $lastBackupText = $lastBackupTs ? ($backupAgeDays === 0 ? 'Today, ' : ($backupAgeDays === 1 ? 'Yesterday, ' : date('M j, ', $lastBackupTs))) . date('g:i A', $lastBackupTs) : 'None';
    $adminChecks = [
        ['label' => 'Audit chain', 'ok' => $auditBroken === 0, 'status' => $auditBroken === 0 ? 'Intact' : 'Broken at entry ' . $auditCheck['broken'][0]],
        ['label' => 'Last backup', 'ok' => !$backupStale, 'status' => $lastBackupText],
        ['label' => 'Second copy (USB)', 'ok' => $driveOk, 'status' => $driveStatus],
        ['label' => 'Backup key', 'ok' => $hasBackupKey, 'status' => $hasBackupKey ? 'Set up' : 'Missing'],
        ['label' => 'Database connection', 'ok' => true, 'status' => 'Connected'],
        ['label' => 'Login protection', 'ok' => $loginProtected, 'status' => $loginProtected ? 'Enabled' : 'Off'],
    ];
    $checksFailing = count(array_filter($adminChecks, static fn(array $c): bool => !$c['ok']));

    // Blotter by status, this month (view only)
    $monthStart = date('Y-m-01');
    $blotterMonth = ['Pending' => 0, 'Settled' => 0, 'Dismissed' => 0, 'CFA issued' => 0];
    $bst = $pdo->prepare('SELECT stage, COUNT(*) n FROM blotters WHERE incident_date >= ? AND incident_date < ? GROUP BY stage');
    $bst->execute([$monthStart, date('Y-m-01', strtotime($monthStart . ' +1 month'))]);
    foreach ($bst->fetchAll() as $row) {
        $key = in_array($row['stage'], BLOTTER_OPEN_STAGES, true) ? 'Pending' : ($row['stage'] === 'CFA Issued' ? 'CFA issued' : $row['stage']);
        if (isset($blotterMonth[$key])) { $blotterMonth[$key] += (int)$row['n']; }
    }
    $blotterMonthTotal = array_sum($blotterMonth);

    // Recent sign-ins, including failed ones
    $recentLogins = $pdo->query(
        "SELECT a.action, a.detail, a.created_at, COALESCE(NULLIF(u.full_name, ''), u.username) AS actor
         FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
         WHERE a.action IN ('Signed in', 'Failed sign-in')
         ORDER BY a.created_at DESC, a.id DESC LIMIT 5"
    )->fetchAll();

    $checksPassed = count(array_filter($systemChecks, static fn(array $check): bool => $check['ok']));
    $checksPercent = (int)round($checksPassed / count($systemChecks) * 100);
} else {
    $today = date('Y-m-d');
    $st = $pdo->prepare('SELECT c.*, r.first_name, r.middle_name, r.last_name, r.suffix
                         FROM certificates c JOIN residents r ON r.id = c.resident_id
                         WHERE DATE(c.created_at) = ? OR DATE(c.issued_at) = ? ORDER BY c.id DESC LIMIT 5');
    $st->execute([$today, $today]);
    $queue = $st->fetchAll();

    $st = $pdo->prepare('SELECT status, has_pending_case, COUNT(*) n FROM certificates WHERE DATE(created_at) = ? GROUP BY status, has_pending_case');
    $st->execute([$today]);
    $cnt = ['waiting' => 0, 'pending' => 0, 'issued' => 0];
    foreach ($st->fetchAll() as $row) {
        if ($row['status'] === 'Issued') { $cnt['issued'] += $row['n']; }
        elseif ($row['has_pending_case']) { $cnt['pending'] += $row['n']; }
        else { $cnt['waiting'] += $row['n']; }
    }
    $total = array_sum($cnt);

    $monday = date('Y-m-d', strtotime('monday this week'));
    $week = array_fill(0, 7, 0);
    $st = $pdo->prepare('SELECT DATE(issued_at) d, COUNT(*) n FROM certificates WHERE status = "Issued" AND DATE(issued_at) BETWEEN ? AND ? GROUP BY DATE(issued_at)');
    $st->execute([$monday, date('Y-m-d', strtotime($monday . ' +6 days'))]);
    foreach ($st->fetchAll() as $row) { $week[(int)((strtotime($row['d']) - strtotime($monday)) / 86400)] = (int)$row['n']; }
    $max = max(1, max($week));
    $todayIdx = (int)date('N') - 1;
    $days = ['Mon','Tue','Wed','Thu','Fri','Sat','Sun'];

    // Receipts the treasurer flagged, and reminders for the resident template and the export for BIMS
    $flagged = $pdo->query('SELECT p.*, r.first_name, r.last_name, c.id AS cert_id, c.cert_type, c.control_no AS cert_control_no
                            FROM payments p JOIN residents r ON r.id = p.resident_id LEFT JOIN certificates c ON c.payment_id = p.id
                            WHERE p.treasurer_status = "Flagged" ORDER BY p.confirmed_at DESC LIMIT 10')->fetchAll();
    $lastImport = app_setting($pdo, 'dilg_last_import_at', '');
    $lastExport = app_setting($pdo, 'dilg_last_export_at', '');
    $syncDays = bims_sync_days($pdo);
    $usesBims = resident_uses_bims($pdo);   // no BIMS reminders for a barangay that keeps its own list
    $toExport = $usesBims ? (int)$pdo->query("SELECT COUNT(*) FROM residents WHERE source = 'BrgyTrace' AND exported_at IS NULL")->fetchColumn() : 0;
    $importDue = $usesBims && ($lastImport === '' || strtotime($lastImport) < strtotime('-' . $syncDays . ' days'));

    // Work that is open right now (all days), for the summary cards
    $openCounts = ['Waiting for receipt' => 0, 'Ready to print' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) n FROM certificates WHERE status IN ("Waiting for receipt", "Ready to print") GROUP BY status') as $row) {
        $openCounts[$row['status']] = (int)$row['n'];
    }
    $flaggedTotal = (int)$pdo->query('SELECT COUNT(*) FROM payments WHERE treasurer_status = "Flagged"')->fetchColumn();

}

$page_title = $isAdmin ? 'System overview' : 'Certificate desk';
$page_sub = 'Barangay ' . app_setting($pdo, 'barangay_name', BRGY_NAME) . ' · ' . date('l, M j, Y');
$active = 'dashboard';
include __DIR__ . '/includes/layout_top.php';
?>
<section class="tiles">
  <?php if ($isAdmin): ?>
    <a class="tile tile-primary" href="backup.php">
        <span class="b"><?= icon('backup') ?></span>
        Backup
    </a>

    <a class="tile" href="users.php">
        <span class="b"><?= icon('users') ?></span>
        Users and roles
    </a>

    <a class="tile" href="settings.php">
        <span class="b"><?= icon('settings') ?></span>
        Settings
    </a>
<?php else: ?>
  <a class="tile tile-primary" href="issue.php"><span class="b"><?= icon('plus') ?></span>New certificate request</a>
  <a class="tile" href="blotter_add.php"><span class="b"><?= icon('addbox') ?></span>New blotter entry</a>
  <a class="tile" href="residents.php"><span class="b"><?= icon('search') ?></span>Search resident</a>
<?php endif; ?>
</section>

<?php if ($isAdmin): ?>
<div class="desk desk-admin desk-admin-v2">
<?php if ($chips): ?>
  <section class="admin-attn" role="alert" aria-label="Needs attention">
    <span class="admin-attn-head"><span class="admin-attn-icon" aria-hidden="true">!</span>Needs attention <span class="desk-count"><?= count($chips) ?></span></span>
    <?php foreach ($chips as $chip): ?>
      <a class="admin-attn-chip <?= $chip['tone'] === 'red' ? 'is-red' : '' ?>" href="<?= e($chip['href']) ?>"><?= e($chip['label']) ?> <i aria-hidden="true">›</i></a>
    <?php endforeach; ?>
  </section>
<?php endif; ?>

<section class="desk-stats" aria-label="System at a glance">
  <a class="desk-stat <?= $backupStale ? 'is-alert' : '' ?>" href="backup.php">
    <span class="desk-stat-dot <?= $backupStale ? 'is-red' : 'is-green' ?>"></span><span class="desk-stat-label">Last backup</span>
    <strong><?= $lastBackupTs ? e(date('M j, Y', $lastBackupTs)) : 'None' ?></strong>
    <small><?= $lastBackupTs ? ($backupAgeDays === 0 ? 'Today, ' . e(date('g:i A', $lastBackupTs)) : ($backupAgeDays === 1 ? 'Yesterday, ' . e(date('g:i A', $lastBackupTs)) : $backupAgeDays . ' days ago, ' . e(date('g:i A', $lastBackupTs)))) : 'Run the first backup' ?></small>
  </a>
  <a class="desk-stat" href="users.php">
    <span class="desk-stat-dot is-teal"></span><span class="desk-stat-label">Active users</span>
    <strong><?= number_format($activeUserCount) ?></strong><small><?= number_format($signInsToday) ?> sign-in<?= $signInsToday === 1 ? '' : 's' ?> today</small>
  </a>
  <a class="desk-stat" href="treasurer.php?status=Pending">
    <span class="desk-stat-dot is-grey"></span><span class="desk-stat-label">Receipts to check</span>
    <strong><?= $receiptCounts['Pending'] ?></strong><small>Waiting for the treasurer</small>
  </a>
  <a class="desk-stat <?= $failedSignInsToday > 0 ? 'is-alert is-failed' : '' ?>" href="audit.php">
    <span class="desk-stat-dot <?= $failedSignInsToday > 0 ? 'is-red' : 'is-green' ?>"></span><span class="desk-stat-label">Failed sign-ins today</span>
    <strong><?= number_format($failedSignInsToday) ?></strong><small><?= $failedSignInsToday > 0 ? 'Review the audit log' : 'None today' ?></small>
  </a>
</section>

<section class="desk-panel">
  <div class="desk-panel-head">
    <h2>Treasurer’s receipt checks</h2>
    <a href="treasurer.php?status=<?= $receiptCounts['Flagged'] ? 'Flagged' : 'all' ?>">Open receipts</a>
  </div>
  <div class="desk-chips">
    <a href="treasurer.php?status=Pending"><b><?= $receiptCounts['Pending'] ?></b> waiting</a>
    <a href="treasurer.php?status=Flagged" class="<?= $receiptCounts['Flagged'] ? 'is-alert' : '' ?>"><b><?= $receiptCounts['Flagged'] ?></b> flagged</a>
    <a href="treasurer.php?status=Confirmed"><b><?= $receiptCounts['Confirmed'] ?></b> confirmed</a>
  </div>
  <div class="table-responsive">
    <table class="table-b desk-table">
      <thead><tr><th>Receipt</th><th>Resident</th><th class="text-end">Amount</th><th>Check</th><th>Treasurer’s note</th><th>When</th></tr></thead>
      <tbody>
      <?php foreach ($receiptChecks as $p): ?>
        <tr>
          <td class="fw-semibold"><?= e(payment_label($p)) ?></td>
          <td class="text-nowrap"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
          <td class="text-end text-nowrap"><?= peso($p['amount']) ?></td>
          <td><?= treasurer_status_pill($p['treasurer_status']) ?></td>
          <td class="desk-note"><?= $p['treasurer_note'] ? e($p['treasurer_note']) : '<span class="text-secondary">—</span>' ?></td>
          <td class="text-secondary text-nowrap"><?= $p['confirmed_at'] ? e(date('M j, Y, g:i A', strtotime($p['confirmed_at']))) : '—' ?></td>
        </tr>
      <?php endforeach; if (!$receiptChecks): ?>
        <tr><td colspan="6" class="desk-empty">The treasurer has not confirmed or flagged any receipt yet.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<section class="admin-pair">
  <div class="desk-panel">
    <div class="desk-panel-head">
      <h2>System checks</h2>
      <span class="desk-badge <?= $checksFailing ? 'is-alert' : 'is-good' ?>"><?= $checksFailing ? $checksFailing . ' need' . ($checksFailing === 1 ? 's' : '') . ' attention' : 'All OK' ?></span>
    </div>
    <ul class="desk-checks">
      <?php foreach ($adminChecks as $check): ?>
        <li><span><?= e($check['label']) ?></span><b class="<?= $check['ok'] ? 'is-good' : 'is-bad' ?>"><?= e($check['status']) ?></b></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="desk-panel">
    <div class="desk-panel-head"><h2>Blotter by status</h2><span>This month · view only</span></div>
    <div class="admin-blotter-total"><strong><?= $blotterMonthTotal ?></strong> <span>case<?= $blotterMonthTotal === 1 ? '' : 's' ?> this month</span></div>
    <ul class="admin-blotter-bars">
      <?php foreach ($blotterMonth as $label => $n): $pct = $blotterMonthTotal ? (int)round($n / $blotterMonthTotal * 100) : 0; ?>
        <li class="is-<?= strtolower(strtok($label, ' ')) ?>"><span><?= e($label) ?></span><i><b style="width:<?= $pct ?>%"></b></i><em><?= $n ?> · <?= $pct ?>%</em></li>
      <?php endforeach; ?>
    </ul>
    <a class="admin-panel-link" href="reports.php">Blotter report ›</a>
  </div>
</section>

<section class="admin-pair">
  <div class="desk-panel">
    <div class="desk-panel-head"><h2>Recent sign-ins</h2><a href="audit.php">Audit log</a></div>
    <ul class="desk-checks">
      <?php foreach ($recentLogins as $login): $failed = $login['action'] === 'Failed sign-in';
        $who = $login['actor'] ?: (preg_match('/^Disabled account: (.+)$/', (string)$login['detail'], $m) ? $m[1] : 'unknown user'); ?>
        <li class="<?= $failed ? 'is-failed' : '' ?>"><span><?= $failed ? 'Failed sign-in · ' . e($who) : e($who) ?></span><b class="fw-normal <?= $failed ? 'is-bad' : 'text-secondary' ?>"><?= e(date('M j, Y, g:i A', strtotime($login['created_at']))) ?></b></li>
      <?php endforeach; if (!$recentLogins): ?>
        <li><span class="text-secondary">No sign-in recorded yet.</span></li>
      <?php endif; ?>
    </ul>
  </div>
  <div class="desk-panel">
    <div class="desk-panel-head"><h2>Sign-ins this week</h2><span>Successful sign-ins per day</span></div>
    <div class="chart">
      <?php foreach ($weekDays as $day): ?>
        <div class="<?= $day['date'] === date('Y-m-d') ? 'today' : '' ?>"><?= $day['sign_ins'] ?><i style="height:<?= max(3, round($day['sign_ins'] / $maxSignIns * 100)) ?>px"></i><span><?= e($day['label']) ?></span></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
</div>
<?php else: ?>
<div class="desk">
<section class="desk-stats" aria-label="Work at a glance">
  <a class="desk-stat" href="certificates.php?status=Waiting+for+receipt">
    <span class="desk-stat-dot is-grey"></span><span class="desk-stat-label">Waiting for receipt</span>
    <strong><?= $openCounts['Waiting for receipt'] ?></strong><small>Send to the treasurer</small>
  </a>
  <a class="desk-stat" href="certificates.php?status=Ready+to+print">
    <span class="desk-stat-dot is-teal"></span><span class="desk-stat-label">Ready to print</span>
    <strong><?= $openCounts['Ready to print'] ?></strong><small>Receipt recorded</small>
  </a>
  <a class="desk-stat" href="certificates.php?status=Issued">
    <span class="desk-stat-dot is-green"></span><span class="desk-stat-label">Issued today</span>
    <strong><?= $cnt['issued'] ?> <em>of <?= $total ?></em></strong><small><?= $total ? round($cnt['issued'] / $total * 100) . '% of today’s requests' : 'No request yet today' ?></small>
    <span class="desk-stat-bar"><i style="width:<?= $total ? round($cnt['issued'] / $total * 100) : 0 ?>%"></i></span>
  </a>
  <a class="desk-stat <?= $flaggedTotal ? 'is-alert' : '' ?>" href="#desk-flagged">
    <span class="desk-stat-dot is-red"></span><span class="desk-stat-label">Flagged receipts</span>
    <strong><?= $flaggedTotal ?></strong><small><?= $flaggedTotal ? 'Check with the treasurer' : 'Nothing to check' ?></small>
  </a>
</section>

<?php if ($flagged || $importDue || $toExport): ?>
<section class="desk-attention <?= ($flagged && ($importDue || $toExport)) ? '' : 'is-single' ?>">
  <?php if ($flagged): ?>
  <div class="desk-panel desk-panel-danger" id="desk-flagged" role="alert">
    <div class="desk-panel-head">
      <h2><?= notice_icon('danger') ?>Flagged by the treasurer</h2>
      <span class="desk-count"><?= $flaggedTotal ?></span>
    </div>
    <p class="desk-panel-text">Check each receipt with the treasurer.<?= help_link('dash-flagged', 'Flagged receipts') ?></p>
    <ul class="desk-flag-list">
      <?php foreach (array_slice($flagged, 0, 3) as $p): ?>
        <li>
          <?php $flagTag = $p['cert_id'] ? 'a href="template.php?id=' . (int)$p['cert_id'] . '"' : 'div'; ?>
          <<?= $flagTag ?> class="desk-flag-row">
            <div><strong><?= e(payment_label($p)) ?></strong><span><?= e($p['first_name'] . ' ' . $p['last_name']) ?> · <?= peso($p['amount']) ?><?= $p['cert_type'] ? ' · ' . e($p['cert_type']) : '' ?></span></div>
            <?php if (!empty($p['treasurer_note'])): ?><em title="Treasurer’s note">“<?= e($p['treasurer_note']) ?>”</em><?php endif; ?>
            <?php if ($p['cert_id']): ?><i class="desk-chev" aria-hidden="true">›</i><?php endif; ?>
          </<?= $p['cert_id'] ? 'a' : 'div' ?>>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($flaggedTotal > 3): ?><p class="desk-more">and <?= $flaggedTotal - 3 ?> more · ask the treasurer for the full list</p><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($importDue || $toExport): ?>
  <div class="desk-panel" role="status">
    <div class="desk-panel-head"><h2><?= notice_icon('info') ?>Resident list and BIMS</h2>
      <div class="desk-actions">
      <?php if ($importDue): ?><a class="btn btn-sm btn-outline-teal" href="residents_export.php">Upload template</a><?php endif; ?>
      <?php if ($toExport): ?><a class="btn btn-sm btn-teal" href="residents_export.php">Export for BIMS</a><?php endif; ?>
    </div>
    </div>
    <dl class="desk-kv">
      <div><dt>Last template upload</dt><dd><?= $lastImport !== '' ? e(date('M j, Y', strtotime($lastImport))) : 'Never' ?></dd></div>
      <div><dt>Last export for BIMS</dt><dd><?= $lastExport !== '' ? e(date('M j, Y', strtotime($lastExport))) : 'Never' ?></dd></div>
      <div><dt>Not yet exported to BIMS</dt><dd><?= $toExport ?> resident<?= $toExport === 1 ? '' : 's' ?></dd></div>
    </dl>
    <?php if ($importDue): ?><p class="desk-panel-text"><?= $syncDays ?> days since the last template upload. Upload the updated resident template (new and changed residents from RBI Form B).</p><?php endif; ?>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="desk-grid">
  <div class="desk-panel desk-queue">
    <div class="desk-panel-head"><h2>Today's queue</h2><a href="certificates.php">See all</a></div>
    <table class="table-b desk-table">
      <thead><tr><th>Resident</th><th>Certificate</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($queue as $c): ?>
        <tr>
          <td class="fw-semibold"><a href="<?= $c['status'] === 'Waiting for receipt' ? 'receipt.php' : 'template.php' ?>?id=<?= (int)$c['id'] ?>"><?= e($c['first_name'] . ' ' . $c['last_name']) ?></a></td>
          <td><?= e($c['cert_type']) ?><?= $c['control_no'] ? '<br><span class="small text-secondary">' . e($c['control_no']) . '</span>' : '' ?></td>
          <td><?= status_pill($c) ?></td>
        </tr>
      <?php endforeach; if (!$queue): ?>
        <tr><td colspan="3" class="desk-empty">Nothing in the queue today. Press <strong>New certificate request</strong> to start.</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="desk-panel desk-week">
    <div class="desk-panel-head"><h2>Certificates this week</h2><span>Issued per day</span></div>
    <div class="chart">
      <?php foreach ($week as $i => $n): ?>
        <div class="<?= $i === $todayIdx ? 'today' : '' ?>"><?= $n ?><i style="height:<?= max(3, round($n / $max * 100)) ?>px"></i><span><?= $days[$i] ?></span></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
