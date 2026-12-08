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

    // Receipts the treasurer flagged, and reminders for the BIMS resident list exchange
    $flagged = $pdo->query('SELECT p.*, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id
                            WHERE p.treasurer_status = "Flagged" ORDER BY p.confirmed_at DESC LIMIT 10')->fetchAll();
    $lastImport = app_setting($pdo, 'dilg_last_import_at', '');
    $lastExport = app_setting($pdo, 'dilg_last_export_at', '');
    $syncDays = max(1, (int)app_setting($pdo, 'dilg_sync_days', '180'));
    $toExport = (int)$pdo->query("SELECT COUNT(*) FROM residents WHERE source = 'BrgyTrace' AND exported_at IS NULL")->fetchColumn();
    $importDue = $lastImport === '' || strtotime($lastImport) < strtotime('-' . $syncDays . ' days');

    // Work that is open right now (all days), for the summary cards
    $openCounts = ['Waiting for receipt' => 0, 'Ready to print' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) n FROM certificates WHERE status IN ("Waiting for receipt", "Ready to print") GROUP BY status') as $row) {
        $openCounts[$row['status']] = (int)$row['n'];
    }
    $flaggedTotal = (int)$pdo->query('SELECT COUNT(*) FROM payments WHERE treasurer_status = "Flagged"')->fetchColumn();

    $circ = 2 * M_PI * 58;
    $dash = $total ? $circ * $cnt['issued'] / $total : 0;
}

$page_title = $isAdmin ? 'System overview' : 'Certificate desk';
$page_sub = $isAdmin ? 'Barangay ' . app_setting($pdo, 'barangay_name', BRGY_NAME) . '  ›  ' . date('l, F j, Y') : null;
$active = 'dashboard';
include __DIR__ . '/includes/layout_top.php';
?>
<section class="tiles">
  <?php if ($isAdmin): ?>
    <a class="tile" href="backup.php">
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
<div class="admin-overview">
  <section class="admin-overview-stats" aria-label="System statistics">
    <?php
      $lastBackup = app_setting($pdo, 'backup_last_run', '');
      $lastBackupTimestamp = $lastBackup !== '' ? strtotime($lastBackup) : false;
      $lastBackupValue = $lastBackupTimestamp !== false ? date('M j, Y', $lastBackupTimestamp) : 'Not yet run';
      $lastBackupNote = $lastBackupTimestamp !== false ? 'Completed at ' . date('g:i A', $lastBackupTimestamp) : 'Not yet run';
    ?>
    <article class="admin-overview-card">
      <span>Last backup</span>
      <strong><?= e($lastBackupValue) ?></strong>
      <small class="<?= $lastBackupTimestamp !== false ? 'is-good' : 'is-warning' ?>"><?= e($lastBackupNote) ?></small>
    </article>
    <article class="admin-overview-card">
      <span>Active users</span>
      <strong><?= number_format($activeUserCount) ?></strong>
      <small>Across all roles</small>
    </article>
    <article class="admin-overview-card">
      <span>Sign-ins today</span>
      <strong><?= number_format($signInsToday) ?></strong>
      <small>From the audit log</small>
    </article>
    <article class="admin-overview-card">
      <span>Failed sign-ins today</span>
      <strong><?= number_format($failedSignInsToday) ?></strong>
      <small class="<?= $failedSignInsToday > 0 ? 'is-warning' : 'is-good' ?>"><?= $failedSignInsToday > 0 ? 'Review activity' : 'No failed sign-ins' ?></small>
    </article>
  </section>

  <div class="admin-overview-columns">
    <div class="admin-overview-primary">
      <section class="admin-overview-panel" aria-labelledby="admin-receipts-title">
        <div class="admin-overview-panel-heading">
          <h2 id="admin-receipts-title">Treasurer’s receipt checks</h2>
          <a href="treasurer.php?status=<?= $receiptCounts['Flagged'] ? 'Flagged' : 'all' ?>">Open receipt checks</a>
        </div>
        <div class="admin-receipt-counts">
          <a href="treasurer.php?status=Pending"><strong><?= $receiptCounts['Pending'] ?></strong><span>Waiting for the treasurer</span></a>
          <a href="treasurer.php?status=Flagged" class="<?= $receiptCounts['Flagged'] ? 'is-flagged' : '' ?>"><strong><?= $receiptCounts['Flagged'] ?></strong><span>Flagged</span></a>
          <a href="treasurer.php?status=Confirmed"><strong><?= $receiptCounts['Confirmed'] ?></strong><span>Confirmed</span></a>
        </div>
        <div class="table-responsive">
          <table class="table-b admin-overview-table">
            <thead><tr><th>Receipt</th><th>Resident</th><th class="text-end">Amount</th><th>Treasurer’s check</th></tr></thead>
            <tbody>
            <?php foreach ($receiptChecks as $p): ?>
              <tr>
                <td><?= e(payment_label($p)) ?></td>
                <td><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
                <td class="text-end"><?= peso($p['amount']) ?></td>
                <td>
                  <?= treasurer_status_pill($p['treasurer_status']) ?>
                  <?php if ($p['treasurer_note']): ?><div class="t-note"><?= e($p['treasurer_note']) ?></div><?php endif; ?>
                  <?php if ($p['confirmed_at']): ?><div class="small text-secondary"><?= e(trim(($p['confirmed_by_name'] ?? '') . ' · ' . date('M j, g:i A', strtotime($p['confirmed_at'])), ' ·')) ?></div><?php endif; ?>
                </td>
              </tr>
            <?php endforeach; if (!$receiptChecks): ?>
              <tr><td colspan="4" class="text-center text-secondary py-4">The treasurer has not confirmed or flagged any receipt yet.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="admin-overview-panel" aria-labelledby="admin-signins-title">
        <div class="admin-overview-panel-heading">
          <h2 id="admin-signins-title">Recent sign-ins</h2>
          <a href="audit.php">Open the audit log</a>
        </div>
        <div class="table-responsive">
          <table class="table-b admin-overview-table">
            <thead><tr><th>Time</th><th>User</th><th>Result</th></tr></thead>
            <tbody>
            <?php foreach ($recentSignIns as $signIn): ?>
              <tr>
                <td><?= e(date('g:i A', strtotime($signIn['created_at']))) ?></td>
                <td><?= e($signIn['actor']) ?></td>
                <td><span class="admin-overview-status is-good">Success</span></td>
              </tr>
            <?php endforeach; if (!$recentSignIns): ?>
              <tr><td colspan="3" class="text-center text-secondary py-4">No sign-in activity recorded.</td></tr>
            <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

      <section class="admin-overview-panel" aria-labelledby="admin-weekly-title">
        <div class="admin-overview-panel-heading">
          <h2 id="admin-weekly-title">Sign-ins this week</h2>
          <span>Successful sign-ins per day</span>
        </div>
        <div class="admin-overview-chart" role="img" aria-label="Successful sign-ins per day this week">
          <?php foreach ($weekDays as $day): ?>
            <?php $barHeight = $day['sign_ins'] > 0 ? ($day['sign_ins'] / $maxSignIns * 100) : 0; ?>
            <div class="admin-overview-chart-day <?= $day['date'] === date('Y-m-d') ? 'is-today' : '' ?>">
              <span><?= $day['sign_ins'] ?></span>
              <div><i style="height: <?= $barHeight ?>%"></i></div>
              <small><?= e($day['label']) ?></small>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
    </div>

    <aside class="admin-overview-panel admin-overview-checks" aria-labelledby="admin-checks-title">
      <div class="admin-overview-panel-heading">
        <h2 id="admin-checks-title">System checks</h2>
      </div>
      <div class="admin-overview-ring" style="--checks-progress: <?= $checksPercent ?>%">
        <div><strong><?= $checksPassed ?> of <?= count($systemChecks) ?></strong><span>checks OK</span></div>
      </div>
      <ul>
        <?php foreach ($systemChecks as $check): ?>
          <li>
            <span><?= e($check['label']) ?></span>
            <span class="admin-overview-status <?= $check['ok'] ? 'is-good' : 'is-warning' ?>"><?= e($check['status']) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </aside>
  </div>
</div>
<?php else: ?>
<div class="desk">
<section class="desk-stats" aria-label="Work at a glance">
  <a class="desk-stat" href="certificates.php?status=Waiting+for+receipt">
    <span class="desk-stat-dot is-amber"></span><span class="desk-stat-label">Waiting for receipt</span>
    <strong><?= $openCounts['Waiting for receipt'] ?></strong><small>Send to the treasurer</small>
  </a>
  <a class="desk-stat" href="certificates.php?status=Ready+to+print">
    <span class="desk-stat-dot is-teal"></span><span class="desk-stat-label">Ready to print</span>
    <strong><?= $openCounts['Ready to print'] ?></strong><small>Receipt recorded</small>
  </a>
  <a class="desk-stat" href="certificates.php?status=Issued">
    <span class="desk-stat-dot is-green"></span><span class="desk-stat-label">Issued today</span>
    <strong><?= $cnt['issued'] ?></strong><small>of <?= $total ?> requested today</small>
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
    <p class="desk-panel-text">Check each receipt against the OR or cash-ticket stub, then talk to the treasurer.</p>
    <ul class="desk-flag-list">
      <?php foreach (array_slice($flagged, 0, 3) as $p): ?>
        <li>
          <div><strong><?= e(payment_label($p)) ?></strong><span><?= e($p['first_name'] . ' ' . $p['last_name']) ?> · <?= peso($p['amount']) ?></span></div>
          <?php if (!empty($p['treasurer_note'])): ?><em title="Treasurer’s note">“<?= e($p['treasurer_note']) ?>”</em><?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($flaggedTotal > 3): ?><p class="desk-more">and <?= $flaggedTotal - 3 ?> more · ask the treasurer for the full list</p><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($importDue || $toExport): ?>
  <div class="desk-panel" role="status">
    <div class="desk-panel-head"><h2><?= notice_icon('info') ?>BIMS resident list</h2></div>
    <dl class="desk-kv">
      <div><dt>Last import</dt><dd><?= $lastImport !== '' ? e(date('M j, Y', strtotime($lastImport))) : 'Never' ?></dd></div>
      <div><dt>Last export</dt><dd><?= $lastExport !== '' ? e(date('M j, Y', strtotime($lastExport))) : 'Never' ?></dd></div>
      <div><dt>Not yet exported</dt><dd><?= $toExport ?> resident<?= $toExport === 1 ? '' : 's' ?></dd></div>
    </dl>
    <?php if ($importDue): ?><p class="desk-panel-text">A re-import of the BIMS export is due (every <?= $syncDays ?> days).</p><?php endif; ?>
    <div class="desk-actions">
      <?php if ($importDue): ?><a class="btn btn-sm btn-outline-teal" href="residents_export.php">Import</a><?php endif; ?>
      <?php if ($toExport): ?><a class="btn btn-sm btn-teal" href="residents_export.php">Export for BIMS</a><?php endif; ?>
    </div>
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

  <div class="desk-panel desk-progress">
    <div class="desk-panel-head"><h2>Today's progress</h2></div>
    <div class="ring" role="img" aria-label="<?= $cnt['issued'] ?> of <?= $total ?> issued today">
      <svg viewBox="0 0 140 140" width="132" height="132">
        <circle cx="70" cy="70" r="58" fill="none" stroke="#e7eeec" stroke-width="10"/>
        <?php if ($cnt['issued'] > 0): ?><circle cx="70" cy="70" r="58" fill="none" stroke="#0f5a54" stroke-width="10" stroke-linecap="round"
                stroke-dasharray="<?= round($dash, 1) ?> <?= round($circ, 1) ?>"/><?php endif; ?>
      </svg>
      <div class="mid"><b><?= $cnt['issued'] ?> of <?= $total ?></b><span>Issued today</span></div>
    </div>
    <?php foreach ([['Waiting for receipt','waiting','#f4a300'],['With a pending case','pending','#e8740c'],['Issued','issued','#0f5a54']] as [$label,$k,$color]): ?>
      <div class="bar-row"><span><i class="desk-dot" style="background:<?= $color ?>"></i><?= $label ?></span><b><?= $cnt[$k] ?></b></div>
      <div class="bar-track"><i style="width:<?= $total ? round($cnt[$k] / $total * 100) : 0 ?>%;background:<?= $color ?>"></i></div>
    <?php endforeach; ?>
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
