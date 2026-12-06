<?php
require_once __DIR__ . '/includes/auth.php';
require_role('secretary', 'admin');   // secretary and admin can both read the report; it never changes data

$validDate = static function ($value): bool {
    return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)
        && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4));
};
$monthInput = $_GET['month'] ?? date('Y-m');
if (!is_string($monthInput) || !preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $monthInput)) {
    $monthInput = date('Y-m');
}
$from = $_GET['from'] ?? '';
$to = $_GET['to'] ?? '';
$rawFrom = is_string($from) ? $from : '';
$rawTo = is_string($to) ? $to : '';
if ($validDate($from) && $validDate($to) && $from <= $to && (strtotime($to) - strtotime($from)) <= 366 * 86400) {
    $mode = 'range';
    $title = date('M j, Y', strtotime($from)) . ' to ' . date('M j, Y', strtotime($to));
} else {
    $mode = 'month';
    $from = $monthInput . '-01';
    $to = date('Y-m-t', strtotime($from));
    $title = date('F Y', strtotime($from));
}
$rangeRequested = ($_GET['range'] ?? '') === '1';
$rangeError = '';
if ($rangeRequested && $mode !== 'range') {
    $rangeError = 'Fill in both dates. From must not be after To, and the range can be at most 1 year. Showing the month instead.';
}
$rangeOpen = $mode === 'range' || $rangeRequested;
$fromTime = $from . ' 00:00:00';
$toTime = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';

// ---- Extra filters: certificate type and receipt type ----
$certTypeFilter = $_GET['cert_type'] ?? '';
if (!is_string($certTypeFilter) || !in_array($certTypeFilter, cert_type_names($pdo), true)) { $certTypeFilter = ''; }
$receiptFilter = $_GET['receipt'] ?? '';
if (!is_string($receiptFilter) || !in_array($receiptFilter, ['OR', 'Cash ticket'], true)) { $receiptFilter = ''; }
$hasTypeFilter = $certTypeFilter !== '' || $receiptFilter !== '';
$showBlotter = !$hasTypeFilter;   // blotters have no certificate type, so hide them when filtered

$filterParts = [];
if ($certTypeFilter !== '') { $filterParts[] = $certTypeFilter; }
if ($receiptFilter !== '') { $filterParts[] = $receiptFilter === 'OR' ? 'Official receipt (OR)' : 'Cash ticket'; }
$filterLabel = implode(' · ', $filterParts);

// Shared WHERE pieces for certificate queries
$certWhere = 'status = "Issued" AND printed_at IS NOT NULL AND issued_at >= ? AND issued_at < ?';
$certParams = [$fromTime, $toTime];
$printWhere = 'printed_at >= ? AND printed_at < ?';
$printParams = [$fromTime, $toTime];
if ($certTypeFilter !== '') {
    $certWhere .= ' AND cert_type = ?';  $certParams[] = $certTypeFilter;
    $printWhere .= ' AND cert_type = ?'; $printParams[] = $certTypeFilter;
}
if ($receiptFilter !== '') {
    $certWhere .= ' AND receipt_type = ?';  $certParams[] = $receiptFilter;
    $printWhere .= ' AND receipt_type = ?'; $printParams[] = $receiptFilter;
}

// Certificates issued per day (issued_at) with fees collected
$certStmt = $pdo->prepare(
    "SELECT DATE(issued_at) AS d, COUNT(*) AS n, COALESCE(SUM(fee), 0) AS fees
     FROM certificates WHERE $certWhere GROUP BY DATE(issued_at)"
);
$certStmt->execute($certParams);
$certByDay = [];
foreach ($certStmt->fetchAll() as $row) { $certByDay[$row['d']] = $row; }

// Blotter entries per day
$blotterStmt = $pdo->prepare('SELECT DATE(created_at) AS d, COUNT(*) AS n FROM blotters WHERE created_at >= ? AND created_at < ? GROUP BY DATE(created_at)');
$blotterStmt->execute([$fromTime, $toTime]);
$blotterByDay = [];
foreach ($blotterStmt->fetchAll() as $row) { $blotterByDay[$row['d']] = (int)$row['n']; }

// Blotter entries by status (filed in this period)
$blotterStatusStmt = $pdo->prepare('SELECT status, COUNT(*) AS n FROM blotters WHERE created_at >= ? AND created_at < ? GROUP BY status');
$blotterStatusStmt->execute([$fromTime, $toTime]);
$blotterStatus = ['Pending' => 0, 'Settled' => 0, 'Dismissed' => 0];
foreach ($blotterStatusStmt->fetchAll() as $row) { $blotterStatus[$row['status']] = (int)$row['n']; }

// By certificate type
$typeStmt = $pdo->prepare(
    "SELECT cert_type, COUNT(*) AS n, COALESCE(SUM(fee), 0) AS fees
     FROM certificates WHERE $certWhere GROUP BY cert_type ORDER BY n DESC"
);
$typeStmt->execute($certParams);
$byType = $typeStmt->fetchAll();

// By receipt type; cash tickets also count pieces (last - first + 1)
$receiptStmt = $pdo->prepare(
    "SELECT receipt_type, COUNT(*) AS n, COALESCE(SUM(fee), 0) AS fees,
            COALESCE(SUM(CASE WHEN receipt_type = \"Cash ticket\" THEN CAST(COALESCE(receipt_no_end, receipt_no) AS UNSIGNED) - CAST(receipt_no AS UNSIGNED) + 1 ELSE 0 END), 0) AS pieces
     FROM certificates WHERE $certWhere AND receipt_type IS NOT NULL
     GROUP BY receipt_type"
);
$receiptStmt->execute($certParams);
$byReceipt = ['OR' => ['n' => 0, 'fees' => 0, 'pieces' => 0], 'Cash ticket' => ['n' => 0, 'fees' => 0, 'pieces' => 0]];
foreach ($receiptStmt->fetchAll() as $row) { $byReceipt[$row['receipt_type']] = $row; }

$printStmt = $pdo->prepare("SELECT COUNT(*) FROM certificates WHERE $printWhere");
$printStmt->execute($printParams);
$printed = (int)$printStmt->fetchColumn();
$pendingCases = (int)$pdo->query("SELECT COUNT(*) FROM blotters WHERE stage IN ('" . implode("','", BLOTTER_OPEN_STAGES) . "')")->fetchColumn();

// Barangay information from Admin Settings
$reportBarangayName = app_setting($pdo, 'barangay_name', BRGY_NAME);
$reportMunicipality = app_setting($pdo, 'barangay_municipality', BRGY_MUNI);
$reportProvince = app_setting($pdo, 'barangay_province', BRGY_PROVINCE);
$reportPunong = app_setting($pdo, 'barangay_punong_barangay', '');
$reportPreparedBy = (string)(current_user()['full_name'] ?? '');
$reportPreparedRole = (current_user()['role'] ?? '') === 'admin' ? 'Administrator' : 'Barangay Secretary';

// Barangay logo from Admin Settings
$reportSealFile = app_setting($pdo, 'barangay_seal', '');
$reportSealUrl = '';
if (
    preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $reportSealFile)
    && is_file(__DIR__ . '/assets/uploads/barangay-seals/' . $reportSealFile)
) {
    $reportSealUrl = 'assets/uploads/barangay-seals/' . $reportSealFile;
}

// Left logo (municipality) from Admin Settings
$reportLeftLogoFile = app_setting($pdo, 'barangay_municipality_logo', '');
$reportLeftLogoUrl = '';
if (
    preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $reportLeftLogoFile)
    && is_file(__DIR__ . '/assets/uploads/barangay-seals/' . $reportLeftLogoFile)
) {
    $reportLeftLogoUrl = 'assets/uploads/barangay-seals/' . $reportLeftLogoFile;
}

// Detailed list of certificates issued (no resident names)
$listStmt = $pdo->prepare(
    "SELECT id, cert_type, issued_at, receipt_type, receipt_no, receipt_no_end, fee
     FROM certificates WHERE $certWhere ORDER BY issued_at, id"
);
$listStmt->execute($certParams);
$issuedList = $listStmt->fetchAll();

// Day-by-day rows and totals
$days = [];
$totalCerts = $totalBlotter = 0; $totalFees = 0.0;
$peakDay = null;
for ($t = strtotime($from); $t <= strtotime($to); $t = strtotime('+1 day', $t)) {
    $d = date('Y-m-d', $t);
    $n = (int)($certByDay[$d]['n'] ?? 0);
    $b = $blotterByDay[$d] ?? 0;
    $f = (float)($certByDay[$d]['fees'] ?? 0);
    $days[] = ['date' => $d, 'n' => $n, 'b' => $b, 'f' => $f];
    $totalCerts += $n; $totalBlotter += $b; $totalFees += $f;
    if ($n > 0 && ($peakDay === null || $n > $peakDay['n'])) { $peakDay = ['date' => $d, 'n' => $n]; }
}

// ---- Chart data: per day (up to 31 days), per month for longer ranges ----
$chartPoints = [];
if (count($days) <= 31) {
    foreach ($days as $day) {
        $chartPoints[] = [
            'label' => date('j', strtotime($day['date'])),
            'tip'   => date('M j, Y', strtotime($day['date'])),
            'n'     => (int)$day['n'],
            'b'     => (int)$day['b'],
        ];
    }
    $chartTitle = 'Daily activity';
} else {
    $byMonth = [];
    foreach ($days as $day) {
        $key = substr($day['date'], 0, 7);
        if (!isset($byMonth[$key])) { $byMonth[$key] = ['n' => 0, 'b' => 0]; }
        $byMonth[$key]['n'] += (int)$day['n'];
        $byMonth[$key]['b'] += (int)$day['b'];
    }
    foreach ($byMonth as $key => $v) {
        $chartPoints[] = [
            'label' => date('M y', strtotime($key . '-01')),
            'tip'   => date('F Y', strtotime($key . '-01')),
            'n'     => $v['n'],
            'b'     => $v['b'],
        ];
    }
    $chartTitle = 'Monthly activity';
}
$chartMax = 0;
foreach ($chartPoints as $p) { $chartMax = max($chartMax, $p['n'], $showBlotter ? $p['b'] : 0); }
if ($chartMax > 0) {
    $step = (int)ceil(max(4, $chartMax) / 4);
    $top = $step * 4;
    $W = 700; $H = 260; $mL = 38; $mR = 10; $mT = 18; $mB = 30;
    $plotW = $W - $mL - $mR; $plotH = $H - $mT - $mB;
    $count = count($chartPoints);
    $slot = $plotW / $count;
    $series = $showBlotter ? 2 : 1;
    $barW = min(26, ($slot * 0.8) / $series);
    $fmt = static function ($v) { return number_format($v, 1, '.', ''); };
    $showValues = $count <= 16;
    $labelEvery = $count > 24 ? 2 : 1;
}

// Summary cards: [label, value, note, color, soft color, icon]
$icons = [
    'doc'     => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/></svg>',
    'peso'    => '<span class="rp-peso" aria-hidden="true">₱</span>',
    'clip'    => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4h6v3H9z"/><path d="M9 12h6M9 16h4"/></svg>',
    'clock'   => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
    'printer' => '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 9V3h10v6"/><rect x="5" y="9" width="14" height="8" rx="2"/><path d="M8 14h8v7H8z"/></svg>',
];
$cards = [
    ['Certificates issued', (string)$totalCerts, 'Released in this period', '#0f766e', '#dff3ef', $icons['doc']],
    ['Fees collected', peso($totalFees), 'From issued certificates', '#d98e04', '#fdf0cf', $icons['peso']],
];
if ($showBlotter) {
    $cards[] = ['Blotter entries', (string)$totalBlotter, 'Filed in this period', '#3f6fb5', '#e3ecf8', $icons['clip']];
    $cards[] = ['Pending cases', (string)$pendingCases, 'Open now, all dates', '#c8553d', '#fbe6e1', $icons['clock']];
} else {
    // No extra card: certificates are issued only after a confirmed print, so it would repeat "Certificates issued".
}
$cardCol = count($cards) === 4 ? 'col-6 col-md-3' : 'col-12 col-md-4';
$blotterStatusTotal = array_sum($blotterStatus);
$statusColors = ['Pending' => '#F9AD0B', 'Settled' => '#0f766e', 'Dismissed' => '#94a3a0'];

$page_title = 'Reports'; $page_sub = 'Records'; $active = 'reports';
include __DIR__ . '/includes/layout_top.php';
?>
<style>
/* ---------- Report layout (grid, no fixed heights) ---------- */
.rp-filter{display:grid;grid-template-columns:minmax(0,1.7fr) minmax(0,1fr) minmax(0,1fr) auto;gap:12px;align-items:end}
.rp-label-row{display:flex;justify-content:space-between;align-items:baseline;gap:8px}
.rp-link{padding:0;border:0;background:none;color:#0f5a54;font-size:12px;font-weight:600;text-decoration:underline;cursor:pointer;white-space:nowrap}
.rp-range-pair{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.rp-period [hidden]{display:none!important}
.rp-filter .f2{min-width:0}
.rp-filter .rp-hint{grid-column:1 / -1;margin:0}
.rp-filter-actions{display:flex;flex-wrap:nowrap;gap:8px;justify-content:flex-end}
.rp-filter-actions .btn{white-space:nowrap}
@media (max-width:1150px){
  .rp-filter{grid-template-columns:repeat(6,minmax(0,1fr));gap:12px 16px}
  .rp-filter .f2{grid-column:span 2}
  .rp-filter-actions{grid-column:span 2;flex-wrap:wrap}
}
.rp-stack{display:grid;gap:16px}
.rp-grid{display:grid;gap:16px;align-items:stretch}
.rp-kpis{grid-template-columns:repeat(var(--cols,4),minmax(0,1fr))}
.rp-split-8-4{grid-template-columns:repeat(2,minmax(0,1fr))}
.rp-split-7-5{grid-template-columns:repeat(2,minmax(0,1fr))}
.rp-single{grid-template-columns:minmax(0,1fr)}
@media (max-width:600px){
  .rp-filter{grid-template-columns:repeat(2,minmax(0,1fr))}
  .rp-filter .f2,.rp-filter-actions{grid-column:span 2}
  .rp-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
  .rp-split-8-4,.rp-split-7-5{grid-template-columns:minmax(0,1fr)}
}

/* ---------- Look ---------- */
.report-sheet .rp-section-title{display:flex;align-items:center;gap:8px;margin:0 0 10px;font-size:14px;font-weight:800;color:#163f3a;letter-spacing:.2px}
.rp-section-title::before{content:"";width:5px;height:18px;border-radius:3px;background:#F9AD0B}
.rp-panel{min-width:0;padding:16px 18px;background:#fff;border:1px solid #EAE6DF;border-radius:16px;box-shadow:0 6px 22px rgba(20,60,55,.06)}
.rp-kpi{display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0;padding:14px 12px;text-align:center;background:#fff;border:1px solid #dbe7e4;border-top:5px solid #0f766e;border-radius:16px;box-shadow:0 6px 18px rgba(20,60,55,.08)}
.rp-kpi-text{min-width:0;width:100%;text-align:center}
.rp-peso{font-size:20px;font-weight:800;line-height:1}
.rp-kpi .rp-lbl{display:block;font-size:10.5px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:#4d5b63}
.rp-kpi strong{display:block;margin:2px 0;font-size:24px;line-height:1.2;color:#0f4f49;overflow-wrap:anywhere}
.rp-kpi small{display:block;font-size:11px;color:#7a8791}
.rp-chip{display:inline-block;margin-top:8px;padding:3px 10px;font-size:12px;font-weight:600;color:#0f5a54;background:#dff3ef;border-radius:999px}
.rp-bar{height:10px;background:#e8f1ee;border-radius:6px;overflow:hidden}
.rp-bar i{display:block;height:100%;background:linear-gradient(90deg,#0f766e,#2bb3a3);border-radius:6px}
.rp-status-row{margin-bottom:12px}
.rp-status-row:last-child{margin-bottom:0}
.rp-status-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;font-size:13px;font-weight:600;color:#26342f}
.rp-dot{display:inline-block;width:10px;height:10px;margin-right:6px;border-radius:50%}
.rp-big{font-size:28px;font-weight:800;line-height:1.1;color:#172a32}
.rp-tiles{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.rp-tile{min-width:0;padding:12px;background:#f2f6fc;border:1px solid #dfe8f5;border-radius:12px}
.rp-tile-cash{background:#fff8e8;border-color:#f6e6bb}
.rp-tile span{display:block;font-size:11px;font-weight:700;letter-spacing:.4px;text-transform:uppercase;color:#5b6770}
.rp-tile strong{display:block;font-size:18px;color:#172a32;overflow-wrap:anywhere}
.rp-tile small{display:block;font-size:12px;color:#5b6770}
.rp-total-line{display:flex;justify-content:space-between;margin-top:12px;padding-top:10px;border-top:1px dashed #d6e2df;font-size:13px;font-weight:700;color:#163f3a}
.rp-legend{display:flex;flex-wrap:wrap;justify-content:center;gap:16px;margin-top:6px;font-size:13px;color:#5b6770}
.rp-legend i{display:inline-block;width:10px;height:10px;margin-right:6px;border-radius:2px}
.rp-chart svg{display:block;width:100%;height:auto}
.rp-weekend td{background:#fbf8f1}
.report-sheet .rp-zero td{color:#a0abb3}
.rp-peak{display:inline-block;margin-left:6px;padding:1px 7px;font-size:10px;font-weight:800;letter-spacing:.4px;text-transform:uppercase;color:#7a4b00;background:#fde9b8;border-radius:999px}
.rp-sign{display:none}
.rp-printed{display:none}
.rp-panel,.rp-kpi,.rp-bar,.rp-bar i,.rp-tile,.rp-chip,.rp-dot,.rp-peak,.rp-chart svg *{print-color-adjust:exact;-webkit-print-color-adjust:exact}

/* ---------- Print: compact, 2 pages, nothing cut or overlapping ---------- */
@page{margin:10mm 10mm 14mm 10mm;@bottom-center{content:"Page " counter(page) " of " counter(pages);font-size:8pt;color:#52615e}}
.rp-head-row{display:grid;grid-template-columns:72px minmax(0,1fr) 72px;align-items:center;gap:8px}
.rp-head-row .report-print-government{text-align:center}
.rp-head-logo{display:flex;justify-content:center}
.rp-head-logo img{width:62px;height:62px;object-fit:contain}
@media print{
  html,body{background:#fff !important}
  .content{display:block !important;padding:0 !important}
  .card-box.report-sheet{max-width:none !important;margin:0 !important;padding:0 !important;border:0 !important;border-radius:0 !important;box-shadow:none !important}
  .report-sheet .report-print-header{margin-bottom:5mm !important}
  .report-sheet .report-print-logo{width:auto !important;height:auto !important;margin:0 auto 4px !important}
  .report-sheet .report-print-logo img{width:62px !important;height:62px !important}
  .report-sheet .report-print-divider{margin:2mm auto !important}
  .rp-stack{gap:10px}
  .rp-grid{gap:10px;break-inside:avoid}
  .rp-kpis{grid-template-columns:repeat(var(--cols,4),minmax(0,1fr))}
  .rp-split-8-4{grid-template-columns:repeat(2,minmax(0,1fr))}
  .rp-split-7-5{grid-template-columns:repeat(2,minmax(0,1fr))}
  .rp-single{grid-template-columns:minmax(0,1fr)}
  .rp-panel{padding:10px 12px;border-radius:10px;box-shadow:none;break-inside:avoid}
  .rp-kpi{padding:8px 10px;border-radius:10px;box-shadow:none;break-inside:avoid}
  .rp-kpi strong{font-size:16px}
  .rp-kpi .rp-lbl{font-size:8pt}
  .rp-kpi small{font-size:7.5pt}
  .report-sheet .rp-section-title{font-size:10pt;margin:0 0 6px}
  .rp-section-title::before{height:14px}
  .rp-big{font-size:20px}
  .rp-tile strong{font-size:14px}
  .report-sheet .rp-panel table thead th{padding:5px 8px;font-size:8pt}
  .report-sheet .rp-panel table tbody td{padding:3px 8px;font-size:9pt}
  .rp-panel.rp-daily{break-inside:auto !important;page-break-inside:auto !important}
  .rp-daily .rp-section-title{break-after:avoid}
  .report-sheet .rp-daily thead{display:table-header-group !important}
  .rp-daily tr{break-inside:avoid;page-break-inside:avoid}
  .rp-tile span{font-size:7pt;letter-spacing:.2px}
  .rp-sign{display:flex;justify-content:space-between;gap:40px;margin-top:6mm;break-inside:avoid}
  .rp-sign > div{flex:1;text-align:center}
  .rp-sign-line{height:26px;margin-bottom:4px;border-bottom:1px solid #172a32}
  .rp-sign strong{display:block;font-size:11pt;text-transform:uppercase}
  .rp-sign span{font-size:9pt;color:#52615e}
  .rp-foot{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;break-inside:avoid}
  .rp-foot p{font-size:8.5pt}
  .rp-printed{display:block;margin:0;font-size:8.5pt;color:#52615e;text-align:right;white-space:nowrap}
}
</style>

<?php if (trim($reportPunong) === ''): ?>
  <div class="alert alert-warning no-print small">
    The Punong Barangay name is not set, so the printed report will have a blank &ldquo;Noted by&rdquo; name.
    <?php if ((current_user()['role'] ?? '') === 'admin'): ?>
      <a href="settings.php#barangay-info">Set it in Settings</a>.
    <?php else: ?>
      Ask the Administrator to set it in Settings.
    <?php endif; ?>
  </div>
<?php endif; ?>
<!-- FILTERS -->
<form class="card-box no-print rp-filter" method="get">
  <div class="f2 rp-period">
    <div id="period-month" <?= $rangeOpen ? 'hidden' : '' ?>>
      <div class="rp-label-row">
        <label class="form-label" for="report-month">Month</label>
        <button type="button" class="rp-link" id="use-range">Use a date range</button>
      </div>
      <input class="form-control" type="month" id="report-month" name="month" value="<?= e($monthInput) ?>">
    </div>
    <div id="period-range" <?= $rangeOpen ? '' : 'hidden' ?>>
      <div class="rp-range-pair">
        <div>
          <label class="form-label" for="report-from">From</label>
          <input class="form-control" type="date" id="report-from" name="from" value="<?= $mode === 'range' ? e($from) : e($validDate($rawFrom) ? $rawFrom : '') ?>">
        </div>
        <div>
          <div class="rp-label-row">
            <label class="form-label" for="report-to">To</label>
            <button type="button" class="rp-link" id="use-month">Use a month</button>
          </div>
          <input class="form-control" type="date" id="report-to" name="to" value="<?= $mode === 'range' ? e($to) : e($validDate($rawTo) ? $rawTo : '') ?>">
        </div>
      </div>
      <input type="hidden" id="report-range-flag" name="range" value="1">
    </div>
  </div>
  <div class="f2"><label class="form-label" for="report-cert-type">Certificate type</label>
    <select class="form-select" id="report-cert-type" name="cert_type">
      <option value="">All types</option>
      <?php foreach (cert_type_names($pdo) as $type): ?>
        <option value="<?= e($type) ?>" <?= $certTypeFilter === $type ? 'selected' : '' ?>><?= e($type) ?></option>
      <?php endforeach; ?>
    </select></div>
  <div class="f2"><label class="form-label" for="report-receipt">Receipt type</label>
    <select class="form-select" id="report-receipt" name="receipt">
      <option value="">All receipts</option>
      <option value="OR" <?= $receiptFilter === 'OR' ? 'selected' : '' ?>>Official receipt (OR)</option>
      <option value="Cash ticket" <?= $receiptFilter === 'Cash ticket' ? 'selected' : '' ?>>Cash ticket</option>
    </select></div>
  <div class="rp-filter-actions">
    <button class="btn btn-teal px-3" type="submit">Show report</button>
    <?php if ($hasTypeFilter || $mode === 'range' || $rangeRequested): ?><a class="btn btn-outline-teal px-3" href="reports.php">Clear</a><?php endif; ?>
    <button class="btn btn-outline-teal px-3" type="button" onclick="window.print()">Print report</button>
  </div>
  <?php if ($rangeError !== ''): ?><div class="alert alert-warning py-2 small rp-hint"><?= e($rangeError) ?></div><?php endif; ?>
</form>
<script>
(() => {
  const form = document.querySelector('.rp-filter');
  if (!form) return;
  const monthBox = document.getElementById('period-month');
  const rangeBox = document.getElementById('period-range');
  const month = document.getElementById('report-month');
  const from = document.getElementById('report-from');
  const to = document.getElementById('report-to');
  const flag = document.getElementById('report-range-flag');

  function setRange(on) {
    monthBox.hidden = on;
    rangeBox.hidden = !on;
    month.disabled = on;
    from.disabled = !on;
    to.disabled = !on;
    flag.disabled = !on;
  }

  document.getElementById('use-range').addEventListener('click', () => setRange(true));
  document.getElementById('use-month').addEventListener('click', () => { setRange(false); form.requestSubmit(); });
  setRange(<?= $rangeOpen ? 'true' : 'false' ?>);

  month.addEventListener('change', () => { if (month.value) form.requestSubmit(); });
  [from, to].forEach(input => input.addEventListener('change', () => {
    if (from.value && to.value) form.requestSubmit();
  }));
  ['report-cert-type', 'report-receipt'].forEach(id => {
    document.getElementById(id).addEventListener('change', () => {
      if (!from.disabled && !(from.value && to.value)) return;
      form.requestSubmit();
    });
  });
})();
</script>

<div class="card-box report-sheet">

  <!-- OFFICIAL HEADER: PRINT ONLY -->
  <div class="report-print-header">
         <div class="rp-head-row">
      <div class="rp-head-logo"><?php if ($reportLeftLogoUrl !== ''): ?><img src="<?= e($reportLeftLogoUrl) ?>" alt="Municipality Logo"><?php endif; ?></div>
      <div class="report-print-government">
        <div>REPUBLIC OF THE PHILIPPINES</div>
        <div>Province of <?= e($reportProvince) ?></div>
        <div>Municipality of <?= e($reportMunicipality) ?></div>
        <h2>BARANGAY <?= e(strtoupper($reportBarangayName)) ?></h2>
      </div>
      <div class="rp-head-logo"><?php if ($reportSealUrl !== ''): ?><img src="<?= e($reportSealUrl) ?>" alt="Barangay Logo"><?php endif; ?></div>
    </div>
    <div class="report-print-divider"></div>
    <h1>OFFICIAL REPORT</h1>
    <h2><?= $showBlotter ? 'CERTIFICATE AND BLOTTER REPORT' : 'CERTIFICATE REPORT' ?></h2>
    <p>Reporting Period: <?= e($title) ?></p>
    <?php if ($hasTypeFilter): ?><p>Filter: <?= e($filterLabel) ?> only</p><?php endif; ?>
  </div>

  <!-- SCREEN HEADER -->
  <div class="text-center mb-3 report-heading">
    <div class="small text-secondary report-barangay">
      Barangay <?= e($reportBarangayName) ?>, <?= e($reportMunicipality) ?>, <?= e($reportProvince) ?>
    </div>
       <h2 class="mb-0"><?= $showBlotter ? 'Certificate and blotter report' : 'Certificate report' ?></h2>
    <div class="fw-semibold"><?= e($title) ?></div>
    <?php if ($hasTypeFilter): ?>
      <div class="small text-secondary">Showing: <?= e($filterLabel) ?> only</div>
    <?php endif; ?>
  </div>

  <div class="rp-stack">

    <!-- 1. AT A GLANCE: one row, 4 columns -->
    <section>
      <h3 class="rp-section-title">At a glance</h3>
      <div class="rp-grid rp-kpis" style="--cols:<?= count($cards) ?>">
        <?php foreach ($cards as $card): ?>
          <div class="rp-kpi">
            <div class="rp-kpi-text">
              <span class="rp-lbl"><?= e($card[0]) ?></span>
              <strong><?= e($card[1]) ?></strong>
              <small><?= e($card[2]) ?></small>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- 2. GRAPH + BLOTTER STATUS -->
    <div class="rp-grid <?= $showBlotter ? 'rp-split-8-4' : 'rp-single' ?>">
      <div class="rp-panel rp-chart">
        <h3 class="rp-section-title"><?= e($chartTitle) ?></h3>
        <?php if ($chartMax === 0): ?>
          <p class="small text-secondary mb-0">No activity in this period, so there is nothing to graph.</p>
        <?php else: ?>
          <svg viewBox="0 0 <?= $W ?> <?= $H ?>" role="img" aria-label="<?= e($chartTitle) ?> bar chart">
            <?php for ($i = 0; $i <= 4; $i++):
              $val = $i * $step;
              $y = $mT + $plotH - ($val / $top) * $plotH; ?>
              <line x1="<?= $mL ?>" x2="<?= $W - $mR ?>" y1="<?= $fmt($y) ?>" y2="<?= $fmt($y) ?>" stroke="#e3eeec" stroke-width="1"/>
              <text x="<?= $mL - 6 ?>" y="<?= $fmt($y + 4) ?>" text-anchor="end" font-size="11" fill="#5b6770"><?= $val ?></text>
            <?php endfor; ?>
            <?php foreach ($chartPoints as $i => $p):
              $groupX = $mL + $i * $slot + ($slot - $barW * $series) / 2;
              $hN = ($p['n'] / $top) * $plotH;
              $yN = $mT + $plotH - $hN; ?>
              <rect x="<?= $fmt($groupX) ?>" y="<?= $fmt($yN) ?>" width="<?= $fmt($barW) ?>" height="<?= $fmt($hN) ?>" rx="2" fill="#0f766e">
                <title><?= e($p['tip']) ?>: <?= $p['n'] ?> certificate<?= $p['n'] === 1 ? '' : 's' ?></title>
              </rect>
              <?php if ($showValues && $p['n'] > 0): ?>
                <text x="<?= $fmt($groupX + $barW / 2) ?>" y="<?= $fmt($yN - 4) ?>" text-anchor="middle" font-size="10" fill="#26342f"><?= $p['n'] ?></text>
              <?php endif; ?>
              <?php if ($showBlotter):
                $hB = ($p['b'] / $top) * $plotH;
                $yB = $mT + $plotH - $hB; ?>
                <rect x="<?= $fmt($groupX + $barW) ?>" y="<?= $fmt($yB) ?>" width="<?= $fmt($barW) ?>" height="<?= $fmt($hB) ?>" rx="2" fill="#F9AD0B">
                  <title><?= e($p['tip']) ?>: <?= $p['b'] ?> blotter entr<?= $p['b'] === 1 ? 'y' : 'ies' ?></title>
                </rect>
                <?php if ($showValues && $p['b'] > 0): ?>
                  <text x="<?= $fmt($groupX + $barW * 1.5) ?>" y="<?= $fmt($yB - 4) ?>" text-anchor="middle" font-size="10" fill="#26342f"><?= $p['b'] ?></text>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($i % $labelEvery === 0): ?>
                <text x="<?= $fmt($mL + $i * $slot + $slot / 2) ?>" y="<?= $H - 10 ?>" text-anchor="middle" font-size="10" fill="#5b6770"><?= e($p['label']) ?></text>
              <?php endif; ?>
            <?php endforeach; ?>
            <line x1="<?= $mL ?>" x2="<?= $W - $mR ?>" y1="<?= $mT + $plotH ?>" y2="<?= $mT + $plotH ?>" stroke="#9db5b0" stroke-width="1"/>
          </svg>
          <div class="rp-legend">
            <span><i style="background:#0f766e"></i>Certificates issued</span>
            <?php if ($showBlotter): ?><span><i style="background:#F9AD0B"></i>Blotter entries</span><?php endif; ?>
          </div>
          <?php if ($peakDay !== null && count($days) <= 31): ?>
            <div class="text-center"><span class="rp-chip">Busiest day: <?= e(date('M j', strtotime($peakDay['date']))) ?> · <?= (int)$peakDay['n'] ?> certificate<?= $peakDay['n'] === 1 ? '' : 's' ?></span></div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <?php if ($showBlotter): ?>
      <div class="rp-panel">
        <h3 class="rp-section-title">Blotter by status</h3>
        <div class="rp-big mb-1"><?= (int)$blotterStatusTotal ?></div>
        <div class="small text-secondary mb-3">entr<?= $blotterStatusTotal === 1 ? 'y' : 'ies' ?> filed in this period</div>
        <?php foreach ($blotterStatus as $status => $n):
          $pct = $blotterStatusTotal > 0 ? round($n / $blotterStatusTotal * 100) : 0; ?>
          <div class="rp-status-row">
            <div class="rp-status-head">
              <span><i class="rp-dot" style="background:<?= e($statusColors[$status] ?? '#94a3a0') ?>"></i><?= e($status) ?></span>
              <span><?= (int)$n ?> · <?= (int)$pct ?>%</span>
            </div>
            <div class="rp-bar"><i style="width:<?= (int)$pct ?>%;background:<?= e($statusColors[$status] ?? '#94a3a0') ?>"></i></div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div>

    <!-- 3. WHAT WAS ISSUED + HOW IT WAS PAID -->
    <div class="rp-grid rp-split-7-5">
      <div class="rp-panel">
        <h3 class="rp-section-title">By certificate type</h3>
        <table class="table-b">
          <thead><tr><th style="text-align:left">Type</th><th>Issued</th><th style="width:30%">Share</th><th>Fees</th></tr></thead>
          <tbody>
          <?php foreach ($byType as $row): ?>
            <?php $share = $totalCerts > 0 ? round(((int)$row['n'] / $totalCerts) * 100) : 0; ?>
            <tr>
              <td style="text-align:left"><?= e($row['cert_type']) ?></td>
              <td><strong><?= (int)$row['n'] ?></strong></td>
              <td><div class="rp-bar" title="<?= (int)$share ?>%"><i style="width:<?= (int)$share ?>%"></i></div></td>
              <td><?= peso($row['fees']) ?></td>
            </tr>
          <?php endforeach; if (!$byType): ?>
            <tr><td colspan="4" class="text-center text-secondary">No certificates issued in this period.</td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
      <div class="rp-panel">
        <h3 class="rp-section-title">Collections by receipt</h3>
        <div class="rp-tiles">
          <div class="rp-tile">
            <span>Official receipt</span>
            <strong><?= peso($byReceipt['OR']['fees']) ?></strong>
            <small><?= (int)$byReceipt['OR']['n'] ?> certificate<?= (int)$byReceipt['OR']['n'] === 1 ? '' : 's' ?></small>
          </div>
          <div class="rp-tile rp-tile-cash">
            <span>Cash ticket</span>
            <strong><?= peso($byReceipt['Cash ticket']['fees']) ?></strong>
            <small><?= (int)$byReceipt['Cash ticket']['n'] ?> certificate<?= (int)$byReceipt['Cash ticket']['n'] === 1 ? '' : 's' ?> · <?= (int)$byReceipt['Cash ticket']['pieces'] ?> piece<?= (int)$byReceipt['Cash ticket']['pieces'] === 1 ? '' : 's' ?></small>
          </div>
        </div>
        <div class="rp-total-line"><span>Total fees collected</span><span><?= peso($totalFees) ?></span></div>
        <p class="small text-secondary mt-2 mb-0">Certificate print records in this period: <?= (int)$printed ?>. Indigency is free, so it adds ₱0.00.</p>
      </div>
    </div>

    <!-- 4. DAILY BREAKDOWN (right after the collections, same spacing) -->
    <div class="rp-panel rp-daily">
      <h3 class="rp-section-title">Daily breakdown</h3>
      <div class="table-responsive daily-summary">
        <table class="table-b mb-0">
          <thead>
            <tr>
              <th style="text-align:left">Date</th>
              <th>Certificates</th>
              <?php if ($showBlotter): ?><th>Blotter entries</th><th>Daily total</th><?php endif; ?>
              <th>Fees collected</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($days as $day): ?>
              <?php
                $isEmptyDay = $day['n'] === 0 && ($showBlotter ? $day['b'] === 0 : true);
                if ($isEmptyDay && count($days) > 31) { continue; }
                $dow = (int)date('N', strtotime($day['date']));
                $rowClass = trim(($dow >= 6 ? 'rp-weekend ' : '') . ($isEmptyDay ? 'rp-zero' : ''));
                $isPeak = $peakDay !== null && $peakDay['date'] === $day['date'];
              ?>
              <tr class="<?= e($rowClass) ?>">
                <td style="text-align:left"><?= e(date('D, M j, Y', strtotime($day['date']))) ?><?= $isPeak ? '<span class="rp-peak">Peak</span>' : '' ?></td>
                <td><?= $day['n'] ?></td>
                <?php if ($showBlotter): ?>
                  <td><?= $day['b'] ?></td>
                  <td><strong><?= $day['n'] + $day['b'] ?></strong></td>
                <?php endif; ?>
                <td><?= peso($day['f']) ?></td>
              </tr>
            <?php endforeach; ?>
            <tr class="fw-bold daily-summary-total">
              <td style="text-align:left">GRAND TOTAL</td>
              <td><?= $totalCerts ?></td>
              <?php if ($showBlotter): ?><td><?= $totalBlotter ?></td><td><?= $totalCerts + $totalBlotter ?></td><?php endif; ?>
              <td><?= peso($totalFees) ?></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

        <!-- 5. DETAILED LIST: no resident names -->
    <div class="rp-panel rp-daily rp-list">
      <h3 class="rp-section-title">Detailed list of certificates issued</h3>
      <div class="table-responsive">
        <table class="table-b mb-0">
          <thead>
            <tr>
              <th style="text-align:left">No.</th>
              <th style="text-align:left">Date issued</th>
              <th style="text-align:left">Reference</th>
              <th style="text-align:left">Certificate type</th>
              <th style="text-align:left">Receipt number</th>
              <th>Amount</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($issuedList as $i => $item): ?>
            <?php
              if ($item['receipt_type'] === 'OR') {
                  $receiptText = 'OR No. ' . $item['receipt_no'];
              } elseif ($item['receipt_type'] === 'Cash ticket') {
                  $receiptText = 'Cash ticket ' . $item['receipt_no']
                      . ((($item['receipt_no_end'] ?? '') !== '' && $item['receipt_no_end'] !== $item['receipt_no']) ? ' to ' . $item['receipt_no_end'] : '');
              } else {
                  $receiptText = 'Free';
              }
            ?>
            <tr>
              <td style="text-align:left"><?= $i + 1 ?></td>
              <td style="text-align:left"><?= e(date('M j, Y g:i A', strtotime($item['issued_at']))) ?></td>
              <td style="text-align:left"><?= e(ref_no((int)$item['id'])) ?></td>
              <td style="text-align:left"><?= e($item['cert_type']) ?></td>
              <td style="text-align:left"><?= e($receiptText) ?></td>
              <td><?= e(peso((float)$item['fee'])) ?></td>
            </tr>
          <?php endforeach; if (!$issuedList): ?>
            <tr><td colspan="6" class="text-center text-secondary py-3">No certificates were issued in this period.</td></tr>
          <?php endif; ?>
          </tbody>
          <?php if ($issuedList): ?>
          <tfoot>
            <tr>
              <td colspan="5" style="text-align:left"><strong>Total (<?= count($issuedList) ?> certificates)</strong></td>
              <td><strong><?= e(peso($totalFees)) ?></strong></td>
            </tr>
          </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
    <div class="rp-foot">
      <p class="small text-secondary mb-0">
        Counts use the date each certificate was issued. Shaded rows are weekends. No resident names are shown.
        <?php if ($hasTypeFilter): ?>Blotter entries and pending cases are left out because this report is filtered by certificate or receipt type.<?php endif; ?>
      </p>
      <span class="rp-printed">Date printed: <?= e(date('F j, Y, g:i A')) ?></span>
    </div>

    <!-- SIGNATURES: PRINT ONLY -->
    <div class="rp-sign">
      <div>
        <div class="rp-sign-line"></div>
        <strong><?= e($reportPreparedBy !== '' ? $reportPreparedBy : ' ') ?></strong>
        <span>Prepared by &middot; <?= e($reportPreparedRole) ?></span>
      </div>
      <div>
        <div class="rp-sign-line"></div>
        <strong><?= e($reportPunong !== '' ? $reportPunong : ' ') ?></strong>
        <span>Punong Barangay · Noted by</span>
      </div>
    </div>
  </div>
</div>
<style>
.report-stat{border:1px solid #e3eeec;border-radius:10px;padding:12px;background:#f6fbfa}
.report-stat span{display:block;font-size:13px;color:#5b6770}
.report-stat strong{font-size:22px}
.report-bar{height:10px;background:#e3efea;border-radius:5px;overflow:hidden}
.report-bar i{display:block;height:100%;background:#0f766e}
@media print {

    .report-sheet {
        border: 0 !important;
        box-shadow: none !important;
    }

    /* Show official barangay header */
    .report-print-header {
        display: block !important;
        margin-bottom: 10mm;
    }

    .report-print-logo {
    width: 85px;
    height: 85px;
    object-fit: contain;
    display: block;
    margin: 0 auto 8px;
}

    .report-print-government {
        font-size: 11pt;
        line-height: 1.5;
    }

    .report-print-government h2 {
        font-size: 14pt;
        margin-top: 2mm;
    }

    .report-print-divider {
        margin: 4mm auto;
        background: #155b51 !important;
        print-color-adjust: exact;
        -webkit-print-color-adjust: exact;
    }

    .report-print-header h1 {
        font-size: 17pt;
        margin-bottom: 2mm;
    }

    .report-print-header > h2 {
        font-size: 13pt;
        margin-bottom: 2mm;
    }

    .report-print-header > p {
        font-size: 10pt;
        margin-bottom: 6mm;
    }

    /* Hide normal header during printing */
    .report-heading {
        display: none !important;
    }
}

/* Official Report Header - Hidden on Screen */
.report-print-header {
    display: none;
}

.report-print-logo {
    display: flex;
    justify-content: center;
    margin-bottom: 12px;
}

.report-print-logo img {
    width: 85px;
    height: 85px;
    object-fit: contain;
}

.report-print-government {
    text-align: center;
    color: #26342f;
    line-height: 1.6;
    font-size: 13px;
}

.report-print-government h2 {
    margin: 4px 0;
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 0.5px;
}

.report-print-divider {
    width: 100%;
    height: 2px;
    background: #0f5a54;
    margin: 15px auto;
}

.report-print-header h1 {
    text-align: center;
    font-size: 20px;
    font-weight: 800;
    margin: 0 0 5px;
    color: #172a32;
}

.report-print-header > h2 {
    text-align: center;
    font-size: 15px;
    font-weight: 700;
    margin: 0 0 8px;
    color: #172a32;
}

.report-print-header > p {
    text-align: center;
    font-size: 12px;
    margin-bottom: 18px;
    color: #52615e;
}
</style>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
