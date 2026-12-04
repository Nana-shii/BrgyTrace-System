<?php
require_once __DIR__ . '/includes/auth.php';
require_admin();

// ---- Filters (month + action + user + search) ----
$month  = trim((string)($_GET['month'] ?? ''));    // format: YYYY-MM
$action = trim((string)($_GET['action'] ?? ''));
$user   = trim((string)($_GET['user'] ?? ''));     // user id, or "none"
$q      = trim((string)($_GET['q'] ?? ''));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) { $month = ''; }
if ($user !== 'none' && !ctype_digit($user)) { $user = ''; }
if (mb_strlen($q) > 80) { $q = mb_substr($q, 0, 80); }

$where = [];
$params = [];
if ($month !== '') {
    $start = $month . '-01 00:00:00';
    $end   = date('Y-m-d H:i:s', strtotime($start . ' +1 month'));
    $where[] = 'a.created_at >= ? AND a.created_at < ?';
    array_push($params, $start, $end);
}
if ($action !== '') {
    $where[] = 'a.action = ?';
    $params[] = $action;
}
if ($user === 'none') {
    $where[] = 'a.user_id IS NULL';
} elseif ($user !== '') {
    $where[] = 'a.user_id = ?';
    $params[] = (int)$user;
}
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(a.action LIKE ? OR a.detail LIKE ?)';
    array_push($params, $like, $like);
}
$hasFilter = $month !== '' || $action !== '' || $user !== '' || $q !== '';
$limit = $hasFilter ? 1000 : 200;   // no filter = latest 200 only

$sql = 'SELECT a.*, u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id'
     . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
     . ' ORDER BY a.id DESC LIMIT ' . $limit;
$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

$actions = $pdo->query('SELECT DISTINCT action FROM audit_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$userList = $pdo->query('SELECT id, username FROM users ORDER BY username')->fetchAll();
$monthLabel = $month !== '' ? date('F Y', strtotime($month . '-01')) : '';

$page_title = 'Audit log'; $page_sub = 'Admin'; $active = 'audit';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="card-box">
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
  <div class="small text-secondary mb-2">
    <?= count($rows) ?> entr<?= count($rows) === 1 ? 'y' : 'ies' ?>
    <?= $monthLabel !== '' ? ' in ' . e($monthLabel) : (!$hasFilter ? ' (latest 200)' : '') ?>
    <?= $action !== '' ? ' for “' . e($action) . '”' : '' ?>
    <?= $q !== '' ? ' matching “' . e($q) . '”' : '' ?>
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
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>