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
<div class="row g-3">
  <div class="col-lg-7"><div class="card-box">
    <h2><?= e($caseNo) ?> <span class="pill <?= $open ? 'pill-red' : 'pill-grey' ?> ms-2"><?= e(blotter_stage_label($b['stage'])) ?></span></h2>
    <dl class="kv mb-3">
      <dt>Date of incident</dt><dd><?= e(date('F j, Y', strtotime($b['incident_date']))) ?></dd>
      <?php if (!empty($b['incident_time'])): ?><dt>Time of incident</dt><dd><?= e(date('g:i A', strtotime($b['incident_time']))) ?></dd><?php endif; ?>
      <dt>Summary</dt><dd class="fw-normal"><?= nl2br(e($b['summary'])) ?></dd>
    </dl>
    <h2 class="h6">Parties</h2>
    <table class="table-b mb-3">
      <thead><tr><th>Role</th><th>Name</th><th>Resident record</th></tr></thead>
      <tbody>
      <?php foreach ($parties as $p): ?>
        <tr>
          <td style="text-align:left"><?= e($p['party_role']) ?></td>
          <td style="text-align:left" class="fw-semibold"><?= e($p['party_name']) ?></td>
          <td style="text-align:left">
            <?php if ($p['resident_id']): ?>
              <a href="resident_view.php?id=<?= (int)$p['resident_id'] ?>">Linked · <?= e($p['purok']) ?></a>
            <?php else: ?>
              <form method="post" class="d-flex gap-1">
                <?= csrf_field() ?><input type="hidden" name="action" value="link_party"><input type="hidden" name="party_id" value="<?= (int)$p['id'] ?>">
                <select class="form-select form-select-sm" name="resident_id" required><option value="">Not linked — choose resident</option>
                  <?php foreach ($residents as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name'] . ' · ' . $r['purok']) ?></option><?php endforeach; ?></select>
                <button class="btn btn-sm btn-outline-teal">Link</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <a class="btn btn-outline-teal" href="blotter.php">Back to blotter list</a>
  </div></div>
  <div class="col-lg-5">
    <form method="post" class="card-box mb-3">
      <?= csrf_field() ?><input type="hidden" name="action" value="stage"><h2>Katarungang Pambarangay stage</h2>
      <select class="form-select mb-2" name="stage"><?php foreach (BLOTTER_STAGES as $s): ?><option value="<?= e($s) ?>" <?= $b['stage'] === $s ? 'selected' : '' ?>><?= e(blotter_stage_label($s)) ?></option><?php endforeach; ?></select>
      <p class="form-text">The first four stages count as pending. BrgyTrace records only the stage; hearings are kept in the paper records.</p>
      <button class="btn btn-teal">Save</button>
    </form>
    <form method="post" class="card-box">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_party"><h2>Add a party</h2>
      <select class="form-select mb-2" name="party_role"><option>Respondent</option><option>Complainant</option></select>
      <select class="form-select mb-2" name="resident_id"><option value="">Not in the resident list</option>
        <?php foreach ($residents as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['last_name'] . ', ' . $r['first_name'] . ' · ' . $r['purok']) ?></option><?php endforeach; ?></select>
      <input class="form-control mb-2" name="party_name" maxlength="160" placeholder="Name as written (if not in the list)">
      <button class="btn btn-teal">Add party</button>
    </form>
  </div>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
