<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificate_document.php';
require_secretary();

$id = (int)filter_var($_GET['id'] ?? $_POST['id'] ?? 0, FILTER_VALIDATE_INT);

function template_load_certificate(PDO $pdo, int $id) {
    $st = $pdo->prepare(
        'SELECT c.*, c.id AS cid, c.purpose AS cpurpose, r.*, t.template_name, t.file_name AS template_file_name
         FROM certificates c
         JOIN residents r ON r.id = c.resident_id
         LEFT JOIN certificate_templates t ON t.id = c.template_id
         WHERE c.id = ?'
    );
    $st->execute([$id]);
    return $st->fetch();
}

$certificate = template_load_certificate($pdo, $id);
if (!$certificate) {
    http_response_code(404);
    exit('Request not found.');
}
if ($certificate['cert_type'] === '') {
    redirect('issue.php?draft_id=' . $id . '&resident_id=' . (int)$certificate['resident_id'] . '&purpose=' . rawurlencode((string)$certificate['cpurpose']));
}
if ($certificate['status'] === 'Waiting for receipt') {
    redirect('receipt.php?id=' . $id);
}
$issued = $certificate['status'] === 'Issued';
$type = (string)$certificate['cert_type'];

$templateStmt = $pdo->prepare(
    'SELECT id, template_name, file_name, is_default FROM certificate_templates
     WHERE cert_type = ? AND is_active = 1 ORDER BY is_default DESC, template_name'
);
$templateStmt->execute([$type]);
$templates = $templateStmt->fetchAll();
$templatesById = [];
foreach ($templates as $t) {
    $templatesById[(int)$t['id']] = $t;
}
$signers = signing_officials($pdo);

/**
 * Certificate HTML generated from the records (locked fields). Nothing is added to the template:
 * the control number appears only where the template has {{control_number}}.
 */
function template_generate(PDO $pdo, array $certificate, array $template): string {
    return certificate_uploaded_document_html($pdo, $certificate, (string)$template['file_name']);
}

/** The saved text of an issued certificate, built on the server from the record (never from the editor). */
function template_issued_html(PDO $pdo, array $certificate): string {
    if (!empty($certificate['certificate_text'])) {
        // Certificates saved by older versions keep an automatic footer (QR code, "Control No." line); it is not shown or printed.
        return template_strip_old_footer((string)$certificate['certificate_text']);
    }
    // Certificates issued before version 3 have no saved text; show them as they were generated then.
    return !empty($certificate['template_file_name'])
        ? certificate_uploaded_document_html($pdo, $certificate, (string)$certificate['template_file_name'])
        : certificate_standard_document_html($pdo, $certificate);
}

/** Adds the REPRINT mark at the top of the page. It is the only thing BrgyTrace adds to the template. */
function template_add_reprint_mark(string $html): string {
    $mark = '<div class="reprint-mark">REPRINT</div>';
    $marked = preg_replace('/(<div class="docx-page"[^>]*>)/', '$1' . $mark, $html, 1, $count);
    return $count ? (string)$marked : $mark . $html;
}

const LOCKED_FIELD_REFUSED = 'A locked field was changed. The certificate was not saved or printed.';

/** Removes the automatic footer (QR code and "Control No." line) that older versions added to saved certificates. */
function template_strip_old_footer(string $html): string {
    $html = (string)preg_replace('/<span class="certificate-qr"[^>]*><\/span>/', '', $html);
    return (string)preg_replace('/<div class="certificate-control"[^>]*>.*?<\/div>/s', '', $html);
}

/* =========================================================
   POST: check before printing, then save as issued
========================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $respond = static function (int $status, array $data): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
        exit;
    };
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'check_template') {
        $action = 'prepare_print';
    }
    if (!in_array($action, ['prepare_print', 'finalize_template', 'print_copy'], true)) {
        $respond(400, ['ok' => false, 'error' => 'Invalid action.']);
    }
    $label = ($certificate['control_no'] ?: ref_no($id)) . ' · ' . $type . ' · ' . full_name($certificate);

    // Print or reprint of an issued certificate: the page printed is built here from the saved record.
    if ($action === 'print_copy') {
        if (!$issued) {
            $respond(409, ['ok' => false, 'error' => 'This certificate is not issued yet. Reload the page.']);
        }
        try {
            $html = template_issued_html($pdo, $certificate);
        } catch (RuntimeException $ex) {
            $respond(422, ['ok' => false, 'error' => 'The template of this certificate is no longer available.']);
        }
        // The saved text must still hold the locked fields exactly as generated when it was issued.
        if (!empty($certificate['generated_text'])) {
            $problem = cert_locked_problem((string)$certificate['certificate_text'], (string)$certificate['generated_text']);
            if ($problem === '') {
                $problem = cert_picture_problem((string)$certificate['certificate_text'], (string)$certificate['generated_text']);
            }
            if ($problem !== '') {
                audit($pdo, 'Locked field change refused', $label . ' · saved record · ' . $problem);
                $respond(422, ['ok' => false, 'error' => 'A locked field in the saved certificate differs from the record. It was not printed. Tell the admin.']);
            }
        }
        $pc = $pdo->prepare('SELECT COUNT(*) FROM certificate_prints WHERE certificate_id = ?');
        $pc->execute([$id]);
        $respond(200, ['ok' => true, 'html' => (int)$pc->fetchColumn() > 0 ? template_add_reprint_mark($html) : $html]);
    }
    if ($issued) {
        $respond(409, ['ok' => false, 'error' => 'This certificate is already issued. Use Reprint.']);
    }
    $template = $templatesById[(int)($_POST['template_id'] ?? 0)] ?? null;
    if (!$template) {
        $respond(422, ['ok' => false, 'error' => 'No template yet. Ask the admin to add one in Settings.']);
    }
    $signerIndex = (int)($_POST['signer'] ?? -1);
    if (!isset($signers[$signerIndex])) {
        $respond(422, ['ok' => false, 'error' => 'Choose the signing official.']);
    }
    $certificate['signer_name'] = $signers[$signerIndex]['name'];
    $certificate['signer_position'] = $signers[$signerIndex]['position'];
    try {
        $generated = template_generate($pdo, $certificate, $template);
    } catch (RuntimeException $ex) {
        $respond(422, ['ok' => false, 'error' => 'This template could not be read. Ask the admin to upload it again.']);
    }
    // Saving uses the copy the server checked and printed, never the editor's HTML sent again.
    if ($action === 'finalize_template') {
        $pending = $_SESSION['certificate_print'][$id] ?? null;
        if (!is_array($pending) || (int)$pending['template_id'] !== (int)$template['id'] || $pending['signer'] !== $signerIndex) {
            $respond(409, ['ok' => false, 'error' => 'The printed copy was not found. Press Print again.']);
        }
        $final = (string)$pending['html'];
    } else {
        $final = cert_sanitize_html((string)($_POST['certificate_html'] ?? ''));
    }
    if (trim(cert_plain_text($final)) === '') {
        $respond(422, ['ok' => false, 'error' => 'The certificate text is empty. Reload the page.']);
    }
    if (strlen($final) > 4000000) {
        $respond(422, ['ok' => false, 'error' => 'The certificate is too large to save. Ask the admin to upload the template again with smaller pictures.']);
    }
    // The fields filled from the records must be exactly as generated from the database (test case TC-8):
    // same text, same markup, and not hidden.
    $problem = cert_locked_problem($final, $generated);
    if ($problem === '' && cert_locked_values($final) !== cert_locked_values($generated)) {
        $problem = 'locked field text differs';
    }
    if ($problem !== '') {
        unset($_SESSION['certificate_print'][$id]);
        audit($pdo, 'Locked field change refused', $label . ' · ' . ($action === 'finalize_template' ? 'save' : 'print') . ' · ' . $problem);
        $respond(422, ['ok' => false, 'error' => LOCKED_FIELD_REFUSED]);
    }
    // Pictures from the template and Settings (logos, seal, watermark) must be exactly as generated: same file,
    // size, place and box around them. A picture is a locked field like the name.
    $problem = cert_picture_problem($final, $generated);
    if ($problem === '' && cert_locked_pictures($final) !== cert_locked_pictures($generated)) {
        $problem = 'a picture differs';
    }
    if ($problem !== '') {
        unset($_SESSION['certificate_print'][$id]);
        audit($pdo, 'Locked field change refused', $label . ' · ' . ($action === 'finalize_template' ? 'save' : 'print') . ' · ' . $problem);
        $respond(422, ['ok' => false, 'error' => LOCKED_FIELD_REFUSED]);
    }
    if ($action === 'prepare_print') {
        // Keep the checked copy: it is what is printed now and what is saved when the print is confirmed.
        $_SESSION['certificate_print'] = [$id => ['html' => $final, 'template_id' => (int)$template['id'], 'signer' => $signerIndex]];
        $respond(200, ['ok' => true, 'html' => $final]);
    }
    unset($_SESSION['certificate_print'][$id]);

    $pdo->prepare(
        'UPDATE certificates SET template_id = ?, signer_name = ?, signer_position = ?, generated_text = ?, certificate_text = ?,
                status = "Issued", issued_at = ?
         WHERE id = ? AND status = "Ready to print"'
    )->execute([(int)$template['id'], $certificate['signer_name'], $certificate['signer_position'], $generated, $final, now(), $id]);
    audit($pdo, 'Certificate issued', $label . ' · ' . $template['template_name'] . ' · signed by ' . $certificate['signer_name']);
    $diff = cert_text_diff($generated, $final);
    if ($diff !== '') {
        audit($pdo, 'Certificate text edited', $label . ' · ' . $diff);
    }
    $respond(200, ['ok' => true]);
}

/* =========================================================
   GET: build the certificate shown on screen
========================================================= */
$previewHtml = '';
$previewError = '';
$selectedTemplateId = (int)($_GET['template_id'] ?? ($certificate['template_id'] ?? 0));
if (!isset($templatesById[$selectedTemplateId])) {
    $selectedTemplateId = $templates ? (int)$templates[0]['id'] : 0;
}
$selectedSigner = isset($_GET['signer']) ? (int)$_GET['signer'] : -1;
if ($selectedSigner < 0) {
    foreach ($signers as $i => $s) {
        if ($s['name'] === ($certificate['signer_name'] ?? null)) { $selectedSigner = $i; }
    }
}
if (!isset($signers[$selectedSigner])) {
    // Suggest today's officer of the day, or the Punong Barangay when the person has a pending case.
    $selectedSigner = signer_suggestion($signers, !empty($certificate['has_pending_case']));
}

$printCount = 0;
if ($issued) {
    $pc = $pdo->prepare('SELECT COUNT(*) FROM certificate_prints WHERE certificate_id = ?');
    $pc->execute([$id]);
    $printCount = (int)$pc->fetchColumn();
    try {
        $previewHtml = template_issued_html($pdo, $certificate);
    } catch (RuntimeException $ex) {
        $previewError = 'The template of this certificate is no longer available.';
    }
} elseif (!$templates) {
    $previewError = 'No template yet. Ask the admin to add one in Settings.';
} elseif (!$signers) {
    $previewError = 'No signing official is set. Ask the admin to enter the Punong Barangay and the other signing officials in Settings.';
} else {
    $certificate['signer_name'] = $signers[$selectedSigner]['name'];
    $certificate['signer_position'] = $signers[$selectedSigner]['position'];
    try {
        $previewHtml = template_generate($pdo, $certificate, $templatesById[$selectedTemplateId]);
    } catch (RuntimeException $ex) {
        error_log('Certificate template preview failed: ' . $ex->getMessage());
        $previewError = 'This template could not be read. Ask the admin to upload it again.';
    }
}

$page_title = $issued ? 'Issued certificate' : 'Template and edit';
$page_sub = 'Daily work';
$active = 'issue';
include __DIR__ . '/includes/layout_top.php';
?>
<ol class="certificate-progress list-unstyled d-flex gap-2 mb-0 small fw-semibold no-print">
  <li class="is-done"><span class="step-dot" aria-hidden="true">1</span><span class="step-text">Request, blotter check and fee</span></li>
  <li class="is-done"><span class="step-dot" aria-hidden="true">2</span><span class="step-text">Receipt</span></li>
  <li class="<?= $issued ? 'is-done' : 'is-current' ?>"><span class="step-dot" aria-hidden="true">3</span><span class="step-text">Template, edit and print</span></li>
</ol>

<div class="certificate-request-summary no-print <?= $certificate['has_pending_case'] ? 'has-pending-case' : '' ?>">
  <strong><?= e($certificate['control_no'] ?: ref_no($id)) ?></strong>
  <span>·</span> <span><?= e($type) ?></span>
  <span>·</span> <strong><?= e(full_name($certificate)) ?></strong>
  <span>·</span> <span>Purpose: <?= e($certificate['cpurpose']) ?></span>
  <span>·</span>
  <span>Fee: <?= $certificate['fee'] > 0 ? peso($certificate['fee']) : (!empty($certificate['waiver_reason']) ? 'Waived (' . e($certificate['waiver_reason']) . ')' : 'Free') ?></span>
  <?php if (!empty($certificate['receipt_no'])): ?>
    <span>·</span> <span><?= e(cert_receipt_text($certificate)) ?></span>
  <?php endif; ?>
  <?php if ($issued): ?>
    <span>·</span> <span class="pill pill-green">Issued <?= e(date('M j, Y', strtotime($certificate['issued_at']))) ?> · printed <?= $printCount ?>×</span>
  <?php endif; ?>
</div>
<?php if ($certificate['needs_official_review']): ?>
  <div class="alert alert-danger small no-print"><strong>For the signing official to decide.</strong> <?= e($certificate['review_reason'] ?: 'This certificate speaks of the resident\'s conduct and the resident has a pending blotter case.') ?> Show the case to the signing official before releasing it.</div>
<?php endif; ?>

<section class="certificate-stage" id="template-stage">
  <div class="card-box certificate-template-controls certificate-sticky no-print">
    <?php if (!$issued): ?>
      <form method="get" class="certificate-template-fields" id="template-choice-form">
        <input type="hidden" name="id" value="<?= $id ?>">
        <div>
          <label class="form-label" for="template-choice">Template</label>
          <select class="form-select" id="template-choice" name="template_id" <?= $templates ? '' : 'disabled' ?>>
            <?php foreach ($templates as $t): ?>
              <option value="<?= (int)$t['id'] ?>" <?= (int)$t['id'] === $selectedTemplateId ? 'selected' : '' ?>><?= e($t['template_name']) ?><?= $t['is_default'] ? ' (default)' : '' ?></option>
            <?php endforeach; ?>
            <?php if (!$templates): ?><option>No template yet</option><?php endif; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="signer-choice">Signing official</label>
          <select class="form-select" id="signer-choice" name="signer" <?= $signers ? '' : 'disabled' ?>>
            <?php foreach ($signers as $i => $s): ?>
              <option value="<?= $i ?>" <?= $i === $selectedSigner ? 'selected' : '' ?>><?= e($s['name'] . ' — ' . $s['position'] . (in_array(date('D'), $s['days'] ?? [], true) ? ' · on duty today' : '')) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </form>
    <?php endif; ?>
    <?php if ($previewError !== ''): ?>
      <div class="alert alert-warning small my-2"><?= e($previewError) ?></div>
    <?php endif; ?>
    <div class="certificate-editor-toolbar" id="certificate-editor-toolbar" role="toolbar" aria-label="Certificate text formatting">
      <div class="certificate-toolbar-formatting">
        <?php if (!$issued && $previewHtml !== ''): ?>
          <select class="form-select" id="editor-font-family" aria-label="Font family">
            <option>Times New Roman</option><option>Arial</option><option>Calibri</option><option>Georgia</option>
          </select>
          <select class="form-select" id="editor-font-size" aria-label="Font size">
            <option value="2">10 pt</option><option value="3" selected>12 pt</option><option value="4">14 pt</option>
            <option value="5">18 pt</option><option value="6">24 pt</option><option value="7">32 pt</option>
          </select>
          <button type="button" class="btn btn-outline-teal" data-command="bold" aria-label="Bold"><b>B</b></button>
          <button type="button" class="btn btn-outline-teal" data-command="italic" aria-label="Italic"><i>I</i></button>
          <button type="button" class="btn btn-outline-teal" data-command="underline" aria-label="Underline"><u>U</u></button>
          <span class="certificate-toolbar-divider"></span>
          <button type="button" class="btn btn-outline-teal" data-command="justifyLeft">Left</button>
          <button type="button" class="btn btn-outline-teal" data-command="justifyCenter">Center</button>
          <button type="button" class="btn btn-outline-teal" data-command="justifyRight">Right</button>
          <button type="button" class="btn btn-outline-teal" data-command="justifyFull">Justify</button>
          <span class="small text-secondary ms-2">Shaded text comes from the records and is locked.</span>
        <?php elseif ($issued): ?>
          <span class="small text-secondary">This is the saved text of the issued certificate. It cannot be edited. Every print after the first is marked “REPRINT”.</span>
        <?php endif; ?>
      </div>
      <div class="certificate-editor-actions">
        <a class="btn btn-outline-teal" href="certificates.php">Back</a>
        <button class="btn btn-teal" type="button" id="print-button" <?= $previewHtml === '' ? 'disabled' : '' ?>><?= $issued ? 'Reprint' : 'Print' ?></button>
      </div>
    </div>
  </div>

  <?php if ($previewHtml !== ''): ?>
    <div class="certificate-preview-scroll">
      <div id="certificate-editor" class="certificate-edit-preview paper docx-paper" <?= $issued ? '' : 'contenteditable="true"' ?> spellcheck="false" data-edited="false"><?= $previewHtml ?></div>
    </div>
  <?php endif; ?>
</section>

<section class="certificate-print-stage" id="print-stage" hidden>
  <div class="certificate-print-preview-wrap"><div class="certificate-print-preview" id="certificate-print-preview"></div></div>
</section>

<div id="print-confirm" class="print-confirm no-print" role="dialog" aria-modal="true" aria-labelledby="print-confirm-text" hidden>
  <div class="print-confirm-box">
    <p id="print-confirm-text">Did the certificate print successfully?</p>
    <div class="print-confirm-actions">
      <button type="button" class="btn btn-outline-teal" id="print-confirm-no">No, it did not print</button>
      <button type="button" class="btn btn-teal" id="print-confirm-yes">Yes, it printed</button>
      <button type="button" class="btn btn-teal" id="print-confirm-close" hidden>Close</button>
    </div>
  </div>
</div>

<form id="template-finalize-form" class="d-none">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="template_id" value="<?= $selectedTemplateId ?>">
  <input type="hidden" name="signer" value="<?= $selectedSigner ?>">
</form>
<form id="print-log-form" class="d-none">
  <?= csrf_field() ?>
  <input type="hidden" name="id" value="<?= $id ?>">
  <input type="hidden" name="action" value="record_print">
</form>

<style id="certificate-page-settings">@page { size: A4 portrait; margin: 0.5in; }</style>
<style>
  #certificate-editor-toolbar { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; width: 100%; }
  .certificate-toolbar-formatting { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; min-width: 0; }
  .certificate-toolbar-formatting .form-select { width: auto; min-width: 100px; }
  .certificate-template-fields { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
  .certificate-template-fields > div { min-width: 240px; }
  .certificate-editor-actions { display: flex; gap: 8px; margin-left: auto; }
  .certificate-preview-scroll { width: 100%; height: 75vh; max-height: 850px; min-height: 400px; overflow: auto; padding: 20px; background: #e9efed; border: 1px solid #d8e3df; border-radius: 12px; }
  .certificate-edit-preview { position: relative; box-sizing: border-box; width: 100%; max-width: 816px; min-height: 1056px; margin: 0 auto; padding: 48px; background: #fff; border: 1px solid #d5dcd9; box-shadow: 0 4px 16px rgba(20,60,55,.12); outline: none; }
  .certificate-edit-preview[contenteditable="true"] { cursor: text; }
  .locked-field { background: #e3efea; border-radius: 2px; cursor: not-allowed; }
  .reprint-mark { position: absolute; top: 12px; right: 16px; border: 2px solid #b42318; color: #b42318; font-weight: 700; padding: 2px 10px; letter-spacing: 2px; font-size: 14px; }
  .print-confirm { position: fixed; inset: 0; z-index: 2000; display: flex; align-items: center; justify-content: center; background: rgba(0,0,0,.45); }
  .print-confirm[hidden], .print-confirm-actions [hidden] { display: none !important; }
  .print-confirm-box { width: min(92vw, 440px); padding: 22px; border-radius: 14px; background: #fff; box-shadow: 0 12px 40px rgba(0,0,0,.25); }
  .print-confirm-box p { margin: 0 0 16px; font-weight: 600; }
  .print-confirm-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; }
  /* The watermark seal stays behind the text: the certificate is its own stacking layer. */
  .certificate-edit-preview, .certificate-print-document { isolation: isolate; }
  @media print {
    .locked-field { background: none; }
    .certificate-edit-preview { border: 0; box-shadow: none; padding: 0; min-height: 0; }
    /* Nothing may sit over the certificate on paper (dialogs, their dark backdrop, messages). */
    .modal, .modal-backdrop, .print-confirm, .flash-toast { display: none !important; }
    body.modal-open { overflow: visible !important; padding-right: 0 !important; }
    /* Full-strength print: no fading, no filters; text without its own colour prints pure black. */
    .certificate-print-document { color: #000 !important; background: transparent !important; }
    .certificate-print-document, .certificate-print-document *:not(.docx-watermark):not(.docx-watermark *):not(.docx-picture) {
      opacity: 1 !important; filter: none !important; text-shadow: none !important; mix-blend-mode: normal !important;
      -webkit-print-color-adjust: exact; print-color-adjust: exact;
    }
    .certificate-print-preview-wrap, .certificate-print-stage { background: transparent !important; opacity: 1 !important; filter: none !important; }
    /* A Word page prints at its own size and margins (set in @page just before printing). */
    .certificate-print-document.docx-paper:has(> .docx-page) { padding: 0 !important; min-height: 0 !important; border: 0 !important; width: auto !important; max-width: none !important; box-shadow: none !important; }
    .certificate-print-preview-wrap:has(.docx-page) { padding: 0 !important; }
    .docx-page { outline: none !important; box-shadow: none !important; margin: 0 !important; min-height: calc(var(--page-h) - 2px) !important; }
    html, body, .app, .content, main { margin: 0 !important; padding: 0 !important; }
  }
</style>
<script>
(() => {
  const certificateId = <?= $id ?>;
  const issued = <?= $issued ? 'true' : 'false' ?>;
  const printCount = <?= $printCount ?>;
  const editor = document.getElementById('certificate-editor');
  const printButton = document.getElementById('print-button');
  const printPreview = document.getElementById('certificate-print-preview');
  const finalizeForm = document.getElementById('template-finalize-form');
  const printForm = document.getElementById('print-log-form');
  const confirmBox = document.getElementById('print-confirm');
  const confirmText = document.getElementById('print-confirm-text');
  const confirmYes = document.getElementById('print-confirm-yes');
  const confirmNo = document.getElementById('print-confirm-no');
  const confirmClose = document.getElementById('print-confirm-close');
  let printWasRequested = false;
  let reprintReason = '';

  // Changing the template or signer reloads the certificate (edits are discarded)
  const choiceForm = document.getElementById('template-choice-form');
  if (choiceForm) {
    choiceForm.querySelectorAll('select').forEach(select => {
      const previous = select.value;
      select.addEventListener('change', () => {
        if (editor && editor.dataset.edited === 'true' && !confirm('This reloads the certificate and discards your edits. Continue?')) {
          select.value = previous;
          return;
        }
        choiceForm.submit();
      });
    });
  }

  // Formatting toolbar
  const toolbar = document.getElementById('certificate-editor-toolbar');
  if (!issued && toolbar && editor) {
    let savedRange = null;
    const remember = () => {
      const sel = window.getSelection();
      if (sel && sel.rangeCount && editor.contains(sel.anchorNode)) savedRange = sel.getRangeAt(0).cloneRange();
    };
    const restore = () => {
      editor.focus();
      if (savedRange && editor.contains(savedRange.commonAncestorContainer)) {
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(savedRange);
      }
    };
    const unwrapFont = (attr, apply) => editor.querySelectorAll('font[' + attr + ']').forEach(font => {
      const span = document.createElement('span');
      apply(span, font.getAttribute(attr));
      while (font.firstChild) span.append(font.firstChild);
      font.replaceWith(span);
    });
    toolbar.addEventListener('mousedown', ev => { if (ev.target.closest('button[data-command]')) ev.preventDefault(); });
    toolbar.querySelectorAll('[data-command]').forEach(button => button.addEventListener('click', () => {
      restore();
      document.execCommand(button.dataset.command, false, null);
      editor.dataset.edited = 'true';
      remember();
    }));
    const family = document.getElementById('editor-font-family');
    const size = document.getElementById('editor-font-size');
    [family, size].forEach(s => s && s.addEventListener('mousedown', remember));
    if (family) family.addEventListener('change', ev => {
      restore();
      document.execCommand('fontName', false, ev.target.value);
      unwrapFont('face', (span, v) => { span.style.fontFamily = v; });
      editor.dataset.edited = 'true';
    });
    if (size) size.addEventListener('change', ev => {
      restore();
      document.execCommand('fontSize', false, ev.target.value);
      const points = { 2: 10, 3: 12, 4: 14, 5: 18, 6: 24, 7: 32 };
      unwrapFont('size', (span, v) => { span.style.fontSize = (points[v] || 12) + 'pt'; });
      editor.dataset.edited = 'true';
    });
    editor.addEventListener('input', () => { editor.dataset.edited = 'true'; remember(); });
    editor.addEventListener('mouseup', remember);
    editor.addEventListener('keyup', remember);
    // Block typing or deleting across a locked field
    editor.addEventListener('beforeinput', ev => {
      const ranges = ev.getTargetRanges ? ev.getTargetRanges() : [];
      const touchesLocked = ranges.some(r => {
        const range = document.createRange();
        range.setStart(r.startContainer, r.startOffset);
        range.setEnd(r.endContainer, r.endOffset);
        return Array.from(editor.querySelectorAll('.locked-field, .docx-picture, .docx-watermark')).some(span => range.intersectsNode(span) && !range.collapsed);
      });
      if (touchesLocked) ev.preventDefault();
    });
    // Pictures from the template cannot be dragged, dropped, resized, cropped or replaced.
    editor.addEventListener('dragstart', ev => { if (ev.target.closest && ev.target.closest('.docx-picture')) ev.preventDefault(); });
    try { document.execCommand('enableObjectResizing', false, 'false'); } catch (e) { /* not every browser has resize handles */ }
    try { document.execCommand('enableInlineTableEditing', false, 'false'); } catch (e) { /* idem */ }
    ['mousedown', 'pointerdown', 'dblclick', 'contextmenu'].forEach(type => editor.addEventListener(type, ev => {
      if (ev.target.closest && ev.target.closest('.docx-picture')) ev.preventDefault();
    }));
    // A picture changed on screen anyway (a resize handle or the developer tools) is put back as it came from the
    // template. The print is checked again on the server, so a change that is not put back is refused there.
    const pictureAttrs = new Map();
    editor.querySelectorAll('[data-pic]').forEach(pic => {
      pictureAttrs.set(pic, Array.from(pic.attributes).map(a => [a.name, a.value]));
    });
    const pictureWatch = new MutationObserver(records => {
      const changed = new Set(records.map(r => r.target).filter(t => pictureAttrs.has(t)));
      changed.forEach(pic => {
        const want = pictureAttrs.get(pic);
        const same = pic.attributes.length === want.length && want.every(([name, value]) => pic.getAttribute(name) === value);
        if (same) return;
        Array.from(pic.attributes).forEach(a => pic.removeAttribute(a.name));
        want.forEach(([name, value]) => pic.setAttribute(name, value));
      });
      pictureWatch.takeRecords();   // the changes made here to put the pictures back are not changes to undo
    });
    pictureWatch.observe(editor, { attributes: true, subtree: true });
    editor.addEventListener('drop', ev => ev.preventDefault());
    editor.addEventListener('paste', ev => {
      if (!ev.clipboardData) return;
      ev.preventDefault();
      document.execCommand('insertText', false, ev.clipboardData.getData('text/plain'));
    });
  }

  function showConfirm(message, mode) {
    confirmText.textContent = message;
    confirmYes.hidden = confirmNo.hidden = mode !== 'ask';
    confirmClose.hidden = mode === 'ask';
    confirmBox.hidden = false;
  }

  async function post(url, form, extra) {
    const data = new FormData(form);
    Object.entries(extra || {}).forEach(([k, v]) => data.set(k, v));
    const response = await fetch(url, { method: 'POST', body: new URLSearchParams(data), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    let result = {};
    try { result = await response.json(); } catch (e) { result = { error: 'Unexpected answer from the server.' }; }
    return { ok: response.ok && result.ok, result };
  }

  // Paper size and margins: those of the Word file when the certificate is a Word page.
  function setPageSize(doc) {
    const page = doc.querySelector('.docx-page');
    const rule = document.getElementById('certificate-page-settings');
    if (!rule) return;
    rule.textContent = page && page.dataset.pageW && page.dataset.pageH
      ? '@page { size: ' + page.dataset.pageW + 'in ' + page.dataset.pageH + 'in; margin: 0; }'
      : '@page { size: A4 portrait; margin: 0.5in; }';
  }

  // The page printed is the HTML the server built and checked (never the editor itself), so a change made
  // in the browser's developer tools is not printed. The REPRINT mark is added by the server.
  function openPrint(html) {
    const doc = document.createElement('div');
    doc.className = editor.className;
    doc.classList.add('certificate-print-document');
    doc.innerHTML = html;
    setPageSize(doc);
    printPreview.replaceChildren(doc);
    printWasRequested = true;
    // A confirm dialog that is still fading out would lie over the page and make the print faint:
    // remove it (and its backdrop) first, then print on the next frames.
    document.querySelectorAll('.modal.show').forEach(m => { const i = window.bootstrap && bootstrap.Modal.getInstance(m); if (i) i.hide(); });
    document.querySelectorAll('.modal-backdrop').forEach(b => b.remove());
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
    requestAnimationFrame(() => requestAnimationFrame(() => window.print()));
  }

  if (printButton && editor) {
    printButton.addEventListener('click', async () => {
      if (issued) {
        const isReprint = printCount > 0;
        if (isReprint) {
          const reason = window.BrgyConfirm
            ? await BrgyConfirm.ask({ title: 'Reprint this certificate?', ok: 'Reprint',
                text: 'The copy is marked “REPRINT” and keeps the same control number. The reason is written to the audit log.',
                input: { label: 'Reason for reprinting' } })
            : prompt('Reason for reprinting this certificate (written to the audit log):');
          reprintReason = (reason || '').trim();
          if (!reprintReason) return;
        }
        printButton.disabled = true;
        try {
          const copy = await post('template.php?id=' + certificateId, finalizeForm, { action: 'print_copy' });
          if (!copy.ok) { showConfirm(copy.result.error || 'Could not prepare the print page.', 'done'); return; }
          openPrint(copy.result.html);
        } catch (e) {
          showConfirm('Could not prepare the print page. Try again.', 'done');
        } finally {
          printButton.disabled = false;
        }
        return;
      }
      printButton.disabled = true;
      try {
        const check = await post('template.php?id=' + certificateId, finalizeForm, { action: 'prepare_print', certificate_html: editor.innerHTML });
        if (!check.ok) { showConfirm(check.result.error || 'Could not prepare the certificate.', 'done'); return; }
        if (window.BrgyConfirm && await BrgyConfirm.ask({ title: 'Ready to print?', ok: 'Print',
            text: 'Check the name, purpose and other details once more. After a successful print, the certificate is saved as Issued and can no longer be edited. A later copy is a reprint and needs a reason.' }) === null) { return; }
        openPrint(check.result.html);
      } catch (e) {
        showConfirm('Could not prepare the print page. Try again.', 'done');
      } finally {
        printButton.disabled = false;
      }
    });
  }

  window.addEventListener('afterprint', () => {
    if (!printWasRequested) return;
    printWasRequested = false;
    showConfirm('Did the certificate print successfully?', 'ask');
  });
  confirmNo.addEventListener('click', () => showConfirm('Nothing was saved as printed. Press Print again when you are ready.', 'done'));
  confirmClose.addEventListener('click', () => {
    confirmBox.hidden = true;
    if (confirmBox.dataset.reload === '1') window.location.reload();
  });
  confirmYes.addEventListener('click', async () => {
    confirmYes.disabled = confirmNo.disabled = true;
    try {
      if (!issued) {
        const saved = await post('template.php?id=' + certificateId, finalizeForm, { action: 'finalize_template' });
        if (!saved.ok) { showConfirm(saved.result.error || 'Could not save the certificate.', 'done'); return; }
      }
      const logged = await post('print.php', printForm, { reason: reprintReason });
      confirmBox.dataset.reload = '1';
      showConfirm(logged.ok
        ? (logged.result.reprint ? 'Reprint saved (print no. ' + logged.result.print_no + ').' : 'Saved as issued. Printed on ' + logged.result.printed_at + '.')
        : (logged.result.error || 'The certificate was saved, but the print could not be recorded.'), 'done');
    } catch (e) {
      showConfirm('Could not save. Try again.', 'ask');
    } finally {
      confirmYes.disabled = confirmNo.disabled = false;
    }
  });
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
