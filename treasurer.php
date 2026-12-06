<?php
// Treasurer: confirms or flags each receipt the secretary recorded, and reads the collections report.
// The treasurer cannot change any record; only the confirmation status and note of a payment.
require_once __DIR__ . '/includes/auth.php';
require_role('treasurer', 'admin');
$isTreasurer = current_user()['role'] === 'treasurer';
$view = ($_GET['view'] ?? '') === 'report' ? 'report' : 'confirm';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isTreasurer) {
    csrf_check();
    $paymentId = (int)($_POST['payment_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    $note = mb_substr(trim((string)($_POST['note'] ?? '')), 0, 255);
    $st = $pdo->prepare('SELECT p.*, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id WHERE p.id = ?');
    $st->execute([$paymentId]);
    $p = $st->fetch();
    if (!$p) {
        flash('Receipt not found.', 'warning');
    } elseif ($decision === 'Flagged' && $note === '') {
        flash('Write what is wrong with the receipt before flagging it.', 'warning');
    } elseif (in_array($decision, ['Confirmed', 'Flagged'], true)) {
        $pdo->prepare('UPDATE payments SET treasurer_status = ?, treasurer_note = ?, confirmed_by = ?, confirmed_at = ? WHERE id = ?')
            ->execute([$decision, $note !== '' ? $note : null, current_user()['id'], now(), $paymentId]);
        audit($pdo, $decision === 'Confirmed' ? 'Receipt confirmed' : 'Receipt flagged',
            payment_label($p) . ' · ' . peso($p['amount']) . ' · ' . $p['first_name'] . ' ' . $p['last_name'] . ($note !== '' ? ' · ' . $note : ''));
        flash($decision === 'Confirmed' ? 'Receipt confirmed.' : 'Receipt flagged. The secretary sees it on her dashboard.');
    }
    redirect('treasurer.php' . (isset($_GET['status']) ? '?status=' . rawurlencode((string)$_GET['status']) : ''));
}

$certsFor = static function (PDO $pdo, array $paymentIds): array {
    if (!$paymentIds) { return []; }
    $rows = $pdo->query('SELECT payment_id, control_no, cert_type, fee FROM certificates WHERE payment_id IN (' . implode(',', array_map('intval', $paymentIds)) . ')')->fetchAll();
    $out = [];
    foreach ($rows as $r) { $out[(int)$r['payment_id']][] = $r; }
    return $out;
};

if ($view === 'confirm') {
    $status = in_array($_GET['status'] ?? '', ['Pending', 'Confirmed', 'Flagged', 'all'], true) ? $_GET['status'] : 'Pending';
    $sql = 'SELECT p.*, r.first_name, r.last_name, u.full_name AS recorded_by_name, cu.full_name AS confirmed_by_name
            FROM payments p JOIN residents r ON r.id = p.resident_id LEFT JOIN users u ON u.id = p.recorded_by
            LEFT JOIN users cu ON cu.id = p.confirmed_by';
    $args = [];
    if ($status !== 'all') { $sql .= ' WHERE p.treasurer_status = ?'; $args[] = $status; }
    $st = $pdo->prepare($sql . ' ORDER BY p.date_paid DESC, p.id DESC LIMIT 300');
    $st->execute($args);
    $payments = $st->fetchAll();
    $certs = $certsFor($pdo, array_column($payments, 'id'));
    $counts = ['Pending' => 0, 'Flagged' => 0, 'Confirmed' => 0];
    $sums = ['Pending' => 0.0, 'Flagged' => 0.0, 'Confirmed' => 0.0];
    foreach ($pdo->query('SELECT treasurer_status, COUNT(*) n, COALESCE(SUM(amount), 0) total FROM payments GROUP BY treasurer_status') as $row) {
        $counts[$row['treasurer_status']] = (int)$row['n'];
        $sums[$row['treasurer_status']] = (float)$row['total'];
    }
} else {
    $from = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01');
    $to = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : date('Y-m-d');
    $st = $pdo->prepare('SELECT p.*, r.first_name, r.middle_name, r.last_name, r.suffix
                         FROM payments p JOIN residents r ON r.id = p.resident_id
                         WHERE p.date_paid BETWEEN ? AND ? ORDER BY p.receipt_type, p.series, p.no_start');
    $st->execute([$from, $to]);
    $payments = $st->fetchAll();
    $certs = $certsFor($pdo, array_column($payments, 'id'));
    $totals = ['OR' => 0.0, 'Cash ticket' => 0.0];
    $ranges = [];   // form type + series => first, last, pieces (accountable forms used)
    $countByType = ['OR' => 0, 'Cash ticket' => 0];
    $notConfirmed = 0;
    foreach ($payments as $p) {
        $countByType[$p['receipt_type']]++;
        if ($p['treasurer_status'] !== 'Confirmed') { $notConfirmed++; }
        $totals[$p['receipt_type']] += (float)$p['amount'];
        $key = $p['receipt_type'] . '|' . $p['series'];
        $end = (int)($p['no_end'] ?? $p['no_start']);
        if (!isset($ranges[$key])) { $ranges[$key] = ['type' => $p['receipt_type'], 'series' => $p['series'], 'first' => (int)$p['no_start'], 'last' => $end, 'pieces' => 0, 'width' => strlen($p['no_text'])]; }
        $ranges[$key]['first'] = min($ranges[$key]['first'], (int)$p['no_start']);
        $ranges[$key]['last'] = max($ranges[$key]['last'], $end);
        $ranges[$key]['pieces'] += $end - (int)$p['no_start'] + 1;
    }
}

$page_title = $view === 'report' ? 'Collections report' : 'Receipts to confirm';
$page_sub = 'Treasurer';
$active = $view === 'report' ? 'treasurer_report' : 'treasurer';
include __DIR__ . '/includes/layout_top.php';
?>
<?php if ($view === 'confirm'): ?>
<p class="text-secondary mb-3">Check each receipt the secretary recorded against your OR and cash-ticket stubs. <strong>Confirm</strong> it if it matches, or <strong>Flag</strong> it with a note. The secretary sees flagged receipts on her dashboard.</p>

<div class="t-stats mb-3">
  <?php foreach (['Pending' => ['Waiting for you', 'amber'], 'Flagged' => ['Flagged', 'red'], 'Confirmed' => ['Confirmed', 'green']] as $k => [$label, $tone]): ?>
    <a class="t-stat t-stat-<?= $tone ?><?= $status === $k ? ' active' : '' ?>" href="treasurer.php?status=<?= $k ?>">
      <span class="t-stat-label"><?= $label ?></span>
      <span class="t-stat-value"><?= $counts[$k] ?></span>
      <span class="t-stat-sub"><?= peso($sums[$k]) ?></span>
    </a>
  <?php endforeach; ?>
  <a class="t-stat<?= $status === 'all' ? ' active' : '' ?>" href="treasurer.php?status=all">
    <span class="t-stat-label">All receipts</span>
    <span class="t-stat-value"><?= array_sum($counts) ?></span>
    <span class="t-stat-sub"><?= peso(array_sum($sums)) ?></span>
  </a>
</div>

<div class="card-box">
  <h2><?= e(['Pending' => 'Waiting for you', 'Flagged' => 'Flagged receipts', 'Confirmed' => 'Confirmed receipts', 'all' => 'All receipts'][$status]) ?></h2>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Receipt</th><th>Resident</th><th>Certificates</th><th class="text-end">Amount</th><th>Recorded by</th><th>Status</th><?php if ($isTreasurer): ?><th class="text-end">Action</th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><div class="fw-semibold"><?= e(payment_label($p)) ?></div><div class="small text-secondary">Paid <?= e(date('M j, Y', strtotime($p['date_paid']))) ?></div></td>
        <td><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
        <td class="small">
          <?php foreach ($certs[(int)$p['id']] ?? [] as $c): ?>
            <div><?= e($c['cert_type']) ?> <span class="text-secondary"><?= e($c['control_no'] ?: '') ?></span></div>
          <?php endforeach; if (empty($certs[(int)$p['id']])): ?><span class="text-secondary">—</span><?php endif; ?>
        </td>
        <td class="text-end fw-semibold"><?= peso($p['amount']) ?></td>
        <td class="small"><?= e($p['recorded_by_name'] ?? '—') ?><div class="text-secondary"><?= e(date('M j, g:i A', strtotime($p['recorded_at']))) ?></div></td>
        <td class="small">
          <?= treasurer_status_pill($p['treasurer_status']) ?>
          <?php if ($p['treasurer_note']): ?><div class="t-note"><?= e($p['treasurer_note']) ?></div><?php endif; ?>
          <?php if ($p['treasurer_status'] !== 'Pending' && $p['confirmed_at']): ?><div class="text-secondary"><?= e(($p['confirmed_by_name'] ?? '') . ' · ' . date('M j', strtotime($p['confirmed_at']))) ?></div><?php endif; ?>
        </td>
        <?php if ($isTreasurer): ?><td class="text-end">
          <form method="post" class="t-action">
            <?= csrf_field() ?><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
            <div class="t-buttons">
              <?php if ($p['treasurer_status'] !== 'Confirmed'): ?><button class="btn btn-sm btn-teal" name="decision" value="Confirmed">Confirm</button><?php endif; ?>
              <button type="button" class="btn btn-sm btn-outline-danger" data-flag-toggle><?= $p['treasurer_status'] === 'Flagged' ? 'Edit note' : 'Flag' ?></button>
            </div>
            <div class="t-flag-box" hidden>
              <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="What is wrong? e.g. stub shows 0001301" value="<?= e($p['treasurer_note'] ?? '') ?>">
              <div class="t-buttons">
                <button type="button" class="btn btn-sm btn-outline-teal" data-flag-toggle>Cancel</button>
                <button class="btn btn-sm btn-danger" name="decision" value="Flagged">Save flag</button>
              </div>
            </div>
          </form>
        </td><?php endif; ?>
      </tr>
    <?php endforeach; if (!$payments): ?><tr><td colspan="7" class="text-center text-secondary py-4"><?= $status === 'Pending' ? 'Nothing to check. All recorded receipts are confirmed or flagged.' : 'No receipts here.' ?></td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<script>
document.querySelectorAll('[data-flag-toggle]').forEach(btn => btn.addEventListener('click', () => {
  const form = btn.closest('form');
  const box = form.querySelector('.t-flag-box');
  box.hidden = !box.hidden;
  form.querySelector('.t-buttons').hidden = !box.hidden;
  if (!box.hidden) { box.querySelector('input').focus(); }
}));
</script>
<?php else: ?>
<div class="card-box mb-3 no-print">
  <form class="t-filter" method="get">
    <input type="hidden" name="view" value="report">
    <div><label class="form-label small mb-1" for="from">From</label><input class="form-control" id="from" type="date" name="from" value="<?= e($from) ?>"></div>
    <div><label class="form-label small mb-1" for="to">To</label><input class="form-control" id="to" type="date" name="to" value="<?= e($to) ?>"></div>
    <button class="btn btn-teal">Show</button>
    <div class="t-quick">
      <a class="btn btn-sm btn-outline-teal" href="treasurer.php?view=report&amp;from=<?= date('Y-m-d') ?>&amp;to=<?= date('Y-m-d') ?>">Today</a>
      <a class="btn btn-sm btn-outline-teal" href="treasurer.php?view=report&amp;from=<?= date('Y-m-01') ?>&amp;to=<?= date('Y-m-d') ?>">This month</a>
    </div>
    <button class="btn btn-outline-teal ms-auto" type="button" onclick="window.print()">Print report</button>
  </form>
</div>

<div class="t-stats mb-3">
  <div class="t-stat"><span class="t-stat-label">Official receipts</span><span class="t-stat-value"><?= peso($totals['OR']) ?></span><span class="t-stat-sub"><?= $countByType['OR'] ?> receipt<?= $countByType['OR'] === 1 ? '' : 's' ?></span></div>
  <div class="t-stat"><span class="t-stat-label">Cash tickets</span><span class="t-stat-value"><?= peso($totals['Cash ticket']) ?></span><span class="t-stat-sub"><?= $countByType['Cash ticket'] ?> payment<?= $countByType['Cash ticket'] === 1 ? '' : 's' ?></span></div>
  <div class="t-stat t-stat-green"><span class="t-stat-label">Total collected</span><span class="t-stat-value"><?= peso($totals['OR'] + $totals['Cash ticket']) ?></span><span class="t-stat-sub"><?= count($payments) ?> payment<?= count($payments) === 1 ? '' : 's' ?></span></div>
  <a class="t-stat <?= $notConfirmed ? 't-stat-amber' : '' ?>" href="treasurer.php?status=Pending"><span class="t-stat-label">Not yet confirmed</span><span class="t-stat-value"><?= $notConfirmed ?></span><span class="t-stat-sub"><?= $notConfirmed ? 'Check before you sign the RCD' : 'All confirmed' ?></span></a>
</div>

<div class="card-box mb-3">
  <h2 class="mb-1">Certificate collections</h2>
  <p class="small text-secondary"><?= e(date('M j, Y', strtotime($from))) ?> to <?= e(date('M j, Y', strtotime($to))) ?> · arranged like the Report of Collections and Deposits. Compare it with your RCD.</p>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Date</th><th>OR / ticket no.</th><th>Payor</th><th>Nature of collection</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= e(date('m/d/Y', strtotime($p['date_paid']))) ?></td>
        <td class="fw-semibold"><?= e(payment_label($p)) ?></td>
        <td><?= e(full_name($p)) ?></td>
        <td class="small">Certificate fee<?php foreach ($certs[(int)$p['id']] ?? [] as $c): ?> · <?= e($c['cert_type']) ?><?php endforeach; ?></td>
        <td class="text-end"><?= number_format((float)$p['amount'], 2) ?></td>
        <td><?= treasurer_status_pill($p['treasurer_status']) ?></td>
      </tr>
    <?php endforeach; if (!$payments): ?><tr><td colspan="6" class="text-center text-secondary py-4">No collections in this period.</td></tr><?php endif; ?>
    </tbody>
    <?php if ($payments): ?>
    <tfoot class="t-totals">
      <tr><td colspan="4" class="text-end">Official receipts</td><td class="text-end"><?= number_format($totals['OR'], 2) ?></td><td></td></tr>
      <tr><td colspan="4" class="text-end">Cash tickets</td><td class="text-end"><?= number_format($totals['Cash ticket'], 2) ?></td><td></td></tr>
      <tr class="t-grand"><td colspan="4" class="text-end">Total</td><td class="text-end"><?= number_format($totals['OR'] + $totals['Cash ticket'], 2) ?></td><td></td></tr>
    </tfoot>
    <?php endif; ?>
  </table>
  </div>
</div>

<div class="card-box">
  <h2 class="mb-1">Accountable forms used</h2>
  <p class="small text-secondary">First and last number of each booklet used in this period. A gap means numbers that were not recorded in BrgyTrace: spoiled, cancelled, or used for another collection.</p>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Form</th><th>Series</th><th>First no.</th><th>Last no.</th><th class="text-end">Pieces recorded</th><th>Gaps</th></tr></thead>
    <tbody>
    <?php foreach ($ranges as $r): $span = $r['last'] - $r['first'] + 1; ?>
      <tr>
        <td><?= e($r['type'] === 'OR' ? 'Official receipt' : 'Cash ticket') ?></td>
        <td><?= e($r['series'] !== '' ? $r['series'] : '—') ?></td>
        <td><?= e(str_pad((string)$r['first'], $r['width'], '0', STR_PAD_LEFT)) ?></td>
        <td><?= e(str_pad((string)$r['last'], $r['width'], '0', STR_PAD_LEFT)) ?></td>
        <td class="text-end"><?= $r['pieces'] ?></td>
        <td><?= $span > $r['pieces'] ? '<span class="pill pill-amber">' . ($span - $r['pieces']) . ' not recorded</span>' : '<span class="pill pill-green">None</span>' ?></td>
      </tr>
    <?php endforeach; if (!$ranges): ?><tr><td colspan="6" class="text-center text-secondary py-4">None.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
