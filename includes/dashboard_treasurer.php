<?php
// Treasurer dashboard: today's and this month's collections, receipts waiting, flagged receipts, latest receipts.
// Included by dashboard.php for the treasurer role.
$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$sumSince = function (string $from, string $to) use ($pdo): array {
    $st = $pdo->prepare('SELECT COUNT(*) n, COALESCE(SUM(amount), 0) total FROM payments WHERE date_paid BETWEEN ? AND ?');
    $st->execute([$from, $to]);
    $r = $st->fetch();
    return [(int)$r['n'], (float)$r['total']];
};
[$todayCount, $todayTotal] = $sumSince($today, $today);
[$monthCount, $monthTotal] = $sumSince($monthStart, $today);

$byStatus = ['Pending' => [0, 0.0], 'Flagged' => [0, 0.0]];
foreach ($pdo->query("SELECT treasurer_status s, COUNT(*) n, COALESCE(SUM(amount), 0) t FROM payments WHERE treasurer_status IN ('Pending', 'Flagged') GROUP BY treasurer_status") as $r) {
    $byStatus[$r['s']] = [(int)$r['n'], (float)$r['t']];
}
$oldDays = 3;
$oldSt = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE treasurer_status = 'Pending' AND date_paid < ?");
$oldSt->execute([date('Y-m-d', strtotime("-$oldDays days"))]);
$oldWaiting = (int)$oldSt->fetchColumn();

$flaggedList = $pdo->query("SELECT p.*, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id
                            WHERE p.treasurer_status = 'Flagged' ORDER BY p.confirmed_at DESC LIMIT 6")->fetchAll();
$latest = $pdo->query('SELECT p.*, r.first_name, r.last_name, u.full_name AS recorded_by_name FROM payments p
                       JOIN residents r ON r.id = p.resident_id LEFT JOIN users u ON u.id = p.recorded_by
                       ORDER BY p.recorded_at DESC, p.id DESC LIMIT 5')->fetchAll();

// Collections per day this week (Monday to Sunday), by date paid.
$monday = date('Y-m-d', strtotime('monday this week'));
$weekSt = $pdo->prepare('SELECT date_paid d, COALESCE(SUM(amount), 0) t FROM payments WHERE date_paid BETWEEN ? AND ? GROUP BY date_paid');
$weekSt->execute([$monday, date('Y-m-d', strtotime($monday . ' +6 days'))]);
$weekSums = [];
foreach ($weekSt as $r) { $weekSums[$r['d']] = (float)$r['t']; }
$weekDays = [];
for ($i = 0; $i < 7; $i++) {
    $d = date('Y-m-d', strtotime($monday . " +$i days"));
    $weekDays[] = ['date' => $d, 'label' => date('D', strtotime($d)), 'total' => $weekSums[$d] ?? 0.0];
}
$weekMax = max(1.0, ...array_column($weekDays, 'total'));
$weekTotal = array_sum(array_column($weekDays, 'total'));

$page_title = 'Collections desk';
$page_sub = 'Barangay ' . app_setting($pdo, 'barangay_name', BRGY_NAME) . ' · ' . date('l, M j, Y');
$active = 'dashboard';
include __DIR__ . '/layout_top.php';
?>
<section class="tiles">
  <a class="tile tile-primary" href="treasurer.php"><span class="b"><?= icon('shield') ?></span>Receipts to confirm<?php if ($byStatus['Pending'][0]): ?> <span class="td-badge"><?= $byStatus['Pending'][0] ?></span><?php endif; ?></a>
  <a class="tile" href="treasurer.php?view=report"><span class="b"><?= icon('audit') ?></span>Receipts of the month</a>
</section>

<?php if ($oldWaiting): ?>
  <div class="notice notice-warning" role="status">
    <?= notice_icon('warning') ?>
    <div class="notice-body">
      <p class="notice-title"><?= $oldWaiting ?> receipt<?= $oldWaiting === 1 ? '' : 's' ?> still waiting after <?= $oldDays ?> days</p>
      <p class="notice-text">Check <?= $oldWaiting === 1 ? 'it' : 'them' ?> against your stubs.<?= help_link('confirm-receipts', 'Confirming receipts') ?></p>
    </div>
    <div class="notice-actions"><a class="notice-action" href="treasurer.php?status=Pending">Check now</a></div>
  </div>
<?php endif; ?>

<section class="desk-stats mb-3" aria-label="Collections">
  <div class="desk-stat">
    <span class="desk-stat-dot is-teal"></span><span class="desk-stat-label">Collected today</span>
    <strong><?= peso($todayTotal) ?></strong><small><?= $todayCount ?> receipt<?= $todayCount === 1 ? '' : 's' ?></small>
  </div>
  <a class="desk-stat" href="treasurer.php?view=report">
    <span class="desk-stat-dot is-green"></span><span class="desk-stat-label">This month</span>
    <strong><?= peso($monthTotal) ?></strong><small><?= $monthCount ?> receipt<?= $monthCount === 1 ? '' : 's' ?> &middot; <?= e(date('F')) ?></small>
  </a>
  <a class="desk-stat" href="treasurer.php?status=Pending">
    <span class="desk-stat-dot is-grey"></span><span class="desk-stat-label">Waiting for you</span>
    <strong><?= $byStatus['Pending'][0] ?></strong><small><?= peso($byStatus['Pending'][1]) ?> to check</small>
  </a>
  <a class="desk-stat <?= $byStatus['Flagged'][0] ? 'is-alert' : '' ?>" href="treasurer.php?status=Flagged">
    <span class="desk-stat-dot is-red"></span><span class="desk-stat-label">Flagged</span>
    <strong><?= $byStatus['Flagged'][0] ?></strong><small><?= $byStatus['Flagged'][0] ? 'Waiting to be fixed' : 'None' ?></small>
  </a>
</section>

<section class="dash-grid">
  <div class="d-flex flex-column gap-3">
    <div class="card-box">
      <div class="d-flex justify-content-between"><h2>Latest receipts</h2><a href="treasurer.php?status=all" class="small fw-semibold">See all</a></div>
      <div class="table-responsive">
      <table class="table-b td-table">
        <thead><tr><th>Receipt</th><th>Resident</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($latest as $p): ?>
          <tr>
            <td><div class="fw-semibold"><?= e(payment_label($p)) ?></div><div class="small text-secondary">Recorded <?= e(date('M j, Y, g:i A', strtotime($p['recorded_at']))) ?><?= !empty($p['recorded_by_name']) ? ' by ' . e($p['recorded_by_name']) : '' ?></div></td>
            <td><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
            <td class="text-end fw-semibold"><?= peso($p['amount']) ?></td>
            <td><?= treasurer_status_pill($p['treasurer_status']) ?></td>
          </tr>
        <?php endforeach; if (!$latest): ?>
          <tr><td colspan="4" class="text-center text-secondary py-4">No receipts recorded yet.</td></tr>
        <?php endif; ?>
        </tbody>
      </table>
      </div>
      <?php if ($byStatus['Pending'][0]): ?><a class="btn btn-teal mt-3" href="treasurer.php?status=Pending">Check <?= $byStatus['Pending'][0] ?> waiting receipt<?= $byStatus['Pending'][0] === 1 ? '' : 's' ?></a><?php endif; ?>
    </div>

    <div class="card-box">
      <div class="d-flex justify-content-between"><h2>Collections this week</h2><span class="small text-secondary"><?= peso($weekTotal) ?> &middot; by date paid</span></div>
      <div class="chart td-chart">
        <?php foreach ($weekDays as $d): ?>
          <div class="<?= $d['date'] === $today ? 'today' : '' ?>" title="<?= e(date('M j, Y', strtotime($d['date'])) . ': ' . peso($d['total'])) ?>"><?= $d['total'] > 0 ? e(number_format($d['total'])) : '0' ?><i style="height:<?= max(3, round($d['total'] / $weekMax * 100)) ?>px"></i><span><?= e($d['label']) ?></span></div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="card-box">
    <div class="d-flex justify-content-between"><h2>Flagged receipts</h2><?php if ($flaggedList): ?><a href="treasurer.php?status=Flagged" class="small fw-semibold">Open</a><?php endif; ?></div>
    <?php if ($flaggedList): ?>
      <p class="small text-secondary">Open each corrected receipt and press Confirm.<?= help_link('confirm-receipts', 'Confirming receipts') ?></p>
      <ul class="td-flag-list">
        <?php foreach ($flaggedList as $p): ?>
          <li>
            <div class="d-flex justify-content-between gap-2"><strong><?= e(payment_label($p)) ?></strong><span class="fw-semibold"><?= peso($p['amount']) ?></span></div>
            <div class="small text-secondary"><?= e($p['first_name'] . ' ' . $p['last_name']) ?><?= $p['confirmed_at'] ? ' &middot; flagged ' . e(date('M j, Y', strtotime($p['confirmed_at']))) : '' ?></div>
            <?php if ($p['treasurer_note']): ?><div class="t-note"><?= e($p['treasurer_note']) ?></div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php else: ?>
      <div class="td-empty"><span class="pill pill-green">All clear</span><p class="small text-secondary mb-0 mt-2">No flagged receipts. Every problem you reported has been checked.</p></div>
    <?php endif; ?>
  </div>
</section>
<?php include __DIR__ . '/layout_bottom.php'; ?>
