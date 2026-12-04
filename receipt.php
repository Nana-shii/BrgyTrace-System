<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$id = filter_var($_GET['id'] ?? '', FILTER_VALIDATE_INT);
$id = $id === false ? 0 : (int)$id;
$st = $pdo->prepare(
    'SELECT c.*, r.first_name, r.middle_name, r.last_name, r.suffix, r.purok
     FROM certificates c JOIN residents r ON r.id = c.resident_id WHERE c.id = ?'
);
$st->execute([$id]);
$c = $st->fetch();
if (!$c) { http_response_code(404); exit('Request not found.'); }
if ($c['status'] === 'Issued') { redirect('template.php?id=' . $id); }

$isTypeDraft = $c['cert_type'] === '';
$allowedFees = $isTypeDraft
    ? ($c['has_pending_case'] ? [0, 100, PENDING_CASE_CERTIFICATE_FEE] : [0, 100])
    : [(int)$c['fee']];
$defaultFee = $isTypeDraft
    ? ($c['has_pending_case'] ? PENDING_CASE_CERTIFICATE_FEE : 100)
    : (int)$c['fee'];
$feeValue = $defaultFee;
$receiptTypeValue = (string)($c['receipt_type'] ?? 'OR');
$receiptNumberValue = (string)($c['receipt_no'] ?? '');
$receiptDateValue = !empty($c['receipt_date']) ? (string)$c['receipt_date'] : date('Y-m-d');
$err = '';
$ticketPrice = max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
$cashAllowed = !$c['has_pending_case'];          // a resident with a blotter case always gets an OR
$ticketFirstValue = (string)($c['receipt_type'] === 'Cash ticket' ? ($c['receipt_no'] ?? '') : '');
$ticketLastValue = (string)($c['receipt_no_end'] ?? '');
// Latest cash ticket already recorded (used to suggest the next first ticket number)
$lastTicketStmt = $pdo->prepare(
    'SELECT COALESCE(receipt_no_end, receipt_no) AS last_no FROM certificates
     WHERE receipt_type = "Cash ticket" AND receipt_no IS NOT NULL AND id <> ?
     ORDER BY CAST(COALESCE(receipt_no_end, receipt_no) AS UNSIGNED) DESC LIMIT 1'
);
$lastTicketStmt->execute([$id]);
$lastTicketText = (string)($lastTicketStmt->fetchColumn() ?: '');
$lastTicketUsed = preg_match('/\A\d{1,12}\z/', $lastTicketText) ? (int)$lastTicketText : null;
$ticketSuggestion = $lastTicketUsed !== null
    ? str_pad((string)($lastTicketUsed + 1), strlen($lastTicketText), '0', STR_PAD_LEFT)
    : '';
if ($ticketFirstValue === '' && $_SERVER['REQUEST_METHOD'] !== 'POST') { $ticketFirstValue = $ticketSuggestion; }
if (!$cashAllowed && $receiptTypeValue === 'Cash ticket') { $receiptTypeValue = 'OR'; }
if ($receiptTypeValue === 'Cash ticket') { $receiptNumberValue = ''; }
$pendingCase = null;
if ($c['has_pending_case']) {
    $pendingCaseStmt = $pdo->prepare(
        'SELECT id, incident_date, summary FROM blotters
         WHERE respondent_id = ? AND status = "Pending"
         ORDER BY incident_date DESC, id DESC LIMIT 1'
    );
    $pendingCaseStmt->execute([(int)$c['resident_id']]);
    $pendingCase = $pendingCaseStmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $feeInput = filter_var($_POST['fee'] ?? '', FILTER_VALIDATE_INT);
    $feeValue = $feeInput === false ? -1 : (int)$feeInput;
    $typeInput = $_POST['receipt_type'] ?? '';
    $receiptTypeValue = is_string($typeInput) ? $typeInput : '';
    $numberInput = $_POST['receipt_no'] ?? '';
    $receiptNumberValue = is_string($numberInput) ? trim($numberInput) : '';
    $ticketFirstValue = is_string($_POST['ticket_first'] ?? null) ? trim($_POST['ticket_first']) : '';
    $ticketLastValue = is_string($_POST['ticket_last'] ?? null) ? trim($_POST['ticket_last']) : '';
    $dateInput = $_POST['receipt_date'] ?? '';
    $receiptDateValue = is_string($dateInput) ? trim($dateInput) : '';

    if (!in_array($feeValue, $allowedFees, true)) {
        $err = 'Choose a fee amount available for this request.';
    } elseif ($feeValue === 0) {
        if ($isTypeDraft) {
            $pdo->prepare(
                'UPDATE certificates SET fee = 0, receipt_type = NULL, receipt_no = NULL, receipt_no_end = NULL, receipt_date = NULL WHERE id = ?'
            )->execute([$id]);
            audit($pdo, 'Free certificate selected', full_name($c) . ' · no receipt');
        } else {
            $pdo->prepare(
                'UPDATE certificates
                 SET fee = 0, receipt_type = NULL, receipt_no = NULL, receipt_no_end = NULL, receipt_date = NULL, status = "Issued", issued_at = ?
                 WHERE id = ?'
            )->execute([now(), $id]);
            audit($pdo, 'Certificate issued', full_name($c) . ' · ' . $c['cert_type'] . ' · free');
        }
        redirect('template.php?id=' . $id);
    } elseif (!in_array($receiptTypeValue, ['OR', 'Cash ticket'], true)) {
        $err = 'Choose a receipt type.';
    } elseif ($receiptTypeValue === 'Cash ticket' && !$cashAllowed) {
        $err = 'This resident has a blotter case, so the receipt must be an official receipt (OR).';
    } elseif ($receiptTypeValue === 'OR' && $receiptNumberValue === '') {
        $err = 'Enter the OR number.';
       } elseif ($receiptTypeValue === 'OR' && !preg_match('/\A\d{1,40}\z/', $receiptNumberValue)) {
        $err = 'The OR number must contain numbers only (no letters, spaces or symbols).';
    } elseif ($receiptTypeValue === 'Cash ticket'
        && (!preg_match('/\A\d{1,12}\z/', $ticketFirstValue) || !preg_match('/\A\d{1,12}\z/', $ticketLastValue))) {
        $err = 'Enter the first and last cash ticket numbers (digits only).';
    } elseif ($receiptTypeValue === 'Cash ticket' && ($feeValue % $ticketPrice !== 0
        || (int)$ticketLastValue - (int)$ticketFirstValue + 1 !== intdiv($feeValue, $ticketPrice))) {
        $pieces = intdiv($feeValue, $ticketPrice);
        $err = peso($feeValue) . ' is ' . $pieces . ' tickets at ' . peso($ticketPrice)
            . ' each. The first and last ticket numbers must cover exactly ' . $pieces . ' tickets.';
    } elseif (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $receiptDateValue)
        || !checkdate((int)substr($receiptDateValue, 5, 2), (int)substr($receiptDateValue, 8, 2), (int)substr($receiptDateValue, 0, 4))) {
        $err = 'Choose a valid date paid.';
    } else {
        if ($receiptTypeValue === 'Cash ticket') {
            $storeNo = $ticketFirstValue;
            $storeEnd = $ticketLastValue;
            $duplicate = $pdo->prepare(
                'SELECT c2.receipt_no, c2.receipt_no_end, r.first_name, r.last_name
                 FROM certificates c2 JOIN residents r ON r.id = c2.resident_id
                 WHERE c2.receipt_type = "Cash ticket" AND c2.id <> ?
                   AND CAST(c2.receipt_no AS UNSIGNED) <= ?
                   AND CAST(COALESCE(c2.receipt_no_end, c2.receipt_no) AS UNSIGNED) >= ?
                 LIMIT 1'
            );
            $duplicate->execute([$id, (int)$ticketLastValue, (int)$ticketFirstValue]);
            $used = $duplicate->fetch();
            $usedMessage = $used
                ? 'Tickets ' . $used['receipt_no'] . ' to ' . ($used['receipt_no_end'] ?? $used['receipt_no'])
                    . ' were already used for ' . $used['first_name'] . ' ' . $used['last_name'] . '. Check the tickets and try again.'
                : '';
        } else {
            $storeNo = $receiptNumberValue;
            $storeEnd = null;
            $duplicate = $pdo->prepare(
                'SELECT r.first_name, r.last_name FROM certificates c2 JOIN residents r ON r.id = c2.resident_id
                 WHERE c2.receipt_type = "OR" AND c2.receipt_no = ? AND c2.id <> ? LIMIT 1'
            );
            $duplicate->execute([$receiptNumberValue, $id]);
            $used = $duplicate->fetch();
            $usedMessage = $used
                ? 'This OR number was already used for ' . $used['first_name'] . ' ' . $used['last_name'] . '. Check the OR and enter the number again.'
                : '';
        }
        if ($used) {
            $err = $usedMessage;
        } else {
            if ($isTypeDraft) {
                $pdo->prepare(
                    'UPDATE certificates
                     SET fee = ?, receipt_type = ?, receipt_no = ?, receipt_no_end = ?, receipt_date = ?
                     WHERE id = ?'
                )->execute([$feeValue, $receiptTypeValue, $storeNo, $storeEnd, $receiptDateValue, $id]);
                audit($pdo, 'Receipt recorded', $receiptTypeValue . ' ' . $storeNo . ($storeEnd ? ' to ' . $storeEnd . ' (' . ((int)$storeEnd - (int)$storeNo + 1) . ' pcs)' : '') . ' · ' . peso($feeValue) . ' · ' . full_name($c));
                redirect('template.php?id=' . $id);
            }

            $pdo->prepare(
                'UPDATE certificates
                 SET fee = ?, receipt_type = ?, receipt_no = ?, receipt_no_end = ?, receipt_date = ?, status = "Issued", issued_at = ?
                 WHERE id = ?'
            )->execute([$feeValue, $receiptTypeValue, $storeNo, $storeEnd, $receiptDateValue, now(), $id]);
            audit($pdo, 'Receipt recorded', $receiptTypeValue . ' ' . $storeNo . ($storeEnd ? ' to ' . $storeEnd . ' (' . ((int)$storeEnd - (int)$storeNo + 1) . ' pcs)' : '') . ' · ' . peso($feeValue) . ' · ' . full_name($c));
            flash('Receipt recorded. The certificate is ready for template selection.');
            redirect('template.php?id=' . $id);
        }
    }
}

$page_title = 'Record receipt number'; $page_sub = 'Daily work'; $active = 'issue';
include __DIR__ . '/includes/layout_top.php';
?>
<ol class="certificate-progress list-unstyled d-flex gap-2 mb-0 small fw-semibold">
  <li class="is-done">1 Request and blotter check</li>
  <li class="is-current">2 Receipt</li>
  <li>3 Template, edit and print</li>
</ol>

<div class="certificate-request-summary <?= $c['has_pending_case'] ? 'has-pending-case' : '' ?>">
  <span>Request for</span>
  <strong><?= e(full_name($c)) ?></strong>

  <span>·</span>
  <span><?= e($c['purok']) ?></span>

  <span>·</span>
  <span>Purpose: <?= e($c['purpose']) ?></span>

  <span>·</span>
  <span class="fw-semibold <?= $c['has_pending_case'] ? 'text-danger' : 'text-success' ?>" id="summary-fee">
    Fee: <?= $feeValue > 0 ? peso($feeValue) : 'Free' ?>
  </span>

  <?php if ($c['has_pending_case']): ?>
    <span class="fw-semibold text-danger">· Pending blotter case — OR required</span>
  <?php else: ?>
    <span class="fw-semibold text-success">· No pending case</span>
  <?php endif; ?>
</div>
<div class="row g-3">
  <div class="col-12">
    <form method="post" class="card-box receipt-entry-card" id="receipt-entry-form">
      <?= csrf_field() ?>
      <h2>Record receipt</h2>
      <?php if ($err): ?><div class="alert alert-warning py-2 small"><?= e($err) ?></div><?php endif; ?>
      <p class="small text-secondary">The resident pays the treasurer first. Copy the receipt type, number and fee here. <a href="help.php#receipt">More in Help</a></p>
      <?php if ($isTypeDraft): ?>
        <div class="mb-3">
          <label class="form-label" for="receipt-fee">Fee paid (PHP)</label>
          <select class="form-select" name="fee" id="receipt-fee" required>
            <?php foreach ($allowedFees as $amount): ?>
              <option value="<?= $amount ?>" <?= $feeValue === $amount ? 'selected' : '' ?>><?= $amount === 0 ? 'Free — no receipt (Indigency)' : peso($amount) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="form-text">₱100.00 normally; <?= peso(PENDING_CASE_CERTIFICATE_FEE) ?> when the resident has a blotter case. Indigency is free and skips the receipt.</div>
        </div>
      <?php else: ?>
        <input type="hidden" name="fee" id="receipt-fee" value="<?= (int)$feeValue ?>">
        <p class="small text-secondary">Record the OR or cash ticket for <?= peso($feeValue) ?>.</p>
      <?php endif; ?>
      <div id="paid-receipt-fields" <?= $feeValue === 0 ? 'hidden' : '' ?>>
        <div class="mb-3">
          <label class="form-label">Receipt type</label>
          <div class="d-flex flex-wrap gap-3">
            <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="OR" id="receipt-or" <?= $receiptTypeValue !== 'Cash ticket' ? 'checked' : '' ?>><label class="form-check-label" for="receipt-or">Official receipt (OR)</label></div>
            <div class="form-check"><input class="form-check-input" type="radio" name="receipt_type" value="Cash ticket" id="receipt-cash-ticket" <?= $receiptTypeValue === 'Cash ticket' ? 'checked' : '' ?> <?= $cashAllowed ? '' : 'disabled' ?>><label class="form-check-label" for="receipt-cash-ticket">Cash ticket</label></div>
          </div>
          <?php if (!$cashAllowed): ?><div class="form-text text-danger">This resident has a blotter case, so the receipt type is locked to OR.</div><?php endif; ?>
        </div>
        <div class="mb-3" id="or-fields">
          <label class="form-label" for="receipt-number">OR number</label>
         <input class="form-control" id="receipt-number" name="receipt_no" maxlength="40" value="<?= e($receiptNumberValue) ?>" placeholder="0001246" inputmode="numeric" pattern="[0-9]+" title="Numbers only">
        </div>
        <div class="mb-3" id="ticket-fields" hidden>
          <div class="row g-3">
            <div class="col-sm-4"><label class="form-label" for="ticket-first">First ticket no.</label>
              <input class="form-control" id="ticket-first" name="ticket_first" maxlength="12" value="<?= e($ticketFirstValue) ?>" placeholder="0501" inputmode="numeric"></div>
            <div class="col-sm-4"><label class="form-label" for="ticket-last">Last ticket no.</label>
              <input class="form-control" id="ticket-last" name="ticket_last" maxlength="12" value="<?= e($ticketLastValue) ?>" placeholder="0510" inputmode="numeric"></div>
            <div class="col-sm-4"><span class="form-label d-block">Pieces</span>
              <div class="form-control fw-bold" id="ticket-pieces" style="background:#e3efea">—</div></div>
          </div>
          <div class="mt-2 p-2 rounded fw-semibold" id="ticket-release" style="background:#e3efea;color:#0f5a54" aria-live="polite"></div>
          <div class="alert alert-warning py-2 small mt-2 mb-0" id="ticket-gap" hidden></div>
          <div class="form-text">
            <?php if ($ticketSuggestion !== ''): ?>
              Suggested first ticket: <strong><?= e($ticketSuggestion) ?></strong>, the number after the last ticket recorded (<?= e($lastTicketText) ?>). Change it if your booklet starts somewhere else.
            <?php else: ?>
              No cash ticket has been recorded yet, so type the first number from the booklet.
            <?php endif; ?>
            Pieces = fee ÷ <?= peso($ticketPrice) ?>. Any ticket number already used by an earlier certificate is rejected.
          </div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="receipt-date">Date paid</label>
          <input class="form-control" type="date" id="receipt-date" name="receipt_date" value="<?= e($receiptDateValue) ?>">
        </div>
      </div>
      <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-teal px-4" type="submit"><?= $feeValue === 0 ? 'Continue to template' : 'Save and continue' ?></button>
       <a class="btn btn-outline-teal"
   href="issue.php?resident_id=<?= (int)$c['resident_id'] ?>&amp;purpose=<?= rawurlencode((string)$c['purpose']) ?>">
   Back
</a>
      </div>
    </form>
  </div>
</div>
<script>
(() => {
  const feeSelect = document.getElementById('receipt-fee');
  const fields = document.getElementById('paid-receipt-fields');
  const number = document.getElementById('receipt-number');
  const date = document.getElementById('receipt-date');
  const orFields = document.getElementById('or-fields');
  const ticketFields = document.getElementById('ticket-fields');
  const first = document.getElementById('ticket-first');
  const last = document.getElementById('ticket-last');
  const pieces = document.getElementById('ticket-pieces');
  const radioCash = document.getElementById('receipt-cash-ticket');
  const price = <?= (int)$ticketPrice ?>;
  const release = document.getElementById('ticket-release');
  const gap = document.getElementById('ticket-gap');
  const lastUsed = <?= $lastTicketUsed === null ? 'null' : (int)$lastTicketUsed ?>;
  const lastText = <?= json_encode($lastTicketText) ?>;
  if (!feeSelect || !fields) return;
  const update = () => {
    const fee = parseInt(feeSelect.value, 10) || 0;
    const isFree = fee === 0;
    const isCash = !!radioCash && radioCash.checked && !radioCash.disabled && !isFree;
    fields.hidden = isFree;
    orFields.hidden = isCash;
    ticketFields.hidden = !isCash;
    number.required = !isFree && !isCash;
    first.required = last.required = isCash;
    date.required = !isFree;
    fields.querySelectorAll('input[type="radio"]').forEach(input => {
      input.disabled = isFree || (input === radioCash && <?= $cashAllowed ? 'false' : 'true' ?>);
    });
    pieces.textContent = fee > 0 && fee % price === 0 ? String(fee / price) : '—';
    if (isCash && fee % price === 0 && /^\d+$/.test(first.value) && !last.dataset.touched) {
      last.value = String(parseInt(first.value, 10) + fee / price - 1).padStart(first.value.length, '0');
    }
    if (release) {
      if (fee > 0 && fee % price === 0) {
        const n = fee / price;
        release.textContent = 'Release ' + n + (n === 1 ? ' ticket' : ' tickets') + ' (₱' + fee.toFixed(2) + ' ÷ ₱' + price.toFixed(2) + ' each).';
      } else if (fee > 0) {
        release.textContent = '₱' + fee.toFixed(2) + ' does not divide evenly into ₱' + price.toFixed(2) + ' tickets. Check the ticket price in Settings.';
      } else {
        release.textContent = '';
      }
    }
    if (gap) {
      let message = '';
      const firstNo = /^\d+$/.test(first.value) ? parseInt(first.value, 10) : null;
      const pad = n => String(n).padStart(first.value.length, '0');
      if (isCash && lastUsed !== null && firstNo !== null) {
        if (firstNo > lastUsed + 1) {
          message = (firstNo - 1 === lastUsed + 1
            ? 'Ticket ' + pad(lastUsed + 1) + ' was skipped.'
            : 'Tickets ' + pad(lastUsed + 1) + ' to ' + pad(firstNo - 1) + ' were skipped.')
            + ' This is fine if they were spoiled or a new booklet started.';
        } else if (firstNo <= lastUsed) {
          message = 'Ticket ' + first.value + ' is not after the latest recorded ticket (' + lastText + '). It will be rejected if it was already used.';
        }
      }
      gap.textContent = message;
      gap.hidden = message === '';
    }
    document.getElementById('summary-fee').textContent = 'Fee: ' + (isFree ? 'Free' : '₱' + fee.toFixed(2));
    document.querySelector('#receipt-entry-form button[type="submit"]').textContent = isFree ? 'Continue to template' : 'Save and continue';
  };
    number.addEventListener('input', () => {
    const digits = number.value.replace(/\D/g, '');
    if (number.value !== digits) number.value = digits;
  });
  feeSelect.addEventListener('change', update);
  fields.querySelectorAll('input[type="radio"]').forEach(input => input.addEventListener('change', update));
  first.addEventListener('input', () => { delete last.dataset.touched; update(); });
  last.addEventListener('input', () => { last.dataset.touched = '1'; });
  update();
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
