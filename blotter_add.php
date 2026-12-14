<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$residents = $pdo->query('SELECT id, first_name, middle_name, last_name, suffix, purok, birthdate FROM residents ORDER BY last_name, first_name')->fetchAll();
$sameNameIds = residents_same_name_ids($residents);
$residentsById = [];
foreach ($residents as $r) { $residentsById[(int)$r['id']] = $r; }
$err = '';
$parties = [['role' => 'Complainant', 'resident_id' => 0, 'name' => '', 'address' => ''], ['role' => 'Respondent', 'resident_id' => 0, 'name' => '', 'address' => '']];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $date = (string)($_POST['incident_date'] ?? '');
    $time = trim((string)($_POST['incident_time'] ?? ''));
    if ($time !== '' && !preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $time)) { $time = ''; }
    $sum = trim((string)($_POST['summary'] ?? ''));
    $stage = (string)($_POST['stage'] ?? 'Filed');
    $parties = [];
    foreach ((array)($_POST['party_role'] ?? []) as $i => $role) {
        $rid = (int)($_POST['party_resident'][$i] ?? 0);
        $name = trim((string)($_POST['party_name'][$i] ?? ''));
        $address = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['party_address'][$i] ?? '')));
        if ($rid && isset($residentsById[$rid])) {
            $name = full_name($residentsById[$rid]);
            $address = '';   // the resident record has the address
        } else {
            $rid = 0;
        }
        if ($name === '') { continue; }
        $parties[] = ['role' => $role === 'Complainant' ? 'Complainant' : 'Respondent', 'resident_id' => $rid, 'name' => mb_substr($name, 0, 160), 'address' => mb_substr($address, 0, 150)];
    }
    $roles = array_column($parties, 'role');
    if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) || $sum === '') {
        $err = 'Fill in the date of incident and the summary.';
    } elseif (!($inc = DateTime::createFromFormat('!Y-m-d', $date)) || $inc->format('Y-m-d') !== $date || $inc > new DateTime('today')) {
        $err = 'The date of incident cannot be in the future.';
    } elseif (!in_array('Complainant', $roles, true) || !in_array('Respondent', $roles, true)) {
        $err = 'Enter at least one complainant and one respondent.';
    } elseif (!in_array($stage, BLOTTER_STAGES, true)) {
        $err = 'Choose the stage of the case.';
    } else {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO blotters (incident_date, incident_time, summary, stage, status, created_by, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$date, $time === '' ? null : $time, $sum, $stage, blotter_status_for_stage($stage), current_user()['id'], now()]);
        $id = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO blotter_parties (blotter_id, party_role, resident_id, party_name, party_address) VALUES (?,?,?,?,?)');
        foreach ($parties as $p) {
            $ins->execute([$id, $p['role'], $p['resident_id'] ?: null, $p['name'], $p['address'] !== '' ? $p['address'] : null]);
        }
        $pdo->commit();
        audit($pdo, 'Blotter entry added', blotter_case_no($id) . ' · ' . $stage . ' · ' . count($parties) . ' parties');
        flash('Blotter entry saved. Its parties are checked whenever a certificate is requested.');
        redirect('blotter_case.php?id=' . $id);
    }
}
$page_title = 'New blotter entry'; $page_sub = 'Records · Blotter'; $active = 'blotter';
include __DIR__ . '/includes/layout_top.php';
?>
<form method="post" class="card-box blotter-entry-card">
  <?= csrf_field() ?>
  <?php if ($err): ?><div class="alert alert-warning py-2 small"><?= e($err) ?></div><?php endif; ?>
  <h2>Parties</h2>
  <p class="form-text mt-0">Add everyone in the complaint. Choose the resident if they are in the list; if not, type the name.</p>
  <div id="party-rows">
    <?php foreach ($parties as $p): ?>
      <div class="row g-2 mb-2 party-row">
        <div class="col-md-2"><select class="form-select" name="party_role[]">
          <?php foreach (['Complainant', 'Respondent'] as $role): ?><option <?= $p['role'] === $role ? 'selected' : '' ?>><?= $role ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><select class="form-select" name="party_resident[]">
          <option value="">Not in the resident list</option>
          <?php foreach ($residents as $r): ?><option value="<?= (int)$r['id'] ?>" <?= (int)$p['resident_id'] === (int)$r['id'] ? 'selected' : '' ?>><?= e(resident_pick_label($r) . (isset($sameNameIds[(int)$r['id']]) ? ' · Same name' : '')) ?></option><?php endforeach; ?>
        </select></div>
        <div class="col-md-3"><input class="form-control" name="party_name[]" maxlength="160" placeholder="Name as written" value="<?= e($p['resident_id'] ? '' : $p['name']) ?>"></div>
        <div class="col-md-2"><input class="form-control party-address" name="party_address[]" maxlength="150" placeholder="Address / Purok (optional)" aria-label="Address / Purok (optional)" value="<?= e($p['resident_id'] ? '' : ($p['address'] ?? '')) ?>" <?= $p['resident_id'] ? 'hidden' : '' ?>></div>
        <div class="col-md-1"><button type="button" class="btn btn-outline-teal w-100 remove-party" aria-label="Remove party">×</button></div>
      </div>
    <?php endforeach; ?>
  </div>
  <button type="button" class="btn btn-sm btn-outline-teal mb-3" id="add-party">Add another party</button>

  <h2>Case details</h2>
  <div class="row g-3 mb-3">
    <div class="col-md-4"><label class="form-label">Date of incident</label><input class="form-control" type="date" name="incident_date" value="<?= e($_POST['incident_date'] ?? date('Y-m-d')) ?>" max="<?= date('Y-m-d') ?>" required></div>
    <div class="col-md-4"><label class="form-label">Time of incident</label><input class="form-control" type="time" name="incident_time" value="<?= e($_POST['incident_time'] ?? date('H:i')) ?>"></div>
    <div class="col-md-4"><label class="form-label">Stage</label><select class="form-select" name="stage">
      <?php foreach (BLOTTER_STAGES as $s): ?><option value="<?= e($s) ?>" <?= ($_POST['stage'] ?? 'Filed') === $s ? 'selected' : '' ?>><?= e(blotter_stage_label($s)) ?></option><?php endforeach; ?></select>
      <div class="form-text">Keep Filed for a new case.</div></div>
    <div class="col-12"><label class="form-label">Short summary</label><textarea class="form-control" rows="4" name="summary" required><?= e($_POST['summary'] ?? '') ?></textarea></div>
  </div>
  <div class="note mb-3">A case is <b>pending</b> while it is Filed, Under Mediation, Under Conciliation or Under Arbitration.</div>
  <div class="d-flex gap-2"><button class="btn btn-teal px-4">Save entry</button><a class="btn btn-outline-teal" href="blotter.php">Cancel</a></div>
</form>
<script>
(() => {
  const rows = document.getElementById('party-rows');
  const bind = row => {
    row.querySelector('.remove-party').addEventListener('click', () => {
      if (rows.querySelectorAll('.party-row').length > 2) row.remove();
    });
    // Address / Purok is only for a party typed by name (a resident record already has the address).
    const pick = row.querySelector('select[name="party_resident[]"]');
    const address = row.querySelector('.party-address');
    pick.addEventListener('change', () => { address.hidden = pick.value !== ''; if (pick.value !== '') address.value = ''; });
  };
  rows.querySelectorAll('.party-row').forEach(bind);
  document.getElementById('add-party').addEventListener('click', () => {
    const row = rows.querySelector('.party-row').cloneNode(true);
    row.querySelectorAll('select').forEach(s => { s.selectedIndex = 0; });
    row.querySelector('select[name="party_role[]"]').value = 'Respondent';
    row.querySelectorAll('input').forEach(i => { i.value = ''; });
    row.querySelector('.party-address').hidden = false;
    rows.append(row);
    bind(row);
  });
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
