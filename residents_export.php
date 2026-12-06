<?php
// Exchange with the BIMS resident system (Section 5.7.1): re-import its export with match-and-merge rules,
// review differences and possible matches, and export residents first registered in BrgyTrace.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/residents_import.php';
require_secretary();

$review = json_decode(app_setting($pdo, 'dilg_review', '[]'), true) ?: [];
$error = '';

if (($_GET['download'] ?? '') === '1') {
    $all = ($_GET['all'] ?? '') === '1';
    $rows = $pdo->query("SELECT * FROM residents WHERE source = 'BrgyTrace'" . ($all ? '' : ' AND exported_at IS NULL') . ' ORDER BY last_name, first_name')->fetchAll();
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    if ($ids) {
        $pdo->exec('UPDATE residents SET exported_at = NOW() WHERE id IN (' . implode(',', $ids) . ')');
    }
    save_app_setting($pdo, 'dilg_last_export_at', now());
    audit($pdo, 'Residents exported for BIMS', count($rows) . ' residents');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="brgytrace-new-residents-' . date('Y-m-d') . '.csv"');
    echo residents_export_csv($rows);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'import') {
        $upload = $_FILES['residents_csv'] ?? null;
        if (!is_array($upload) || (int)$upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) {
            $error = 'Choose the CSV saved from the BIMS Excel export.';
        } elseif ((int)$upload['size'] > RESIDENT_IMPORT_MAX_BYTES || !preg_match('/\.(?:csv|txt)\z/i', (string)$upload['name'])) {
            $error = 'Upload a .csv file of at most 5 MB.';
        } else {
            $r = residents_import_csv($pdo, (string)$upload['tmp_name'], true);
            if ($r['error'] !== '') {
                $error = $r['error'];
            } else {
                $summary = 'BIMS re-import: ' . $r['added'] . ' added, ' . $r['updated'] . ' matched with changes, ' . $r['existing'] . ' unchanged, '
                    . $r['possible'] . ' possible matches to review, ' . $r['invalid'] . ' skipped.';
                audit($pdo, 'Residents re-imported', $summary);
                flash($summary, $r['invalid'] || $r['possible'] ? 'warning' : 'success');
                redirect('residents_export.php');
            }
        }
    } elseif ($action === 'resolve') {
        $i = (int)($_POST['item'] ?? -1);
        $item = $review[$i] ?? null;
        $choice = (string)($_POST['choice'] ?? '');
        if ($item) {
            if ($item['kind'] === 'differs') {
                $use = (array)($_POST['use'] ?? []);
                $sets = [];
                $vals = [];
                foreach ($item['fields'] as $f => $pair) {
                    if (($use[$f] ?? '') === 'dilg' && in_array($f, ['middle_name', 'suffix', 'sex', 'civil_status', 'purok', 'address', 'contact'], true)) {
                        $sets[] = "$f = ?";
                        $vals[] = $pair['dilg'];
                    }
                }
                if ($sets) {
                    $vals[] = (int)$item['resident_id'];
                    $pdo->prepare('UPDATE residents SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
                }
                audit($pdo, 'BIMS differences resolved', $item['name'] . ' · ' . count($sets) . ' field(s) taken from BIMS');
            } elseif ($choice === 'merge') {
                $row = $item['row'];
                $pdo->prepare('UPDATE residents SET last_name = ?, first_name = ?, middle_name = ?, suffix = ?, sex = ?, civil_status = ?, purok = ?,
                               address = COALESCE(?, address), contact = COALESCE(?, contact), last_synced_at = ? WHERE id = ?')
                    ->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['sex'], $row['civil_status'],
                               $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, now(), (int)$item['resident_id']]);
                audit($pdo, 'BIMS match merged', $item['name'] . ' ← ' . $row['first_name'] . ' ' . $row['last_name']);
            } elseif ($choice === 'keep_both') {
                $row = $item['row'];
                $pdo->prepare("INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, last_synced_at, created_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?,'DILG',?,?)")
                    ->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['birthdate'], $row['sex'],
                               $row['civil_status'], $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, now(), now()]);
                audit($pdo, 'BIMS match kept separate', $item['name'] . ' and ' . $row['first_name'] . ' ' . $row['last_name']);
            }
            array_splice($review, $i, 1);
            save_app_setting($pdo, 'dilg_review', json_encode($review));
            flash('Saved.');
        }
        redirect('residents_export.php');
    }
}

$toExport = (int)$pdo->query("SELECT COUNT(*) FROM residents WHERE source = 'BrgyTrace' AND exported_at IS NULL")->fetchColumn();
$lastImport = app_setting($pdo, 'dilg_last_import_at', '');
$lastExport = app_setting($pdo, 'dilg_last_export_at', '');
$page_title = 'BIMS resident list'; $page_sub = 'Records · Residents'; $active = 'residents';
include __DIR__ . '/includes/layout_top.php';
?>
<div class="row g-3">
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>1. Re-import the BIMS export</h2>
    <p class="small text-secondary">Export the resident list from BIMS (Barangay Inhabitants Monitoring System) to Excel, about every 6 months, save it as CSV UTF-8, and import it here. Last import: <strong><?= $lastImport !== '' ? e(date('M j, Y g:i A', strtotime($lastImport))) : 'never' ?></strong>.</p>
    <?php if ($error): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="import">
      <input class="form-control mb-2" type="file" name="residents_csv" accept=".csv,text/csv" required>
      <button class="btn btn-teal">Import and match</button>
    </form>
    <ul class="small text-secondary mt-3 mb-0">
      <li>Same last name, first name and birthdate: the same person. Empty fields are filled; different values are listed below for you to choose.</li>
      <li>Same birthdate and a similar name: listed below as a possible match. Merge, or keep both.</li>
      <li>No match: added as a new resident (source BIMS).</li>
    </ul>
  </div></div>
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>2. Export new residents to BIMS</h2>
    <p class="small text-secondary">Residents first registered in BrgyTrace are exported in the same columns as the BIMS export so you can encode them in BIMS. Last export: <strong><?= $lastExport !== '' ? e(date('M j, Y g:i A', strtotime($lastExport))) : 'never' ?></strong>.</p>
    <p><strong><?= $toExport ?></strong> resident<?= $toExport === 1 ? '' : 's' ?> not yet exported.</p>
    <a class="btn btn-teal" href="residents_export.php?download=1">Download CSV</a>
    <a class="btn btn-outline-teal" href="residents_export.php?download=1&amp;all=1">Download all BrgyTrace-registered residents</a>
  </div></div>
</div>

<div class="card-box mt-3">
  <h2>3. Review (<?= count($review) ?>)</h2>
  <?php if (!$review): ?><p class="text-secondary small mb-0">Nothing to review.</p><?php endif; ?>
  <?php foreach ($review as $i => $item): ?>
    <form method="post" class="border rounded p-2 mb-2">
      <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="item" value="<?= $i ?>">
      <?php if ($item['kind'] === 'differs'): ?>
        <strong><?= e($item['name']) ?></strong> — the BIMS export has different values. Choose which to keep:
        <table class="table table-sm small mt-1 mb-1"><thead><tr><th>Field</th><th>BrgyTrace</th><th>BIMS</th></tr></thead><tbody>
        <?php foreach ($item['fields'] as $f => $pair): ?>
          <tr><td><?= e($f) ?></td>
            <td><label><input type="radio" name="use[<?= e($f) ?>]" value="brgytrace" checked> <?= e($pair['brgytrace']) ?></label></td>
            <td><label><input type="radio" name="use[<?= e($f) ?>]" value="dilg"> <?= e($pair['dilg']) ?></label></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <button class="btn btn-sm btn-teal">Save choice</button>
      <?php else: $row = $item['row']; ?>
        <strong>Possible match:</strong> BIMS row “<?= e(trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name'])) ?>, born <?= e($row['birthdate']) ?>, <?= e($row['purok']) ?>”
        looks like BrgyTrace resident <a href="resident_view.php?id=<?= (int)$item['resident_id'] ?>"><?= e($item['name']) ?></a>.
        <div class="mt-1"><button class="btn btn-sm btn-teal" name="choice" value="merge">Same person — merge (use BIMS spelling)</button>
        <button class="btn btn-sm btn-outline-teal" name="choice" value="keep_both">Different people — keep both</button></div>
      <?php endif; ?>
    </form>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
