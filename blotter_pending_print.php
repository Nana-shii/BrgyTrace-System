<?php
// Weekly printed Pending-Case List: the manual fallback when the computer is down (Section 5.7.5).
require_once __DIR__ . '/includes/auth.php';
require_secretary();
$openList = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
$rows = $pdo->query("SELECT b.id, b.incident_date, b.stage, p.party_role, p.party_name, r.purok, r.birthdate
                     FROM blotters b JOIN blotter_parties p ON p.blotter_id = b.id LEFT JOIN residents r ON r.id = p.resident_id
                     WHERE b.stage IN ($openList) ORDER BY p.party_name, b.id")->fetchAll();
audit($pdo, 'Pending-case list printed', count($rows) . ' parties');
$barangay = app_setting($pdo, 'barangay_name', BRGY_NAME);
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Pending-Case List</title>
<style>body{font:12px Arial,sans-serif;margin:24px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #444;padding:4px 6px;text-align:left}h1{font-size:16px;margin:0}p{margin:4px 0 12px}</style>
</head><body onload="window.print()">
<h1>Barangay <?= e($barangay) ?> — Pending-Case List</h1>
<p>Printed <?= e(date('M j, Y, g:i A')) ?> · Confidential: contains sensitive personal information (RA 10173). Keep at the certificate desk and replace every week.</p>
<table><thead><tr><th>Name of party</th><th>Role</th><th>Purok</th><th>Case</th><th>Stage</th><th>Date filed</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><?= e($r['party_name']) ?></td><td><?= e($r['party_role']) ?></td><td><?= e($r['purok'] ?? '—') ?></td><td><?= e(blotter_case_no($r['id'])) ?></td><td><?= e($r['stage']) ?></td><td><?= e(date('M j, Y', strtotime($r['incident_date']))) ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="6">No pending cases.</td></tr><?php endif; ?>
</tbody></table>
</body></html>
