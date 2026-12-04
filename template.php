
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificate_document.php';
require_secretary();

$id = filter_var($_GET['id'] ?? $_POST['id'] ?? '', FILTER_VALIDATE_INT);
$id = $id === false ? 0 : (int)$id;

$certificateStmt = $pdo->prepare(
    'SELECT c.*, c.id AS cid, c.purpose AS cpurpose, r.*,
            t.template_name, t.file_name AS template_file_name
     FROM certificates c
     JOIN residents r ON r.id = c.resident_id
     LEFT JOIN certificate_templates t ON t.id = c.template_id
     WHERE c.id = ?'
);

$certificateStmt->execute([$id]);
$certificate = $certificateStmt->fetch();

if (!$certificate) {
    http_response_code(404);
    exit('Request not found.');
}

$isTypeDraft = $certificate['cert_type'] === '';
$storedType = (string)$certificate['cert_type'];

if (
    $certificate['status'] !== 'Issued'
    && !$isTypeDraft
    && empty($certificate['receipt_no'])
) {
    redirect('receipt.php?id=' . $id);
}

/* =========================================================
   POST: FINALIZE CERTIFICATE TEMPLATE
========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    $action = $_POST['action'] ?? '';
    $typeValue = $_POST['cert_type'] ?? '';
    $selectedType = is_string($typeValue) ? $typeValue : '';

    $templateValue = $_POST['template_id'] ?? '';
    $templateIdInput = $templateValue === ''
        ? null
        : filter_var($templateValue, FILTER_VALIDATE_INT);

    $respond = static function (int $status, array $data): void {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');

        echo json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT
        );

        exit;
    };

    $isCheck = $action === 'check_template';

    if (!in_array($action, ['finalize_template', 'check_template'], true)) {
        $respond(400, [
            'ok' => false,
            'error' => 'Invalid template action.'
        ]);
    }

    if (!isset(CERT_TYPES[$selectedType])) {
        $respond(422, [
            'ok' => false,
            'error' => 'Choose a valid certificate type.'
        ]);
    }

    if (!$isTypeDraft && $selectedType !== $storedType) {
        $respond(422, [
            'ok' => false,
            'error' => 'The certificate type on this issued certificate cannot be changed.'
        ]);
    }

    $template = null;

    if ($templateIdInput !== null) {
        if ($templateIdInput === false || $templateIdInput < 1) {
            $respond(422, [
                'ok' => false,
                'error' => 'Choose a valid template.'
            ]);
        }

        $templateStmt = $pdo->prepare(
            'SELECT id, template_name
             FROM certificate_templates
             WHERE id = ? AND cert_type = ?'
        );

        $templateStmt->execute([
            (int)$templateIdInput,
            $selectedType
        ]);

        $template = $templateStmt->fetch();

        if (!$template) {
            $respond(422, [
                'ok' => false,
                'error' => 'Choose a template that matches the certificate type.'
            ]);
        }
    }

    if ($isTypeDraft) {
        $fee = (float)$certificate['fee'];
        $receiptNumber = (string)($certificate['receipt_no'] ?? '');

        if ($selectedType === 'Certificate of Indigency') {
            if (
                $fee !== 0.0
                || $receiptNumber !== ''
                || !empty($certificate['receipt_type'])
            ) {
                $respond(422, [
                    'ok' => false,
                    'error' => 'Indigency certificates are free. Go back to the receipt step and choose Free — no receipt.',
                    'receipt_url' => 'receipt.php?id=' . $id,
                ]);
            }
        } else {
            $expectedFee = $certificate['has_pending_case']
                ? PENDING_CASE_CERTIFICATE_FEE
                : 100;

            if (
                $fee !== (float)$expectedFee
                || $receiptNumber === ''
                || !in_array(
                    $certificate['receipt_type'],
                    ['OR', 'Cash ticket'],
                    true
                )
            ) {
                $respond(422, [
                    'ok' => false,
                    'error' => 'The receipt amount does not match this request. Return to the receipt step and record the correct fee and receipt.',
                    'receipt_url' => 'receipt.php?id=' . $id,
                ]);
            }
        }

        if ($isCheck) {
            $respond(200, ['ok' => true]);
        }

        $pdo->prepare(
            'UPDATE certificates
             SET cert_type = ?, template_id = ?, status = "Issued", issued_at = ?
             WHERE id = ?'
        )->execute([
            $selectedType,
            $template ? (int)$template['id'] : null,
            now(),
            $id
        ]);

        audit(
            $pdo,
            'Certificate issued',
            ref_no($id) . ' · ' . $selectedType
            . ($template
                ? ' · ' . $template['template_name']
                : ' · Standard template')
        );
    } else {
        if ($isCheck) {
            $respond(200, ['ok' => true]);
        }

        $pdo->prepare(
            'UPDATE certificates
             SET template_id = ?
             WHERE id = ?'
        )->execute([
            $template ? (int)$template['id'] : null,
            $id
        ]);

        audit(
            $pdo,
            'Certificate template selected',
            ref_no($id) . ' · '
            . ($template
                ? $template['template_name']
                : 'Standard template')
        );
    }

    $respond(200, ['ok' => true]);
}

/* =========================================================
   GET: TEMPLATE SELECTION
========================================================= */

$requestedType = $_GET['cert_type'] ?? '';

$selectedType = $isTypeDraft
    ? (
        is_string($requestedType)
        && isset(CERT_TYPES[$requestedType])
            ? $requestedType
            : ''
    )
    : $storedType;

$requestedTemplateId = $_GET['template_id'] ?? null;

$selectedTemplateId = is_string($requestedTemplateId)
    && $requestedTemplateId !== ''
        ? $requestedTemplateId
        : (
            !$isTypeDraft && !empty($certificate['template_id'])
                ? (string)$certificate['template_id']
                : ''
        );

$templateOptions = [];

if ($selectedType !== '') {
    $optionStmt = $pdo->prepare(
        'SELECT id, template_name
         FROM certificate_templates
         WHERE cert_type = ?
         ORDER BY template_name'
    );

    $optionStmt->execute([$selectedType]);
    $templateOptions = $optionStmt->fetchAll();
}

$templateOptionIds = array_map(
    static function (array $template): string {
        return (string)$template['id'];
    },
    $templateOptions
);

if (
    $selectedTemplateId !== ''
    && !in_array($selectedTemplateId, $templateOptionIds, true)
) {
    $selectedTemplateId = '';
}

/* =========================================================
   CERTIFICATE PREVIEW
========================================================= */

$previewHtml = '';
$previewClass = 'paper standard-certificate';
$previewError = '';

if ($selectedType !== '') {
    $previewCertificate = $certificate;
    $previewCertificate['cert_type'] = $selectedType;

    if ($selectedTemplateId !== '') {
        $templateNameStmt = $pdo->prepare(
            'SELECT template_name, file_name
             FROM certificate_templates
             WHERE id = ? AND cert_type = ?'
        );

        $templateNameStmt->execute([
            (int)$selectedTemplateId,
            $selectedType
        ]);

        $selectedTemplate = $templateNameStmt->fetch();

        if ($selectedTemplate) {
            try {
                $previewHtml = certificate_uploaded_document_html(
                    $pdo,
                    $previewCertificate,
                    (string)$selectedTemplate['file_name']
                );

                $previewClass = 'paper docx-paper';
            } catch (RuntimeException $exception) {
                error_log(
                    'Certificate template preview failed: '
                    . $exception->getMessage()
                );

                $previewError = 'This template could not be previewed. Ask an Admin to upload it again.';
            }
        }
    } else {
        $previewHtml = certificate_standard_document_html(
            $pdo,
            $previewCertificate
        );
    }
}

/* =========================================================
   TEMPLATE DATA FOR JAVASCRIPT
========================================================= */

$templateMap = [];

$allTemplateRows = $pdo->query(
    'SELECT id, template_name, cert_type
     FROM certificate_templates
     ORDER BY template_name'
)->fetchAll();

foreach ($allTemplateRows as $templateRow) {
    $templateMap[$templateRow['cert_type']][] = [
        'id' => (int)$templateRow['id'],
        'name' => (string)$templateRow['template_name'],
    ];
}

$page_title = 'Template and edit';
$page_sub = 'Daily work';
$active = 'issue';

include __DIR__ . '/includes/layout_top.php';
?>

<!-- =====================================================
     PROGRESS
===================================================== -->

<ol class="certificate-progress list-unstyled d-flex gap-2 mb-0 small fw-semibold no-print"
    id="certificate-progress">

    <li class="is-done">1 Request and blotter check</li>

    <li class="is-done">2 Receipt</li>

    <li class="is-current" data-step="3">
        3 Template, edit and print
    </li>

</ol>

<!-- =====================================================
     REQUEST SUMMARY
===================================================== -->

<div class="certificate-request-summary no-print">

    <span>Request for</span>

    <strong><?= e(full_name($certificate)) ?></strong>

    <span>·</span>

    <span><?= e($certificate['purok']) ?></span>

    <span>·</span>

    <span>
        Purpose: <?= e($certificate['cpurpose']) ?>
    </span>

    <span>·</span>

    <span>
        Fee:
        <?= $certificate['fee'] > 0
            ? peso($certificate['fee'])
            : 'Free' ?>
    </span>

</div>

<!-- =====================================================
     CERTIFICATE TEMPLATE STAGE
===================================================== -->

<section class="certificate-stage" id="template-stage">

    <!-- =================================================
         1. CERTIFICATE SELECTION CARD
    ================================================== -->

    <div class="card-box certificate-template-controls certificate-sticky"
         id="certificate-selection-card">

        <!-- CERTIFICATE TYPE + TEMPLATE + LOAD PREVIEW -->

        <div class="certificate-template-fields">
            <?php if ($isTypeDraft): ?>
                <div>
                    <label class="form-label"
                           for="certificate-type-choice">

                        Certificate type

                    </label>

                    <select class="form-select"
                            id="certificate-type-choice"
                            name="cert_type"
                            form="template-choice-form"
                            required>

                        <option value="">
                            Choose a certificate type
                        </option>

                        <?php foreach (CERT_TYPES as $type => $typeFee): ?>

                            <option value="<?= e($type) ?>"
                                <?= $selectedType === $type
                                    ? 'selected'
                                    : '' ?>>

                                <?= e($type) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </div>

            <?php else: ?>

                <div>

                    <span class="form-label d-block">
                        Certificate type
                    </span>

                    <div class="form-control certificate-fixed-value">
                        <?= e($selectedType) ?>
                    </div>

                </div>

            <?php endif; ?>

            <!-- TEMPLATE -->

            <div>

                <label class="form-label"
                       for="template-choice">

                    Template (from Settings)

                </label>

                <select class="form-select"
                        id="template-choice"
                        name="template_id"
                        form="template-choice-form"
                        <?= $selectedType === ''
                            ? 'disabled'
                            : '' ?>>

                    <option value="">

                        Standard
                        <?= $selectedType !== ''
                            ? e($selectedType)
                            : 'certificate' ?>

                        (default)

                    </option>

                    <?php foreach ($templateOptions as $template): ?>

                        <option value="<?= (int)$template['id'] ?>"
                            <?= $selectedTemplateId === (string)$template['id']
                                ? 'selected'
                                : '' ?>>

                            <?= e($template['template_name']) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </div>

            <!-- LOAD PREVIEW -->

            <div class="certificate-template-load">

                <form method="get"
                      id="template-choice-form">

                    <input type="hidden"
                           name="id"
                           value="<?= $id ?>">

                    <button class="btn btn-outline-teal"
                            type="submit"
                            id="load-preview-button"
                            <?= $selectedType === ''
                                ? 'disabled'
                                : '' ?>>

                        Load preview

                    </button>

                </form>

            </div>

        </div>

        <!-- =================================================
             RECEIPT VALIDATION WARNINGS
        ================================================== -->

        <?php if (
            $isTypeDraft
            && $selectedType !== ''
            && $certificate['fee'] == 0
            && $selectedType !== 'Certificate of Indigency'
        ): ?>

            <div class="alert alert-warning small mb-2">

                A free receipt choice only matches Certificate
                of Indigency. Return to the receipt step to
                record a paid certificate before continuing.

            </div>

        <?php elseif (
            $isTypeDraft
            && $selectedType === 'Certificate of Indigency'
            && $certificate['fee'] > 0
        ): ?>

            <div class="alert alert-warning small mb-2">

                Indigency is free. The paid receipt cannot be
                used for this certificate; return to the receipt
                step to correct it.

            </div>

        <?php elseif (
            $isTypeDraft
            && $certificate['fee'] > 0
            && $certificate['has_pending_case']
            && (float)$certificate['fee']
                !== (float)PENDING_CASE_CERTIFICATE_FEE
        ): ?>

            <div class="alert alert-warning small mb-2">

                A paid certificate with a pending case must use
                the <?= peso(PENDING_CASE_CERTIFICATE_FEE) ?> fee.
                Return to the receipt step to correct it.

            </div>

        <?php elseif (
            $isTypeDraft
            && $certificate['fee'] > 0
            && !$certificate['has_pending_case']
            && (float)$certificate['fee'] !== 100.0
        ): ?>

            <div class="alert alert-warning small mb-2">

                A paid certificate without a pending case
                must use <?= peso(100) ?>.
                Return to the receipt step to correct it.

            </div>

        <?php endif; ?>

        <!-- TEMPLATE ERROR -->

        <?php if ($previewError !== ''): ?>

            <div class="alert alert-warning small mb-2">
                <?= e($previewError) ?>
            </div>

        <?php endif; ?>

        <!-- =================================================
             2. EDITING TOOLBAR
             BACK + PRINT AT THE FAR RIGHT
        ================================================== -->

        <?php if ($previewHtml !== ''): ?>

            <div class="certificate-editor-toolbar no-print"
                 id="certificate-editor-toolbar"
                 role="toolbar"
                 aria-label="Certificate text formatting">

                <!-- EDITING TOOLS -->

                <div class="certificate-toolbar-formatting">

                    <select class="form-select"
                            id="editor-font-family"
                            aria-label="Font family">

                        <option value="Times New Roman">
                            Times New Roman
                        </option>

                        <option value="Arial">
                            Arial
                        </option>

                        <option value="Calibri">
                            Calibri
                        </option>

                        <option value="Georgia">
                            Georgia
                        </option>

                    </select>

                    <select class="form-select"
                            id="editor-font-size"
                            aria-label="Font size">

                        <option value="2">10 pt</option>

                        <option value="3" selected>12 pt</option>

                        <option value="4">14 pt</option>

                        <option value="5">18 pt</option>

                        <option value="6">24 pt</option>

                        <option value="7">32 pt</option>

                    </select>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="bold"
                            aria-label="Bold">

                        <b>B</b>

                    </button>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="italic"
                            aria-label="Italic">

                        <i>I</i>

                    </button>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="underline"
                            aria-label="Underline">

                        <u>U</u>

                    </button>

                    <span class="certificate-toolbar-divider"></span>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="justifyLeft"
                            aria-label="Align left">

                        Left

                    </button>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="justifyCenter"
                            aria-label="Align center">

                        Center

                    </button>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="justifyRight"
                            aria-label="Align right">

                        Right

                    </button>

                    <button type="button"
                            class="btn btn-outline-teal"
                            data-command="justifyFull"
                            aria-label="Justify">

                        Justify

                    </button>

                </div>

                <!-- =================================================
                     BACK + PRINT
                     SAME ROW / FAR RIGHT
                ================================================== -->

                <div class="certificate-editor-actions no-print">

                    <a class="btn btn-outline-teal certificate-icon-btn"
                       href="receipt.php?id=<?= $id ?>"
                       title="Back to receipt"
                       aria-label="Back to receipt">

                        <svg width="16"
                             height="16"
                             viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="2"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">

                            <path d="M9 14 4 9l5-5"/>
                            <path d="M4 9h10a6 6 0 0 1 0 12h-3"/>

                        </svg>

                        <span>Back</span>

                    </a>

                    <button class="btn btn-teal certificate-icon-btn"
                            type="button"
                            id="continue-to-print"
                            title="Print certificate"
                            aria-label="Print certificate"
                            <?= $previewError
                                ? 'disabled'
                                : '' ?>>

                        <svg width="16"
                             height="16"
                             viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="2"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">

                            <path d="M6 9V3h12v6"/>

                            <rect x="6" y="14" width="12" height="7"/>

                            <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/>

                        </svg>

                        <span>Print</span>

                    </button>

                </div>

            </div>

            <!-- =================================================
                 HIDDEN PRINT SETTINGS
                 KEEP THESE IDS FOR EXISTING JAVASCRIPT
            ================================================== -->

            <div class="d-none" aria-hidden="true">

                <select id="paper-size">
                    <option value="A4" selected>A4</option>
                </select>

                <select id="paper-orientation">
                    <option value="portrait" selected>Portrait</option>
                </select>

                <select id="paper-margins">
                    <option value="0.5in" selected>
                        Normal margins
                    </option>
                </select>

                <span id="last-printed">
                    <?= !empty($certificate['printed_at'])
                        ? 'Last printed: '
                            . e(date(
                                'M j, Y g:i A',
                                strtotime($certificate['printed_at'])
                            ))
                        : '' ?>
                </span>

            </div>

        <?php endif; ?>

    </div>

    <!-- =================================================
         3. CERTIFICATE PREVIEW
         OUTSIDE THE CARD / INDEPENDENT SCROLL
    ================================================== -->

    <?php if ($previewHtml !== ''): ?>

        <div class="certificate-preview-scroll">

            <div id="certificate-editor"
                 class="certificate-edit-preview <?= e($previewClass) ?>"
                 contenteditable="true"
                 spellcheck="false"
                 data-edited="false">

                <?= $previewHtml ?>

            </div>

        </div>

    <?php endif; ?>

</section>

<!-- =====================================================
     PRINT STAGE
===================================================== -->

<section class="certificate-print-stage"
         id="print-stage"
         hidden>

    <div class="certificate-print-preview-wrap">

        <div class="certificate-print-preview"
             id="certificate-print-preview">
        </div>

    </div>

</section>

<!-- =====================================================
     PRINT CONFIRMATION
===================================================== -->

<div id="print-confirm"
     class="print-confirm no-print"
     role="dialog"
     aria-modal="true"
     aria-labelledby="print-confirm-text"
     hidden>

    <div class="print-confirm-box">

        <p id="print-confirm-text">
            Did the certificate print successfully?
        </p>

        <div class="print-confirm-actions">

            <button type="button"
                    class="btn btn-outline-teal"
                    id="print-confirm-no">
                No, it did not print
            </button>

            <button type="button"
                    class="btn btn-teal"
                    id="print-confirm-yes">
                Yes, it printed
            </button>

            <button type="button"
                    class="btn btn-teal"
                    id="print-confirm-close"
                    hidden>
                Close
            </button>

        </div>

    </div>

</div>

<style>
    .print-confirm {
        position: fixed;
        inset: 0;
        z-index: 2000;
        display: flex;
        align-items: center;
        justify-content: center;
        background: rgba(0, 0, 0, 0.45);
    }

    .print-confirm[hidden],
    .print-confirm-actions [hidden] {
        display: none !important;
    }

    .print-confirm-box {
        width: min(92vw, 420px);
        padding: 22px;
        border-radius: 14px;
        background: #ffffff;
        box-shadow: 0 12px 40px rgba(0, 0, 0, 0.25);
    }

    .print-confirm-box p {
        margin: 0 0 16px;
        font-weight: 600;
    }

    .print-confirm-actions {
        display: flex;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 8px;
    }
</style>

<!-- =====================================================
     FINALIZE TEMPLATE FORM
===================================================== -->

<form id="template-finalize-form" class="d-none">

    <?= csrf_field() ?>

    <input type="hidden"
           name="id"
           value="<?= $id ?>">

    <input type="hidden"
           name="action"
           value="finalize_template">

    <input type="hidden"
           name="cert_type"
           id="final-cert-type"
           value="<?= e($selectedType) ?>">

    <input type="hidden"
           name="template_id"
           id="final-template-id"
           value="<?= e($selectedTemplateId) ?>">

</form>

<!-- =====================================================
     PRINT LOG FORM
===================================================== -->

<form id="print-log-form" class="d-none">

    <?= csrf_field() ?>

    <input type="hidden"
           name="id"
           value="<?= $id ?>">

    <input type="hidden"
           name="action"
           value="record_print">

</form>

<!-- =====================================================
     PRINT PAGE SETTINGS
===================================================== -->

<style id="certificate-page-settings">
    @page {
        size: A4 portrait;
        margin: 0.5in;
    }
</style>

<!-- =====================================================
     TOOLBAR + PREVIEW LAYOUT
===================================================== -->

<style>
    /* Toolbar row */

    #certificate-editor-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: nowrap;
        gap: 12px;
        width: 100%;
    }

    /* Formatting buttons */

    .certificate-toolbar-formatting {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        min-width: 0;
    }

    .certificate-toolbar-formatting .form-select {
        width: auto;
        min-width: 100px;
    }

    /* Back and Print pushed to the right */

    .certificate-editor-actions {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        margin-left: auto;
        flex-shrink: 0;
    }

    .certificate-editor-actions .btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        white-space: nowrap;
    }

    /* Preview scroll area */

    .certificate-preview-scroll {
        width: 100%;
        height: 75vh;
        max-height: 850px;
        min-height: 400px;
        overflow-y: auto;
        overflow-x: auto;
        padding: 20px;
        background: #e9efed;
        border: 1px solid #d8e3df;
        border-radius: 12px;
        scroll-behavior: smooth;
    }

    /* Certificate page */

    .certificate-edit-preview {
        width: 100%;
        min-width: 0;
        margin: 0 auto;
        outline: none;
    }

    .certificate-edit-preview .docx-paper,
    .certificate-edit-preview .paper {
        position: relative;
        box-sizing: border-box;
        width: 100%;
        max-width: 816px;
        min-height: 1056px;
        margin: 0 auto 24px;
        padding: 48px;
        background: #ffffff;
        border: 1px solid #d5dcd9;
        box-shadow: 0 4px 16px rgba(20, 60, 55, 0.12);
    }

    .certificate-edit-preview .docx-paper:last-child,
    .certificate-edit-preview .paper:last-child {
        margin-bottom: 0;
    }

    .certificate-edit-preview[contenteditable="true"] {
        cursor: text;
    }

    /* Responsive */

    @media (max-width: 1000px) {
        #certificate-editor-toolbar {
            flex-wrap: wrap;
        }

        .certificate-editor-actions {
            margin-left: auto;
        }
    }

    @media (max-width: 768px) {
        #certificate-editor-toolbar {
            align-items: flex-start;
        }

        .certificate-editor-actions {
            width: 100%;
            margin-left: 0;
        }

        .certificate-preview-scroll {
            height: 65vh;
            min-height: 350px;
            padding: 10px;
        }

        .certificate-edit-preview .docx-paper,
        .certificate-edit-preview .paper {
            min-height: auto;
            padding: 24px;
        }
    }
</style>

<!-- =====================================================
     JAVASCRIPT
===================================================== -->

<script>
(() => {

    const certificateId = <?= $id ?>;

    const templatesByType = <?= json_encode(
        $templateMap,
        JSON_HEX_TAG
        | JSON_HEX_APOS
        | JSON_HEX_AMP
        | JSON_HEX_QUOT
    ) ?>;

    const typeSelect = document.getElementById(
        'certificate-type-choice'
    );

    const templateSelect = document.getElementById(
        'template-choice'
    );

    const templateForm = document.getElementById(
        'template-choice-form'
    );

    const editor = document.getElementById(
        'certificate-editor'
    );

    const finalizeButton = document.getElementById(
        'continue-to-print'
    );

    const printPreview = document.getElementById(
        'certificate-print-preview'
    );

    const finalizeForm = document.getElementById(
        'template-finalize-form'
    );

    const printForm = document.getElementById(
        'print-log-form'
    );

    const printPageSettings = document.getElementById(
        'certificate-page-settings'
    );

    let printWasRequested = false;

    let previousTypeValue = typeSelect
        ? typeSelect.value
        : '';

    let previousTemplateValue = templateSelect
        ? templateSelect.value
        : '';

    /* =====================================================
       UPDATE TEMPLATE OPTIONS
    ====================================================== */

    function updateTemplateOptions() {

        if (!typeSelect || !templateSelect) {
            return;
        }

        const typeTemplates =
            templatesByType[typeSelect.value] || [];

        const previousValue = templateSelect.value;

        templateSelect.replaceChildren(
            new Option(
                typeSelect.value
                    ? 'Standard ' + typeSelect.value + ' (default)'
                    : 'Choose a certificate type first',
                ''
            )
        );

        typeTemplates.forEach(template => {
            templateSelect.add(
                new Option(
                    template.name,
                    String(template.id)
                )
            );
        });

        templateSelect.disabled = !typeSelect.value;

        if (
            typeTemplates.some(
                template =>
                    String(template.id) === previousValue
            )
        ) {
            templateSelect.value = previousValue;
        }

        const loadButton = templateForm
            ? templateForm.querySelector(
                'button[type="submit"]'
            )
            : null;

        if (loadButton) {
            loadButton.disabled = !typeSelect.value;
        }

        document.getElementById(
            'final-cert-type'
        ).value = typeSelect.value;

        document.getElementById(
            'final-template-id'
        ).value = templateSelect.value;
    }

    /* =====================================================
       CERTIFICATE TYPE CHANGE
    ====================================================== */

    if (typeSelect) {

        typeSelect.addEventListener('change', () => {

            if (
                editor
                && editor.dataset.edited === 'true'
                && !confirm(
                    'Changing the certificate type will discard your current edits. Continue?'
                )
            ) {
                typeSelect.value = previousTypeValue;
                return;
            }

            previousTypeValue = typeSelect.value;

            updateTemplateOptions();

            if (editor) {
                editor.setAttribute(
                    'data-edited',
                    'false'
                );
            }

            if (
                typeSelect.value
                && templateForm
            ) {
                templateForm.requestSubmit();
            }

        });

    }

    /* =====================================================
       TEMPLATE CHANGE
    ====================================================== */

    if (templateSelect) {

        templateSelect.addEventListener('change', () => {

            if (
                editor
                && editor.dataset.edited === 'true'
                && !confirm(
                    'Loading a different template will discard your current edits. Continue?'
                )
            ) {
                templateSelect.value = previousTemplateValue;
                return;
            }

            previousTemplateValue =
                templateSelect.value;

            document.getElementById(
                'final-template-id'
            ).value = templateSelect.value;

            if (editor) {
                editor.setAttribute(
                    'data-edited',
                    'false'
                );
            }

            if (templateForm) {
                templateForm.requestSubmit();
            }

        });

    }

    /* =====================================================
       LOAD PREVIEW FORM
    ====================================================== */

    if (templateForm) {

        templateForm.addEventListener('submit', event => {

            if (
                editor
                && editor.dataset.edited === 'true'
                && !confirm(
                    'Loading a template will discard your current edits. Continue?'
                )
            ) {
                event.preventDefault();
            }

        });

    }

    /* =====================================================
       TEXT EDITOR TOOLBAR
    ====================================================== */

    const toolbar = document.getElementById(
        'certificate-editor-toolbar'
    );

    if (toolbar && editor) {

        let savedRange = null;

        /* SAVE TEXT SELECTION */

        const rememberSelection = () => {

            const selection = window.getSelection();

            if (
                selection
                && selection.rangeCount
                && editor.contains(
                    selection.anchorNode
                )
            ) {
                savedRange = selection
                    .getRangeAt(0)
                    .cloneRange();
            }

        };

        /* RESTORE TEXT SELECTION */

        const restoreSelection = () => {

            editor.focus();

            if (
                savedRange
                && editor.contains(
                    savedRange.commonAncestorContainer
                )
            ) {

                const selection = window.getSelection();

                if (selection) {
                    selection.removeAllRanges();
                    selection.addRange(savedRange);
                }

            }

        };

        /* PREVENT TOOLBAR FROM LOSING SELECTION */

        toolbar.addEventListener('mousedown', event => {

            if (event.target.closest('button')) {
                event.preventDefault();
            }

        });

        /* FORMATTING BUTTONS */

        toolbar.querySelectorAll('[data-command]')
            .forEach(button => {

                button.addEventListener('click', () => {

                    restoreSelection();

                    document.execCommand(
                        button.dataset.command,
                        false,
                        null
                    );

                    editor.dataset.edited = 'true';

                    rememberSelection();

                });

            });

        /* FONT FAMILY */

        const fontFamily = document.getElementById(
            'editor-font-family'
        );

        fontFamily.addEventListener(
            'mousedown',
            rememberSelection
        );

        fontFamily.addEventListener('change', event => {

            restoreSelection();

            document.execCommand(
                'fontName',
                false,
                event.target.value
            );

            editor.querySelectorAll('font[face]')
                .forEach(font => {

                    const span = document.createElement(
                        'span'
                    );

                    span.style.fontFamily =
                        font.getAttribute('face');

                    while (font.firstChild) {
                        span.append(font.firstChild);
                    }

                    font.replaceWith(span);

                });

            editor.dataset.edited = 'true';

            rememberSelection();

        });

        /* FONT SIZE */

        const fontSize = document.getElementById(
            'editor-font-size'
        );

        fontSize.addEventListener(
            'mousedown',
            rememberSelection
        );

        fontSize.addEventListener('change', event => {

            restoreSelection();

            document.execCommand(
                'fontSize',
                false,
                event.target.value
            );

            const points = {
                '2': 10,
                '3': 12,
                '4': 14,
                '5': 18,
                '6': 24,
                '7': 32
            };

            editor.querySelectorAll('font[size]')
                .forEach(font => {

                    const span = document.createElement(
                        'span'
                    );

                    span.style.fontSize =
                        (points[
                            font.getAttribute('size')
                        ] || 12) + 'pt';

                    while (font.firstChild) {
                        span.append(font.firstChild);
                    }

                    font.replaceWith(span);

                });

            editor.dataset.edited = 'true';

            rememberSelection();

        });

        /* DIRECT EDITING */

        editor.addEventListener('input', () => {

            editor.dataset.edited = 'true';

            rememberSelection();

        });

        editor.addEventListener(
            'mouseup',
            rememberSelection
        );

        editor.addEventListener(
            'keyup',
            rememberSelection
        );

        /* PASTE PLAIN TEXT */

        editor.addEventListener('paste', event => {

            const clipboard = event.clipboardData;

            if (!clipboard) {
                return;
            }

            event.preventDefault();

            document.execCommand(
                'insertText',
                false,
                clipboard.getData('text/plain')
            );

        });

    }

    /* =====================================================
       PRINT PAGE SETTINGS
    ====================================================== */

    function updatePageRule() {

        const size = document.getElementById(
            'paper-size'
        ).value;

        const orientation = document.getElementById(
            'paper-orientation'
        ).value;

        const margin = document.getElementById(
            'paper-margins'
        ).value;

        printPageSettings.textContent =
            '@page { size: '
            + size
            + ' '
            + orientation
            + '; margin: '
            + margin
            + '; }';

    }

    [
        'paper-size',
        'paper-orientation',
        'paper-margins'
    ].forEach(id => {

        document.getElementById(id)
            .addEventListener(
                'change',
                updatePageRule
            );

    });

        /* =====================================================
       PRINT BUTTON
       1) check the certificate (nothing is saved yet)
       2) open the print dialog
       3) ask "Did it print?" - only YES saves it as printed
    ====================================================== */

    const confirmBox = document.getElementById('print-confirm');
    const confirmText = document.getElementById('print-confirm-text');
    const confirmYes = document.getElementById('print-confirm-yes');
    const confirmNo = document.getElementById('print-confirm-no');
    const confirmClose = document.getElementById('print-confirm-close');

    function showConfirm(message, mode) {
        confirmText.textContent = message;
        confirmYes.hidden = mode !== 'ask';
        confirmNo.hidden = mode !== 'ask';
        confirmClose.hidden = mode === 'ask';
        confirmBox.hidden = false;
    }

    async function postForm(url, formElement, action) {
        const data = new FormData(formElement);

        if (action) {
            data.set('action', action);
        }

        const response = await fetch(url, {
            method: 'POST',
            body: new URLSearchParams(data),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });

        const result = await response.json();

        return { ok: response.ok && result.ok, result: result };
    }

    if (finalizeButton) {

        finalizeButton.addEventListener('click', async () => {

            if (
                !editor
                || !document.getElementById('final-cert-type').value
            ) {
                alert('Choose a certificate type and load a preview first.');
                return;
            }

            const selectedType =
                document.getElementById('final-cert-type').value;

            const selectedTemplateId =
                document.getElementById('final-template-id').value;

            if (
                selectedTemplateId
                && !(templatesByType[selectedType] || []).some(
                    template => String(template.id) === selectedTemplateId
                )
            ) {
                alert('Choose a template that matches the certificate type.');
                return;
            }

            finalizeButton.disabled = true;
            finalizeButton.innerHTML = 'Preparing…';

            try {

                /* CHECK ONLY - NOTHING IS SAVED YET */

                const check = await postForm(
                    'template.php?id=' + certificateId,
                    finalizeForm,
                    'check_template'
                );

                if (!check.ok) {

                    const error = document.createElement('div');

                    error.className = 'alert alert-warning small mt-3';
                    error.setAttribute('role', 'alert');
                    error.textContent =
                        check.result.error
                        || 'Could not prepare the certificate.';

                    if (check.result.receipt_url) {

                        const link = document.createElement('a');

                        link.href = check.result.receipt_url;
                        link.textContent = ' Go back to the receipt step.';

                        error.append(link);
                    }

                    document.querySelector(
                        '.certificate-editor-actions'
                    ).before(error);

                    return;
                }

                /* CLONE EDITED CERTIFICATE */

                const printDocument = editor.cloneNode(true);

                printDocument.removeAttribute('id');
                printDocument.removeAttribute('contenteditable');
                printDocument.removeAttribute('spellcheck');
                printDocument.classList.add('certificate-print-document');

                printPreview.replaceChildren(printDocument);

                updatePageRule();

                printWasRequested = true;

                window.print();

            } catch (error) {

                alert(
                    'Could not prepare the print page. Check your connection and try again.'
                );

            } finally {

                finalizeButton.disabled = false;

                finalizeButton.innerHTML =
                    '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6"/><rect x="6" y="14" width="12" height="7"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/></svg><span>Print</span>';
            }
        });
    }

    /* =====================================================
       AFTER THE PRINT DIALOG CLOSES: ASK, THEN SAVE
    ====================================================== */

    window.addEventListener('afterprint', () => {

        if (!printWasRequested) {
            return;
        }

        printWasRequested = false;

        showConfirm('Did the certificate print successfully?', 'ask');
    });

    confirmNo.addEventListener('click', () => {
        showConfirm(
            'Nothing was saved as printed. Press Print again when you are ready.',
            'done'
        );
    });

    confirmClose.addEventListener('click', () => {
        confirmBox.hidden = true;
    });

    confirmYes.addEventListener('click', async () => {

        confirmYes.disabled = true;
        confirmNo.disabled = true;

        try {

            /* 1) SAVE THE CERTIFICATE AS ISSUED */

            const saved = await postForm(
                'template.php?id=' + certificateId,
                finalizeForm,
                'finalize_template'
            );

            if (!saved.ok) {
                showConfirm(
                    saved.result.error || 'Could not save the certificate.',
                    'done'
                );
                return;
            }

            /* 2) SAVE THE PRINT DATE AND TIME */

            const logged = await postForm(
                'print.php?id=' + certificateId,
                printForm,
                null
            );

            if (logged.ok) {

                document.getElementById('last-printed').textContent =
                    'Last printed: ' + logged.result.printed_at;

                showConfirm(
                    'Saved. Printed on ' + logged.result.printed_at + '.',
                    'done'
                );

            } else {

                showConfirm(
                    'The certificate was saved, but the print time could not be recorded. Please contact an Administrator.',
                    'done'
                );
            }

        } catch (error) {

            showConfirm(
                'Could not save. Check your connection and try again.',
                'ask'
            );

        } finally {

            confirmYes.disabled = false;
            confirmNo.disabled = false;
        }
    });
})();
</script>

<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
