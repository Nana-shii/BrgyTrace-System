<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT * FROM blotters WHERE id = ?');
$st->execute([$id]);
$b = $st->fetch();
if (!$b) { http_response_code(404); exit('Case not found.'); }
$caseNo = blotter_case_no($id);
$residents = $pdo->query('SELECT id, first_name, middle_name, last_name, suffix, purok FROM residents ORDER BY last_name, first_name')->fetchAll();
$residentsById = [];
foreach ($residents as $r) { $residentsById[(int)$r['id']] = $r; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'stage' && in_array($_POST['stage'] ?? '', BLOTTER_STAGES, true)) {
        $new = (string)$_POST['stage'];
        $pdo->prepare('UPDATE blotters SET stage = ?, status = ? WHERE id = ?')->execute([$new, blotter_status_for_stage($new), $id]);
        audit($pdo, 'Blotter stage changed', $caseNo . ' · ' . $b['stage'] . ' → ' . $new);
        flash('Case updated.');
    } elseif ($action === 'stage') {
        flash('Choose a stage from the list.', 'warning');
    } elseif ($action === 'add_party') {
        $rid = (int)($_POST['resident_id'] ?? 0);
        $name = $rid && isset($residentsById[$rid]) ? full_name($residentsById[$rid]) : trim((string)($_POST['party_name'] ?? ''));
        $role = ($_POST['party_role'] ?? '') === 'Complainant' ? 'Complainant' : 'Respondent';
        if ($name !== '') {
            $pdo->prepare('INSERT INTO blotter_parties (blotter_id, party_role, resident_id, party_name) VALUES (?,?,?,?)')
                ->execute([$id, $role, isset($residentsById[$rid]) ? $rid : null, mb_substr($name, 0, 160)]);
            audit($pdo, 'Blotter party added', $caseNo . ' · ' . $role . ' · ' . $name);
            flash('Party added.');
        } else {
            flash('Choose a resident or type the name of the party.', 'warning');
        }
    } elseif ($action === 'summon') {
        // Revenue code, grounds for non-issuance: a respondent who did not appear to a summons. The official decides.
        $pid = (int)($_POST['party_id'] ?? 0);
        $date = (string)($_POST['missed_date'] ?? '');
        $clear = !empty($_POST['clear']);
        $pst = $pdo->prepare("SELECT * FROM blotter_parties WHERE id = ? AND blotter_id = ? AND party_role = 'Respondent'");
        $pst->execute([$pid, $id]);
        $party = $pst->fetch();
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$party) {
            flash('Only a respondent can be marked for a missed summons.', 'warning');
        } elseif ($clear) {
            $pdo->prepare('UPDATE blotter_parties SET missed_summon = NULL WHERE id = ?')->execute([$pid]);
            audit($pdo, 'Missed summons cleared', $caseNo . ' · ' . $party['party_name']);
            flash('Missed summons cleared.');
        } elseif (!$d || $d->format('Y-m-d') !== $date || $date > date('Y-m-d') || $date < $b['incident_date']) {
            flash('Enter the date of the summons the respondent did not appear to (not before the incident, not in the future).', 'warning');
        } else {
            $pdo->prepare('UPDATE blotter_parties SET missed_summon = ? WHERE id = ?')->execute([$date, $pid]);
            audit($pdo, 'Missed summons recorded', $caseNo . ' · ' . $party['party_name'] . ' · summons of ' . $date);
            flash('Recorded. A certificate for this respondent will be flagged for the signing official while the case is open.');
        }
    } elseif ($action === 'link_party') {
        $pid = (int)($_POST['party_id'] ?? 0);
        $rid = (int)($_POST['resident_id'] ?? 0);
        if (isset($residentsById[$rid])) {
            $pdo->prepare('UPDATE blotter_parties SET resident_id = ? WHERE id = ? AND blotter_id = ?')->execute([$rid, $pid, $id]);
            audit($pdo, 'Blotter party linked', $caseNo . ' · party ' . $pid . ' → ' . full_name($residentsById[$rid]));
            flash('Party linked to the resident record.');
        } else {
            flash('Choose a resident from the list.', 'warning');
        }
    }
    redirect('blotter_case.php?id=' . $id);
}
$ps = $pdo->prepare('SELECT p.*, r.purok FROM blotter_parties p LEFT JOIN residents r ON r.id = p.resident_id WHERE p.blotter_id = ? ORDER BY p.party_role, p.id');
$ps->execute([$id]);
$parties = $ps->fetchAll();
$open = in_array($b['stage'], BLOTTER_OPEN_STAGES, true);
$page_title = 'Blotter case'; $page_sub = 'Records · Blotter'; $active = 'blotter';
include __DIR__ . '/includes/layout_top.php';
?>
<?php
$respondentsPay = pending_fee_parties($pdo) === 'respondent';
$byRole = ['Complainant' => [], 'Respondent' => []];
foreach ($parties as $p) { $byRole[$p['party_role']][] = $p; }
?>
<section class="card-box bc-head">
  <div class="bc-head-main">
    <div class="bc-title">
      <h2><?= e($caseNo) ?></h2>
      <span class="pill <?= $open ? 'pill-red' : 'pill-grey' ?>"><?= $open ? 'Pending · ' : 'Closed · ' ?><?= e(blotter_stage_label($b['stage'])) ?></span>
    </div>
    <dl class="bc-facts">
      <div><dt>Date of incident</dt><dd><?= e(date('F j, Y', strtotime($b['incident_date']))) ?><?= !empty($b['incident_time']) ? ' · ' . e(date('g:i A', strtotime($b['incident_time']))) : '' ?></dd></div>
      <div class="bc-summary"><dt>Summary</dt><dd><?= nl2br(e($b['summary'])) ?></dd></div>
    </dl>
  </div>
  <form method="post" class="bc-stage">
    <?= csrf_field() ?><input type="hidden" name="action" value="stage">
    <label class="form-label" for="bc-stage">Katarungang Pambarangay stage</label>
    <div class="d-flex gap-2">
      <select class="form-select" id="bc-stage" name="stage"><?php foreach (BLOTTER_STAGES as $s): ?><option value="<?= e($s) ?>" <?= $b['stage'] === $s ? 'selected' : '' ?>><?= e(blotter_stage_label($s)) ?><?= in_array($s, BLOTTER_OPEN_STAGES, true) ? ' (pending)' : '' ?></option><?php endforeach; ?></select>
      <button class="btn btn-teal">Save</button>
    </div>
    <p class="form-text mb-0">Change it after each hearing, as written in the paper records. Filed to Under Arbitration count as pending.</p>
  </form>
</section>

<section class="card-box">
  <h2>Parties</h2>
  <p class="form-text mt-0">When a resident asks for a certificate, BrgyTrace looks for open cases that name them.
    <?= $respondentsPay ? 'A respondent of a pending case is charged the pending-case fee (Settings).' : 'Every party of a pending case is charged the pending-case fee (Settings).' ?>
    Link each party to their resident record so the check finds them for sure.</p>
  <?php foreach (['Complainant' => 'Complainants', 'Respondent' => 'Respondents'] as $role => $heading): ?>
    <h3 class="bc-role"><?= $heading ?></h3>
    <?php if (!$byRole[$role]): ?><p class="small text-secondary">None.</p><?php endif; ?>
    <?php foreach ($byRole[$role] as $p): ?>
      <div class="bc-party">
        <div class="bc-party-name">
          <strong><?= e($p['party_name']) ?></strong>
          <?php if ($p['resident_id']): ?>
            <span class="bc-linked"><?= icon('user') ?>Linked to resident record &middot; <?= e($p['purok']) ?> &middot; <a href="resident_view.php?id=<?= (int)$p['resident_id'] ?>">View</a></span>
          <?php else: ?>
            <span class="bc-unlinked">Not linked yet: the check can only guess by the name.</span>
          <?php endif; ?>
        </div>
        <?php if (!$p['resident_id']): ?>
          <form method="post" class="bc-action bc-col-link">
            <?= csrf_field() ?><input type="hidden" name="action" value="link_party"><input type="hidden" name="party_id" value="<?= (int)$p['id'] ?>">
            <label class="form-label" for="link-<?= (int)$p['id'] ?>">Same person as resident</label>
            <div class="d-flex gap-2">
              <select class="form-select form-select-sm" id="link-<?= (int)$p['id'] ?>" name="resident_id" required><option value="">Choose the resident…</option><?php foreach ($residents as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name'] . ' · ' . $r['purok']) ?></option><?php endforeach; ?></select>
              <button class="btn btn-sm btn-outline-teal">Link</button>
            </div>
          </form>
        <?php endif; ?>
        <?php if ($role === 'Respondent'): ?>
          <?php if ($p['missed_summon']): ?>
            <form method="post" class="bc-action bc-col-summon">
              <?= csrf_field() ?><input type="hidden" name="action" value="summon"><input type="hidden" name="party_id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="clear" value="1">
              <span class="form-label d-block">Summons</span>
              <span class="pill pill-red">Did not appear &middot; <?= e(date('M j, Y', strtotime($p['missed_summon']))) ?></span>
              <button class="btn btn-sm btn-outline-teal ms-1">Clear</button>
            </form>
          <?php elseif ($open): ?>
            <form method="post" class="bc-action bc-col-summon">
              <?= csrf_field() ?><input type="hidden" name="action" value="summon"><input type="hidden" name="party_id" value="<?= (int)$p['id'] ?>">
              <label class="form-label" for="summon-<?= (int)$p['id'] ?>">Missed a summons? Its date</label>
              <div class="d-flex gap-2">
                <input class="form-control form-control-sm" id="summon-<?= (int)$p['id'] ?>" type="date" name="missed_date" min="<?= e($b['incident_date']) ?>" max="<?= date('Y-m-d') ?>" required>
                <button class="btn btn-sm btn-outline-attn text-nowrap">Mark</button>
              </div>
            </form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endforeach; ?>
  <p class="form-text bc-summon-note">A respondent who did not appear to a summons: while the case is pending, their certificate is flagged for the signing official to decide (revenue code, grounds for non-issuance).</p>

  <form method="post" class="bc-add">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_party">
    <h3 class="bc-role">Add a party</h3>
    <div class="bc-add-fields">
      <select class="form-select" name="party_role" aria-label="Role"><option>Respondent</option><option>Complainant</option></select>
      <select class="form-select" name="resident_id" aria-label="Resident record"><option value="">Not in the resident list</option><?php foreach ($residents as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name'] . ' · ' . $r['purok']) ?></option><?php endforeach; ?></select>
      <input class="form-control" name="party_name" maxlength="160" placeholder="Name as written (if not in the list)" aria-label="Name as written">
      <button class="btn btn-teal">Add party</button>
    </div>
  </form>
</section>
<div class="mt-3"><a class="btn btn-outline-teal" href="blotter.php">Back to blotter list</a></div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
