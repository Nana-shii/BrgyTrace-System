<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

require_once __DIR__ . '/includes/audit_filter.php';
require_once __DIR__ . '/includes/print_header.php';

// ---- Filters (month + action + user + search), shared with audit_print.php ----
$f = audit_filter_from_get($pdo);
['month' => $month, 'action' => $action, 'user' => $user, 'q' => $q, 'has_filter' => $hasFilter] = $f;
$limit = $hasFilter ? 1000 : 200;   // the screen shows the latest 200 (1000 when filtered); "Print log" prints all

$st = $pdo->prepare('SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
     . $f['sql_where'] . ' ORDER BY a.id DESC LIMIT ' . $limit);
$st->execute($f['params']);
$rows = $st->fetchAll();
$ct = $pdo->prepare('SELECT COUNT(*) FROM audit_log a' . $f['sql_where']);
$ct->execute($f['params']);
$totalMatching = (int)$ct->fetchColumn();

// "Print log" with no filter prints the current month.
$printQuery = $hasFilter ? $f['query'] : ['month' => date('Y-m')];
if ($hasFilter) {
    $printCount = $totalMatching;
} else {
    $pc = $pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE created_at >= ? AND created_at < ?');
    $pc->execute([date('Y-m-01 00:00:00'), date('Y-m-01 00:00:00', strtotime('first day of next month'))]);
    $printCount = (int)$pc->fetchColumn();
}

$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$userList = $pdo->query('SELECT id, username FROM users ORDER BY username')->fetchAll();
$monthLabel = $f['month_label'];
$printInfo = print_header_info($pdo);

// ---- Audit Verification Report (hash chain, Section 5.7.2) ----
$verify = audit_verify($pdo);
$anchorCheck = null;
$anchorId = (int)($_GET['anchor_id'] ?? 0);
$anchorHash = strtolower(trim((string)($_GET['anchor_hash'] ?? '')));
if ($anchorId > 0 && preg_match('/\A[0-9a-f]{64}\z/', $anchorHash)) {
    $ah = $pdo->prepare('SELECT row_hash FROM audit_log WHERE id = ?');
    $ah->execute([$anchorId]);
    $anchorCheck = $ah->fetchColumn() === $anchorHash;
    audit($pdo, 'Audit anchor checked', 'Entry ' . $anchorId . ' · ' . ($anchorCheck ? 'matches' : 'DOES NOT MATCH'));
}
$anchors = array_slice(array_reverse(json_decode(app_setting($pdo, 'audit_anchors', '[]'), true) ?: []), 0, 7);

$page_title = 'Audit log'; $page_sub = 'Admin'; $active = 'audit';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box mb-3 audit-verify-card">
  <?php render_print_header($printInfo, 'OFFICIAL REPORT', 'AUDIT VERIFICATION REPORT', ['As of ' . date('F j, Y, g:i A')]); ?>
  <div class="d-flex justify-content-between flex-wrap gap-2 audit-verify-title">
    <h2 class="m-0">Audit verification report</h2>
    <button class="btn btn-sm btn-outline-teal no-print" type="button" onclick="window.print()" title="Prints this verification report only. Use Print log below for the entries.">Print report</button>
  </div>
  <?php if (!$verify['broken']): ?>
    <div class="alert alert-success small mt-2 mb-2"><strong>Hash chain intact.</strong> <?= number_format($verify['checked']) ?> entries checked; no entry was changed or removed between entries.</div>
  <?php else: ?>
    <div class="alert alert-danger small mt-2 mb-2"><strong>Hash chain broken.</strong> <?= count($verify['broken']) ?> entr<?= count($verify['broken']) === 1 ? 'y does' : 'ies do' ?> not match the chain: no. <?= e(implode(', ', array_slice($verify['broken'], 0, 30))) ?><?= count($verify['broken']) > 30 ? '…' : '' ?>. An entry was edited or deleted outside the application (for example in phpMyAdmin). Report this to the Punong Barangay.</div>
  <?php endif; ?>
  <p class="audit-chain-print mb-1"><strong>Hash chain: <?= !$verify['broken'] ? 'INTACT' : 'BROKEN' ?>.</strong>
    <?= !$verify['broken'] ? number_format($verify['checked']) . ' entries checked; no entry was changed or removed.' : count($verify['broken']) . ' entr' . (count($verify['broken']) === 1 ? 'y does' : 'ies do') . ' not match the chain: no. ' . e(implode(', ', array_slice($verify['broken'], 0, 30))) . (count($verify['broken']) > 30 ? '…' : '') . '.' ?></p>
  <p class="small mb-1">Latest entry no. <strong><?= (int)$verify['last_id'] ?></strong> · hash <code class="text-break"><?= e($verify['last_hash']) ?></code></p>
  <p class="small text-secondary">Daily anchor: the latest hash is written in the backup log each day. Compare a hash from the signed paper log below; if the whole chain were rewritten after an edit, the hash of that entry would no longer match.</p>
  <form class="d-flex flex-wrap gap-2 align-items-end no-print" method="get">
    <div><label class="form-label small mb-0" for="anchor_id">Entry no.</label><input class="form-control form-control-sm" id="anchor_id" name="anchor_id" inputmode="numeric" value="<?= $anchorId ?: '' ?>"></div>
    <div style="flex:1;min-width:260px"><label class="form-label small mb-0" for="anchor_hash">Hash from the signed backup log</label><input class="form-control form-control-sm" id="anchor_hash" name="anchor_hash" maxlength="64" value="<?= e($anchorHash) ?>"></div>
    <button class="btn btn-sm btn-teal">Check anchor</button>
  </form>
  <?php if ($anchorCheck !== null): ?>
    <div class="alert <?= $anchorCheck ? 'alert-success' : 'alert-danger' ?> small mt-2 mb-0"><?= $anchorCheck ? 'The hash matches: the log up to that entry is unchanged.' : 'The hash does NOT match: the log was changed after the anchor was written.' ?></div>
  <?php endif; ?>
  <?php if ($anchors): ?>
    <table class="table table-sm small mt-2 mb-0"><thead><tr><th>Backup</th><th>Entry no.</th><th>Hash written in the backup log</th></tr></thead><tbody>
      <?php foreach ($anchors as $a): ?><tr><td><?= e($a['at'] ?? '') ?></td><td><?= (int)($a['id'] ?? 0) ?></td><td><code><?= e($a['hash'] ?? '') ?></code></td></tr><?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  <div class="rp-foot"><span></span><span class="rp-printed">Date printed: <?= e(date('F j, Y, g:i A')) ?></span></div>
  <?php render_print_signatures($printInfo); ?>
</div>
<div class="card-box audit-log-card">
   <style>
    .audit-filter > div { flex: 1 1 150px; min-width: 0; }
    .audit-filter > div:nth-child(4) { flex: 2 1 240px; }   /* Search box is the widest */
  </style>
  <form class="audit-filter d-flex flex-wrap align-items-end gap-2 mb-3" method="get">
    <div>
      <label class="form-label small mb-1" for="month">Month</label>
      <input class="form-control" type="month" id="month" name="month" value="<?= e($month) ?>" max="<?= e(date('Y-m')) ?>">
    </div>
    <div>
      <label class="form-label small mb-1" for="action">Action</label>
      <select class="form-select" id="action" name="action">
        <option value="">All actions</option>
        <?php foreach ($actions as $act): ?>
          <option value="<?= e($act) ?>" <?= $action === $act ? 'selected' : '' ?>><?= e($act) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="form-label small mb-1" for="user">User</label>
      <select class="form-select" id="user" name="user">
        <option value="">All users</option>
        <option value="none" <?= $user === 'none' ? 'selected' : '' ?>>Not signed in</option>
        <?php foreach ($userList as $u): ?>
          <option value="<?= (int)$u['id'] ?>" <?= $user === (string)$u['id'] ? 'selected' : '' ?>><?= e($u['username']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="form-label small mb-1" for="q">Search</label>
      <input class="form-control" id="q" name="q" maxlength="80" value="<?= e($q) ?>" placeholder="Search action or details">
    </div>
    <button class="btn btn-teal px-4" type="submit">Filter</button>
    <?php if ($hasFilter): ?>
      <a class="btn btn-outline-teal" href="audit.php">Clear</a>
    <?php endif; ?>
  </form>
  <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
    <div class="small text-secondary">
      <?php if (count($rows) < $totalMatching): ?>Showing the latest <?= count($rows) ?> of <?= number_format($totalMatching) ?> entries<?php else: ?><?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?><?php endif; ?>
      <?= $monthLabel !== '' ? ' in ' . e($monthLabel) : '' ?>
      <?= $action !== '' ? ' for “' . e($action) . '”' : '' ?>
      <?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?>
    </div>
    <form method="get" action="audit_print.php" target="_blank" class="no-print" data-confirm-builder="audit-print"
          data-count="<?= (int)$printCount ?>" data-filtered="<?= $hasFilter ? '1' : '0' ?>" data-month-label="<?= e(date('F Y')) ?>">
      <?php foreach ($printQuery as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
      <input type="hidden" name="autoprint" value="1">
      <button class="btn btn-sm btn-outline-teal" type="submit">Print log</button>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table-b audit-log-table">
      <thead><tr><th>When</th><th>User</th><th>Action</th><th>Details</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $a): ?>
        <?php
          $formattedTime = date('M j, Y, g:i A', strtotime($a['created_at']));
          $username = $a['username'] ?? '—';
          $detail = trim((string)($a['detail'] ?? ''));
        ?>
        <tr>
          <td><?= e($formattedTime) ?></td>
          <td><?= e($username) ?></td>
          <td class="fw-semibold"><?= e($a['action']) ?></td>
          <td>
            <details class="audit-log-detail">
              <summary>View details</summary>
              <div class="audit-log-detail-panel">
                <dl>
                  <div><dt>When</dt><dd><?= e($formattedTime) ?></dd></div>
                  <div><dt>User</dt><dd><?= e($username) ?></dd></div>
                  <div><dt>Action</dt><dd><?= e($a['action']) ?></dd></div>
                  <div><dt>Details</dt><dd><?= $detail !== '' ? e($detail) : 'No additional details recorded.' ?></dd></div>
                </dl>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; if (!$rows): ?><tr><td colspan="4" class="text-center text-secondary py-4">No entries found<?= $hasFilter ? ' for this filter' : ' yet' ?>.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<style>
@page{margin:12mm 12mm 14mm 12mm;@bottom-center{content:"Page " counter(page) " of " counter(pages);font-size:8pt;color:#52615e}}
.audit-chain-print{display:none}
@media print { .audit-chain-print{display:block;font-size:10pt} .audit-log-card { display: none !important; } .audit-verify-title { display: none !important; } .audit-verify-card { border: 0 !important; box-shadow: none !important; padding: 0 !important; } }
</style>
<script>
window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
window.BrgyConfirmBuilders['audit-print'] = (form) => {
  const count = Number(form.dataset.count || 0);
  const pages = Math.max(1, Math.ceil(count / 28));
  const filtered = form.dataset.filtered === '1';
  if (count === 0) {
    BrgyConfirm.ask({ title: 'Nothing to print', text: filtered ? 'No entries match this filter.' : 'There are no entries this month yet.', ok: 'OK', cancel: 'Close' });
    return false;
  }
  const what = filtered ? 'all ' + count.toLocaleString() + ' entries that match the filter'
                        : 'this month\u2019s log (' + form.dataset.monthLabel + ', ' + count.toLocaleString() + ' entries). To print another month, choose it in Month and press Filter first';
  if (!filtered || count > 500) {
    return { title: 'Print the audit log?', ok: 'Open print view',
             text: 'This prints ' + what + '. About ' + pages + ' page' + (pages === 1 ? '' : 's') + '.' + (count > 500 ? ' That is a lot of paper; narrow the filter if you need less.' : '') };
  }
  return null;
};
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>