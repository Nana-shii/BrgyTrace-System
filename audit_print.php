<?php
// Printable audit log: every entry that matches the filter (not only the latest 200 on the screen),
// with the details written out, the official header and the signature lines.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/audit_filter.php';
require_once __DIR__ . '/includes/print_header.php';
require_admin();

if (!isset($_GET['month']) && !isset($_GET['action']) && !isset($_GET['user']) && !isset($_GET['q'])) {
    $_GET['month'] = date('Y-m');   // no filter at all: print the current month
}
$f = audit_filter_from_get($pdo);
$maxRows = 10000;   // safety limit for one printout

$st = $pdo->prepare('SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
     . $f['sql_where'] . ' ORDER BY a.id ASC LIMIT ' . ($maxRows + 1));
$st->execute($f['params']);
$rows = $st->fetchAll();
$cut = count($rows) > $maxRows;
if ($cut) { array_pop($rows); }

$verify = audit_verify($pdo);
$anchors = array_slice(array_reverse(json_decode(app_setting($pdo, 'audit_anchors', '[]'), true) ?: []), 0, 7);
$printInfo = print_header_info($pdo);
$period = $f['month_label'] !== '' ? $f['month_label'] : 'All dates';
$headLines = ['Reporting Period: ' . $period];
if ($f['filter_label'] !== '') { $headLines[] = 'Filter: ' . $f['filter_label']; }

audit($pdo, 'Audit log printed', $period . ($f['filter_label'] !== '' ? ' · ' . $f['filter_label'] : '') . ' · ' . count($rows) . ' entries');

$page_title = 'Print audit log'; $page_sub = 'Admin'; $active = 'audit';
$page_print = ['label' => 'Print'];
include __DIR__ . '/includes/layout_top.php';
?>
<style>
@page{margin:10mm 10mm 14mm 10mm;@bottom-center{content:"Page " counter(page) " of " counter(pages);font-size:8pt;color:#52615e}}
.audit-print-sheet .report-print-header{display:block}
.audit-print-table{width:100%;border-collapse:collapse;font-size:12px}
.audit-print-table th,.audit-print-table td{padding:5px 7px;border:1px solid #d6e2df;text-align:left;vertical-align:top}
.audit-print-table th{background:#eef5f3;color:#163f3a;font-weight:700}
.audit-print-table td.ap-no{white-space:nowrap;color:#52615e}
.audit-print-table td.ap-when{white-space:nowrap}
.audit-print-table td.ap-detail{word-break:break-word}
.audit-print-table td.ap-action{min-width:150px}
.ap-chain{margin:10px 0 0;font-size:12px}
.ap-verify{margin:0 0 14px;padding:10px 12px;border:1px solid #d6e2df;border-radius:8px;font-size:12px}
.ap-verify h2,.ap-section-title{font-size:13px;font-weight:700;color:#163f3a;margin:0 0 6px}
.ap-anchors{margin-top:6px}
.ap-anchors code,.ap-verify code{font-size:11px;word-break:break-all;color:#163f3a}
@media print{
  html,body{background:#fff !important}
  .content{display:block !important;padding:0 !important}
  .card-box.audit-print-sheet{max-width:none !important;margin:0 !important;padding:0 !important;border:0 !important;border-radius:0 !important;box-shadow:none !important}
  .audit-print-sheet .report-print-header{margin-bottom:5mm !important}
  .audit-print-sheet .report-print-divider{margin:2mm auto !important}
  .audit-print-table{font-size:8.5pt}
  .audit-print-table th,.audit-print-table td{padding:3px 6px}
  .audit-print-table th{print-color-adjust:exact;-webkit-print-color-adjust:exact}
  .audit-print-table thead{display:table-header-group}
  .audit-print-table tr{break-inside:avoid;page-break-inside:avoid}
  .ap-chain{font-size:8.5pt}
  .ap-verify{font-size:9pt;break-inside:avoid}
  .ap-verify h2,.ap-section-title{font-size:10pt}
}
</style>

<div class="d-flex flex-wrap gap-2 mb-3 no-print">
  <a class="btn btn-outline-teal" href="audit.php?<?= e(http_build_query($f['query'])) ?>">Back to audit log</a>
  <?= print_button($page_print) ?>
</div>
<?php if ($cut): ?>
  <div class="alert alert-warning small no-print">Only the first <?= number_format($maxRows) ?> entries are included. Choose a month or narrow the filter to print the rest.</div>
<?php endif; ?>

<div class="card-box audit-print-sheet">
  <?php render_print_header($printInfo, 'OFFICIAL REPORT', 'AUDIT LOG', $headLines); ?>

  <section class="ap-verify">
    <h2>Verification</h2>
    <p class="mb-1"><strong>Hash chain: <?= !$verify['broken'] ? 'INTACT' : 'BROKEN' ?>.</strong>
      <?= !$verify['broken'] ? number_format($verify['checked']) . ' entries checked as of ' . e(date('F j, Y, g:i A')) . '; no entry was changed or removed.'
        : count($verify['broken']) . ' entr' . (count($verify['broken']) === 1 ? 'y does' : 'ies do') . ' not match the chain: no. ' . e(implode(', ', array_slice($verify['broken'], 0, 30))) . (count($verify['broken']) > 30 ? '…' : '') . '. An entry was edited or deleted outside the application.' ?></p>
    <p class="mb-1">Latest entry no. <strong><?= (int)$verify['last_id'] ?></strong> &middot; hash <code class="text-break"><?= e($verify['last_hash']) ?></code></p>
    <?php if ($anchors): ?>
      <table class="audit-print-table ap-anchors">
        <thead><tr><th>Backup</th><th>Entry no.</th><th>Hash written in the backup log</th></tr></thead>
        <tbody><?php foreach ($anchors as $a): ?><tr><td class="ap-when"><?= e($a['at'] ?? '') ?></td><td><?= (int)($a['id'] ?? 0) ?></td><td class="ap-detail"><code><?= e($a['hash'] ?? '') ?></code></td></tr><?php endforeach; ?></tbody>
      </table>
    <?php endif; ?>
  </section>

  <h2 class="ap-section-title">Entries</h2>

  <table class="audit-print-table">
    <thead><tr><th>No.</th><th>When</th><th>User</th><th>Action</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $a): $detail = trim((string)($a['detail'] ?? '')); ?>
      <tr>
        <td class="ap-no"><?= (int)$a['id'] ?></td>
        <td class="ap-when"><?= e(date('M j, Y, g:i A', strtotime($a['created_at']))) ?></td>
        <td><?= e($a['username'] ?? '—') ?></td>
        <td class="fw-semibold ap-action"><?= e($a['action']) ?></td>
        <td class="ap-detail"><?= $detail !== '' ? e($detail) : '—' ?></td>
      </tr>
    <?php endforeach; if (!$rows): ?>
      <tr><td colspan="5" class="text-center text-secondary py-3">No entries for this period and filter.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>

  <div class="rp-foot ap-chain">
    <p class="mb-0">
      <?= number_format(count($rows)) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?>, oldest first.
      Hash chain: <?php if (!$verify['broken']): ?><strong>intact</strong> (<?= number_format($verify['checked']) ?> entries checked)<?php else: ?><strong>BROKEN</strong> at entr<?= count($verify['broken']) === 1 ? 'y' : 'ies' ?> no. <?= e(implode(', ', array_slice($verify['broken'], 0, 20))) ?><?= count($verify['broken']) > 20 ? '…' : '' ?><?php endif; ?>.
      Latest entry no. <?= (int)$verify['last_id'] ?>.
    </p>
    <span class="rp-printed">Date printed: <?= e(date('F j, Y, g:i A')) ?></span>
  </div>

  <?php render_print_signatures($printInfo); ?>
</div>
<?php if (($_GET['autoprint'] ?? '') === '1'): ?>
<script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
