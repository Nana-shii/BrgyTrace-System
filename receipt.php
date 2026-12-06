<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$id = (int)filter_var($_GET['id'] ?? 0, FILTER_VALIDATE_INT);
$st = $pdo->prepare(
    'SELECT c.*, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok
     FROM certificates c JOIN residents r ON r.id = c.resident_id WHERE c.id = ?'
);
$st->execute([$id]);
$c = $st->fetch();
if (!$c) { http_response_code(404); exit('Request not found.'); }
if ($c['status'] !== 'Waiting for receipt' || (float)$c['fee'] <= 0 || $c['cert_type'] === '') {
    redirect(($c['cert_type'] === '' ? 'issue.php?draft_id=' . $id . '&resident_id=' . (int)$c['resident_id'] : 'template.php?id=' . $id));
}

$fee = (float)$c['fee'];
$ticketPrice = max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
$cashAllowed = !$c['has_pending_case'];          // a resident with a blotter case always gets an OR
$err = '';

// Last ticket recorded in each booklet series (suggests the next first ticket)
$lastBySeries = [];
foreach ($pdo->query('SELECT series, MAX(COALESCE(no_end, no_start)) AS last_no, MAX(LENGTH(no_text)) AS width
                      FROM payments WHERE receipt_type = "Cash ticket" GROUP BY series') as $row) {
    $lastBySeries[$row['series']] = ['last' => (int)$row['last_no'], 'width' => (int)$row['width']];
}

// ORs of the same resident from the last 7 days that still have money left for another certificate
$shareable = $pdo->prepare(
    'SELECT p.*, COALESCE((SELECT SUM(c2.fee) FROM certificates c2 WHERE c2.payment_id = p.id), 0) AS used
     FROM payments p
     WHERE p.resident_id = ? AND p.receipt_type = "OR" AND p.treasurer_status <> "Flagged" AND p.date_paid >= ?
     ORDER BY p.date_paid DESC, p.id DESC'
);
$shareable->execute([(int)$c['resident_id'], date('Y-m-d', strtotime('-7 days'))]);
$shareablePayments = array_values(array_filter($shareable->fetchAll(), static fn($p) => (float)$p['amount'] - (float)$p['used'] >= $fee - 0.001));

$mode = 'new';
$receiptType = 'OR';
$orNo = '';
$series = '';
$ticketFirst = '';
$ticketLast = '';
$amount = number_format($fee, 2, '.', '');
$datePaid = date('Y-m-d');
$existingId = 0;

function receipt_valid_date(string $d): bool {
    return (bool)preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))
        && $d <= date('Y-m-d');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $mode = ($_POST['mode'] ?? 'new') === 'existing' ? 'existing' : 'new';
    $receiptType = ($_POST['receipt_type'] ?? 'OR') === 'Cash ticket' ? 'Cash ticket' : 'OR';
    $orNo = trim((string)($_POST['or_no'] ?? ''));
    $series = strtoupper(trim((string)($_POST['series'] ?? '')));
    $ticketFirst = trim((string)($_POST['ticket_first'] ?? ''));
    $ticketLast = trim((string)($_POST['ticket_last'] ?? ''));
    $amount = trim((string)($_POST['amount'] ?? ''));
    $datePaid = trim((string)($_POST['date_paid'] ?? ''));
    $existingId = (int)($_POST['payment_id'] ?? 0);
    $payment = null;

    if ($mode === 'existing') {
        foreach ($shareablePayments as $p) {
            if ((int)$p['id'] === $existingId) { $payment = $p; }
        }
        if (!$payment) {
            $err = 'Choose one of the listed receipts, or record a new one.';
        }
    } else {
        if ($receiptType === 'Cash ticket' && !$cashAllowed) {
            $err = 'This resident has a blotter case, so the receipt must be an official receipt (OR).';
        } elseif (!receipt_valid_date($datePaid)) {
            $err = 'Choose a valid date paid (not in the future).';
        } elseif ($receiptType === 'OR') {
            if (!preg_match('/\A\d{1,18}\z/', $orNo)) {
                $err = 'The OR number must contain numbers only (no letters, spaces or symbols).';
            } elseif (!is_numeric($amount) || (float)$amount < $fee || (float)$amount > 100000) {
                $err = 'The amount on the OR must be at least the fee of ' . peso($fee) . '.';
            } else {
                $dup = $pdo->prepare('SELECT p.date_paid, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id
                                      WHERE p.receipt_type = "OR" AND p.series = "" AND p.no_start = ? LIMIT 1');
                $dup->execute([(int)$orNo]);
                if ($used = $dup->fetch()) {
                    $err = 'OR ' . $orNo . ' was already recorded on ' . date('M j, Y', strtotime($used['date_paid'])) . ' for '
                        . $used['first_name'] . ' ' . $used['last_name'] . '. Check the OR and enter the number again.';
                    audit($pdo, 'Duplicate receipt rejected', 'OR ' . $orNo . ' · ' . full_name($c));
                }
            }
        } else {
            $pieces = $fee / $ticketPrice;
            if (!preg_match('/\A[A-Z0-9-]{0,30}\z/', $series)) {
                $err = 'The booklet series may contain letters, numbers and dashes only.';
            } elseif (!preg_match('/\A\d{1,12}\z/', $ticketFirst) || !preg_match('/\A\d{1,12}\z/', $ticketLast)) {
                $err = 'Enter the first and last cash ticket numbers (digits only).';
            } elseif (floor($pieces) != $pieces || (int)$ticketLast - (int)$ticketFirst + 1 !== (int)$pieces) {
                $err = peso($fee) . ' is ' . rtrim(rtrim(number_format($pieces, 2), '0'), '.') . ' tickets at ' . peso($ticketPrice)
                    . ' each. The first and last ticket numbers must cover exactly that many tickets.';
            } else {
                // Numbers are compared as integers and only within the same booklet series.
                $dup = $pdo->prepare('SELECT p.no_text, p.no_end_text, r.first_name, r.last_name FROM payments p JOIN residents r ON r.id = p.resident_id
                                      WHERE p.receipt_type = "Cash ticket" AND p.series = ?
                                        AND p.no_start <= ? AND COALESCE(p.no_end, p.no_start) >= ? LIMIT 1');
                $dup->execute([$series, (int)$ticketLast, (int)$ticketFirst]);
                if ($used = $dup->fetch()) {
                    $err = 'Tickets ' . $used['no_text'] . ' to ' . ($used['no_end_text'] ?? $used['no_text']) . ($series !== '' ? ' of series ' . $series : '')
                        . ' were already recorded for ' . $used['first_name'] . ' ' . $used['last_name'] . '. Check the tickets and try again.';
                    audit($pdo, 'Duplicate receipt rejected', 'Cash tickets ' . ($series !== '' ? $series . ' · ' : '') . $ticketFirst . ' to ' . $ticketLast . ' · ' . full_name($c));
                }
            }
        }
    }

    if ($err === '') {
        $pdo->beginTransaction();
        try {
            if (!$payment) {
                $pdo->prepare(
                    'INSERT INTO payments (resident_id, receipt_type, series, no_start, no_end, no_text, no_end_text, amount, date_paid, recorded_by, recorded_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute($receiptType === 'OR'
                    ? [(int)$c['resident_id'], 'OR', '', (int)$orNo, null, $orNo, null, (float)$amount, $datePaid, current_user()['id'], now()]
                    : [(int)$c['resident_id'], 'Cash ticket', $series, (int)$ticketFirst, (int)$ticketLast, $ticketFirst, $ticketLast, $fee, $datePaid, current_user()['id'], now()]);
                $paymentId = (int)$pdo->lastInsertId();
                $pst = $pdo->prepare('SELECT * FROM payments WHERE id = ?');
                $pst->execute([$paymentId]);
                $payment = $pst->fetch();
            }
            $pdo->prepare(
                'UPDATE certificates SET payment_id = ?, receipt_type = ?, receipt_no = ?, receipt_no_end = ?, receipt_series = ?, receipt_date = ?, status = "Ready to print"
                 WHERE id = ? AND status = "Waiting for receipt"'
            )->execute([(int)$payment['id'], $payment['receipt_type'], $payment['no_text'], $payment['no_end_text'],
                        $payment['series'] !== '' ? $payment['series'] : null, $payment['date_paid'], $id]);
            $controlNo = cert_assign_control_no($pdo, $id);
            $pdo->commit();
        } catch (PDOException $ex) {
            $pdo->rollBack();
            if ($ex->getCode() !== '23000') { throw $ex; }
            $err = 'That receipt number was just recorded by someone else. Check the receipt and try again.';
        }
        if ($err === '') {
            audit($pdo, $mode === 'existing' ? 'Receipt shared' : 'Receipt recorded',
                payment_label($payment) . ' · ' . peso($payment['amount']) . ' · ' . $controlNo . ' · ' . $c['cert_type'] . ' · ' . full_name($c));
            flash('Receipt recorded. Control number ' . $controlNo . ' is ready to print. The treasurer will confirm the receipt.');
            redirect('template.php?id=' . $id);
        }
    }
}

$page_title = 'Record receipt'; $page_sub = 'Daily work'; $active = 'issue';
include __DIR__ . '/includes/layout_top.php';
?>
<ol class="certificate-progress list-unstyled d-flex gap-2 mb-0 small fw-semibold">
  <li class="is-done">1 Request, blotter check and fee</li>
  <li class="is-current">2 Receipt</li>
  <li>3 Template, edit and print</li>
</ol>

<div class="certificate-request-summary <?= $c['has_pending_case'] ? 'has-pending-case' : '' ?>">
  <span>Request for</span> <strong><?= e(full_name($c)) ?></strong>
  <span>·</span> <span><?= e($c['cert_type']) ?></span>
  <span>·</span> <span>Purpose: <?= e($c['purpose']) ?></span>
  <span>·</span> <span class="fw-semibold <?= $c['has_pending_case'] ? 'text-danger' : 'text-success' ?>">Fee: <?= peso($fee) ?></span>
  <?php if ($c['has_pending_case']): ?>
    <span class="fw-semibold text-danger">· Pending blotter case — OR required</span>
  <?php endif; ?>
</div>
<form method="post" class="card-box receipt-entry-card" id="receipt-entry-form" data-confirm-builder="receipt"
      data-resident="<?= e(full_name($c)) ?>" data-cert="<?= e($c['cert_type']) ?>" data-fee="<?= e(number_format($fee, 2, '.', '')) ?>" data-pieces="<?= $fee / $ticketPrice == floor($fee / $ticketPrice) ? (int)($fee / $ticketPrice) : 0 ?>">
  <?= csrf_field() ?>
  <h2>Record receipt<?= help_link('receipt', 'Recording a receipt') ?></h2>
  <?php if ($err): ?><div class="alert alert-warning py-2 small"><?= e($err) ?></div><?php endif; ?>
  <p class="small text-secondary">Copy the details from the receipt the treasurer gave the resident.</p>

  <?php if ($shareablePayments): ?>
    <div class="mb-3">
      <div class="form-check"><input class="form-check-input" type="radio" name="mode" value="new" id="mode-new" <?= $mode === 'new' ? 'checked' : '' ?>><label class="form-check-label" for="mode-new">New receipt</label></div>
      <div class="form-check"><input class="form-check-input" type="radio" name="mode" value="existing" id="mode-existing" <?= $mode === 'existing' ? 'checked' : '' ?>><label class="form-check-label" for="mode-existing">The same OR also covers this certificate</label></div>
      <div class="ms-4 mt-1" id="existing-fields">
        <select class="form-select" name="payment_id">
          <?php foreach ($shareablePayments as $p): ?>
            <option value="<?= (int)$p['id'] ?>" <?= $existingId === (int)$p['id'] ? 'selected' : '' ?>>
              <?= e(payment_label($p)) ?> · <?= peso($p['amount']) ?> paid <?= e(date('M j', strtotime($p['date_paid']))) ?> · <?= peso((float)$p['amount'] - (float)$p['used']) ?> not yet used
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
  <?php else: ?>
    <input type="hidden" name="mode" value="new">
  <?php endif; ?>

  <div id="new-fields">
    <div class="mb-3">
      <label class="form-label">Receipt type</label>
      <div class="d-flex flex-wrap gap-3">
        <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="OR" id="receipt-or" <?= $receiptType !== 'Cash ticket' ? 'checked' : '' ?>><label class="form-check-label" for="receipt-or">Official receipt (OR)</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="Cash ticket" id="receipt-cash-ticket" <?= $receiptType === 'Cash ticket' ? 'checked' : '' ?> <?= $cashAllowed ? '' : 'disabled' ?>><label class="form-check-label" for="receipt-cash-ticket">Cash tickets</label></div>
      </div>
      <?php if (!$cashAllowed): ?><div class="form-text text-danger">This resident has a blotter case, so the receipt type is locked to OR.</div><?php endif; ?>
    </div>
    <div class="row g-3 mb-3" id="or-fields">
      <div class="col-sm-6"><label class="form-label" for="or-no">OR number</label>
        <input class="form-control" id="or-no" name="or_no" maxlength="18" value="<?= e($orNo) ?>" placeholder="0001246" inputmode="numeric" pattern="[0-9]+" title="Numbers only"></div>
      <div class="col-sm-6"><label class="form-label" for="amount">Amount on the OR (PHP)</label>
        <input class="form-control" id="amount" name="amount" type="number" min="<?= e(number_format($fee, 2, '.', '')) ?>" step="0.01" value="<?= e($amount) ?>">
        <div class="form-text">More than the fee when one OR pays for several certificates of this resident.</div></div>
    </div>
    <div class="mb-3" id="ticket-fields" hidden>
      <div class="row g-3">
        <div class="col-sm-3"><label class="form-label" for="series">Booklet series</label>
          <input class="form-control text-uppercase" id="series" name="series" maxlength="30" value="<?= e($series) ?>" placeholder="A"></div>
        <div class="col-sm-3"><label class="form-label" for="ticket-first">First ticket no.</label>
          <input class="form-control" id="ticket-first" name="ticket_first" maxlength="12" value="<?= e($ticketFirst) ?>" placeholder="0501" inputmode="numeric"></div>
        <div class="col-sm-3"><label class="form-label" for="ticket-last">Last ticket no.</label>
          <input class="form-control" id="ticket-last" name="ticket_last" maxlength="12" value="<?= e($ticketLast) ?>" placeholder="0510" inputmode="numeric"></div>
        <div class="col-sm-3"><span class="form-label d-block">Pieces</span>
          <div class="form-control fw-bold" style="background:#e3efea"><?= $fee / $ticketPrice == floor($fee / $ticketPrice) ? (int)($fee / $ticketPrice) : '—' ?></div></div>
      </div>
      <div class="form-text" id="ticket-hint"></div>
      <div class="alert alert-warning py-2 small mt-2 mb-0" id="ticket-gap" hidden></div>
    </div>
    <div class="mb-3">
      <label class="form-label" for="date-paid">Date paid</label>
      <input class="form-control" type="date" id="date-paid" name="date_paid" max="<?= date('Y-m-d') ?>" value="<?= e($datePaid) ?>">
    </div>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-teal px-4" type="submit">Save and continue</button>
    <a class="btn btn-outline-teal" href="issue.php?draft_id=<?= $id ?>&amp;resident_id=<?= (int)$c['resident_id'] ?>&amp;cert_type=<?= rawurlencode($c['cert_type']) ?>&amp;purpose=<?= rawurlencode((string)$c['purpose']) ?>">Back</a>
  </div>
</form>
<script>
(() => {
  const B = window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const peso = v => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const day = v => v ? new Date(v + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
  B.receipt = form => {
    const f = form.elements, d = form.dataset;
    const mode = f.mode ? (f.mode.value || (form.querySelector('input[name=mode]:checked') || {}).value || 'new') : 'new';
    const rows = [['Resident', d.resident], ['Certificate', d.cert + ' · fee ' + peso(d.fee)]];
    if (mode === 'existing') {
      const opt = f.payment_id && f.payment_id.selectedOptions[0];
      rows.push(['Receipt', opt ? opt.textContent.trim().split(' · ')[0] : '']);
      rows.push(['', 'The same OR also covers this certificate']);
    } else {
      const type = (form.querySelector('input[name=receipt_type]:checked') || {}).value || 'OR';
      if (type === 'OR') {
        if (!f.or_no.value.trim() || !f.amount.value) return null;
        rows.push(['Receipt', 'OR ' + f.or_no.value.trim()], ['Amount on the OR', peso(f.amount.value)]);
      } else {
        if (!f.ticket_first.value.trim() || !f.ticket_last.value.trim()) return null;
        rows.push(['Receipt', 'Cash tickets' + (f.series.value.trim() ? ' · series ' + f.series.value.trim().toUpperCase() : '')],
                  ['Ticket numbers', f.ticket_first.value.trim() + ' to ' + f.ticket_last.value.trim() + (d.pieces !== '0' ? ' (' + d.pieces + ' pieces)' : '')]);
      }
      if (!f.date_paid.value) return null;
      rows.push(['Date paid', day(f.date_paid.value)]);
    }
    return { title: 'Check the receipt before saving', ok: 'Save receipt', cancel: 'Go back',
      html: '<p class="mb-1">Compare these with the receipt in your hand:</p><table class="confirm-summary">'
        + rows.map(([a, b]) => `<tr><th>${esc(a)}</th><td>${esc(b)}</td></tr>`).join('') + '</table>'
        + '<div class="confirm-warn">A receipt number can be recorded only once. If a number is wrong, press Go back and fix it.</div>' };
  };
})();
</script>
<script>
(() => {
  const lastBySeries = <?= json_encode((object)$lastBySeries, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const pieces = <?= json_encode($fee / $ticketPrice == floor($fee / $ticketPrice) ? (int)($fee / $ticketPrice) : 0) ?>;
  const form = document.getElementById('receipt-entry-form');
  const newFields = document.getElementById('new-fields');
  const existingFields = document.getElementById('existing-fields');
  const orFields = document.getElementById('or-fields');
  const ticketFields = document.getElementById('ticket-fields');
  const cash = document.getElementById('receipt-cash-ticket');
  const orNo = document.getElementById('or-no');
  const series = document.getElementById('series');
  const first = document.getElementById('ticket-first');
  const last = document.getElementById('ticket-last');
  const hint = document.getElementById('ticket-hint');
  const gap = document.getElementById('ticket-gap');
  const pad = (n, w) => String(n).padStart(w, '0');

  function update() {
    const existing = (form.querySelector('input[name="mode"]:checked') || {}).value === 'existing';
    newFields.hidden = existing;
    if (existingFields) existingFields.hidden = !existing;
    const isCash = cash.checked && !cash.disabled;
    orFields.hidden = isCash;
    ticketFields.hidden = !isCash;
    orNo.required = !existing && !isCash;
    first.required = last.required = !existing && isCash;
    const info = lastBySeries[series.value.trim().toUpperCase()];
    hint.textContent = info
      ? 'Last ticket recorded in this series: ' + pad(info.last, info.width) + '. Ticket numbers are checked only against the same series, so a new booklet that starts again at 1 is accepted.'
      : 'No ticket of this series has been recorded yet.';
    if (isCash && info && !first.dataset.touched && !first.value) first.value = pad(info.last + 1, info.width);
    if (isCash && /^\d+$/.test(first.value) && pieces && !last.dataset.touched) {
      last.value = pad(parseInt(first.value, 10) + pieces - 1, first.value.length);
    }
    let message = '';
    const firstNo = /^\d+$/.test(first.value) ? parseInt(first.value, 10) : null;
    if (isCash && info && firstNo !== null) {
      if (firstNo > info.last + 1) message = 'Tickets ' + pad(info.last + 1, info.width) + ' to ' + pad(firstNo - 1, info.width) + ' were skipped. This is fine only if they were spoiled.';
      else if (firstNo <= info.last) message = 'Ticket ' + first.value + ' is not after the last recorded ticket of this series. It will be rejected if it was already used.';
    }
    gap.textContent = message;
    gap.hidden = message === '';
  }
  form.querySelectorAll('input[type="radio"]').forEach(r => r.addEventListener('change', update));
  series.addEventListener('input', () => { if (!first.dataset.touched) first.value = ''; update(); });
  first.addEventListener('input', () => { first.dataset.touched = '1'; delete last.dataset.touched; update(); });
  last.addEventListener('input', () => { last.dataset.touched = '1'; });
  orNo.addEventListener('input', () => { const d = orNo.value.replace(/\D/g, ''); if (d !== orNo.value) orNo.value = d; });
  update();
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
