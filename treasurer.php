<?php
// Treasurer: confirms or flags each receipt the secretary recorded, and reads the monthly RCD and RAAF.
// The treasurer cannot change the secretary's records; only the confirmation status and note of a payment.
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
    $month = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
    $data = treasury_month($pdo, $month);
}

$page_title = $view === 'report' ? 'Monthly reports (RCD and RAAF)' : 'Receipts to confirm';
$page_sub = 'Treasurer';
$active = $view === 'report' ? 'treasurer_report' : 'treasurer';
include __DIR__ . '/includes/layout_top.php';
?>
<?php if ($view === 'confirm'): ?>
<p class="text-secondary mb-3">Compare each receipt with your stub, then Confirm or Flag it.<?= help_link('confirm-receipts', 'Confirming receipts') ?></p>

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
<div class="card-box mb-3">
  <form class="t-filter" method="get">
    <input type="hidden" name="view" value="report">
    <div><label class="form-label small mb-1" for="month">Month</label><input class="form-control" id="month" type="month" name="month" value="<?= e($month) ?>" max="<?= date('Y-m') ?>"></div>
    <button class="btn btn-teal">Show</button>
    <div class="ms-auto d-flex gap-2">
      <a class="btn btn-outline-teal" target="_blank" href="treasurer_print.php?r=rcd&amp;month=<?= e($month) ?>">Print RCD</a>
      <a class="btn btn-outline-teal" target="_blank" href="treasurer_print.php?r=raaf&amp;month=<?= e($month) ?>">Print RAAF</a>
    </div>
  </form>
</div>

<?php if ($data['unconfirmed'] || $data['flagged']): ?>
<div class="alert alert-warning small">
  <?php if ($data['unconfirmed']): ?><b><?= $data['unconfirmed'] ?> receipt<?= $data['unconfirmed'] === 1 ? '' : 's' ?></b> of this month <?= $data['unconfirmed'] === 1 ? 'is' : 'are' ?> still waiting for your confirmation. <a href="treasurer.php?status=Pending">Check <?= $data['unconfirmed'] === 1 ? 'it' : 'them' ?></a> before you sign.<?php endif; ?>
  <?php if ($data['flagged']): ?> <b><?= $data['flagged'] ?> flagged receipt<?= $data['flagged'] === 1 ? ' is' : 's are' ?></b> left out of the reports until fixed.<?php endif; ?>
</div>
<?php endif; ?>

<div class="t-stats mb-3">
  <div class="t-stat"><span class="t-stat-label">Beginning balance</span><span class="t-stat-value"><?= peso($data['beginning_cash']) ?></span><span class="t-stat-sub">Cash not yet deposited</span></div>
  <div class="t-stat"><span class="t-stat-label">Collections</span><span class="t-stat-value"><?= peso($data['collected']) ?></span><span class="t-stat-sub"><?= count($data['collections']) ?> line<?= count($data['collections']) === 1 ? '' : 's' ?> in Part A</span></div>
  <div class="t-stat"><span class="t-stat-label">Deposits</span><span class="t-stat-value"><?= peso($data['deposited']) ?></span><span class="t-stat-sub"><?= count($data['deposits']) ?> deposit slip<?= count($data['deposits']) === 1 ? '' : 's' ?></span></div>
  <div class="t-stat t-stat-green"><span class="t-stat-label">Balance</span><span class="t-stat-value"><?= peso($data['ending_cash']) ?></span><span class="t-stat-sub">Cash on hand at month end</span></div>
</div>

<div class="card-box mb-3">
  <h2 class="mb-1">Report on Collections and Deposits<?= help_link('collections', 'Monthly RCD and RAAF') ?></h2>
  <p class="small text-secondary">Preview. Press Print RCD for the portrait copy you sign.</p>
  <div class="tf-preview"><?php render_rcd($pdo, $data); ?></div>
</div>
<div class="card-box">
  <h2 class="mb-1">Report of Accountability for Accountable Forms</h2>
  <p class="small text-secondary">Enter stock received, forms used for other fees, and deposits in <a href="treasurer_forms.php">Forms and deposits</a>.</p>
  <div class="tf-preview"><?php render_raaf($pdo, $data); ?></div>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
