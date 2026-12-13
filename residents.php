<?php
require_once __DIR__ . '/includes/auth.php';
require_role('secretary', 'admin');
$q = trim($_GET['q'] ?? '');
$sql = "SELECT r.*, (SELECT COUNT(*) FROM blotter_parties p JOIN blotters b ON b.id = p.blotter_id
                     WHERE p.resident_id = r.id AND b.stage IN ('" . implode("','", BLOTTER_OPEN_STAGES) . "')) AS pending
        FROM residents r";
$args = [];
if ($q !== '') { $sql .= ' WHERE r.first_name LIKE ? OR r.last_name LIKE ? OR r.purok LIKE ?'; $args = ["%$q%", "%$q%", "%$q%"]; }
$st = $pdo->prepare($sql . ' ORDER BY r.last_name, r.first_name LIMIT 200');
$st->execute($args);
$rows = $st->fetchAll();

$usesBims = resident_uses_bims($pdo);
$reviewCount = count(json_decode(app_setting($pdo, 'dilg_review', '[]'), true) ?: []);
$page_title = 'Residents'; $page_sub = 'Records'; $active = 'residents';
include __DIR__ . '/includes/layout_top.php';
?>
<?php if ($reviewCount && current_user()['role'] === 'secretary'): ?>
<div class="notice notice-warning" role="status">
  <?= notice_icon('warning') ?>
  <div class="notice-body">
    <p class="notice-title"><?= $reviewCount ?> resident<?= $reviewCount === 1 ? '' : 's' ?> from the last import to review</p>
    <p class="notice-text">They may already be in the list, or <?= $usesBims ? 'the uploaded template' : 'the file' ?> has different details. Decide each one so the list has no doubles.</p>
  </div>
  <div class="notice-actions"><a class="notice-action" href="residents_export.php#review">Review</a></div>
</div>
<?php endif; ?>
<div class="card-box">
  <form class="d-flex gap-2 mb-3" method="get">
    <input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search by name or purok">
    <button class="btn btn-teal px-4">Search</button>
    <a class="btn btn-outline-teal text-nowrap" href="resident_add.php">Add resident</a>
    <?php if (current_user()['role'] === 'secretary'): ?><a class="btn btn-outline-teal text-nowrap" href="residents_export.php"><?= $usesBims ? 'BIMS resident list' : 'Import or download list' ?></a><?php endif; ?>
  </form>
  <div class="small text-secondary mb-2"><?= count($rows) ?> result<?= count($rows) === 1 ? '' : 's' ?></div>
  <table class="table-b">
    <thead><tr><th>Name</th><th>Birthdate</th><th>Purok</th><th>Source</th><th>Case</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="fw-semibold"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></td>
        <td><?= e(date('M j, Y', strtotime($r['birthdate']))) ?></td>
        <td><?= e($r['purok']) ?></td>
        <td><?= e(resident_source_label((string)$r['source'])) ?><?= $usesBims && $r['source'] === 'BrgyTrace' && !$r['exported_at'] ? ' <span class="pill pill-amber">Not yet in BIMS</span>' : '' ?></td>
        <td style="text-align:left"><?= $r['pending'] ? '<span class="pill pill-red">Pending case</span>' : '<span class="pill pill-grey">None</span>' ?></td>
        <td><a class="btn btn-sm btn-outline-teal" href="resident_view.php?id=<?= (int)$r['id'] ?>">View</a></td>
      </tr>
    <?php endforeach; if (!$rows): ?>
      <tr><td colspan="6" class="text-center text-secondary py-4">No residents found.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
