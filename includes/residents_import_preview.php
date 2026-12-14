<?php
// Preview of an uploaded resident CSV (Section 5.7.1, step 1). Nothing is saved until the secretary presses Confirm.
// Expects $preview from residents_import_preview(), $bims, and $_SESSION['resident_import'].
$fileName = $_SESSION['resident_import']['name'] ?? '';
$labels = ['error' => 'Error', 'same' => 'Same person', 'possible' => 'Possible match', 'new' => 'New'];
$fieldNames = ['middle_name' => 'Middle name', 'suffix' => 'Suffix', 'sex' => 'Sex', 'civil_status' => 'Civil status', 'purok' => 'Purok', 'address' => 'Address', 'contact' => 'Contact'];
$order = ['error' => 0, 'possible' => 1, 'same' => 2, 'new' => 3];
$rows = $preview['rows'];
usort($rows, static fn($a, $b) => [$order[$a['status']], $a['line']] <=> [$order[$b['status']], $b['line']]);
$fmtDate = static function (string $d): string {
    return preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $d, $m) ? $m[2] . '/' . $m[3] . '/' . $m[1] : $d;
};
?>
<div class="card-box mb-3" id="import-preview">
  <h2>Check the file before saving<?= help_link('set-residents', 'Resident list') ?></h2>
  <p class="small text-secondary mb-2">File: <strong><?= e($fileName) ?></strong> · <strong><?= count($preview['rows']) ?></strong> <?= count($preview['rows']) === 1 ? 'row' : 'rows' ?> found. Nothing is saved yet. Check the rows, choose for each possible match, then press <b>Confirm and save</b>.</p>
  <?php if (!empty($preview['converted'])): ?>
    <div class="alert alert-warning py-2 small">This file is not saved as CSV UTF-8, so letters like ñ may be wrong. Check the names below. If they are wrong, in Excel use File → Save As → <b>CSV UTF-8 (Comma delimited)</b> and upload again.</div>
  <?php endif; ?>
  <?php if ($preview['error'] !== ''): ?>
    <div class="alert alert-warning py-2 small"><?= e($preview['error']) ?></div>
  <?php endif; ?>
  <section class="admin-overview-stats mb-0" aria-label="Rows by result">
    <?php foreach (['new' => 'New residents', 'same' => 'Same person', 'possible' => 'Possible match', 'error' => 'Errors (skipped)'] as $k => $label): ?>
      <article class="admin-overview-card"><span><?= $label ?></span><strong data-count="<?= $k ?>"><?= (int)$preview['counts'][$k] ?></strong></article>
    <?php endforeach; ?>
  </section>
</div>

<?php if ($preview['error'] === ''): ?>
<form method="post" class="card-box" id="import-confirm-form">
  <?= csrf_field() ?><input type="hidden" name="action" value="confirm_import">
  <div class="table-responsive">
  <table class="table-b t-table import-preview-table">
    <thead><tr><th>Row</th><th>Result</th><th>Name in the file</th><th>Birthdate</th><th>Purok</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $item): $r = $item['row']; $line = (int)$item['line']; ?>
      <tr data-status="<?= e($item['status']) ?>">
        <td class="small"><?= $line ?></td>
        <td><span class="pill <?= ['error' => 'pill-red', 'possible' => 'pill-amber', 'same' => 'pill-grey', 'new' => 'pill-green'][$item['status']] ?>"><?= $labels[$item['status']] ?></span></td>
        <td><?= e(trim($r['first_name'] . ' ' . $r['middle_name'] . ' ' . $r['last_name'] . ' ' . $r['suffix'])) ?></td>
        <td class="small"><?= e($fmtDate($r['birthdate'])) ?></td>
        <td class="small"><?= e($r['purok']) ?></td>
        <td class="small">
          <?php if ($item['status'] === 'error'): ?>
            <span class="text-danger"><?= e($item['message']) ?></span> This row is skipped.
          <?php elseif ($item['status'] === 'new'): ?>
            Added as a new resident.
          <?php elseif ($item['status'] === 'possible'): ?>
            Looks like saved resident <a href="resident_view.php?id=<?= (int)$item['resident']['id'] ?>" target="_blank" rel="noopener"><?= e($item['resident']['name']) ?></a> (<?= e($item['resident']['purok']) ?>), same birthdate.
            <div class="d-flex flex-wrap gap-3 mt-1">
              <label><input type="radio" name="match[<?= $line ?>]" value="merge" required> Merge (same person, use the file&rsquo;s spelling)</label>
              <label><input type="radio" name="match[<?= $line ?>]" value="keep_both" required> Keep both (different people)</label>
            </div>
          <?php else: ?>
            Already saved as <a href="resident_view.php?id=<?= (int)$item['resident']['id'] ?>" target="_blank" rel="noopener"><?= e($item['resident']['name']) ?></a>.
            <?php if ($item['fill']): ?><div>Empty fields filled: <?= e(implode(', ', array_map(static fn($f) => $fieldNames[$f] ?? $f, array_keys($item['fill'])))) ?>.</div><?php endif; ?>
            <?php if ($item['differs']): ?>
              <div class="mt-1">Different values. Choose which to keep:</div>
              <table class="table table-sm small mb-0 mt-1"><tbody>
              <?php foreach ($item['differs'] as $f => $pair): ?>
                <tr><td><?= e($fieldNames[$f] ?? $f) ?></td>
                  <td><label><input type="radio" name="diff[<?= $line ?>][<?= e($f) ?>]" value="keep" checked> Saved: <?= e($pair['saved']) ?></label></td>
                  <td><label><input type="radio" name="diff[<?= $line ?>][<?= e($f) ?>]" value="file"> File: <?= e($pair['file']) ?></label></td></tr>
              <?php endforeach; ?>
              </tbody></table>
            <?php elseif (!$item['fill']): ?>No changes.<?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
  <div class="d-flex flex-wrap gap-2 mt-3">
    <button class="btn btn-teal px-4" type="submit">Confirm and save</button>
    <button class="btn btn-outline-teal" type="submit" form="import-cancel-form" formnovalidate>Cancel</button>
  </div>
  <p class="small text-secondary mt-2 mb-0">Rows with errors are skipped. Fix them in Excel and upload the file again later; rows already saved are matched as the same person.</p>
</form>
<?php endif; ?>
<form method="post" id="import-cancel-form" class="<?= $preview['error'] === '' ? 'd-none' : 'mt-2' ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="cancel_import">
  <?php if ($preview['error'] !== ''): ?><button class="btn btn-outline-teal">Back</button><?php endif; ?>
</form>
