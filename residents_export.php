<?php
// The resident list file. With BIMS (Section 5.7.1): upload the resident template with match-and-merge rules,
// review differences and possible matches, and export residents first registered in BrgyTrace.
// Without BIMS (Settings, Resident list): import an updated Excel list with the same rules, review, and download the list.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/residents_import.php';
// The secretary, and the admin from Settings → Residents, can upload the resident list.
require_role('secretary', 'admin');
$bims = resident_uses_bims($pdo);

$review = json_decode(app_setting($pdo, 'dilg_review', '[]'), true) ?: [];
$error = '';

/** Deletes the uploaded CSV that was waiting for Confirm. */
function residents_import_discard(): void {
    $pending = $_SESSION['resident_import'] ?? null;
    if ($pending) {
        $path = residents_import_temp_path($pending['token']);
        if (is_file($path)) { unlink($path); }
    }
    unset($_SESSION['resident_import']);
}

if (($_GET['download'] ?? '') === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="residents-template.csv"');
    echo residents_import_template_csv();
    exit;
}

if (($_GET['download'] ?? '') === 'list') {
    // Without BIMS: the whole resident list, for the barangay's own copy (personal data: the download is logged).
    $rows = $pdo->query('SELECT * FROM residents ORDER BY last_name, first_name')->fetchAll();
    audit($pdo, 'Resident list downloaded', count($rows) . ' residents');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="brgytrace-residents-' . date('Y-m-d') . '.csv"');
    echo residents_export_csv($rows);
    exit;
}

if ($bims && ($_GET['download'] ?? '') === '1') {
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
        // Step 1: upload and preview. Nothing is saved until the secretary presses Confirm.
        $upload = $_FILES['residents_csv'] ?? null;
        if (!is_array($upload) || (int)$upload['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$upload['tmp_name'])) {
            $error = $bims ? 'Choose the resident template saved as CSV UTF-8.' : 'Choose the resident list saved from Excel as CSV.';
        } elseif (!preg_match('/\.csv\z/i', (string)$upload['name'])) {
            $error = RESIDENT_IMPORT_NOT_TEMPLATE;
        } elseif ((int)$upload['size'] > RESIDENT_IMPORT_MAX_BYTES) {
            $error = 'The file is larger than 2 MB. Split the list into smaller CSV files.';
        } else {
            residents_import_discard();
            $token = bin2hex(random_bytes(16));
            $path = residents_import_temp_path($token);
            if (!move_uploaded_file((string)$upload['tmp_name'], $path)) {
                $error = 'The CSV file could not be read. Please try again.';
            } else {
                // Check that it is a resident template (CSV text with the template's columns) before the preview.
                $check = residents_import_preview($pdo, $path);
                if (!empty($check['not_template'])) {
                    unlink($path);
                    if ($check['error'] === 'No resident rows were found below the header row.') {
                        // The blank template itself: right columns, but nothing filled in.
                        $error = 'The file has the template\'s columns but no residents. Fill in at least one resident below the headings, save it as CSV, then upload it again.';
                    } else {
                        $error = ($check['error'] === 'The CSV file is empty.' ? 'The file is empty. ' : '') . RESIDENT_IMPORT_NOT_TEMPLATE;
                    }
                } else {
                    $_SESSION['resident_import'] = ['token' => $token, 'name' => mb_substr((string)$upload['name'], 0, 120)];
                    redirect('residents_export.php?preview=1');
                }
            }
        }
        if ($error !== '' && ($_POST['from'] ?? '') === 'settings') {
            // Uploaded from Settings → Resident list: show the message there.
            $_SESSION['settings_csv_error'] = $error;
            redirect('settings.php#resident-import');
        }
    } elseif ($action === 'cancel_import') {
        residents_import_discard();
        flash('Import cancelled. Nothing was saved.');
        redirect('residents_export.php');
    } elseif ($action === 'confirm_import') {
        $pending = $_SESSION['resident_import'] ?? null;
        $path = $pending ? residents_import_temp_path($pending['token']) : '';
        if (!$pending || !is_file($path)) {
            flash('The uploaded file is no longer here. Upload it again.', 'warning');
            redirect('residents_export.php');
        }
        $preview = residents_import_preview($pdo, $path);
        $choices = ['diff' => (array)($_POST['diff'] ?? []), 'match' => (array)($_POST['match'] ?? [])];
        $done = $preview['error'] === '' ? residents_import_apply($pdo, $preview, $choices, $bims ? 'DILG' : 'Import') : ['error' => $preview['error']];
        if ($done['error'] !== '') {
            flash($done['error'], 'warning');
            redirect('residents_export.php?preview=1');
        }
        residents_import_discard();
        $summary = ($bims ? 'Resident template upload: ' : 'Resident list import: ') . $done['added'] . ' new, ' . $done['filled'] . ' same person updated, '
            . $done['unchanged'] . ' same person unchanged, ' . $done['merged'] . ' merged, ' . $done['kept_both'] . ' kept as separate residents, '
            . $done['skipped'] . ' rows with errors skipped.';
        audit($pdo, $bims ? 'Residents re-imported' : 'Residents imported', $summary . ' File: ' . $pending['name']);
        flash($summary, $done['skipped'] ? 'warning' : 'success');
        redirect('residents_export.php');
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
                audit($pdo, $bims ? 'BIMS differences resolved' : 'Import differences resolved', $item['name'] . ' · ' . count($sets) . ' field(s) taken from ' . ($bims ? 'BIMS' : 'the file'));
            } elseif ($choice === 'merge') {
                $row = $item['row'];
                $pdo->prepare('UPDATE residents SET last_name = ?, first_name = ?, middle_name = ?, suffix = ?, sex = ?, civil_status = ?, purok = ?,
                               address = COALESCE(?, address), contact = COALESCE(?, contact), last_synced_at = ? WHERE id = ?')
                    ->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['sex'], $row['civil_status'],
                               $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, now(), (int)$item['resident_id']]);
                audit($pdo, $bims ? 'BIMS match merged' : 'Import match merged', $item['name'] . ' ← ' . $row['first_name'] . ' ' . $row['last_name']);
            } elseif ($choice === 'keep_both') {
                $row = $item['row'];
                $pdo->prepare("INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, last_synced_at, created_at)
                               VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['birthdate'], $row['sex'],
                               $row['civil_status'], $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, $bims ? 'DILG' : 'Import', now(), now()]);
                audit($pdo, $bims ? 'BIMS match kept separate' : 'Import match kept separate', $item['name'] . ' and ' . $row['first_name'] . ' ' . $row['last_name']);
            }
            array_splice($review, $i, 1);
            save_app_setting($pdo, 'dilg_review', json_encode($review));
            flash('Saved.');
        }
        redirect('residents_export.php');
    }
}

$preview = null;
if (isset($_GET['preview']) && !empty($_SESSION['resident_import'])) {
    $path = residents_import_temp_path($_SESSION['resident_import']['token']);
    if (is_file($path)) {
        $preview = residents_import_preview($pdo, $path);
    } else {
        unset($_SESSION['resident_import']);
    }
}

$toExport = (int)$pdo->query("SELECT COUNT(*) FROM residents WHERE source = 'BrgyTrace' AND exported_at IS NULL")->fetchColumn();
$lastImport = app_setting($pdo, 'dilg_last_import_at', '');
$lastExport = app_setting($pdo, 'dilg_last_export_at', '');
$residentTotal = (int)$pdo->query('SELECT COUNT(*) FROM residents')->fetchColumn();
$page_title = $bims ? 'BIMS resident list' : 'Resident list file'; $page_sub = 'Records · Residents'; $active = 'residents';
include __DIR__ . '/includes/layout_top.php';
?>
<?php if ($preview !== null): include __DIR__ . '/includes/residents_import_preview.php'; else: ?>
<?php if (!$bims): ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>1. Import an updated list</h2>
    <p class="small text-secondary">This barangay keeps its own resident list (Settings: Resident list). When you have an updated Excel list, for example after a census or an RBI update, save it as CSV UTF-8 and import it here. Last import: <strong><?= $lastImport !== '' ? e(date('M j, Y, g:i A', strtotime($lastImport))) : 'never' ?></strong>.</p>
    <?php if ($error): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="import">
      <input class="form-control mb-2" type="file" name="residents_csv" accept=".csv,text/csv" required>
      <button class="btn btn-teal">Upload and preview</button> <a class="btn btn-outline-teal" href="residents_export.php?download=template">Download CSV template</a>
    </form>
    <ul class="small text-secondary mt-3 mb-0">
      <li>You see every row first; nothing is saved until you press Confirm.</li>
      <li>Same last name, first name and birthdate: the same person. Empty fields are filled; you choose for fields that differ.</li>
      <li>Same birthdate and a similar name: a possible match. You choose Merge or Keep both.</li>
      <li>No match: added as a new resident (source Excel import).</li>
    </ul>
  </div></div>
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>2. Download the resident list</h2>
    <p class="small text-secondary">All <?= number_format($residentTotal) ?> residents in the same columns as the import template, for the barangay&rsquo;s own copy or a report the municipality asks for. The file has personal data: keep it in the office, and the download is written to the audit log.</p>
    <a class="btn btn-teal" href="residents_export.php?download=list">Download CSV</a>
  </div></div>
</div>
<?php else: ?>
<div class="row g-3">
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>1. Upload the resident template</h2>
    <p class="small text-secondary">BIMS has no export of its resident list. About every 6 months, fill in the resident template with new and changed residents from RBI Form B, save it as CSV UTF-8, and upload it here. Last template upload: <strong><?= $lastImport !== '' ? e(date('M j, Y, g:i A', strtotime($lastImport))) : 'never' ?></strong>.</p>
    <?php if ($error): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="import">
      <input class="form-control mb-2" type="file" name="residents_csv" accept=".csv,text/csv" required>
      <button class="btn btn-teal">Upload and preview</button> <a class="btn btn-outline-teal" href="residents_export.php?download=template">Download CSV template</a>
    </form>
    <ul class="small text-secondary mt-3 mb-0">
      <li>You see every row first; nothing is saved until you press Confirm.</li>
      <li>Same last name, first name and birthdate: the same person. Empty fields are filled; you choose for fields that differ.</li>
      <li>Same birthdate and a similar name: a possible match. You choose Merge or Keep both.</li>
      <li>No match: added as a new resident (source BIMS).</li>
    </ul>
  </div></div>
  <div class="col-lg-6"><div class="card-box h-100">
    <h2>2. Export new residents to BIMS</h2>
    <p class="small text-secondary">Residents first registered in BrgyTrace are exported in the resident template columns so you can encode them in BIMS. Last export for BIMS: <strong><?= $lastExport !== '' ? e(date('M j, Y, g:i A', strtotime($lastExport))) : 'never' ?></strong>.</p>
    <p class="small"><strong><?= $toExport ?></strong> resident<?= $toExport === 1 ? '' : 's' ?> not yet exported to BIMS.</p>
    <a class="btn btn-teal" href="residents_export.php?download=1">Download CSV</a>
    <a class="btn btn-outline-teal" href="residents_export.php?download=1&amp;all=1">Download all BrgyTrace-registered residents</a>
  </div></div>
</div>
<?php endif; ?>

<div class="card-box mt-3" id="review">
  <h2>3. Review (<?= count($review) ?>)</h2>
  <p class="small text-secondary">Residents from the last import that may already be in BrgyTrace. Decide each one so the list has no doubles.</p>
  <?php if (!$review): ?><p class="text-secondary small mb-0">Nothing to review.</p><?php endif; ?>
  <?php foreach ($review as $i => $item): ?>
    <form method="post" class="border rounded p-2 mb-2">
      <?= csrf_field() ?><input type="hidden" name="action" value="resolve"><input type="hidden" name="item" value="<?= $i ?>">
      <?php if ($item['kind'] === 'differs'): ?>
        <strong><?= e($item['name']) ?></strong> — <?= $bims ? 'the uploaded template' : 'the imported file' ?> has different values. Choose which to keep:
        <table class="table table-sm small mt-1 mb-1"><thead><tr><th>Field</th><th>BrgyTrace</th><th><?= $bims ? 'Template' : 'File' ?></th></tr></thead><tbody>
        <?php foreach ($item['fields'] as $f => $pair): ?>
          <tr><td><?= e($f) ?></td>
            <td><label><input type="radio" name="use[<?= e($f) ?>]" value="brgytrace" checked> <?= e($pair['brgytrace']) ?></label></td>
            <td><label><input type="radio" name="use[<?= e($f) ?>]" value="dilg"> <?= e($pair['dilg']) ?></label></td></tr>
        <?php endforeach; ?>
        </tbody></table>
        <button class="btn btn-sm btn-teal">Save choice</button>
      <?php else: $row = $item['row']; ?>
        <strong>Possible match:</strong> <?= $bims ? 'Template' : 'File' ?> row “<?= e(trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name'])) ?>, born <?= e($row['birthdate']) ?>, <?= e($row['purok']) ?>”
        looks like BrgyTrace resident <a href="resident_view.php?id=<?= (int)$item['resident_id'] ?>"><?= e($item['name']) ?></a>.
        <div class="mt-1"><button class="btn btn-sm btn-teal" name="choice" value="merge">Same person — merge (use <?= $bims ? 'the template&rsquo;s' : 'the file&rsquo;s' ?> spelling)</button>
        <button class="btn btn-sm btn-outline-teal" name="choice" value="keep_both">Different people — keep both</button></div>
      <?php endif; ?>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
