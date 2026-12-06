<?php
// Treasurer's own records for the monthly RCD and RAAF: beginning balance and stock of accountable forms,
// forms used for fees other than certificates, and bank deposits. The administrator can only view them.
require_once __DIR__ . '/includes/auth.php';
require_role('treasurer', 'admin');
$isTreasurer = current_user()['role'] === 'treasurer';
$price = ticket_price($pdo);

$valid_date = static fn(string $d): bool => (bool)preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d)
    && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)) && $d <= date('Y-m-d');

$old = ['stock' => [], 'other' => [], 'deposit' => []];
$openForm = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isTreasurer) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $error = '';
    if ($action === 'stock' || $action === 'other') {
        $form = (string)($_POST['form_type'] ?? '');
        $movement = $action === 'other' ? 'Issued for other fees' : ((($_POST['movement'] ?? '') === 'Beginning balance') ? 'Beginning balance' : 'Received');
        $date = trim((string)($_POST['move_date'] ?? ''));
        $from = trim((string)preg_replace('/\s+/', ' ', (string)($_POST['serial_from'] ?? '')));
        $to = trim((string)preg_replace('/\s+/', ' ', (string)($_POST['serial_to'] ?? '')));
        $qtyIn = filter_var($_POST['qty'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $amountIn = trim((string)($_POST['amount'] ?? ''));
        $nature = mb_substr(trim((string)($_POST['nature'] ?? '')), 0, 120);
        $old[$action] = compact('form', 'movement', 'date', 'from', 'to', 'nature') + ['qty' => (string)($_POST['qty'] ?? ''), 'amount' => $amountIn];
        $qty = 0; $amount = null;
        if (!isset(TREASURY_FORMS[$form])) {
            $error = 'Choose the accountable form.';
        } elseif (!$valid_date($date)) {
            $error = 'Choose a valid date (not in the future).';
        } elseif ($form === 'Cash ticket') {
            if ($qtyIn === false) { $error = 'Enter the number of cash-ticket pieces.'; }
            $qty = (int)$qtyIn; $from = ''; $to = '';
        } else {
            $a = serial_int($from); $b = $to === '' ? $a : serial_int($to);
            if ($a === null || $b === null || $b < $a) {
                $error = 'Enter the first and last serial numbers (numbers only; the last may be left blank for one form).';
            } elseif ($b - $a >= 20000) {
                $error = 'That range is too long. Enter one booklet or one batch at a time.';
            } else {
                $qty = $b - $a + 1;
                if ($to === '') { $to = $from; }
            }
        }
        if ($error === '' && $action === 'other') {
            if (!is_numeric($amountIn) || (float)$amountIn <= 0 || (float)$amountIn > 10000000) {
                $error = 'Enter the amount collected.';
            } elseif ($nature === '') {
                $error = 'Write the nature of collection (for example Business permit fee).';
            } else {
                $amount = round((float)$amountIn, 2);
            }
        }
        if ($error === '') {
            $pdo->prepare('INSERT INTO form_movements (form_type, movement, move_date, qty, serial_from, serial_to, amount, nature, recorded_by, recorded_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$form, $movement, $date, $qty, $from !== '' ? $from : null, $to !== '' ? $to : null, $amount, $nature !== '' ? $nature : null, current_user()['id'], now()]);
            audit($pdo, $action === 'other' ? 'Other collection recorded' : 'Accountable forms recorded',
                $movement . ' · ' . TREASURY_FORMS[$form] . ' · ' . $qty . ' pcs' . ($from !== '' ? ' · ' . $from . '–' . $to : '')
                . ($amount !== null ? ' · ' . peso($amount) . ' · ' . $nature : '') . ' · ' . date('M j, Y', strtotime($date)));
            flash('Saved.');
            redirect('treasurer_forms.php');
        }
        flash($error, 'warning');
        $openForm = $action;
    } elseif ($action === 'deposit') {
        $date = trim((string)($_POST['deposit_date'] ?? ''));
        $slip = mb_substr(trim((string)($_POST['slip_no'] ?? '')), 0, 40);
        $amountIn = trim((string)($_POST['amount'] ?? ''));
        $old['deposit'] = ['date' => $date, 'slip' => $slip, 'amount' => $amountIn];
        if (!$valid_date($date)) {
            $error = 'Choose a valid deposit date (not in the future).';
        } elseif ($slip === '') {
            $error = 'Enter the deposit slip number.';
        } elseif (!is_numeric($amountIn) || (float)$amountIn <= 0 || (float)$amountIn > 10000000) {
            $error = 'Enter the amount deposited.';
        } else {
            try {
                $pdo->prepare('INSERT INTO bank_deposits (deposit_date, slip_no, amount, recorded_by, recorded_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$date, $slip, round((float)$amountIn, 2), current_user()['id'], now()]);
                audit($pdo, 'Bank deposit recorded', 'Slip ' . $slip . ' · ' . peso((float)$amountIn) . ' · ' . date('M j, Y', strtotime($date)));
                flash('Deposit saved.');
                redirect('treasurer_forms.php');
            } catch (PDOException $ex) {
                if ($ex->getCode() !== '23000') { throw $ex; }
                $error = 'Deposit slip ' . $slip . ' is already recorded.';
            }
        }
        flash($error, 'warning');
        $openForm = 'deposit';
    } elseif ($action === 'delete_move' || $action === 'delete_deposit') {
        $id = (int)($_POST['id'] ?? 0);
        if ($action === 'delete_move') {
            $st = $pdo->prepare('SELECT * FROM form_movements WHERE id = ?'); $st->execute([$id]);
            if ($m = $st->fetch()) {
                $pdo->prepare('DELETE FROM form_movements WHERE id = ?')->execute([$id]);
                audit($pdo, 'Treasurer entry deleted', $m['movement'] . ' · ' . TREASURY_FORMS[$m['form_type']] . ' · ' . (int)$m['qty'] . ' pcs'
                    . ($m['serial_from'] ? ' · ' . $m['serial_from'] . '–' . $m['serial_to'] : '') . ($m['amount'] !== null ? ' · ' . peso((float)$m['amount']) : '')
                    . ' · ' . date('M j, Y', strtotime($m['move_date'])));
                flash('Entry deleted.');
            }
        } else {
            $st = $pdo->prepare('SELECT * FROM bank_deposits WHERE id = ?'); $st->execute([$id]);
            if ($d = $st->fetch()) {
                $pdo->prepare('DELETE FROM bank_deposits WHERE id = ?')->execute([$id]);
                audit($pdo, 'Bank deposit deleted', 'Slip ' . $d['slip_no'] . ' · ' . peso((float)$d['amount']) . ' · ' . date('M j, Y', strtotime($d['deposit_date'])));
                flash('Deposit deleted.');
            }
        }
        redirect('treasurer_forms.php');
    }
}

$moves = $pdo->query('SELECT m.*, u.full_name FROM form_movements m LEFT JOIN users u ON u.id = m.recorded_by ORDER BY m.move_date DESC, m.id DESC LIMIT 60')->fetchAll();
$deposits = $pdo->query('SELECT d.*, u.full_name FROM bank_deposits d LEFT JOIN users u ON u.id = d.recorded_by ORDER BY d.deposit_date DESC, d.id DESC LIMIT 30')->fetchAll();
$hasBeginning = (int)$pdo->query("SELECT COUNT(*) FROM form_movements WHERE movement = 'Beginning balance'")->fetchColumn() > 0;
$v = static fn(string $form, string $key, string $default = '') => e($old[$form][$key] ?? $default);

$page_title = 'Forms and deposits';
$page_sub = 'Treasurer';
$active = 'treasurer_forms';
include __DIR__ . '/includes/layout_top.php';
?>
<p class="text-secondary mb-3">Your own records for the monthly RCD and RAAF. Certificate receipts come from the secretary&rsquo;s entries; enter here only what BrgyTrace cannot know.<?= help_link('forms-deposits', 'Forms and deposits') ?></p>
<?php if (!$hasBeginning): ?>
  <div class="alert alert-info small">First time here? Start with your <b>beginning balance</b>: the cash-ticket pieces on hand and the OR and check serial numbers not yet used, as in the ending balance of your last RAAF.</div>
<?php endif; ?>

<?php if ($isTreasurer): ?>
<div class="tf-forms mb-3">
  <form method="post" class="card-box" data-tf-form>
    <?= csrf_field() ?><input type="hidden" name="action" value="stock">
    <h2>Stock received</h2>
    <div class="mb-2"><label class="form-label small mb-1">Entry</label>
      <select class="form-select" name="movement">
        <option value="Received" <?= ($old['stock']['movement'] ?? '') !== 'Beginning balance' ? 'selected' : '' ?>>Received from the municipality</option>
        <option value="Beginning balance" <?= ($old['stock']['movement'] ?? '') === 'Beginning balance' ? 'selected' : '' ?>>Beginning balance (first month only)</option>
      </select></div>
    <div class="row g-2 mb-2">
      <div class="col-7"><label class="form-label small mb-1">Form</label>
        <select class="form-select" name="form_type" data-tf-type><?php foreach (TREASURY_FORMS as $k => $label): ?><option value="<?= e($k) ?>" <?= ($old['stock']['form'] ?? '') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
      <div class="col-5"><label class="form-label small mb-1">Date</label><input class="form-control" type="date" name="move_date" max="<?= date('Y-m-d') ?>" value="<?= $v('stock', 'date', date('Y-m-d')) ?>" required></div>
    </div>
    <div class="row g-2 mb-3" data-tf-qty><div class="col-6"><label class="form-label small mb-1">Pieces</label><input class="form-control" type="number" name="qty" min="1" value="<?= $v('stock', 'qty', '200') ?>"></div>
      <div class="col-6 small text-secondary align-self-end pb-2">One stub = 200 pieces (₱<?= number_format(200 * $price) ?>)</div></div>
    <div class="row g-2 mb-3" data-tf-serial hidden><div class="col-6"><label class="form-label small mb-1">First serial no.</label><input class="form-control" name="serial_from" value="<?= $v('stock', 'from') ?>" placeholder="2026 26501"></div>
      <div class="col-6"><label class="form-label small mb-1">Last serial no.</label><input class="form-control" name="serial_to" value="<?= $v('stock', 'to') ?>" placeholder="2026 26550"></div></div>
    <button class="btn btn-teal">Save</button>
  </form>

  <form method="post" class="card-box" data-tf-form>
    <?= csrf_field() ?><input type="hidden" name="action" value="other">
    <h2>Other fees</h2>
    <p class="small text-secondary mb-2">Forms you used for fees other than certificates.</p>
    <div class="row g-2 mb-2">
      <div class="col-7"><label class="form-label small mb-1">Form</label>
        <select class="form-select" name="form_type" data-tf-type><?php foreach (TREASURY_FORMS as $k => $label): ?><option value="<?= e($k) ?>" <?= ($old['other']['form'] ?? '') === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
      <div class="col-5"><label class="form-label small mb-1">Date</label><input class="form-control" type="date" name="move_date" max="<?= date('Y-m-d') ?>" value="<?= $v('other', 'date', date('Y-m-d')) ?>" required></div>
    </div>
    <div class="row g-2 mb-2" data-tf-qty><div class="col-6"><label class="form-label small mb-1">Pieces</label><input class="form-control" type="number" name="qty" min="1" value="<?= $v('other', 'qty') ?>"></div></div>
    <div class="row g-2 mb-2" data-tf-serial hidden><div class="col-6"><label class="form-label small mb-1">First serial no.</label><input class="form-control" name="serial_from" value="<?= $v('other', 'from') ?>"></div>
      <div class="col-6"><label class="form-label small mb-1">Last serial no.</label><input class="form-control" name="serial_to" value="<?= $v('other', 'to') ?>"></div></div>
    <div class="row g-2 mb-3">
      <div class="col-7"><label class="form-label small mb-1">Nature of collection</label><input class="form-control" name="nature" maxlength="120" value="<?= $v('other', 'nature') ?>" placeholder="Business permit fee"></div>
      <div class="col-5"><label class="form-label small mb-1">Amount (PHP)</label><input class="form-control" type="number" name="amount" min="0.01" step="0.01" value="<?= $v('other', 'amount') ?>"></div>
    </div>
    <button class="btn btn-teal">Save</button>
  </form>

  <form method="post" class="card-box">
    <?= csrf_field() ?><input type="hidden" name="action" value="deposit">
    <h2>Bank deposit</h2>
    <div class="mb-2"><label class="form-label small mb-1">Date deposited</label><input class="form-control" type="date" name="deposit_date" max="<?= date('Y-m-d') ?>" value="<?= $v('deposit', 'date', date('Y-m-d')) ?>" required></div>
    <div class="mb-2"><label class="form-label small mb-1">Deposit slip no.</label><input class="form-control" name="slip_no" maxlength="40" value="<?= $v('deposit', 'slip') ?>" required></div>
    <div class="mb-3"><label class="form-label small mb-1">Amount (PHP)</label><input class="form-control" type="number" name="amount" min="0.01" step="0.01" value="<?= $v('deposit', 'amount') ?>" required></div>
    <button class="btn btn-teal">Save</button>
  </form>
</div>
<?php endif; ?>

<div class="card-box mb-3">
  <h2>Accountable forms and other fees</h2>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Date</th><th>Entry</th><th>Form</th><th class="text-end">Pieces</th><th>Serial nos.</th><th>Nature</th><th class="text-end">Amount</th><th>By</th><?php if ($isTreasurer): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($moves as $m): ?>
      <tr>
        <td><?= e(date('M j, Y', strtotime($m['move_date']))) ?></td>
        <td><?= e($m['movement']) ?></td>
        <td><?= e(TREASURY_FORMS[$m['form_type']]) ?></td>
        <td class="text-end"><?= (int)$m['qty'] ?></td>
        <td><?= e($m['serial_from'] ? $m['serial_from'] . ($m['serial_to'] !== $m['serial_from'] ? '–' . $m['serial_to'] : '') : '—') ?></td>
        <td><?= e($m['nature'] ?? '') ?></td>
        <td class="text-end"><?= $m['amount'] !== null ? peso((float)$m['amount']) : '' ?></td>
        <td class="small"><?= e($m['full_name'] ?? '') ?></td>
        <?php if ($isTreasurer): ?><td class="text-end"><form method="post" data-confirm-title="Delete this entry?" data-confirm-ok="Delete" data-confirm-tone="danger" data-confirm="The entry is removed from your monthly reports. The deletion is written to the audit log.">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_move"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
          <button class="btn btn-sm btn-outline-danger">Delete</button></form></td><?php endif; ?>
      </tr>
    <?php endforeach; if (!$moves): ?><tr><td colspan="9" class="text-center text-secondary py-4">No entries yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<div class="card-box">
  <h2>Bank deposits</h2>
  <div class="table-responsive">
  <table class="table-b t-table">
    <thead><tr><th>Date</th><th>Deposit slip no.</th><th class="text-end">Amount</th><th>By</th><?php if ($isTreasurer): ?><th></th><?php endif; ?></tr></thead>
    <tbody>
    <?php foreach ($deposits as $d): ?>
      <tr>
        <td><?= e(date('M j, Y', strtotime($d['deposit_date']))) ?></td>
        <td class="fw-semibold"><?= e($d['slip_no']) ?></td>
        <td class="text-end"><?= peso((float)$d['amount']) ?></td>
        <td class="small"><?= e($d['full_name'] ?? '') ?></td>
        <?php if ($isTreasurer): ?><td class="text-end"><form method="post" data-confirm-title="Delete this deposit?" data-confirm-ok="Delete" data-confirm-tone="danger" data-confirm="The deposit is removed from your RCD. The deletion is written to the audit log.">
          <?= csrf_field() ?><input type="hidden" name="action" value="delete_deposit"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
          <button class="btn btn-sm btn-outline-danger">Delete</button></form></td><?php endif; ?>
      </tr>
    <?php endforeach; if (!$deposits): ?><tr><td colspan="5" class="text-center text-secondary py-4">No deposits yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</div>
<script>
document.querySelectorAll('[data-tf-form]').forEach(form => {
  const type = form.querySelector('[data-tf-type]');
  const qty = form.querySelector('[data-tf-qty]'), serial = form.querySelector('[data-tf-serial]');
  const update = () => { const cash = type.value === 'Cash ticket'; qty.hidden = !cash; serial.hidden = cash; };
  type.addEventListener('change', update); update();
});
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
