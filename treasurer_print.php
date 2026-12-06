<?php
// Portrait print of the treasurer's monthly RCD or RAAF.
require_once __DIR__ . '/includes/auth.php';
require_role('treasurer', 'admin');
$report = ($_GET['r'] ?? '') === 'raaf' ? 'raaf' : 'rcd';
$month = preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', (string)($_GET['month'] ?? '')) ? $_GET['month'] : date('Y-m');
$data = treasury_month($pdo, $month);
$title = $report === 'raaf' ? 'RAAF' : 'RCD';
audit($pdo, $title . ' printed', date('F Y', strtotime($month . '-01')));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title><?= e($title . ' ' . date('F Y', strtotime($month . '-01'))) ?> · BrgyTrace</title>
  <link rel="stylesheet" href="assets/css/style.css">
  <style>@page { size: A4 portrait; margin: 12mm; }</style>
</head>
<body class="tf-print-body">
  <div class="tf-toolbar no-print">
    <button type="button" onclick="window.print()">Print</button>
    <span><?= e($title) ?> for <?= e(date('F Y', strtotime($month . '-01'))) ?> · portrait</span>
  </div>
  <?php $report === 'raaf' ? render_raaf($pdo, $data) : render_rcd($pdo, $data); ?>
  <?php if (isset($_GET['autoprint'])): ?><script>window.addEventListener('load', () => window.print());</script><?php endif; ?>
</body>
</html>
