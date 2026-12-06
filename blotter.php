<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$q = trim((string)($_GET['q'] ?? ''));
$filter = (string)($_GET['stage'] ?? '');
$sql = "SELECT b.*,
           GROUP_CONCAT(CASE WHEN p.party_role = 'Complainant' THEN p.party_name END ORDER BY p.id SEPARATOR ', ') AS complainants,
           GROUP_CONCAT(CASE WHEN p.party_role = 'Respondent' THEN p.party_name END ORDER BY p.id SEPARATOR ', ') AS respondents
        FROM blotters b LEFT JOIN blotter_parties p ON p.blotter_id = b.id WHERE 1=1";
$args = [];
if ($q !== '') {
    $sql .= ' AND b.id IN (SELECT blotter_id FROM blotter_parties WHERE party_name LIKE ?)';
    $args[] = "%$q%";
}
if ($filter === 'open') {
    $sql .= " AND b.stage IN ('" . implode("','", BLOTTER_OPEN_STAGES) . "')";
} elseif (in_array($filter, BLOTTER_STAGES, true)) {
    $sql .= ' AND b.stage = ?';
    $args[] = $filter;
}
$st = $pdo->prepare($sql . ' GROUP BY b.id ORDER BY b.id DESC LIMIT 200');
$st->execute($args);
$rows = $st->fetchAll();

$page_title = 'Blotter'; $page_sub = 'Records'; $active = 'blotter';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box">
  <form class="d-flex gap-2 mb-3 flex-wrap" method="get">
    <input class="form-control" style="flex:1;min-width:200px" name="q" value="<?= e($q) ?>" placeholder="Search by the name of any party">
    <select class="form-select w-auto" name="stage" onchange="this.form.submit()">
      <option value="">All stages</option>
      <option value="open" <?= $filter === 'open' ? 'selected' : '' ?>>Pending (open stages)</option>
      <?php foreach (BLOTTER_STAGES as $s): ?><option value="<?= e($s) ?>" <?= $filter === $s ? 'selected' : '' ?>><?= e(blotter_stage_label($s)) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-teal px-4">Search</button>
    <a class="btn btn-outline-teal text-nowrap" href="blotter_add.php">New blotter entry</a>
    <a class="btn btn-outline-teal text-nowrap" href="blotter_pending_print.php" target="_blank">Print pending-case list</a>
  </form>
  <table class="table-b">
    <thead><tr><th>Case</th><th>Complainant</th><th>Respondent</th><th>Date</th><th>Stage</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $b): $open = in_array($b['stage'], BLOTTER_OPEN_STAGES, true); ?>
      <tr>
        <td><a href="blotter_case.php?id=<?= (int)$b['id'] ?>"><?= e(blotter_case_no($b['id'])) ?></a></td>
        <td style="text-align:left"><?= e($b['complainants'] ?? '') ?></td>
        <td style="text-align:left"><?= e($b['respondents'] ?? '') ?></td>
        <td style="text-align:left"><?= e(date('M j, Y', strtotime($b['incident_date']))) ?></td>
        <td style="text-align:left"><span class="pill <?= $open ? 'pill-red' : 'pill-grey' ?>"><?= e(blotter_stage_label($b['stage'])) ?></span></td>
      </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="5" class="text-center text-secondary py-4">No cases found.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
