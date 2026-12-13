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
$ticketPrice = ticket_price($pdo);
$stubSize = ticket_stub_size($pdo);
$pieces = ($fee / $ticketPrice == floor($fee / $ticketPrice)) ? (int)($fee / $ticketPrice) : 0;
$cashAllowed = !$c['has_pending_case'] && $pieces > 0;   // a resident with a blotter case always gets an OR
$err = '';
$orUsed = false;

// Cash tickets have no printed numbers: the pieces are counted within each stub. The treasurer sets the stub in use;
// the suggestion is the piece after the last one recorded in that stub. The secretary checks the tickets and may change it.
$next = ticket_suggestion($pdo);

$receiptType = 'OR';
$orNo = '';
$stub = $next['stub'] ? (string)$next['stub'] : '';
$pieceFrom = (string)$next['piece'];
$datePaid = date('Y-m-d');

function receipt_valid_date(string $d): bool {
    return (bool)preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))
        && $d <= date('Y-m-d');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $receiptType = ($_POST['receipt_type'] ?? 'OR') === 'Cash ticket' ? 'Cash ticket' : 'OR';
    // Spaces of any kind (also a non-breaking space pasted from a document) count as one space; ends are trimmed.
    $orNo = trim((string)preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', (string)($_POST['or_no'] ?? '')));
    $stub = trim((string)($_POST['stub'] ?? ''));
    $pieceFrom = trim((string)($_POST['piece_from'] ?? ''));
    $datePaid = trim((string)($_POST['date_paid'] ?? ''));
    $row = null;

    if ($receiptType === 'Cash ticket' && $c['has_pending_case']) {
        $err = 'This resident has a blotter case, so the receipt must be an official receipt (OR).';
    } elseif ($receiptType === 'Cash ticket' && !$pieces) {
        $err = peso($fee) . ' cannot be paid in whole ₱' . $ticketPrice . ' cash tickets. Record an OR instead.';
    } elseif (!receipt_valid_date($datePaid)) {
        $err = 'Choose a valid date paid (not in the future).';
    } elseif ($receiptType === 'OR') {
        $orInt = serial_int($orNo);
        $orNorm = or_norm($orNo);
        if (!preg_match('/\A[0-9][0-9 \-]{0,24}\z/', $orNo) || $orInt === null || $orNorm === null) {
            $err = 'The OR number must contain numbers only (spaces and dashes are allowed, for example 2026 26512).';
        } elseif ($used = or_used_by($pdo, $orNorm, $orInt)) {
            $orUsed = true;
            // One OR per certificate: an OR number can be recorded only once, whether or not that certificate is printed.
            $err = or_used_message($orNo, $used);
            audit($pdo, 'Duplicate receipt rejected', 'OR ' . $orNo . ' · ' . full_name($c) . ' · already used for ' . $used);
        } else {
            $row = [(int)$c['resident_id'], 'OR', '', $orInt, null, null, $orNo, $orNorm, null, $fee, $datePaid, current_user()['id'], now()];
        }
    } else {
        $stubNo = filter_var($stub, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $from = filter_var($pieceFrom, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $stubSize]]);
        if ($stubNo === false || $from === false) {
            $err = 'Enter the stub number and the first piece (1 to ' . $stubSize . ').';
        } else {
            // A range that passes the last piece of the stub continues at piece 1 of the next stub.
            $segments = ticket_segments($stubNo, $from, $pieces, $stubSize);
            $text = ticket_text($segments);
            if ($hit = ticket_overlap($pdo, $segments)) {
                [$s, $x, $y, $a, $b, $date] = $hit;
                $err = 'Pieces ' . $x . '–' . $y . ' of stub ' . $s . ' overlap pieces ' . $a . '–' . $b . ' already recorded on '
                    . date('M j, Y', strtotime($date)) . '. Check the tickets and enter the first piece again.';
                audit($pdo, 'Duplicate receipt rejected', 'Cash tickets ' . $text . ' overlap stub ' . $s . ' pcs ' . $a . '–' . $b . ' · ' . full_name($c));
            } else {
                $last = $segments[count($segments) - 1];
                $series = count($segments) > 1 ? $stubNo . '→' . $last[0] : (string)$stubNo;
                $row = [(int)$c['resident_id'], 'Cash ticket', $series, $from, $last[2], $pieces, $text, null, null, $fee, $datePaid, current_user()['id'], now()];
            }
        }
    }

    if ($err === '' && $row) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO payments (resident_id, receipt_type, series, no_start, no_end, pieces, no_text, or_number_norm, no_end_text, amount, date_paid, recorded_by, recorded_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute($row);
            $paymentId = (int)$pdo->lastInsertId();
            $pst = $pdo->prepare('SELECT * FROM payments WHERE id = ?');
            $pst->execute([$paymentId]);
            $payment = $pst->fetch();
            $upd = $pdo->prepare(
                'UPDATE certificates SET payment_id = ?, receipt_type = ?, receipt_no = ?, receipt_no_end = NULL, receipt_series = NULL, receipt_date = ?, status = "Ready to print"
                 WHERE id = ? AND status = "Waiting for receipt"'
            );
            $upd->execute([$paymentId, $payment['receipt_type'], $payment['no_text'], $payment['date_paid'], $id]);
            if ($upd->rowCount() !== 1) {
                // Another tab or user recorded the receipt for this certificate a moment ago.
                throw new PDOException('Certificate already has a receipt.');
            }
            $controlNo = cert_assign_control_no($pdo, $id);
            $pdo->commit();
        } catch (PDOException $ex) {
            $pdo->rollBack();
            if ((string)$ex->getCode() !== '23000' && $ex->getMessage() !== 'Certificate already has a receipt.') { throw $ex; }
            $err = 'That receipt was just recorded by someone else. Check the receipt and try again.';
            if ($receiptType === 'OR' && ($used = or_used_by($pdo, (string)or_norm($orNo), serial_int($orNo)))) {
                $err = or_used_message($orNo, $used);
            }
        }
        if ($err === '') {
            audit($pdo, 'Receipt recorded',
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
  <li class="is-done"><span class="step-dot" aria-hidden="true">1</span><span class="step-text">Request, blotter check and fee</span></li>
  <li class="is-current"><span class="step-dot" aria-hidden="true">2</span><span class="step-text">Receipt</span></li>
  <li><span class="step-dot" aria-hidden="true">3</span><span class="step-text">Template, edit and print</span></li>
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
      data-resident="<?= e(full_name($c)) ?>" data-cert="<?= e($c['cert_type']) ?>" data-fee="<?= e(number_format($fee, 2, '.', '')) ?>" data-pieces="<?= $pieces ?>">
  <?= csrf_field() ?>
  <h2>Record receipt<?= help_link('receipt', 'Recording a receipt') ?></h2>
  <?php if ($err): ?><div class="alert alert-danger alert-refused py-2 small" role="alert"><?= e($err) ?></div><?php endif; ?>
  <ul class="hint-list">
    <li>Copy the details from the treasurer's receipt.</li>
    <li>One OR or one set of cash tickets per certificate.</li>
  </ul>

  <div class="mb-3">
    <label class="form-label">Receipt type</label>
    <div class="d-flex flex-wrap gap-3">
      <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="OR" id="receipt-or" <?= $receiptType !== 'Cash ticket' ? 'checked' : '' ?>><label class="form-check-label" for="receipt-or">Official receipt (OR)</label></div>
      <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="Cash ticket" id="receipt-cash-ticket" <?= $receiptType === 'Cash ticket' ? 'checked' : '' ?> <?= $cashAllowed ? '' : 'disabled' ?>><label class="form-check-label" for="receipt-cash-ticket">Cash tickets (₱<?= $ticketPrice ?> each)</label></div>
    </div>
    <?php if ($c['has_pending_case']): ?><div class="form-text text-danger">This resident has a blotter case, so the receipt type is locked to OR.</div>
    <?php elseif (!$pieces): ?><div class="form-text">This fee cannot be paid in whole cash tickets, so the receipt is an OR.</div><?php endif; ?>
  </div>
  <div class="row g-3 mb-3" id="or-fields">
    <div class="col-sm-6"><label class="form-label" for="or-no">OR number</label>
      <input class="form-control<?= $orUsed ? ' is-invalid' : '' ?>" id="or-no" name="or_no" maxlength="25" value="<?= e($orNo) ?>" placeholder="2026 26512" inputmode="numeric" title="Numbers only; spaces and dashes are allowed"></div>
    <div class="col-sm-6"><span class="form-label d-block">Amount</span>
      <div class="form-control fw-bold" style="background:#e3efea"><?= peso($fee) ?></div></div>
  </div>
  <div class="mb-3" id="ticket-fields" hidden>
    <div class="row g-3">
      <div class="col-sm-3"><label class="form-label" for="stub">Stub no.</label>
        <input class="form-control" id="stub" name="stub" type="number" min="1" step="1" value="<?= e($stub) ?>"></div>
      <div class="col-sm-3"><label class="form-label" for="piece-from">First piece</label>
        <input class="form-control" id="piece-from" name="piece_from" type="number" min="1" max="<?= $stubSize ?>" step="1" value="<?= e($pieceFrom) ?>"></div>
      <div class="col-sm-6"><span class="form-label d-block">Pieces counted</span>
        <div class="form-control fw-bold" style="background:#e3efea" id="ticket-preview">—</div></div>
    </div>
    <?php if (!$next['stub']): ?>
    <div class="form-text fw-semibold" style="color:var(--attn)">Stub <?= (int)$next['used_up'] ?> is used up and the treasurer has not set a new stub. Enter the number of the new stub the treasurer is using.</div>
    <?php endif; ?>
    <ul class="hint-list mt-2 mb-0">
      <li>Check the tickets the resident is holding.</li>
      <li>The last piece is counted for you (<?= $pieces ?: '—' ?> pieces).</li>
      <li><a href="help.php#receipt">(?) More</a>: tickets used for other fees, crossing to the next stub.</li>
    </ul>
  </div>
  <div class="mb-3">
    <label class="form-label" for="date-paid">Date paid</label>
    <input class="form-control" type="date" id="date-paid" name="date_paid" max="<?= date('Y-m-d') ?>" value="<?= e($datePaid) ?>">
  </div>
  <div class="d-flex flex-wrap gap-2">
    <button class="btn btn-teal px-4" type="submit">Save and continue</button>
    <a class="btn btn-outline-teal" href="issue.php?draft_id=<?= $id ?>&amp;resident_id=<?= (int)$c['resident_id'] ?>&amp;cert_type=<?= rawurlencode($c['cert_type']) ?>&amp;purpose=<?= rawurlencode((string)$c['purpose']) ?>">Back</a>
  </div>
</form>
<script>
(() => {
  const size = <?= (int)$stubSize ?>, pieces = <?= (int)$pieces ?>;
  const ticketText = (stub, piece) => {
    const parts = [];
    let left = pieces;
    while (left > 0) {
      const last = Math.min(size, piece + left - 1);
      parts.push('Stub ' + stub + ' · ' + (last === piece ? 'pc ' + piece : 'pcs ' + piece + '–' + last));
      left -= last - piece + 1; stub++; piece = 1;
    }
    return parts.join('; ') + ' (' + pieces + ' pcs)';
  };
  window.BrgyTicketText = ticketText;
  const B = window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const peso = v => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const day = v => v ? new Date(v + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
  B.receipt = form => {
    const f = form.elements, d = form.dataset;
    const rows = [['Resident', d.resident], ['Certificate', d.cert + ' · fee ' + peso(d.fee)]];
    const type = (form.querySelector('input[name=receipt_type]:checked') || {}).value || 'OR';
    if (type === 'OR') {
      if (!f.or_no.value.trim()) return null;
      rows.push(['Receipt', 'OR ' + f.or_no.value.trim()], ['Amount', peso(d.fee)]);
    } else {
      const stub = parseInt(f.stub.value, 10), piece = parseInt(f.piece_from.value, 10);
      if (!(stub > 0) || !(piece > 0)) return null;
      rows.push(['Receipt', 'Cash tickets'], ['Pieces counted', ticketText(stub, piece)]);
    }
    if (!f.date_paid.value) return null;
    rows.push(['Date paid', day(f.date_paid.value)]);
    return { title: 'Check the receipt before saving', ok: 'Save receipt', cancel: 'Go back',
      html: '<p class="mb-1">Compare these with the receipt in your hand:</p><table class="confirm-summary">'
        + rows.map(([a, b]) => `<tr><th>${esc(a)}</th><td>${esc(b)}</td></tr>`).join('') + '</table>'
        + '<div class="confirm-warn">An OR number, or a cash-ticket piece, can be recorded only once. If something is wrong, press Go back and fix it.</div>' };
  };

  const form = document.getElementById('receipt-entry-form');
  const orFields = document.getElementById('or-fields');
  const ticketFields = document.getElementById('ticket-fields');
  const cash = document.getElementById('receipt-cash-ticket');
  const orNo = document.getElementById('or-no');
  const stub = document.getElementById('stub');
  const piece = document.getElementById('piece-from');
  const preview = document.getElementById('ticket-preview');
  function update() {
    const isCash = cash.checked && !cash.disabled;
    orFields.hidden = isCash;
    ticketFields.hidden = !isCash;
    orNo.required = !isCash;
    stub.required = piece.required = isCash;
    const s = parseInt(stub.value, 10), p = parseInt(piece.value, 10);
    preview.textContent = (s > 0 && p > 0 && p <= size && pieces) ? ticketText(s, p) : '—';
  }
  form.querySelectorAll('input[type="radio"]').forEach(r => r.addEventListener('change', update));
  [stub, piece].forEach(i => i.addEventListener('input', update));
  // Digits, spaces and dashes only; spaces at the start and end are trimmed. The server checks it again.
  function checkOr() {
    const v = orNo.value.trim();
    orNo.setCustomValidity(orNo.required && v !== '' && !/^[0-9][0-9 \-]*$/.test(v)
      ? 'Use numbers only; spaces and dashes are allowed, for example 2026 26512.' : '');
  }
  orNo.addEventListener('input', () => {
    const d = orNo.value.replace(/[\u00A0\u2007\u202F]/g, ' ').replace(/[^0-9 \-]/g, '');
    if (d !== orNo.value) orNo.value = d;
    checkOr();
  });
  orNo.addEventListener('change', () => { orNo.value = orNo.value.trim(); checkOr(); });
  form.addEventListener('submit', () => { orNo.value = orNo.value.trim(); checkOr(); }, true);
  update();
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
