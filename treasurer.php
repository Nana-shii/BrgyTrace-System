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
    $sql = 'SELECT p.*, r.first_name, r.last_name, u.full_name AS recorded_by_name
            FROM payments p JOIN residents r ON r.id = p.resident_id LEFT JOIN users u ON u.id = p.recorded_by';
    $args = [];
    if ($status !== 'all') { $sql .= ' WHERE p.treasurer_status = ?'; $args[] = $status; }
    $st = $pdo->prepare($sql . ' ORDER BY p.date_paid DESC, p.id DESC LIMIT 300');
    $st->execute($args);
    $payments = $st->fetchAll();
    $certs = $certsFor($pdo, array_column($payments, 'id'));
    $counts = [];
    foreach ($pdo->query('SELECT treasurer_status, COUNT(*) n FROM payments GROUP BY treasurer_status') as $row) { $counts[$row['treasurer_status']] = (int)$row['n']; }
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
    foreach ($payments as $p) {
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
<div class="card-box">
  <p class="small text-secondary">Check each receipt the secretary recorded against your OR and cash-ticket stubs. Confirm it if it matches, or flag it with a note. Flagged receipts appear on the secretary's dashboard and in the collections report.</p>
  <div class="d-flex gap-2 flex-wrap mb-3">
    <?php foreach (['Pending' => 'Waiting', 'Flagged' => 'Flagged', 'Confirmed' => 'Confirmed', 'all' => 'All'] as $k => $label): ?>
      <a class="btn btn-sm <?= $status === $k ? 'btn-teal' : 'btn-outline-teal' ?>" href="treasurer.php?status=<?= $k ?>"><?= $label ?><?= isset($counts[$k]) ? ' (' . $counts[$k] . ')' : '' ?></a>
    <?php endforeach; ?>
  </div>
  <table class="table-b">
    <thead><tr><th>Date paid</th><th>Receipt</th><th>Amount</th><th>Resident</th><th>Certificates</th><th>Recorded by</th><th>Status</th><?php if ($isTreasurer): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td style="text-align:left"><?= e(date('M j, Y', strtotime($p['date_paid']))) ?></td>
        <td style="text-align:left" class="fw-semibold"><?= e(payment_label($p)) ?></td>
        <td style="text-align:left"><?= peso($p['amount']) ?></td>
        <td style="text-align:left"><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
        <td style="text-align:left" class="small"><?php foreach ($certs[(int)$p['id']] ?? [] as $c): ?><?= e(($c['control_no'] ?: '—') . ' · ' . $c['cert_type'] . ' · ' . peso($c['fee'])) ?><br><?php endforeach; ?></td>
        <td style="text-align:left" class="small"><?= e($p['recorded_by_name'] ?? '') ?><br><?= e(date('M j g:i A', strtotime($p['recorded_at']))) ?></td>
        <td style="text-align:left"><?= treasurer_status_pill($p['treasurer_status']) ?><?= $p['treasurer_note'] ? '<div class="small">' . e($p['treasurer_note']) . '</div>' : '' ?></td>
        <?php if ($isTreasurer): ?><td>
          <form method="post" class="d-flex flex-column gap-1" style="min-width:200px">
            <?= csrf_field() ?><input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
            <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="Note (required to flag)">
            <div class="d-flex gap-1">
              <button class="btn btn-sm btn-teal" name="decision" value="Confirmed">Confirm</button>
              <button class="btn btn-sm btn-outline-danger" name="decision" value="Flagged">Flag</button>
            </div>
          </form>
        </td><?php endif; ?>
      </tr>
    <?php endforeach; if (!$payments): ?><tr><td colspan="8" class="text-center text-secondary py-4">No receipts here.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php else: ?>
<div class="card-box">
  <form class="d-flex gap-2 flex-wrap mb-3 no-print" method="get">
    <input type="hidden" name="view" value="report">
    <label class="small">From <input class="form-control" type="date" name="from" value="<?= e($from) ?>"></label>
    <label class="small">To <input class="form-control" type="date" name="to" value="<?= e($to) ?>"></label>
    <button class="btn btn-teal align-self-end">Show</button>
    <button class="btn btn-outline-teal align-self-end" type="button" onclick="window.print()">Print</button>
  </form>
  <h2 class="h5">Certificate collections, <?= e(date('M j, Y', strtotime($from))) ?> to <?= e(date('M j, Y', strtotime($to))) ?></h2>
  <p class="small text-secondary">Arranged like the Report of Collections and Deposits: date, official receipt or cash-ticket number, payor, nature of collection and amount. Compare it with your RCD and your Report of Accountability for Accountable Forms.</p>
  <table class="table-b mb-3">
    <thead><tr><th>Date</th><th>OR / ticket no.</th><th>Payor</th><th>Nature of collection</th><th>Amount</th><th>Treasurer</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td style="text-align:left"><?= e(date('m/d/Y', strtotime($p['date_paid']))) ?></td>
        <td style="text-align:left"><?= e(payment_label($p)) ?></td>
        <td style="text-align:left"><?= e(full_name($p)) ?></td>
        <td style="text-align:left" class="small">Certificate fee<?php foreach ($certs[(int)$p['id']] ?? [] as $c): ?> · <?= e($c['cert_type']) ?><?php endforeach; ?></td>
        <td style="text-align:right"><?= number_format((float)$p['amount'], 2) ?></td>
        <td style="text-align:left"><?= e($p['treasurer_status']) ?></td>
      </tr>
    <?php endforeach; if (!$payments): ?><tr><td colspan="6" class="text-center text-secondary py-4">No collections in this period.</td></tr><?php endif; ?>
    </tbody>
    <tfoot>
      <tr><th colspan="4" style="text-align:right">Official receipts</th><th style="text-align:right"><?= number_format($totals['OR'], 2) ?></th><th></th></tr>
      <tr><th colspan="4" style="text-align:right">Cash tickets</th><th style="text-align:right"><?= number_format($totals['Cash ticket'], 2) ?></th><th></th></tr>
      <tr><th colspan="4" style="text-align:right">Total</th><th style="text-align:right"><?= number_format($totals['OR'] + $totals['Cash ticket'], 2) ?></th><th></th></tr>
    </tfoot>
  </table>
  <h3 class="h6">Accountable forms used</h3>
  <table class="table-b">
    <thead><tr><th>Form</th><th>Series</th><th>First no.</th><th>Last no.</th><th>Pieces recorded</th><th>Gaps</th></tr></thead>
    <tbody>
    <?php foreach ($ranges as $r): $span = $r['last'] - $r['first'] + 1; ?>
      <tr>
        <td style="text-align:left"><?= e($r['type']) ?></td>
        <td style="text-align:left"><?= e($r['series'] !== '' ? $r['series'] : '—') ?></td>
        <td style="text-align:left"><?= e(str_pad((string)$r['first'], $r['width'], '0', STR_PAD_LEFT)) ?></td>
        <td style="text-align:left"><?= e(str_pad((string)$r['last'], $r['width'], '0', STR_PAD_LEFT)) ?></td>
        <td style="text-align:left"><?= $r['pieces'] ?></td>
        <td style="text-align:left"><?= $span > $r['pieces'] ? '<span class="pill pill-amber">' . ($span - $r['pieces']) . ' not recorded (spoiled or used elsewhere?)</span>' : 'None' ?></td>
      </tr>
    <?php endforeach; if (!$ranges): ?><tr><td colspan="6" class="text-center text-secondary py-4">None.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
