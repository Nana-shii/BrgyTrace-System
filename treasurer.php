<?php
// Treasurer: confirms or flags each receipt the secretary recorded, and prints the month's list of certificate receipts
// to check against her own RCD. BrgyTrace keeps only certificate receipts; the RCD and RAAF stay with the treasurer.
// The treasurer cannot change the secretary's records; only the confirmation status and note of a payment.
require_once __DIR__ . '/includes/auth.php';
require_role('treasurer', 'admin');
$isTreasurer = current_user()['role'] === 'treasurer';
$view = ($_GET['view'] ?? '') === 'report' ? 'report' : 'confirm';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_stub') {
    csrf_check();
    // Only the treasurer sets the stub of cash tickets in use; the admin can only view it.
    if (!$isTreasurer) {
        flash('Only the treasurer can change the stub in use.', 'warning');
        redirect('treasurer.php');
    }
    $size = ticket_stub_size($pdo);
    $stubNo = filter_var($_POST['stub'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
    $first = filter_var($_POST['first_piece'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $size]]);
    if ($stubNo === false || $first === false) {
        flash('Enter the stub number and its first unused piece (1 to ' . $size . ').', 'warning');
    } else {
        $old = ticket_stub_setting($pdo);
        save_app_setting($pdo, 'cash_ticket_stub', json_encode(['stub' => (string)$stubNo, 'first_piece' => $first, 'saved_at' => now()]));
        audit($pdo, 'Cash-ticket stub set', 'Stub ' . $stubNo . ', first piece ' . $first
            . ($old['set'] ? ' (was stub ' . $old['stub'] . ', first piece ' . $old['first_piece'] . ')' : ''));
        flash('Stub in use saved: stub ' . $stubNo . ', first piece ' . $first . '. The secretary’s next cash-ticket receipt starts there.');
    }
    redirect('treasurer.php');
}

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

$stubSetting = ticket_stub_setting($pdo);
$stubNext = ticket_suggestion($pdo);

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
    $from = $month . '-01';
    $to = date('Y-m-t', strtotime($from));
    $st = $pdo->prepare('SELECT p.*, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id
                         WHERE p.date_paid BETWEEN ? AND ? ORDER BY p.date_paid, p.receipt_type DESC, p.no_start, p.id');
    $st->execute([$from, $to]);
    $receipts = $st->fetchAll();
    $certs = $certsFor($pdo, array_column($receipts, 'id'));
    $tot = ['Confirmed' => [0, 0.0], 'Pending' => [0, 0.0], 'Flagged' => [0, 0.0]];
    $byType = ['OR' => [0, 0.0], 'Cash ticket' => [0, 0.0]];
    foreach ($receipts as $p) {
        $tot[$p['treasurer_status']][0]++; $tot[$p['treasurer_status']][1] += (float)$p['amount'];
        $k = $p['receipt_type'] === 'Cash ticket' ? 'Cash ticket' : 'OR';
        $byType[$k][0] += $k === 'OR' ? 1 : payment_pieces($p);
        $byType[$k][1] += (float)$p['amount'];
    }
    $printInfo = print_header_info($pdo);
}

if ($isTreasurer) {
    $page_title = $view === 'report' ? 'Certificate receipts of the month' : 'Receipts to confirm';
    $page_sub = 'Treasurer';
    $active = $view === 'report' ? 'treasurer_report' : 'treasurer';
} else {
    // Admin: one "Receipts" page, view only, with the two views as tabs.
    $page_title = 'Receipts';
    $page_sub = 'Records · view only';
    $active = 'receipts';
}
if ($view === 'report') { $page_print = ['label' => 'Print list']; }
include __DIR__ . '/includes/layout_top.php';
?>
<?php if (!$isTreasurer): ?>
<nav class="page-tabs no-print" aria-label="Receipt views">
  <a href="treasurer.php"<?= $view === 'confirm' ? ' class="on" aria-current="page"' : '' ?>>Treasurer&rsquo;s checks</a>
  <a href="treasurer.php?view=report"<?= $view === 'report' ? ' class="on" aria-current="page"' : '' ?>>Month list</a>
</nav>
<?php endif; ?>
<?php if ($view === 'confirm'): ?>
<?php if ($isTreasurer): ?>
<p class="text-secondary mb-3">Compare each receipt with your stub, then Confirm or Flag it.<?= help_link('confirm-receipts', 'Confirming receipts') ?></p>
<?php else: ?>
<p class="text-secondary mb-3">What the treasurer confirmed or flagged in each receipt the secretary recorded. View only: only the treasurer confirms or flags.<?= help_link('confirm-receipts', 'Confirming receipts') ?></p>
<?php endif; ?>

<div class="card-box mb-3" id="stub-in-use">
  <h2>Cash-ticket stub in use<?= help_link('ticket-stub', 'Stub in use') ?></h2>
  <?php if ($isTreasurer): ?>
  <p class="small text-secondary mb-1">Cash tickets have no printed number. Write the stub number on each stub's cover and tear tickets in order; the piece number counts tickets from the start of the stub (1 to <?= (int)ticket_stub_size($pdo) ?>).</p>
  <p class="small text-secondary">Set this when you start a new stub, or when tickets were used for other fees. The secretary’s next cash-ticket receipt starts here.</p>
  <form method="post" class="t-filter" id="stub-form">
    <?= csrf_field() ?><input type="hidden" name="action" value="set_stub">
    <div><label class="form-label small mb-1" for="stub">Stub in use: number</label>
      <input class="form-control" id="stub" name="stub" type="number" min="1" step="1" required value="<?= (int)($stubSetting['set'] ? $stubSetting['stub'] : ($stubNext['stub'] ?? $stubSetting['stub'])) ?>"></div>
    <div><label class="form-label small mb-1" for="first-piece">First piece</label>
      <input class="form-control" id="first-piece" name="first_piece" type="number" min="1" max="<?= ticket_stub_size($pdo) ?>" step="1" required value="<?= (int)($stubSetting['set'] ? $stubSetting['first_piece'] : ($stubNext['stub'] ? $stubNext['piece'] : 1)) ?>"></div>
    <button class="btn btn-teal">Save stub</button>
  </form>
  <?php else: ?>
  <p class="small text-secondary mb-2">View only: only the treasurer sets the stub in use.</p>
  <p class="mb-0" id="stub-view"><?= $stubSetting['set'] ? 'Stub ' . (int)$stubSetting['stub'] . ', first piece ' . (int)$stubSetting['first_piece'] . ' · set ' . e(date('M j, Y', strtotime($stubSetting['saved_at']))) : 'Not set yet by the treasurer.' ?></p>
  <?php endif; ?>
  <p class="small mb-0 mt-2">Next suggestion for the secretary:
    <strong><?= $stubNext['stub'] ? 'stub ' . (int)$stubNext['stub'] . ', piece ' . (int)$stubNext['piece'] : 'stub ' . (int)$stubNext['used_up'] . ' is used up; set the new stub' ?></strong></p>
</div>

<section class="admin-overview-stats mb-3" aria-label="Receipts by status">
  <?php foreach (['Pending' => $isTreasurer ? 'Waiting for you' : 'Waiting for the treasurer', 'Flagged' => 'Flagged', 'Confirmed' => 'Confirmed'] as $k => $label): ?>
    <a class="admin-overview-card<?= $status === $k ? ' active' : '' ?>" href="treasurer.php?status=<?= $k ?>">
      <span><?= $label ?></span><strong><?= $counts[$k] ?></strong><small><?= peso($sums[$k]) ?></small>
    </a>
  <?php endforeach; ?>
  <a class="admin-overview-card<?= $status === 'all' ? ' active' : '' ?>" href="treasurer.php?status=all">
    <span>All receipts</span><strong><?= array_sum($counts) ?></strong><small><?= peso(array_sum($sums)) ?></small>
  </a>
</section>

<div class="card-box">
  <h2><?= e(['Pending' => $isTreasurer ? 'Waiting for you' : 'Waiting for the treasurer', 'Flagged' => 'Flagged receipts', 'Confirmed' => 'Confirmed receipts', 'all' => 'All receipts'][$status]) ?></h2>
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
              <button type="button" class="btn btn-sm btn-outline-attn" data-flag-toggle><?= $p['treasurer_status'] === 'Flagged' ? 'Edit note' : 'Flag' ?></button>
            </div>
            <div class="t-flag-box" hidden>
              <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="What is wrong? e.g. stub shows 0001301" value="<?= e($p['treasurer_note'] ?? '') ?>">
              <div class="t-buttons">
                <button type="button" class="btn btn-sm btn-outline-teal" data-flag-toggle>Cancel</button>
                <button class="btn btn-sm btn-attn" name="decision" value="Flagged">Save flag</button>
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
<p class="text-secondary mb-3 no-print">Every receipt the secretary recorded for a certificate this month<?= $isTreasurer ? '. Use it to check your own RCD' : ', with the treasurer’s check of each. View only' ?>: BrgyTrace keeps only certificate receipts, so other collections are not here.<?= help_link('receipt-list', 'Certificate receipts of the month') ?></p>
<div class="card-box mb-3 no-print">
  <form class="t-filter" method="get">
    <input type="hidden" name="view" value="report">
    <div><label class="form-label small mb-1" for="month">Month</label><input class="form-control" id="month" type="month" name="month" value="<?= e($month) ?>" max="<?= date('Y-m') ?>"></div>
    <button class="btn btn-teal">Show</button>
    <?= print_button($page_print) ?>
  </form>
</div>

<?php if ($tot['Pending'][0] || $tot['Flagged'][0]): ?>
<div class="notice <?= $tot['Flagged'][0] ? 'notice-danger' : 'notice-warning' ?> no-print" role="status">
  <?= notice_icon($tot['Flagged'][0] ? 'danger' : 'warning') ?>
  <div class="notice-body">
    <p class="notice-title">This month is not fully checked yet</p>
    <p class="notice-text">
      <?php if ($tot['Pending'][0]): ?><?= $tot['Pending'][0] ?> receipt<?= $tot['Pending'][0] === 1 ? ' is' : 's are' ?> still waiting for <?= $isTreasurer ? 'your' : 'the treasurer’s' ?> confirmation.<?php endif; ?>
      <?php if ($tot['Flagged'][0]): ?> <?= $tot['Flagged'][0] ?> flagged receipt<?= $tot['Flagged'][0] === 1 ? ' is' : 's are' ?> not yet fixed by the secretary.<?php endif; ?>
      <?= $isTreasurer ? 'Check them before you print the list.' : 'The list is final only when every receipt is confirmed.' ?>
    </p>
  </div>
  <div class="notice-actions">
    <?php if ($tot['Pending'][0]): ?><a class="notice-action" href="treasurer.php?status=Pending"><?= $isTreasurer ? 'Check waiting' : 'View waiting' ?></a><?php endif; ?>
    <?php if ($tot['Flagged'][0]): ?><a class="notice-action" href="treasurer.php?status=Flagged">View flagged</a><?php endif; ?>
  </div>
</div>
<?php endif; ?>

<section class="admin-overview-stats mb-3 no-print" aria-label="Totals of the month">
  <article class="admin-overview-card"><span>Official receipts</span><strong><?= $byType['OR'][0] ?></strong><small><?= peso($byType['OR'][1]) ?></small></article>
  <article class="admin-overview-card"><span>Cash tickets</span><strong><?= $byType['Cash ticket'][0] ?> pcs</strong><small><?= peso($byType['Cash ticket'][1]) ?></small></article>
  <article class="admin-overview-card"><span>Confirmed</span><strong><?= peso($tot['Confirmed'][1]) ?></strong><small><?= $tot['Confirmed'][0] ?> receipt<?= $tot['Confirmed'][0] === 1 ? '' : 's' ?></small></article>
  <article class="admin-overview-card"><span>Total</span><strong><?= peso($byType['OR'][1] + $byType['Cash ticket'][1]) ?></strong><small><?= count($receipts) ?> receipt<?= count($receipts) === 1 ? '' : 's' ?></small></article>
</section>

<div class="card-box">
  <?php render_print_header($printInfo, 'CERTIFICATE RECEIPTS', strtoupper(date('F Y', strtotime($from))), ['Receipts recorded in BrgyTrace for certificate fees only']); ?>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Date paid</th><th>Receipt</th><th>Payor</th><th>Certificates</th><th class="text-end">Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($receipts as $p): ?>
      <tr>
        <td class="small"><?= e(date('M j, Y', strtotime($p['date_paid']))) ?></td>
        <td class="fw-semibold"><?= e(payment_label($p)) ?></td>
        <td><?= e($p['first_name'] . ' ' . $p['last_name']) ?></td>
        <td class="small">
          <?php foreach ($certs[(int)$p['id']] ?? [] as $c): ?><div><?= e($c['cert_type']) ?> <span class="text-secondary"><?= e($c['control_no'] ?: '') ?></span></div><?php endforeach; ?>
          <?php if (empty($certs[(int)$p['id']])): ?><span class="text-secondary">—</span><?php endif; ?>
        </td>
        <td class="text-end fw-semibold"><?= peso($p['amount']) ?></td>
        <td class="small"><?= treasurer_status_pill($p['treasurer_status']) ?><?php if ($p['treasurer_note']): ?><div class="t-note"><?= e($p['treasurer_note']) ?></div><?php endif; ?></td>
      </tr>
    <?php endforeach; if (!$receipts): ?><tr><td colspan="6" class="text-center text-secondary py-4">No certificate receipts in <?= e(date('F Y', strtotime($from))) ?>.</td></tr><?php endif; ?>
    </tbody>
    <?php if ($receipts): ?><tfoot><tr><th colspan="4">Total &middot; <?= $byType['OR'][0] ?> OR, <?= $byType['Cash ticket'][0] ?> cash-ticket pieces</th><th class="text-end"><?= peso($byType['OR'][1] + $byType['Cash ticket'][1]) ?></th><th class="small"><?= $tot['Confirmed'][0] ?> confirmed, <?= $tot['Pending'][0] ?> waiting, <?= $tot['Flagged'][0] ?> flagged</th></tr></tfoot><?php endif; ?>
  </table>
  </div>
  <div class="rp-foot"><span></span><span class="rp-printed">Date printed: <?= e(date('F j, Y, g:i A')) ?></span></div>
  <?php render_print_signatures($printInfo); ?>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
