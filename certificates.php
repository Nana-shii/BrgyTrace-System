<?php
require_once __DIR__ . '/includes/auth.php';
require_role('secretary', 'admin');
$isAdminView = current_user()['role'] === 'admin';   // admin can look, not issue
$q = trim((string)($_GET['q'] ?? ''));
$type = (string)($_GET['type'] ?? '');
$status = (string)($_GET['status'] ?? '');
$statuses = ['Waiting for receipt', 'Ready to print', 'Issued'];
$sql = 'SELECT c.*, r.first_name, r.middle_name, r.last_name, r.suffix,
               (SELECT COUNT(*) FROM certificate_prints p WHERE p.certificate_id = c.id) AS prints
        FROM certificates c JOIN residents r ON r.id = c.resident_id WHERE 1=1';
$args = [];
if ($q !== '') {
    // Search by name, receipt number or control number (to look up a certificate someone shows the barangay)
    $sql .= ' AND (r.first_name LIKE ? OR r.last_name LIKE ? OR c.receipt_no LIKE ? OR c.control_no LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%", "%$q%");
}
if (in_array($type, cert_type_names($pdo), true)) { $sql .= ' AND c.cert_type = ?'; $args[] = $type; }
if (in_array($status, $statuses, true)) { $sql .= ' AND c.status = ?'; $args[] = $status; }
$st = $pdo->prepare($sql . ' ORDER BY c.id DESC LIMIT 200');
$st->execute($args);
$rows = $st->fetchAll();

$page_title = 'Certificates'; $page_sub = 'Records'; $active = 'certificates';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box">
  <form class="d-flex gap-2 mb-3 flex-wrap" method="get">
    <input class="form-control" style="flex:1;min-width:200px" name="q" value="<?= e($q) ?>" placeholder="Search by name, receipt number or control number">
    <select class="form-select w-auto" name="type"><option value="">All types</option>
      <?php foreach (cert_type_names($pdo) as $t): ?><option <?= $type === $t ? 'selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
    <select class="form-select w-auto" name="status"><option value="">All status</option>
      <?php foreach ($statuses as $s): ?><option <?= $status === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select>
    <button class="btn btn-teal px-4">Search</button>
  </form>
  <table class="table-b">
    <thead><tr><th>Control no.</th><th>Resident</th><th>Certificate</th><th>Fee</th><th>Date</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $c): ?>
      <tr>
        <td style="text-align:left" class="text-nowrap"><?= e(cert_number($c)) ?></td>
        <td class="fw-semibold" style="text-align:left"><?= e(full_name($c)) ?></td>
        <td style="text-align:left"><?= $c['cert_type'] !== '' ? e($c['cert_type']) : '—' ?><?= $c['needs_official_review'] ? ' <span class="pill pill-red">Official decides</span>' : '' ?></td>
        <td style="text-align:left"><?= $c['fee'] > 0 ? peso($c['fee']) : ($c['waiver_reason'] ? 'Waived' : 'Free') ?></td>
        <td style="text-align:left"><?= e(date('M j', strtotime($c['created_at']))) ?></td>
        <td style="text-align:left"><?= status_pill($c) ?><?= (int)$c['prints'] > 1 ? ' <span class="pill pill-grey">' . ((int)$c['prints'] - 1) . ' reprint' . ((int)$c['prints'] > 2 ? 's' : '') . '</span>' : '' ?></td>
        <td>
          <?php if ($isAdminView): ?>
          <?php elseif ($c['status'] === 'Issued'): ?>
            <a class="btn btn-sm btn-outline-teal" href="template.php?id=<?= (int)$c['id'] ?>">View / reprint</a>
          <?php elseif ($c['status'] === 'Ready to print'): ?>
            <a class="btn btn-sm btn-teal" href="template.php?id=<?= (int)$c['id'] ?>">Edit and print</a>
          <?php elseif ($c['cert_type'] === ''): ?>
            <a class="btn btn-sm btn-teal" href="issue.php?draft_id=<?= (int)$c['id'] ?>&amp;resident_id=<?= (int)$c['resident_id'] ?>&amp;purpose=<?= rawurlencode((string)$c['purpose']) ?>">Choose type</a>
          <?php else: ?>
            <a class="btn btn-sm btn-teal" href="receipt.php?id=<?= (int)$c['id'] ?>">Record receipt</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; if (!$rows): ?><tr><td colspan="7" class="text-center text-secondary py-4">No certificates found.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
