<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();

$feeTable = cert_fee_table($pdo);
$enabledTypes = cert_enabled_types($pdo);

/* ---- Blotter check for one resident (called by the page while the secretary works) ---- */
if (isset($_GET['check'])) {
    header('Content-Type: application/json');
    $st = $pdo->prepare('SELECT * FROM residents WHERE id = ?');
    $st->execute([(int)$_GET['check']]);
    $resident = $st->fetch();
    if (!$resident) {
        echo json_encode(['error' => 'Resident not found.']);
        exit;
    }
    $matches = blotter_open_matches($pdo, $resident);
    $pack = static function (array $row) use ($pdo): array {
        return [
            'party_id' => (int)$row['party_id'],
            'case_no' => blotter_case_no($row['id']),
            'role' => $row['party_role'],
            'name' => $row['party_name'],
            'address' => (string)($row['party_address'] ?? ''),
            'date' => date('M j, Y', strtotime($row['incident_date'])),
            'stage' => $row['stage'],
            'summary' => mb_strimwidth((string)$row['summary'], 0, 140, '…'),
            'counts' => true,   // any party (complainant or respondent) of an open case
            'missed' => $row['party_role'] === 'Respondent' && !empty($row['missed_summon']) ? date('M j, Y', strtotime($row['missed_summon'])) : '',
        ];
    };
    echo json_encode([
        'linked' => array_map($pack, $matches['linked']),
        'possible' => array_map($pack, $matches['possible']),
    ]);
    exit;
}

$residents = $pdo->query(
    'SELECT id, first_name, middle_name, last_name, suffix, purok, birthdate
     FROM residents ORDER BY last_name, first_name'
)->fetchAll();

$selectedResidentId = filter_var($_GET['resident_id'] ?? '', FILTER_VALIDATE_INT);
$selectedResidentId = $selectedResidentId === false ? 0 : (int)$selectedResidentId;
$purpose = is_string($_GET['purpose'] ?? null) ? trim($_GET['purpose']) : '';
$certType = is_string($_GET['cert_type'] ?? null) ? $_GET['cert_type'] : '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $selectedResidentId = (int)filter_var($_POST['resident_id'] ?? 0, FILTER_VALIDATE_INT);
    // "Employment." -> "Employment": templates add their own full stop.
    $purpose = (string)preg_replace('/[\s.]+$/u', '', trim((string)($_POST['purpose'] ?? '')));
    $certType = (string)($_POST['cert_type'] ?? '');
    $decisions = is_array($_POST['match'] ?? null) ? $_POST['match'] : [];
    $waive = !empty($_POST['waive']);
    $waiverChoice = (string)($_POST['waiver_reason'] ?? '');
    $waiverNote = trim((string)($_POST['waiver_note'] ?? ''));

    $st = $pdo->prepare('SELECT * FROM residents WHERE id = ?');
    $st->execute([$selectedResidentId]);
    $resident = $st->fetch();

    if (!$resident || $purpose === '') {
        $err = 'Choose a resident and write the purpose.';
    } elseif (!isset($enabledTypes[$certType])) {
        $err = 'Choose the certificate type.';
    } elseif (mb_strlen($purpose) > 120) {
        $err = 'Purpose must be 120 characters or fewer.';
    }

    $matches = $resident ? blotter_open_matches($pdo, $resident) : ['linked' => [], 'possible' => []];
    $confirmed = [];
    $rejected = [];
    if ($err === '') {
        foreach ($matches['possible'] as $party) {
            $answer = $decisions[(int)$party['party_id']] ?? '';
            if ($answer === 'same') {
                $confirmed[] = $party;
            } elseif ($answer === 'different') {
                $rejected[] = $party;
            } else {
                $err = 'Answer every possible match: is the person in the case the same resident?';
                break;
            }
        }
    }

    $waiverReason = null;
    if ($err === '' && $waive) {
        if (!in_array($waiverChoice, FEE_WAIVER_REASONS, true)) {
            $err = 'Choose the reason for waiving the fee.';
        } elseif (str_starts_with($waiverChoice, 'Other') && $waiverNote === '') {
            $err = 'Write the reason for waiving the fee.';
        } else {
            $waiverReason = str_starts_with($waiverChoice, 'Other') ? 'Other: ' . $waiverNote : $waiverChoice . ($waiverNote !== '' ? ' — ' . $waiverNote : '');
            $waiverReason = mb_substr($waiverReason, 0, 255);
        }
    }

    if ($err === '') {
        // The pending-case fee applies when the requester is any party (complainant or respondent) of an open case:
        // a linked party, or a possible match the secretary confirmed.
        $hasPendingCase = (bool)array_merge($matches['linked'], $confirmed);
        $fee = $waiverReason !== null ? 0.0 : cert_fee_for($pdo, $certType, $hasPendingCase);
        // The signing official decides: a conduct certificate with a pending case, or a respondent who did not
        // appear to a summons (revenue code, grounds for non-issuance).
        $missed = array_values(array_filter(array_merge($matches['linked'], $confirmed),
            static fn(array $p): bool => $p['party_role'] === 'Respondent' && !empty($p['missed_summon'])));
        $reasons = [];
        if ($missed) {
            $reasons[] = 'Did not appear to a summons in ' . implode(', ', array_map(static fn($p) => blotter_case_no($p['id']) . ' (' . date('M j, Y', strtotime($p['missed_summon'])) . ')', $missed))
                . ': a ground for not issuing a clearance or certification in the revenue code.';
        }
        if ($hasPendingCase && !empty($feeTable[$certType]['conduct'])) {
            $reasons[] = 'This certificate speaks of the resident\'s conduct and the resident has a pending blotter case.';
        }
        $needsReview = (bool)$reasons;
        $reviewReason = $reasons ? mb_substr(implode(' ', $reasons), 0, 255) : null;
        $userId = (int)current_user()['id'];

        app_lock($pdo, 'receipt');   // control numbers are given one at a time across all computers
        $pdo->beginTransaction();
        // A confirmed match counts for this request only. The case party stays written by name, so every later
        // request asks again; only linking the party on the case page makes the check find it directly.
        $draftId = (int)filter_var($_POST['draft_id'] ?? 0, FILTER_VALIDATE_INT);
        $status = $fee > 0 ? 'Waiting for receipt' : 'Ready to print';
        if ($draftId > 0) {
            $upd = $pdo->prepare(
                'UPDATE certificates SET resident_id = ?, cert_type = ?, purpose = ?, fee = ?, waiver_reason = ?, has_pending_case = ?,
                        needs_official_review = ?, review_reason = ?, status = ?
                 WHERE id = ? AND status = "Waiting for receipt" AND payment_id IS NULL'
            );
            $upd->execute([$selectedResidentId, $certType, $purpose, $fee, $waiverReason, $hasPendingCase ? 1 : 0, $needsReview ? 1 : 0, $reviewReason, $status, $draftId]);
            $still = $pdo->prepare('SELECT COUNT(*) FROM certificates WHERE id = ? AND status = ? AND payment_id IS NULL');
            $still->execute([$draftId, $status]);
            if ($upd->rowCount() !== 1 && (int)$still->fetchColumn() !== 1) {
                // The request already has a receipt (for example, saved in another tab): leave it as it is.
                $pdo->rollBack();
                flash('This request already has a receipt, so it was not changed.', 'warning');
                redirect('certificates.php');
            }
            $certificateId = $draftId;
        } else {
            $pdo->prepare(
                'INSERT INTO certificates
                 (resident_id, cert_type, template_id, purpose, fee, waiver_reason, has_pending_case, needs_official_review, review_reason, status, created_by, created_at)
                 VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$selectedResidentId, $certType, $purpose, $fee, $waiverReason, $hasPendingCase ? 1 : 0, $needsReview ? 1 : 0, $reviewReason, $status, $userId, now()]);
            $certificateId = (int)$pdo->lastInsertId();
        }
        $controlNo = $status === 'Ready to print' ? cert_assign_control_no($pdo, $certificateId) : '';
        $pdo->commit();
        app_unlock($pdo, 'receipt');

        $label = ($controlNo !== '' ? $controlNo : ref_no($certificateId)) . ' · ' . $certType . ' · ' . full_name($resident);
        audit($pdo, $draftId > 0 ? 'Certificate request updated' : 'Certificate requested',
            $label . ' · fee ' . peso($fee) . ($hasPendingCase ? ' · pending case' : ' · no pending case'));
        foreach ($confirmed as $party) {
            audit($pdo, 'Blotter match confirmed', full_name($resident) . ' is "' . $party['party_name'] . '" in ' . blotter_case_no($party['id']));
        }
        foreach ($rejected as $party) {
            audit($pdo, 'Blotter match rejected', full_name($resident) . ' is not "' . $party['party_name'] . '" in ' . blotter_case_no($party['id']));
        }
        if ($waiverReason !== null) {
            audit($pdo, 'Fee waived', $label . ' · ' . ($hasPendingCase ? 'fee with a pending case ' : 'regular fee ') . peso(cert_fee_for($pdo, $certType, $hasPendingCase)) . ' · reason: ' . $waiverReason);
        }
        if ($needsReview) {
            audit($pdo, 'Flagged for signing official', $label . ' · ' . $reviewReason);
        }
        redirect(($fee > 0 ? 'receipt.php?id=' : 'template.php?id=') . $certificateId);
    }
}

$residentOptions = [];
$sameNameIds = residents_same_name_ids($residents);
foreach ($residents as $resident) {
    $name = full_name($resident);
    $middle = name_part($resident['middle_name'] ?? '');
    $suffix = name_part($resident['suffix'] ?? '');
    $residentOptions[] = [
        'id' => (int)$resident['id'],
        'name' => $name,
        'listName' => $resident['last_name'] . ', ' . $resident['first_name'] . ($middle !== '' ? ' ' . mb_substr($middle, 0, 1) . '.' : '') . ($suffix !== '' ? ' ' . $suffix : ''),
        'sameName' => isset($sameNameIds[(int)$resident['id']]),
        'purok' => (string)$resident['purok'],
        'birth' => date('m/d/Y', strtotime($resident['birthdate'])),
        'search' => strtolower($name . ' ' . $resident['last_name'] . ', ' . $resident['first_name'] . ' ' . $resident['purok']),
    ];
}
$typeOptions = [];
foreach ($enabledTypes as $type => $row) {
    $typeOptions[$type] = ['regular' => (float)$row['regular'], 'pending' => (float)$row['pending'], 'conduct' => (bool)$row['conduct']];
}
$page_title = 'Issue certificate'; $page_sub = 'Daily work'; $active = 'issue'; $page_class = 'issue-flow issue-flow-card';
include __DIR__ . '/includes/layout_top.php';
?>
<?= issue_stepper(1, false) ?>
<form method="post" class="card-box certificate-request-card" id="certificate-request-form">
  <?= csrf_field() ?>
  <input type="hidden" name="draft_id" value="<?= (int)($_GET['draft_id'] ?? $_POST['draft_id'] ?? 0) ?>">
  <?php if ($err): ?><div class="alert alert-warning py-2 small"><?= e($err) ?></div><?php endif; ?>
  <h2>Request</h2>
  <div class="mb-3">
    <label class="form-label" for="resident-search">Resident</label>
    <input class="form-control" type="search" id="resident-search" autocomplete="off" placeholder="Search resident by name or purok">
    <input type="hidden" name="resident_id" id="resident-id">
    <div class="resident-search-results" id="resident-search-results" role="listbox" aria-label="Resident search results" hidden></div>
    <div class="form-text">Not in the list? <a id="add-resident-link" href="resident_add.php?return_to_issue=1">Add the resident first.</a></div>
  </div>
  <div class="row g-3 mb-3">
    <div class="col-md-5">
      <label class="form-label" for="cert-type">Certificate type</label>
      <select class="form-select" id="cert-type" name="cert_type" required>
        <option value="">Choose…</option>
        <?php foreach ($typeOptions as $type => $row): ?>
          <option value="<?= e($type) ?>" <?= $certType === $type ? 'selected' : '' ?>><?= e($type) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-7">
      <label class="form-label" for="certificate-purpose">Purpose</label>
      <input class="form-control" id="certificate-purpose" name="purpose" maxlength="120" value="<?= e($purpose) ?>" placeholder="Employment" required>
    </div>
  </div>
  <div class="certificate-blotter-check" id="certificate-blotter-check" hidden aria-live="polite"></div>
  <div class="card-box mt-3 mb-3 p-3" id="fee-box" hidden>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
      <div>
        <h2 class="h5 m-0">Fee</h2>
        <div class="small text-muted"><?= e(fee_ordinance_label($pdo)) ?></div>
      </div>
      <div class="fs-4 fw-bold" id="fee-amount">—</div>
    </div>
    <div class="small mt-1" id="fee-note"></div>
    <div class="form-check mt-2">
      <input class="form-check-input" type="checkbox" name="waive" value="1" id="waive" <?= !empty($_POST['waive']) ? 'checked' : '' ?>>
      <label class="form-check-label" for="waive">Waive the fee (a reason is required and written to the audit log)</label>
    </div>
    <div class="row g-2 mt-1" id="waiver-fields" hidden>
      <div class="col-md-6">
        <select class="form-select" name="waiver_reason" id="waiver-reason">
          <option value="">Reason…</option>
          <?php foreach (FEE_WAIVER_REASONS as $reason): ?>
            <option value="<?= e($reason) ?>" <?= ($_POST['waiver_reason'] ?? '') === $reason ? 'selected' : '' ?>><?= e($reason) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-6">
        <input class="form-control" name="waiver_note" maxlength="150" placeholder="Note (e.g., oath of undertaking no.)" value="<?= e($_POST['waiver_note'] ?? '') ?>">
      </div>
    </div>
  </div>
  <div class="certificate-request-actions">
    <a class="btn btn-outline-teal" href="dashboard.php">Cancel</a>
    <button class="btn btn-teal px-4" id="continue-request" type="submit">Continue</button>
  </div>
</form>
<script>
(() => {
  const residents = <?= json_encode($residentOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const types = <?= json_encode($typeOptions, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const previousAnswers = <?= json_encode(is_array($_POST['match'] ?? null) ? $_POST['match'] : new stdClass(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const presetResidentId = <?= (int)$selectedResidentId ?>;
  const search = document.getElementById('resident-search');
  const residentId = document.getElementById('resident-id');
  const results = document.getElementById('resident-search-results');
  const blotterCheck = document.getElementById('certificate-blotter-check');
  const purpose = document.getElementById('certificate-purpose');
  const certType = document.getElementById('cert-type');
  const form = document.getElementById('certificate-request-form');
  const addResidentLink = document.getElementById('add-resident-link');
  const continueButton = document.getElementById('continue-request');
  const feeBox = document.getElementById('fee-box');
  const feeAmount = document.getElementById('fee-amount');
  const feeNote = document.getElementById('fee-note');
  const waive = document.getElementById('waive');
  const waiverFields = document.getElementById('waiver-fields');
  let check = null;

  const peso = n => '₱' + Number(n).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const el = (tag, cls, text) => { const x = document.createElement(tag); if (cls) x.className = cls; if (text !== undefined) x.textContent = text; return x; };

  function updateAddResidentLink() {
    addResidentLink.href = 'resident_add.php?' + new URLSearchParams({ return_to_issue: '1', purpose: purpose.value, cert_type: certType.value });
  }

  function missedSummon() {
    if (!check) return false;
    if (check.linked.some(c => c.missed)) return true;
    return check.possible.some(p => p.missed && (form.querySelector('input[name="match[' + p.party_id + ']"]:checked') || {}).value === 'same');
  }

  function hasPendingCase() {
    if (!check) return false;
    if (check.linked.some(c => c.counts)) return true;
    return check.possible.some(p => p.counts && (form.querySelector('input[name="match[' + p.party_id + ']"]:checked') || {}).value === 'same');
  }

  function updateFee() {
    const row = types[certType.value];
    waiverFields.hidden = !waive.checked;
    if (!row || !residentId.value || !check) { feeBox.hidden = true; return; }
    feeBox.hidden = false;
    const pending = hasPendingCase();
    const fee = waive.checked ? 0 : (pending ? row.pending : row.regular);
    // Brief highlight when the amount changes because of a pending case or a waiver.
    const feeState = certType.value + '|' + residentId.value;
    if (feeAmount.dataset.state === feeState && feeAmount.textContent !== peso(fee)) {
      feeAmount.classList.remove('fee-flash'); void feeAmount.offsetWidth; feeAmount.classList.add('fee-flash');
    }
    feeAmount.dataset.state = feeState;
    feeAmount.textContent = peso(fee);
    const notes = [];
    if (waive.checked) notes.push('Fee waived. No receipt is needed.');
    else if (fee === 0) notes.push('This certificate is free. No receipt is needed.');
    else notes.push(pending ? 'Rate for a resident with a pending case. The treasurer must give an OR.' : 'Regular rate. The treasurer gives an OR or cash tickets.');
    if (pending && row.conduct) notes.push('This certificate speaks of the resident\'s conduct: it will be flagged for the signing official to decide.');
    if (missedSummon()) notes.push('The resident did not appear to a summons: the certificate will be flagged for the signing official to decide.');
    feeNote.textContent = notes.join(' ');
    continueButton.textContent = fee > 0 ? 'Continue to receipt' : 'Continue to template';
  }

  function caseLine(c) {
    return c.case_no + ' · ' + (c.stage === 'Filed' ? 'Filed ' + c.date : c.stage + ' · filed ' + c.date) + ' · ' + c.role + ' "' + c.name + '"'
      + (c.missed ? ' · did not appear to the summons of ' + c.missed : '') + ' · ' + c.summary;
  }

  function renderCheck(selected) {
    blotterCheck.hidden = false;
    const pending = check.linked.some(c => c.counts);
    const openOnly = !pending && check.linked.length > 0;   // in an open case, but not as a party who pays the pending-case fee
    const unsure = check.possible.length > 0;
    blotterCheck.className = 'certificate-blotter-check ' + (pending || unsure ? 'is-pending' : 'is-clear');
    const title = el('div', 'd-flex align-items-center gap-2 flex-wrap mb-1');
    title.append(el('h2', 'h5 m-0', 'Blotter check'),
      el('span', 'pill ' + (pending ? 'pill-red' : (unsure ? 'pill-amber' : (openOnly ? 'pill-grey' : 'pill-green'))),
        pending ? 'Pending case' : (unsure ? 'Possible match — confirm' : (openOnly ? 'Complainant in an open case' : 'No pending case'))));
    const parts = [title];
    if (pending) {
      parts.push(el('strong', '', 'Pending case found for ' + selected.name + '.'));
    } else if (openOnly) {
      parts.push(el('strong', '', selected.name + ' is a complainant in an open case. The regular fee applies (Settings: respondents only).'));
    } else if (!unsure) {
      parts.push(el('strong', '', 'No open case names ' + selected.name + '.'));
    }
    check.linked.forEach(c => parts.push(el('p', 'mb-1 small', caseLine(c))));
    if (unsure) {
      parts.push(el('p', 'mb-1 mt-2', 'These parties of open cases were written by name only and look like ' + selected.name + '. Is it the same person?'));
      check.possible.forEach(c => {
        const box = el('div', 'border rounded p-2 mb-2 bg-white');
        box.append(el('div', 'small mb-1', caseLine(c)));
        // Side by side: the party as written in the case, and the requester's record (compare with the valid ID).
        const compare = el('div', 'blotter-compare small mb-1');
        const party = el('div', 'blotter-compare-row');
        party.append(el('span', 'blotter-compare-label', 'Case party'), el('span', '', '"' + c.name + '" · ' + (c.address || 'No address written')));
        const requester = el('div', 'blotter-compare-row');
        requester.append(el('span', 'blotter-compare-label', 'Requester'), el('span', '', '"' + selected.name + '" · ' + selected.purok + ' · born ' + selected.birth));
        compare.append(party, requester);
        box.append(compare, el('p', 'blotter-compare-hint small mb-1', 'Compare with the requester\'s valid ID, then read the case details before choosing.'));
        [['same', 'Same person'], ['different', 'Not the same person']].forEach(([value, label]) => {
          const wrap = el('div', 'form-check form-check-inline');
          const input = el('input', 'form-check-input');
          input.type = 'radio'; input.name = 'match[' + c.party_id + ']'; input.value = value; input.required = true;
          input.id = 'm' + c.party_id + value;
          if (previousAnswers[c.party_id] === value) input.checked = true;
          input.addEventListener('change', updateFee);
          const lab = el('label', 'form-check-label', label); lab.htmlFor = input.id;
          wrap.append(input, lab); box.append(wrap);
        });
        parts.push(box);
      });
    }
    parts.push(el('p', 'mb-0 small', 'A pending case does not stop the certificate; it changes the fee and requires an OR. '
      + 'Complainants and respondents of an open case pay the pending-case fee.'));
    blotterCheck.replaceChildren(...parts);
    updateFee();
  }

  function loadCheck(selected) {
    check = null;
    blotterCheck.hidden = false;
    blotterCheck.className = 'certificate-blotter-check';
    blotterCheck.textContent = 'Checking every party of every open case…';
    fetch('issue.php?check=' + encodeURIComponent(selected.id), { credentials: 'same-origin' })
      .then(r => r.json())
      .then(data => { if (String(selected.id) !== residentId.value) return; check = data; renderCheck(selected); })
      .catch(() => { blotterCheck.textContent = 'The blotter check failed. Reload the page.'; });
  }

  function selectResident(resident) {
    residentId.value = String(resident.id);
    search.value = resident.listName + ' · ' + resident.purok + ' · born ' + resident.birth;
    search.setCustomValidity('');
    results.replaceChildren();
    results.hidden = true;
    loadCheck(resident);
  }

  function renderResults(clearSelection) {
    const query = search.value.trim().toLowerCase();
    if (clearSelection) { residentId.value = ''; check = null; feeBox.hidden = true; blotterCheck.hidden = true; }
    results.replaceChildren();
    const matches = residents.filter(r => !query || r.search.includes(query)).slice(0, 8);
    if (!matches.length) {
      results.append(el('p', 'resident-search-empty', 'No resident matches. Add the resident first.'));
      results.hidden = false;
      return;
    }
    matches.forEach(resident => {
      const option = el('button', 'resident-search-option');
      option.type = 'button';
      option.setAttribute('role', 'option');
      const label = el('strong', '', resident.listName);
      if (resident.sameName) label.append(' ', el('span', 'pill pill-amber resident-same-name', 'Same name'));
      option.append(label, el('span', '', resident.purok + ' · born ' + resident.birth));
      option.addEventListener('click', () => selectResident(resident));
      results.append(option);
    });
    results.hidden = false;
  }

  search.addEventListener('focus', () => { if (!residentId.value) renderResults(false); });
  search.addEventListener('input', () => renderResults(true));
  purpose.addEventListener('input', updateAddResidentLink);
  certType.addEventListener('change', () => { updateAddResidentLink(); updateFee(); });
  waive.addEventListener('change', updateFee);
  form.addEventListener('submit', async event => {
    if (form.dataset.feeConfirmed === '1') { delete form.dataset.feeConfirmed; return; }
    if (!residentId.value) {
      event.preventDefault();
      search.setCustomValidity('Choose a resident from the search results.');
      search.reportValidity();
      search.addEventListener('input', () => search.setCustomValidity(''), { once: true });
      return;
    }
    if (!check) { event.preventDefault(); return; }
    const row = types[certType.value];
    const fee = row ? (hasPendingCase() ? row.pending : row.regular) : 0;
    if (row && !waive.checked && fee > 0) {
      event.preventDefault();
      const submitter = event.submitter && event.submitter.form === form ? event.submitter : null;
      const answer = window.BrgyConfirm
        ? await BrgyConfirm.ask({ title: 'Charge ' + peso(fee) + '?', text: 'The fee for this ' + certType.value + (hasPendingCase() ? ' is the fee for a resident with a pending case.' : ' is the regular fee.') + ' The resident pays the treasurer, and you record the receipt in the next step.', ok: 'Charge ' + peso(fee), tone: 'warning' })
        : (confirm('Charge ' + peso(fee) + ' for this ' + certType.value + '?') ? '' : null);
      if (answer === null) return;
      form.dataset.feeConfirmed = '1';
      submitter ? form.requestSubmit(submitter) : form.requestSubmit();
    }
  });
  document.addEventListener('click', event => {
    if (!results.contains(event.target) && event.target !== search) results.hidden = true;
  });

  const presetResident = residents.find(r => r.id === presetResidentId);
  if (presetResident) selectResident(presetResident);
  updateAddResidentLink();
  updateFee();
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
