<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificate_templates.php';
require_once __DIR__ . '/includes/residents_import.php';
require_admin();

if (($_GET['download'] ?? '') === 'residents_template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="residents-template.csv"');
    echo residents_import_template_csv();
    exit;
}

$sulopBarangays = [
    'Balasinon', 'Buguis', 'Carre', 'Clib', 'Harada Butai', 'Katipunan', 'Kiblagon',
    'Labon', 'Laperas', 'Lapla', 'Litos', 'Luparan', 'McKinley', 'New Cebu',
    'Osmeña', 'Palili', 'Parame', 'Poblacion', 'Roxas', 'Solongvale', 'Tagolilong',
    'Tala-o', 'Talas', 'Tanwalang', 'Waterfal',
];
$municipalities = [
    'Bansalan', 'Hagonoy', 'Kiblawan', 'Magsaysay', 'Malalag',
    'Matanao', 'Padada', 'Santa Cruz', 'Sulop',
];
$barangay = [
    'name' => app_setting($pdo, 'barangay_name', BRGY_NAME),
    'municipality' => app_setting($pdo, 'barangay_municipality', BRGY_MUNI),
    'province' => app_setting($pdo, 'barangay_province', BRGY_PROVINCE),
    'punong_barangay' => app_setting($pdo, 'barangay_punong_barangay', ''),
    'secretary' => app_setting($pdo, 'barangay_secretary', ''),
    'treasurer' => app_setting($pdo, 'barangay_treasurer', ''),
    'signers' => app_setting($pdo, 'signing_officials', ''),
];
$logoFields = [
    'municipality_logo' => ['setting' => 'barangay_municipality_logo', 'label' => 'Left logo (municipality)', 'name' => 'left logo'],
    'barangay_seal'     => ['setting' => 'barangay_seal', 'label' => 'Right logo (barangay)', 'name' => 'right logo'],
    'watermark_seal'    => ['setting' => 'barangay_watermark', 'label' => 'Watermark seal (faint, behind the text)', 'name' => 'watermark seal'],
];
$currentLogos = [];
$logoUrls = [];
foreach ($logoFields as $field => $logo) {
    $currentLogos[$field] = app_setting($pdo, $logo['setting'], '');
    $logoUrls[$field] = '';
    if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $currentLogos[$field])
        && is_file(__DIR__ . '/assets/uploads/barangay-seals/' . $currentLogos[$field])) {
        $logoUrls[$field] = 'assets/uploads/barangay-seals/' . $currentLogos[$field];
    }
}
$residentCount = (int)$pdo->query('SELECT COUNT(*) FROM residents')->fetchColumn();
$importProblems = $_SESSION['resident_import_problems'] ?? [];
unset($_SESSION['resident_import_problems']);
$maxFailedLogins = max(3, min(10, (int)app_setting($pdo, 'max_failed_logins', (string)MAX_FAILED_LOGINS)));
$lockMinutes = max(1, min(60, (int)app_setting($pdo, 'lock_minutes', (string)LOCK_MINUTES)));
$sessionTimeoutOptions = [5, 10, 15, 30, 60];
$failedAttemptOptions = [3, 5, 7, 10];
$lockDurationOptions = [1, 5, 10, 15, 30, 60];
$sessionTimeoutMinutes = (int)app_setting($pdo, 'session_timeout_minutes', '10');
if (!in_array($sessionTimeoutMinutes, $sessionTimeoutOptions, true)) { $sessionTimeoutMinutes = 10; }
if (!in_array($maxFailedLogins, $failedAttemptOptions, true)) { $maxFailedLogins = 5; }
if (!in_array($lockMinutes, $lockDurationOptions, true)) { $lockMinutes = 5; }
$backupTime = app_setting($pdo, 'backup_time', '20:00');
$backupKeep = (int)app_setting($pdo, 'backup_keep_daily', '14');
if ($backupKeep < 1 || $backupKeep > 90) { $backupKeep = 14; }
$backupDrive = app_setting($pdo, 'backup_drive_folder', '');
$backupCloud = app_setting($pdo, 'backup_cloud_account', '');
$lastBackup = app_setting($pdo, 'backup_last_run', '');
$cashTicketPrice = max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
$templateName = '';
$templateCertType = array_key_first(CERT_TYPES);
$error = '';
$errorSection = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $sectionValue = $_POST['section'] ?? '';
    $section = is_string($sectionValue) ? $sectionValue : '';
    $postString = static function (string $key): string {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    };
    $settingsToSave = [];
    $auditDetail = '';
    $pendingLogos = [];
    $newLogoPaths = [];
    $newCertificateTemplate = null;
    $newCertificateTemplatePath = null;
    $deleteCertificateTemplate = null;
    $deleteCertificateTemplatePath = null;
    $auditAction = 'System settings updated';

    if ($section === 'barangay') {
        $barangay = [
            'name' => $postString('barangay_name'),
            'municipality' => $postString('barangay_municipality'),
            'province' => $postString('barangay_province'),
            'punong_barangay' => $postString('barangay_punong_barangay'),
            'secretary' => $postString('barangay_secretary'),
            'treasurer' => $postString('barangay_treasurer'),
            'signers' => trim(str_replace("\r", '', (string)($_POST['signing_officials'] ?? ''))),
        ];
        if (!in_array($barangay['municipality'], $municipalities, true)) {
            $error = 'Choose a municipality from the list.';
        } elseif ($barangay['municipality'] !== 'Sulop') {
            $error = 'Barangay options are currently available for Sulop only. Select Sulop to choose a barangay.';
        } elseif (!in_array($barangay['name'], $sulopBarangays, true)) {
            $error = 'Choose a barangay from the Sulop list.';
        } elseif ($barangay['province'] === '') {
            $error = 'Province is required.';
        } elseif ($barangay['punong_barangay'] === '') {
            $error = 'Punong Barangay is required. Its name is printed on reports.';
        } elseif (strlen($barangay['name']) > 80 || strlen($barangay['municipality']) > 80 || strlen($barangay['province']) > 80
            || strlen($barangay['punong_barangay']) > 100 || strlen($barangay['secretary']) > 100 || strlen($barangay['treasurer']) > 100
            || strlen($barangay['signers']) > 2000) {
            $error = 'One or more barangay information fields exceed their maximum length.';
        } else {
            foreach ($logoFields as $field => $logo) {
                $upload = $_FILES[$field] ?? null;
                if ($upload === null) { continue; }
                if (!is_array($upload)) {
                    $error = 'The ' . $logo['name'] . ' upload is invalid.';
                    break;
                }
                $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($uploadError === UPLOAD_ERR_NO_FILE) { continue; }
                if ($uploadError !== UPLOAD_ERR_OK) {
                    $error = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                        ? 'The ' . $logo['name'] . ' must be no larger than 2 MB.'
                        : 'The ' . $logo['name'] . ' could not be uploaded. Please try again.';
                    break;
                }
                $temporaryPath = $upload['tmp_name'] ?? '';
                $uploadSize = (int)($upload['size'] ?? 0);
                if ($uploadSize < 1 || $uploadSize > 2 * 1024 * 1024) {
                    $error = 'The ' . $logo['name'] . ' must be no larger than 2 MB.';
                    break;
                }
                if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
                    $error = 'The ' . $logo['name'] . ' upload is invalid.';
                    break;
                }
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mime = $finfo->file($temporaryPath);
                $imageInfo = @getimagesize($temporaryPath);
                $extensions = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
                if (!is_string($mime) || !isset($extensions[$mime]) || !$imageInfo || ($imageInfo['mime'] ?? '') !== $mime) {
                    $error = 'Use a valid PNG, JPEG, or WebP image for the ' . $logo['name'] . '.';
                    break;
                }
                if ($imageInfo[0] > 4000 || $imageInfo[1] > 4000 || $imageInfo[0] * $imageInfo[1] > 16000000) {
                    $error = 'The ' . $logo['name'] . ' image dimensions must not exceed 4000 by 4000 pixels.';
                    break;
                }
                $pendingLogos[$field] = ['tmp' => $temporaryPath, 'ext' => $extensions[$mime]];
            }
            if ($error === '') {
                $settingsToSave = [
                    'barangay_name' => $barangay['name'],
                    'barangay_municipality' => $barangay['municipality'],
                    'barangay_province' => $barangay['province'],
                    'barangay_punong_barangay' => $barangay['punong_barangay'],
                    'barangay_secretary' => $barangay['secretary'],
                    'barangay_treasurer' => $barangay['treasurer'],
                    'signing_officials' => $barangay['signers'],
                    'barangay_contact' => '',
                    'barangay_email' => '',
                ];
                $auditDetail = 'Barangay information updated';
            }
        }
    } elseif ($section === 'backups') {
        $backupTime = $postString('backup_time');
        $keepInput = filter_var($_POST['backup_keep_daily'] ?? '', FILTER_VALIDATE_INT);
        $backupMain = $postString('backup_main_folder');
        $backupDrive = $postString('backup_drive_folder');
        $backupCloud = $postString('backup_cloud_account');
        $newPassphrase = (string)($_POST['backup_passphrase'] ?? '');
        if ($newPassphrase !== '' && strlen($newPassphrase) < 12) {
            $error = 'The backup passphrase must have at least 12 characters.';
        } elseif (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $backupTime)) {
            $error = 'Enter a valid daily backup time.';
        } elseif ($keepInput === false || $keepInput < 1 || $keepInput > 90) {
            $error = 'Enter how many days to keep backups (1 to 90).';
        } elseif (strlen($backupMain) > 200) {
            $error = 'The main backup folder name is too long.';
        } elseif ($backupMain !== '' && !is_dir($backupMain) && !@mkdir($backupMain, 0775, true)) {
            $error = 'The main backup folder could not be created. Choose another folder.';
        } elseif ($backupMain !== '' && !is_writable($backupMain)) {
            $error = 'The main backup folder cannot be written to. Choose another folder.';
        } elseif (strlen($backupDrive) > 200 || strlen($backupCloud) > 100) {
            $error = 'The drive folder or cloud account is too long.';
        } elseif ($backupDrive !== '' && !is_dir($backupDrive)) {
            $error = 'The external drive folder was not found. Plug in the drive and check the folder name.';
        } else {
            $backupKeep = (int)$keepInput;
            $settingsToSave = [
                'backup_enabled' => '1',
                'backup_frequency' => 'daily',
                'backup_time' => $backupTime,
                'backup_keep_daily' => (string)$backupKeep,
                'backup_main_folder' => (rtrim($backupMain, '\\/') === rtrim(local_backup_default_directory(), '\\/')) ? '' : $backupMain,
                'backup_drive_folder' => $backupDrive,
                'backup_cloud_account' => $backupCloud,
                'backup_schedule_updated_at' => now(),
            ];
            if ($newPassphrase !== '') {
                $settingsToSave['backup_passphrase'] = $newPassphrase;
            }
            $auditDetail = "Backup settings changed: daily at {$backupTime}, keep {$backupKeep} daily" . ($newPassphrase !== '' ? ', backup passphrase changed' : '');
        }
    } elseif ($section === 'security') {
        $sessionTimeoutInput = filter_var($_POST['session_timeout_minutes'] ?? '', FILTER_VALIDATE_INT);
        $attemptsInput = filter_var($_POST['max_failed_logins'] ?? '', FILTER_VALIDATE_INT);
        $lockInput = filter_var($_POST['lock_minutes'] ?? '', FILTER_VALIDATE_INT);
        if ($sessionTimeoutInput === false || !in_array($sessionTimeoutInput, $sessionTimeoutOptions, true)) {
            $error = 'Choose a valid inactivity timeout.';
        } elseif ($attemptsInput === false || !in_array($attemptsInput, $failedAttemptOptions, true)) {
            $error = 'Choose a valid failed sign-in limit.';
        } elseif ($lockInput === false || !in_array($lockInput, $lockDurationOptions, true)) {
            $error = 'Choose a valid temporary lock duration.';
        } else {
            $sessionTimeoutMinutes = $sessionTimeoutInput;
            $maxFailedLogins = $attemptsInput;
            $lockMinutes = $lockInput;
            $settingsToSave = [
                'session_timeout_minutes' => (string)$sessionTimeoutMinutes,
                'max_failed_logins' => (string)$maxFailedLogins,
                'lock_minutes' => (string)$lockMinutes,
            ];
            $auditDetail = "Session timeout: {$sessionTimeoutMinutes} minutes; lock after {$maxFailedLogins} failed sign-ins for {$lockMinutes} minutes";
        }
    } elseif ($section === 'receipts') {
        $priceInput = filter_var($postString('cash_ticket_price'), FILTER_VALIDATE_INT);
        if ($priceInput === false || $priceInput < 1 || $priceInput > 1000) {
            $error = 'The cash ticket price must be a whole number from 1 to 1000.';
        } else {
            $cashTicketPrice = (int)$priceInput;
            $settingsToSave = ['cash_ticket_price' => (string)$cashTicketPrice];
            $auditDetail = "Cash ticket price changed to {$cashTicketPrice}";
        }
    } elseif ($section === 'fees') {
        $table = [];
        foreach (CERT_TYPE_DEFAULTS as $type => $row) {
            $key = md5($type);
            $regular = filter_var($_POST['fee_regular'][$key] ?? '', FILTER_VALIDATE_FLOAT);
            $pending = filter_var($_POST['fee_pending'][$key] ?? '', FILTER_VALIDATE_FLOAT);
            if ($regular === false || $pending === false || $regular < 0 || $pending < 0 || $regular > 100000 || $pending > 100000) {
                $error = 'Enter a fee from 0 to 100,000 for ' . $type . '.';
                break;
            }
            $table[$type] = ['regular' => round($regular, 2), 'pending' => round($pending, 2),
                             'enabled' => !empty($_POST['fee_enabled'][$key]), 'conduct' => !empty($_POST['fee_conduct'][$key])];
        }
        $ordinance = $postString('fee_ordinance');
        $prefix = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $postString('control_prefix')));
        if ($error === '' && !array_filter($table, static fn($r) => $r['enabled'])) {
            $error = 'Turn on at least one certificate type.';
        } elseif ($error === '' && ($prefix === '' || strlen($prefix) > 8 || mb_strlen($ordinance) > 200)) {
            $error = 'The control-number prefix must be 1 to 8 letters or numbers, and the ordinance at most 200 characters.';
        } elseif ($error === '') {
            $settingsToSave = [
                'fee_table' => json_encode($table),
                'fee_ordinance' => $ordinance,
                'control_prefix' => $prefix,
                'certificate_qr' => !empty($_POST['certificate_qr']) ? '1' : '0',
            ];
            $parts = [];
            foreach ($table as $type => $r) {
                if ($r['enabled']) { $parts[] = $type . ' ' . $r['regular'] . '/' . $r['pending']; }
            }
            $auditAction = 'Fee table updated';
            $auditDetail = mb_substr(($ordinance !== '' ? $ordinance . ' · ' : '') . implode('; ', $parts) . ' · prefix ' . $prefix, 0, 900);
        }
    } elseif ($section === 'retention') {
        $years = filter_var($_POST['retention_years'] ?? '', FILTER_VALIDATE_INT);
        if ($years === false || $years < 1 || $years > 50) {
            $error = 'Enter how many years to keep closed cases (1 to 50).';
        } else {
            $settingsToSave = ['blotter_retention_years' => (string)$years];
            $auditDetail = 'Closed blotter cases are kept ' . $years . ' years';
            if (!empty($_POST['purge'])) {
                $openList = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
                $old = $pdo->prepare("SELECT id FROM blotters WHERE stage NOT IN ($openList) AND incident_date < ?");
                $old->execute([date('Y-m-d', strtotime('-' . $years . ' years'))]);
                $ids = array_map('intval', $old->fetchAll(PDO::FETCH_COLUMN));
                if ($ids) {
                    $pdo->exec('DELETE FROM blotters WHERE id IN (' . implode(',', $ids) . ')');   // parties are removed with the case
                }
                $auditAction = 'Closed blotter cases removed';
                $auditDetail = count($ids) . ' case(s) older than ' . $years . ' years removed: ' . mb_substr(implode(', ', array_map('blotter_case_no', $ids)), 0, 800);
            }
        }
    } elseif ($section === 'residents') {
        $csvUpload = $_FILES['residents_csv'] ?? null;
        $csvError = is_array($csvUpload) ? (int)($csvUpload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        $csvTemporaryPath = is_array($csvUpload) ? ($csvUpload['tmp_name'] ?? '') : '';
        $csvName = is_array($csvUpload) ? (string)($csvUpload['name'] ?? '') : '';
        if ($csvError === UPLOAD_ERR_NO_FILE) {
            $error = 'Choose the residents CSV file first.';
        } elseif ($csvError === UPLOAD_ERR_INI_SIZE || $csvError === UPLOAD_ERR_FORM_SIZE) {
            $error = 'The CSV file is too large (maximum 5 MB).';
        } elseif ($csvError !== UPLOAD_ERR_OK || !is_string($csvTemporaryPath) || !is_uploaded_file($csvTemporaryPath)) {
            $error = 'The CSV file could not be uploaded. Please try again.';
        } elseif ((int)($csvUpload['size'] ?? 0) > RESIDENT_IMPORT_MAX_BYTES) {
            $error = 'The CSV file is too large (maximum 5 MB).';
        } elseif (!preg_match('/\.(?:csv|txt)\z/i', $csvName)) {
            $error = 'Upload the residents list saved as a .csv file.';
        } else {
            $importResult = residents_import_csv($pdo, $csvTemporaryPath, !empty($_POST['update_existing']));
            if ($importResult['error'] !== '') {
                $error = $importResult['error'];
                $importProblems = $importResult['problems'];
            } else {
                $summary = 'Residents imported: ' . $importResult['added'] . ' added';
                if ($importResult['updated'] > 0) { $summary .= ', ' . $importResult['updated'] . ' updated'; }
                if ($importResult['existing'] > 0) { $summary .= ', ' . $importResult['existing'] . ' already in the list'; }
                if ($importResult['possible'] > 0) { $summary .= ', ' . $importResult['possible'] . ' possible matches for the secretary to review'; }
                if ($importResult['invalid'] > 0) { $summary .= ', ' . $importResult['invalid'] . ' skipped'; }
                $summary .= '.';
                audit($pdo, 'Residents imported', mb_substr($summary, 0, 250));
                $_SESSION['resident_import_problems'] = $importResult['problems'];
                flash($summary, $importResult['invalid'] > 0 ? 'warning' : 'success');
                redirect('settings.php#resident-import');
            }
        }
    } elseif ($section === 'templates') {
        $templateAction = $postString('template_action');
        if ($templateAction === 'upload') {
            $templateName = $postString('template_name');
            $templateCertType = $postString('template_cert_type');
            $upload = $_FILES['template_file'] ?? null;
            if ($templateName === '' || strlen($templateName) > 100) {
                $error = 'Enter a template name of 1–100 characters.';
            } elseif (!isset(CERT_TYPES[$templateCertType])) {
                $error = 'Choose a valid certificate type for this template.';
            } elseif (!is_array($upload)) {
                $error = 'Choose a Word .docx template file.';
            } else {
                $uploadError = (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE);
                $temporaryPath = $upload['tmp_name'] ?? '';
                if ($uploadError !== UPLOAD_ERR_OK) {
                    $error = $uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE
                        ? 'The Word template exceeds the server upload limit.'
                        : 'Choose a Word .docx template file.';
                } elseif (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
                    $error = 'The Word template upload is invalid.';
                } elseif (!certificate_template_is_valid_docx($temporaryPath)) {
                    $error = 'Upload a valid, unencrypted Word .docx file (maximum 10 MB).';
                } else {
                    $templateDirectory = certificate_template_directory();
                    if (!is_dir($templateDirectory) && !mkdir($templateDirectory, 0700, true) && !is_dir($templateDirectory)) {
                        $error = 'Could not create the private certificate template folder.';
                    } else {
                        $templateFileName = bin2hex(random_bytes(16)) . '.docx';
                        $newCertificateTemplatePath = certificate_template_path($templateFileName);
                        if (!move_uploaded_file($temporaryPath, $newCertificateTemplatePath)) {
                            $newCertificateTemplatePath = null;
                            $error = 'Could not save the Word template. Please try again.';
                        } elseif (!chmod($newCertificateTemplatePath, 0600)) {
                            unlink($newCertificateTemplatePath);
                            $newCertificateTemplatePath = null;
                            $error = 'Could not secure the uploaded Word template.';
                        } else {
                            $newCertificateTemplate = [
                                'template_name' => $templateName,
                                'cert_type' => $templateCertType,
                                'file_name' => $templateFileName,
                            ];
                            $auditAction = 'Certificate template added';
                            $auditDetail = "{$templateName} ({$templateCertType})";
                        }
                    }
                }
            }
        } elseif ($templateAction === 'set_default' || $templateAction === 'toggle_active') {
            $templateId = (int)filter_var($_POST['template_id'] ?? 0, FILTER_VALIDATE_INT);
            $tst = $pdo->prepare('SELECT * FROM certificate_templates WHERE id = ?');
            $tst->execute([$templateId]);
            $templateRecord = $tst->fetch();
            if (!$templateRecord) {
                $error = 'The certificate template was not found.';
            } elseif ($templateAction === 'set_default') {
                $pdo->prepare('UPDATE certificate_templates SET is_default = (id = ?) WHERE cert_type = ?')->execute([$templateId, $templateRecord['cert_type']]);
                $pdo->prepare('UPDATE certificate_templates SET is_active = 1 WHERE id = ?')->execute([$templateId]);
                $auditAction = 'Default template set';
                $auditDetail = $templateRecord['template_name'] . ' (' . $templateRecord['cert_type'] . ')';
            } else {
                $active = $templateRecord['is_active'] ? 0 : 1;
                $pdo->prepare('UPDATE certificate_templates SET is_active = ?, is_default = IF(? = 0, 0, is_default) WHERE id = ?')->execute([$active, $active, $templateId]);
                $auditAction = $active ? 'Template activated' : 'Template deactivated';
                $auditDetail = $templateRecord['template_name'] . ' (' . $templateRecord['cert_type'] . ')';
            }
        } elseif ($templateAction === 'delete') {
            $templateId = filter_var($_POST['template_id'] ?? '', FILTER_VALIDATE_INT);
            if ($templateId === false || $templateId < 1) {
                $error = 'Choose a valid certificate template.';
            } else {
                $templateStmt = $pdo->prepare('SELECT id, template_name, file_name FROM certificate_templates WHERE id = ?');
                $templateStmt->execute([$templateId]);
                $templateRecord = $templateStmt->fetch();
                if (!$templateRecord) {
                    $error = 'The certificate template was not found.';
                } else {
                    $usageStmt = $pdo->prepare('SELECT COUNT(*) FROM certificates WHERE template_id = ?');
                    $usageStmt->execute([$templateId]);
                    if ((int)$usageStmt->fetchColumn() > 0) {
                        $error = 'This template is already used by a certificate and cannot be deleted.';
                    } else {
                        $deleteCertificateTemplate = $templateRecord;
                        $deleteCertificateTemplatePath = certificate_template_path((string)$templateRecord['file_name']);
                        $auditAction = 'Certificate template deleted';
                        $auditDetail = (string)$templateRecord['template_name'];
                    }
                }
            }
        } else {
            $error = 'Choose whether to upload or delete a certificate template.';
        }
    } else {
        $error = 'Choose a valid settings section.';
    }

    if ($error === '' && $pendingLogos) {
        $uploadDirectory = __DIR__ . '/assets/uploads/barangay-seals';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
            $error = 'Could not create the barangay logo upload folder.';
        } else {
            foreach ($pendingLogos as $field => $pending) {
                $logoFilename = bin2hex(random_bytes(16)) . '.' . $pending['ext'];
                $logoPath = $uploadDirectory . DIRECTORY_SEPARATOR . $logoFilename;
                if (!move_uploaded_file($pending['tmp'], $logoPath)) {
                    $error = 'Could not save the ' . $logoFields[$field]['name'] . '. Please try again.';
                    foreach ($newLogoPaths as $movedPath) {
                        if (is_file($movedPath)) { unlink($movedPath); }
                    }
                    $newLogoPaths = [];
                    break;
                }
                $newLogoPaths[$field] = $logoPath;
                $settingsToSave[$logoFields[$field]['setting']] = $logoFilename;
            }
        }
    }

    if ($error !== '') {
        $errorSection = $section;
    } else {
        try {
            $pdo->beginTransaction();
            foreach ($settingsToSave as $key => $value) {
                save_app_setting($pdo, $key, $value);
            }
            if ($newCertificateTemplate !== null) {
                $hasDefault = $pdo->prepare('SELECT COUNT(*) FROM certificate_templates WHERE cert_type = ? AND is_default = 1');
                $hasDefault->execute([$newCertificateTemplate['cert_type']]);
                $templateInsert = $pdo->prepare(
                    'INSERT INTO certificate_templates (template_name, cert_type, file_name, is_active, is_default, uploaded_by, created_at) VALUES (?, ?, ?, 1, ?, ?, ?)'
                );
                $templateInsert->execute([
                    $newCertificateTemplate['template_name'],
                    $newCertificateTemplate['cert_type'],
                    $newCertificateTemplate['file_name'],
                    (int)$hasDefault->fetchColumn() === 0 ? 1 : 0,
                    current_user()['id'],
                    now(),
                ]);
            }
            if ($deleteCertificateTemplate !== null) {
                $templateDelete = $pdo->prepare('DELETE FROM certificate_templates WHERE id = ?');
                $templateDelete->execute([(int)$deleteCertificateTemplate['id']]);
            }
            audit($pdo, $auditAction, $auditDetail);
            $pdo->commit();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($newLogoPaths as $newLogoPath) {
                if (is_file($newLogoPath)) { unlink($newLogoPath); }
            }
            if ($newCertificateTemplatePath !== null && is_file($newCertificateTemplatePath)) {
                unlink($newCertificateTemplatePath);
            }
            throw $ex;
        }
        foreach ($newLogoPaths as $field => $_) {
            if (preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $currentLogos[$field])) {
                $oldLogoPath = __DIR__ . '/assets/uploads/barangay-seals/' . $currentLogos[$field];
                if (is_file($oldLogoPath)) {
                    unlink($oldLogoPath);
                }
            }
        }
        if ($deleteCertificateTemplatePath !== null && is_file($deleteCertificateTemplatePath)
            && !unlink($deleteCertificateTemplatePath)) {
            throw new RuntimeException('The template record was deleted, but its private file could not be removed.');
        }
                  flash($section === 'security'
            ? 'Security settings saved. The sign-in screen now locks an account after ' . $maxFailedLogins . ' wrong tries for ' . $lockMinutes . ' minutes, and users are signed out after ' . $sessionTimeoutMinutes . ' minutes of inactivity.'
            : 'Settings saved.');
        redirect('settings.php' . ($section === 'templates' ? '#certificate-templates' : ($section === 'fees' ? '#fees' : '')));
    }
}

$certificateTemplates = $pdo->query(
    'SELECT t.id, t.template_name, t.cert_type, t.file_name, t.created_at, t.is_active, t.is_default, COUNT(c.id) AS usage_count
     FROM certificate_templates t
     LEFT JOIN certificates c ON c.template_id = t.id
     GROUP BY t.id, t.template_name, t.cert_type, t.file_name, t.created_at, t.is_active, t.is_default
     ORDER BY t.cert_type, t.template_name'
)->fetchAll();
$templatePlaceholders = certificate_template_placeholders();

$page_title = 'Settings'; $page_sub = 'Admin'; $active = 'settings';
include __DIR__ . '/includes/layout_top.php';
$lastBackup = app_setting($pdo, 'backup_last_run', '');
?>
<div class="settings-grid">
   <section class="card-box settings-card settings-card-wide" id="barangay-info">
    <h2>Barangay information<?= help_link('set-barangay', 'Barangay information') ?></h2>
    <?php if ($error && $errorSection === 'barangay'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <?php if (trim($barangay['punong_barangay']) === ''): ?>
      <div class="alert alert-warning py-2 small" role="alert">Enter the Punong Barangay name below. It is required for the &ldquo;Noted by&rdquo; line on printed reports.</div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="barangay">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="barangay_name">Barangay</label>
          <select class="form-select" id="barangay_name" name="barangay_name" aria-describedby="barangay-list-note" required <?= $barangay['municipality'] === 'Sulop' ? '' : 'disabled' ?>>
            <option value="">Select a barangay</option>
            <?php if ($barangay['municipality'] === 'Sulop'): ?>
              <?php foreach ($sulopBarangays as $name): ?>
                <option value="<?= e($name) ?>" <?= $barangay['name'] === $name ? 'selected' : '' ?>><?= e($name) ?></option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
          <p class="form-text mb-0" id="barangay-list-note" <?= $barangay['municipality'] === 'Sulop' ? 'hidden' : '' ?>>Barangay options are currently available for Sulop only.</p>
        </div>
        <div>
          <label class="form-label" for="barangay_municipality">Municipality</label>
          <select class="form-select" id="barangay_municipality" name="barangay_municipality" required>
            <option value="">Select a municipality</option>
            <?php foreach ($municipalities as $municipality): ?>
              <option value="<?= e($municipality) ?>" <?= $barangay['municipality'] === $municipality ? 'selected' : '' ?>><?= e($municipality) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="barangay_province">Province</label>
          <input class="form-control" id="barangay_province" name="barangay_province" maxlength="80" value="<?= e($barangay['province']) ?>" required>
        </div>
        <div>
          <label class="form-label" for="barangay_punong_barangay">Punong Barangay <span class="text-danger">*</span></label>
          <input class="form-control" id="barangay_punong_barangay" name="barangay_punong_barangay" maxlength="100" value="<?= e($barangay['punong_barangay']) ?>" required>
        </div>
        <div>
          <label class="form-label" for="barangay_secretary">Barangay Secretary</label>
          <input class="form-control" id="barangay_secretary" name="barangay_secretary" maxlength="100" value="<?= e($barangay['secretary']) ?>">
        </div>
        <div>
          <label class="form-label" for="barangay_treasurer">Barangay Treasurer</label>
          <input class="form-control" id="barangay_treasurer" name="barangay_treasurer" maxlength="100" value="<?= e($barangay['treasurer']) ?>">
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="signing_officials">Other signing officials (one per line: Name | Position)</label>
          <textarea class="form-control" id="signing_officials" name="signing_officials" rows="3" maxlength="2000" placeholder="Juan Dela Cruz | Barangay Kagawad (Officer of the Day)"><?= e($barangay['signers']) ?></textarea>
        </div>

      </div>

      <div class="settings-logo-grid">
        <?php foreach ($logoFields as $field => $logo): ?>
          <div class="settings-logo-box">
            <label class="form-label" for="<?= e($field) ?>"><?= e($logo['label']) ?></label>
            <div class="settings-logo-preview" data-preview-for="<?= e($field) ?>">
              <?php if ($logoUrls[$field] !== ''): ?>
                <img src="<?= e($logoUrls[$field]) ?>" alt="Current <?= e($logo['name']) ?>">
              <?php else: ?>
                <span>No image yet</span>
              <?php endif; ?>
            </div>
            <input class="form-control" type="file" id="<?= e($field) ?>" name="<?= e($field) ?>" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
          </div>
        <?php endforeach; ?>
      </div>
      <p class="form-text settings-logo-note">Optional. PNG, JPEG or WebP, up to 2 MB each.</p>
      <button class="btn btn-teal px-4 mt-2" type="submit">Save information</button>
    </form>
    </section>
     <section class="card-box settings-card" id="backups">
    <h2>Backup<?= help_link('set-backup', 'Backup') ?></h2>
    <?php if ($error && $errorSection === 'backups'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <?php
      $driveStatus = app_setting($pdo, 'backup_drive_status', 'Not set up');
    ?>
    <form method="post" data-confirm-builder="backup-settings">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="backups">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="backup_time">Daily backup time</label>
          <input class="form-control" type="time" id="backup_time" name="backup_time" value="<?= e($backupTime) ?>" required>
        </div>
        <div>
          <label class="form-label" for="backup_keep_daily">Keep daily backups (days)</label>
          <input class="form-control" type="number" id="backup_keep_daily" name="backup_keep_daily" min="1" max="90" step="1" value="<?= (int)$backupKeep ?>" required>
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="backup_main_folder">Saved on this computer</label>
          <div class="input-group">
            <input class="form-control" id="backup_main_folder" name="backup_main_folder" maxlength="200" value="<?= e(local_backup_directory()) ?>">
            <button class="btn btn-outline-teal" type="button" data-browse="backup_main_folder">Browse</button>
          </div>
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="backup_drive_folder">Second copy folder (optional)</label>
          <div class="input-group">
            <input class="form-control" id="backup_drive_folder" name="backup_drive_folder" maxlength="200" value="<?= e($backupDrive) ?>" placeholder="E:\BrgyTraceBackups">
            <button class="btn btn-outline-teal" type="button" data-browse="backup_drive_folder">Browse</button>
          </div>
          <p class="form-text mb-0">Status: <span class="pill <?= $driveStatus === 'Saved' ? 'pill-green' : ($driveStatus === 'Not set up' ? 'pill-grey' : 'pill-amber') ?>"><?= e($driveStatus) ?></span></p>
        </div>
      </div>
      <div class="mt-3">
        <label class="form-label" for="backup_passphrase">Backup passphrase (AES-256 encryption)</label>
        <input class="form-control" type="password" id="backup_passphrase" name="backup_passphrase" minlength="12" autocomplete="new-password" placeholder="<?= app_setting($pdo, 'backup_passphrase', '') !== '' ? 'Set — leave blank to keep it' : 'Not set — copies to the drive are not made' ?>">
        <p class="form-text mb-0 text-danger">Write it down and keep it away from this computer. Without it, encrypted backups cannot be restored.</p>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save backup settings</button>
      <a class="btn btn-outline-teal mt-3" href="backup.php">Open Backup page</a>
    </form>
  </section>
  <section class="card-box settings-card">
    <h2>Security<?= help_link('set-security', 'Security') ?></h2>
    <?php if ($error && $errorSection === 'security'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="security">
      <div class="settings-security-grid">
        <div>
          <label class="form-label" for="session_timeout_minutes">Sign out after inactivity</label>
          <select class="form-select" id="session_timeout_minutes" name="session_timeout_minutes" required>
            <?php foreach ($sessionTimeoutOptions as $minutes): ?>
              <option value="<?= $minutes ?>" <?= $sessionTimeoutMinutes === $minutes ? 'selected' : '' ?>><?= $minutes ?> minutes</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="max_failed_logins">Failed sign-in attempts</label>
          <select class="form-select" id="max_failed_logins" name="max_failed_logins" required>
            <?php foreach ($failedAttemptOptions as $attempts): ?>
              <option value="<?= $attempts ?>" <?= $maxFailedLogins === $attempts ? 'selected' : '' ?>>Lock after <?= $attempts ?> tries</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="lock_minutes">Temporary lock duration</label>
          <select class="form-select" id="lock_minutes" name="lock_minutes" required>
            <?php foreach ($lockDurationOptions as $minutes): ?>
              <option value="<?= $minutes ?>" <?= $lockMinutes === $minutes ? 'selected' : '' ?>><?= $minutes ?> <?= $minutes === 1 ? 'minute' : 'minutes' ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save security settings</button>
    </form>
  </section>

  <section class="card-box settings-card settings-card-wide" id="fees">
    <h2>Fee table and control number<?= help_link('set-fees', 'Fee table') ?></h2>
    <?php if ($error && $errorSection === 'fees'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" data-confirm-builder="fee-table">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="fees">
      <label class="form-label" for="fee_ordinance">Revenue ordinance</label>
      <input class="form-control mb-2" id="fee_ordinance" name="fee_ordinance" maxlength="200" value="<?= e(app_setting($pdo, 'fee_ordinance', '')) ?>" placeholder="Revenue Ordinance No. __, Series of ____">
      <div class="table-responsive">
      <table class="table table-sm align-middle">
        <thead><tr><th>Certificate type</th><th>Issued</th><th>Fee (PHP)</th><th>Fee with a pending case (PHP)</th><th>Speaks of conduct</th></tr></thead>
        <tbody>
        <?php foreach (cert_fee_table($pdo) as $type => $row): $k = md5($type); ?>
          <tr>
            <td><?= e($type) ?></td>
            <td><input class="form-check-input" type="checkbox" name="fee_enabled[<?= $k ?>]" value="1" <?= $row['enabled'] ? 'checked' : '' ?>></td>
            <td><input class="form-control form-control-sm" type="number" min="0" step="0.01" name="fee_regular[<?= $k ?>]" value="<?= e((string)$row['regular']) ?>" style="max-width:120px"></td>
            <td><input class="form-control form-control-sm" type="number" min="0" step="0.01" name="fee_pending[<?= $k ?>]" value="<?= e((string)$row['pending']) ?>" style="max-width:120px"></td>
            <td><input class="form-check-input" type="checkbox" name="fee_conduct[<?= $k ?>]" value="1" <?= $row['conduct'] ? 'checked' : '' ?> title="A pending case is flagged for the signing official"></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="control_prefix">Control-number prefix</label>
          <input class="form-control" id="control_prefix" name="control_prefix" maxlength="8" value="<?= e(control_prefix($pdo)) ?>">
          <p class="form-text mb-0">Certificates are numbered <?= e(control_prefix($pdo)) ?>-<?= date('Y') ?>-000001, -000002, …</p>
        </div>
        <div class="d-flex align-items-center">
          <div class="form-check mt-3">
            <input class="form-check-input" type="checkbox" id="certificate_qr" name="certificate_qr" value="1" <?= app_setting($pdo, 'certificate_qr', '1') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="certificate_qr">Print a QR code of the control number on each certificate</label>
          </div>
        </div>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save fee table</button>
    </form>
  </section>
  <section class="card-box settings-card" id="retention">
    <h2>Blotter retention<?= help_link('set-retention', 'Blotter retention') ?></h2>
    <?php
      $retentionYears = (int)app_setting($pdo, 'blotter_retention_years', '5');
      $openListSql = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
      $purgeCount = $pdo->prepare("SELECT COUNT(*) FROM blotters WHERE stage NOT IN ($openListSql) AND incident_date < ?");
      $purgeCount->execute([date('Y-m-d', strtotime('-' . $retentionYears . ' years'))]);
      $purgeCount = (int)$purgeCount->fetchColumn();
    ?>
    <?php if ($error && $errorSection === 'retention'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" data-confirm-builder="retention" data-purge-count="<?= $purgeCount ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="retention">
      <label class="form-label" for="retention_years">Keep closed cases (years)</label>
      <input class="form-control" type="number" min="1" max="50" id="retention_years" name="retention_years" value="<?= $retentionYears ?>">
      <div class="form-check mt-2">
        <input class="form-check-input" type="checkbox" id="purge" name="purge" value="1" <?= $purgeCount ? '' : 'disabled' ?>>
        <label class="form-check-label" for="purge">Also remove the <?= $purgeCount ?> closed case<?= $purgeCount === 1 ? '' : 's' ?> older than this now</label>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save</button>
    </form>
  </section>
  <section class="card-box settings-card" id="receipts">
    <h2>Receipts<?= help_link('set-receipts', 'Receipts') ?></h2>
    <?php if ($error && $errorSection === 'receipts'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="receipts">
      <div>
        <label class="form-label" for="cash_ticket_price">Price of one cash ticket (PHP)</label>
        <input class="form-control" id="cash_ticket_price" name="cash_ticket_price" type="number" min="1" max="1000" step="1" value="<?= (int)$cashTicketPrice ?>" required>
        <p class="form-text mb-0">A ₱100 certificate is <?= (int)floor(100 / $cashTicketPrice) ?> tickets.</p>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save receipt settings</button>
    </form>
  </section>
  <section class="card-box settings-card" id="resident-import">
    <h2>Residents list (CSV)<?= help_link('set-residents', 'Residents list') ?></h2>
    <?php if ($error && $errorSection === 'residents'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <?php if ($importProblems): ?>
      <div class="alert alert-warning py-2 small settings-import-problems">
        <strong>Rows that were not imported</strong>
        <ul class="mb-0 ps-3">
          <?php foreach ($importProblems as $problem): ?><li><?= e($problem) ?></li><?php endforeach; ?>
        </ul>
        <span class="d-block mt-1">Fix these rows in Excel and import the file again. Rows already imported are skipped automatically.</span>
      </div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="residents">
      <label class="form-label" for="residents_csv">Residents CSV file</label>
      <input class="form-control" type="file" id="residents_csv" name="residents_csv" accept=".csv,text/csv,application/vnd.ms-excel,text/plain" required>
      <div class="form-check mt-3">
        <input class="form-check-input" type="checkbox" id="update_existing" name="update_existing" value="1">
        <label class="form-check-label" for="update_existing">Apply the match-and-merge rules (fill empty fields; list different values and near-name matches for the secretary to review)</label>
      </div>
      <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-teal px-4" type="submit">Import residents</button>
        <a class="btn btn-outline-teal" href="settings.php?download=residents_template">Download CSV template</a>
      </div>
    </form>
    <p class="small text-secondary mt-3 mb-0">Residents in the list now: <strong><?= number_format($residentCount) ?></strong></p>
  </section>
    <section class="card-box settings-card settings-card-wide">
    <h2>Certificate templates<?= help_link('set-templates', 'Certificate templates') ?></h2>
    <?php if ($error && $errorSection === 'templates'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="certificate-template-upload">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="templates">
      <input type="hidden" name="template_action" value="upload">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="template_name">Template name</label>
          <input class="form-control" id="template_name" name="template_name" maxlength="100" value="<?= e($templateName) ?>" required>
        </div>
        <div>
          <label class="form-label" for="template_cert_type">Certificate type</label>
          <select class="form-select" id="template_cert_type" name="template_cert_type" required>
            <?php foreach (CERT_TYPES as $type => $fee): ?>
              <option value="<?= e($type) ?>" <?= $templateCertType === $type ? 'selected' : '' ?>><?= e($type) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="template_file">Word template file</label>
          <div class="template-dropzone" id="template-dropzone">
            <p>Choose a .docx file or drag it here.</p>
            <input class="form-control" type="file" id="template_file" name="template_file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
            <span class="form-text" id="template-file-name">No file selected</span>
          </div>
        </div>
      </div>
      <p class="form-text">A .docx file up to 10 MB. Type placeholders such as <code>{{resident_name}}</code> where the details go. <a href="help.php#set-templates">See all placeholders</a></p>
      <button class="btn btn-teal px-4 mt-2" type="submit">Upload template</button>
    </form>

    <div class="certificate-template-list">
      <h3>Uploaded templates</h3>
      <?php if (!$certificateTemplates): ?>
        <p class="small text-secondary mb-0">No templates uploaded yet. A certificate type cannot be printed until it has an active template.</p>
      <?php else: ?>
        <?php foreach ($certificateTemplates as $template): ?>
          <div class="certificate-template-row">
            <div class="certificate-template-info">
              <strong><?= e($template['template_name']) ?></strong>
              <span><?= e($template['cert_type']) ?> · Added <?= e(date('M j, Y', strtotime($template['created_at']))) ?>
                <?= $template['is_default'] ? ' · <span class="pill pill-green">Default</span>' : '' ?>
                <?= $template['is_active'] ? '' : ' · <span class="pill pill-grey">Inactive</span>' ?></span>
            </div>
            <div class="d-flex gap-1">
              <?php if (!$template['is_default']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="templates"><input type="hidden" name="template_action" value="set_default"><input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>"><button class="btn btn-sm btn-outline-teal">Make default</button></form>
              <?php endif; ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="templates"><input type="hidden" name="template_action" value="toggle_active"><input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>"><button class="btn btn-sm btn-outline-teal"><?= $template['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
            </div>
            <?php if ((int)$template['usage_count'] > 0): ?>
              <span class="small text-secondary">Used by <?= (int)$template['usage_count'] ?> certificate<?= (int)$template['usage_count'] === 1 ? '' : 's' ?></span>
            <?php else: ?>
              <form method="post" class="certificate-template-delete" data-confirm="Remove the template “<?= e($template['template_name']) ?>”? It has not been used by any certificate." data-confirm-title="Remove template?" data-confirm-ok="Remove" data-confirm-tone="danger">
                <?= csrf_field() ?>
                <input type="hidden" name="section" value="templates">
                <input type="hidden" name="template_action" value="delete">
                <input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>">
                <button class="btn btn-sm btn-outline-teal" type="submit">Remove</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </section>
</div>
<script>
// Popups before saving settings that are hard to undo
(() => {
  const B = window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const peso = v => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  B['fee-table'] = form => {
    const changes = [];
    form.querySelectorAll('tbody tr').forEach(tr => {
      const type = tr.cells[0].textContent.trim();
      tr.querySelectorAll('input').forEach(input => {
        const what = input.name.startsWith('fee_regular') ? 'Fee' : input.name.startsWith('fee_pending') ? 'Fee with a pending case'
          : input.name.startsWith('fee_enabled') ? 'Issued' : 'Speaks of conduct';
        if (input.type === 'checkbox') {
          if (input.checked !== input.defaultChecked) changes.push([type, what, input.defaultChecked ? 'Yes' : 'No', input.checked ? 'Yes' : 'No']);
        } else if (Number(input.value) !== Number(input.defaultValue)) {
          changes.push([type, what, peso(input.defaultValue), peso(input.value)]);
        }
      });
    });
    ['fee_ordinance', 'control_prefix'].forEach(n => {
      const i = form.elements[n];
      if (i && i.value.trim() !== i.defaultValue.trim()) changes.push([n === 'fee_ordinance' ? 'Revenue ordinance' : 'Control-number prefix', '', i.defaultValue || '(none)', i.value || '(none)']);
    });
    const qr = form.elements.certificate_qr;
    if (qr && qr.checked !== qr.defaultChecked) changes.push(['QR code on certificates', '', qr.defaultChecked ? 'On' : 'Off', qr.checked ? 'On' : 'Off']);
    if (!changes.length) return null;
    const rows = changes.map(([a, b, o, n]) => `<tr><th>${esc(a)}${b ? '<br><span class="fw-normal">' + esc(b) + '</span>' : ''}</th><td><span class="confirm-change-old">${esc(o)}</span> → ${esc(n)}</td></tr>`).join('');
    return { title: 'Save these fee changes?', ok: 'Save fee table',
      html: `<table class="confirm-summary">${rows}</table><div class="confirm-warn">New requests use the new values. Certificates already requested keep their fee. Check that the values match the revenue ordinance.</div>` };
  };
  B['backup-settings'] = form => {
    const p = form.elements.backup_passphrase;
    if (!p || p.value === '') return null;
    return { title: 'Set a new backup passphrase?', ok: 'Save passphrase',
      html: `<p>Backups made from now on are encrypted with the new passphrase.</p><div class="confirm-danger"><strong>Write it down now</strong> and keep it away from this computer. Without it, those backups cannot be restored. Older backups still need the old passphrase.</div>` };
  };
  B['retention'] = form => {
    if (!form.elements.purge || !form.elements.purge.checked) return null;
    const n = form.dataset.purgeCount;
    return { title: 'Remove old blotter cases?', ok: 'Remove ' + n + ' case' + (n === '1' ? '' : 's'), tone: 'danger',
      html: `<p>This permanently removes <strong>${esc(n)}</strong> settled, dismissed or closed case${n === '1' ? '' : 's'} older than ${esc(form.elements.retention_years.value)} years.</p><div class="confirm-danger">This cannot be undone, except by restoring a backup. The removal is written to the audit log.</div>` };
  };
})();
</script>
<div id="folder-picker" hidden style="position:fixed;inset:0;z-index:2000;background:rgba(0,0,0,.45);display:none;align-items:center;justify-content:center;padding:16px;">
  <div role="dialog" aria-modal="true" aria-labelledby="fp-title" style="background:#fff;border-radius:14px;width:100%;max-width:520px;max-height:90vh;display:flex;flex-direction:column;box-shadow:0 10px 40px rgba(0,0,0,.25);">
    <div style="padding:16px 20px 8px;"><h2 id="fp-title" class="h5 mb-1">Choose a folder</h2>
      <div id="fp-path" class="small text-secondary" style="word-break:break-all;">This computer</div></div>
    <div id="fp-list" style="overflow:auto;padding:4px 12px;min-height:200px;flex:1;border-top:1px solid #e5e7eb;border-bottom:1px solid #e5e7eb;"></div>
    <div id="fp-error" class="small text-danger px-3 pt-2" hidden></div>
    <div id="fp-new" class="px-3 pt-2" hidden>
      <div class="input-group input-group-sm">
        <input class="form-control" id="fp-new-name" maxlength="80" placeholder="New folder name">
        <button class="btn btn-teal" type="button" id="fp-new-create">Create</button>
        <button class="btn btn-outline-secondary" type="button" id="fp-new-cancel">Cancel</button>
      </div>
    </div>
    <div class="d-flex gap-2 justify-content-between flex-wrap" style="padding:12px 16px;">
      <button class="btn btn-outline-teal btn-sm" type="button" id="fp-newbtn">New folder</button>
      <span class="d-flex gap-2">
        <button class="btn btn-outline-secondary btn-sm" type="button" id="fp-cancel">Cancel</button>
        <button class="btn btn-teal btn-sm" type="button" id="fp-select">Select this folder</button>
      </span>
    </div>
  </div>
</div>
<script>
(() => {
  const picker = document.getElementById('folder-picker');
  if (!picker) return;
  const listBox = document.getElementById('fp-list');
  const pathBox = document.getElementById('fp-path');
  const errorBox = document.getElementById('fp-error');
  const newBox = document.getElementById('fp-new');
  const newName = document.getElementById('fp-new-name');
  const csrf = <?= json_encode(csrf_token()) ?>;
  let targetInput = null, current = '', canSelect = false;

  const showError = msg => { errorBox.textContent = msg || ''; errorBox.hidden = !msg; };

  async function load(path) {
    showError('');
    try {
      const res = await fetch('folder_browser.php?path=' + encodeURIComponent(path), { credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok) {
        if (path !== '') { load(''); return; }
        showError(data.error || 'Could not open that folder.'); return;
      }
      render(data);
    } catch (e) { showError('Could not reach the system. Try again.'); }
  }

  function row(label, path, icon) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn btn-link text-start text-decoration-none d-block w-100 py-1';
    b.textContent = icon + ' ' + label;
    b.addEventListener('click', () => load(path));
    return b;
  }

  function render(data) {
    current = data.path;
    canSelect = data.path !== '';
    pathBox.textContent = data.path === '' ? 'This computer' : data.path;
    listBox.replaceChildren();
    if (data.parent !== null) listBox.append(row('Back (up one level)', data.parent, '\u2190'));
    data.dirs.forEach(d => listBox.append(row(d.name, d.path, '\uD83D\uDCC1')));
    if (!data.dirs.length) {
      const p = document.createElement('p');
      p.className = 'small text-secondary p-2 mb-0';
      p.textContent = 'No folders here.';
      listBox.append(p);
    }
    document.getElementById('fp-select').disabled = !canSelect;
    document.getElementById('fp-newbtn').disabled = !canSelect;
    newBox.hidden = true;
  }

  function open(input) {
    targetInput = input;
    picker.style.display = 'flex';
    picker.hidden = false;
    load(input.value.trim());
  }
  const close = () => { picker.style.display = 'none'; picker.hidden = true; };

  document.querySelectorAll('[data-browse]').forEach(btn => {
    btn.addEventListener('click', () => open(document.getElementById(btn.dataset.browse)));
  });
  document.getElementById('fp-cancel').addEventListener('click', close);
  picker.addEventListener('click', e => { if (e.target === picker) close(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && picker.style.display === 'flex') close(); });
  document.getElementById('fp-select').addEventListener('click', () => {
    if (!canSelect) return;
    targetInput.value = current;
    close();
  });
  document.getElementById('fp-newbtn').addEventListener('click', () => { newBox.hidden = false; newName.value = ''; newName.focus(); });
  document.getElementById('fp-new-cancel').addEventListener('click', () => { newBox.hidden = true; });
  document.getElementById('fp-new-create').addEventListener('click', async () => {
    showError('');
    const body = new URLSearchParams({ csrf, path: current, name: newName.value });
    try {
      const res = await fetch('folder_browser.php', { method: 'POST', body, credentials: 'same-origin' });
      const data = await res.json();
      if (!res.ok) { showError(data.error || 'Could not create the folder.'); return; }
      render(data);
    } catch (e) { showError('Could not reach the system. Try again.'); }
  });
})();
</script>
<script>
(() => {
  const municipalitySelect = document.getElementById('barangay_municipality');
  const barangaySelect = document.getElementById('barangay_name');
  const barangayNote = document.getElementById('barangay-list-note');
  const sulopBarangays = <?= json_encode($sulopBarangays, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
  const savedBarangay = <?= json_encode($barangay['name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

  function updateBarangayOptions() {
    const isSulop = municipalitySelect.value === 'Sulop';
    const selectedBarangay = barangaySelect.value || savedBarangay;
    barangaySelect.replaceChildren(new Option(isSulop ? 'Select a barangay' : 'Select Sulop to choose a barangay', ''));
    barangaySelect.disabled = !isSulop;
    if (isSulop) {
      sulopBarangays.forEach(name => barangaySelect.add(new Option(name, name)));
      if (sulopBarangays.includes(selectedBarangay)) {
        barangaySelect.value = selectedBarangay;
      }
    }
    barangayNote.hidden = isSulop;
  }

  municipalitySelect.addEventListener('change', updateBarangayOptions);
  updateBarangayOptions();
  document.querySelectorAll('.settings-logo-preview').forEach(box => {
    const input = document.getElementById(box.dataset.previewFor);
    if (!input) return;
    input.addEventListener('change', () => {
      const file = input.files[0];
      if (!file || !file.type.startsWith('image/')) return;
      const img = document.createElement('img');
      img.alt = 'Selected image preview';
      img.src = URL.createObjectURL(file);
      box.replaceChildren(img);
    });
  });
  const templateInput = document.getElementById('template_file');
  const templateDropzone = document.getElementById('template-dropzone');
  const templateFileName = document.getElementById('template-file-name');
  if (templateInput && templateDropzone && templateFileName) {
    const showTemplateFile = () => {
      templateFileName.textContent = templateInput.files.length ? templateInput.files[0].name : 'No file selected';
    };
    templateInput.addEventListener('change', showTemplateFile);
    templateDropzone.addEventListener('dragover', event => {
      event.preventDefault();
      templateDropzone.classList.add('is-dragging');
    });
    templateDropzone.addEventListener('dragleave', () => templateDropzone.classList.remove('is-dragging'));
    templateDropzone.addEventListener('drop', event => {
      event.preventDefault();
      templateDropzone.classList.remove('is-dragging');
      if (event.dataTransfer.files.length) {
        templateInput.files = event.dataTransfer.files;
        showTemplateFile();
      }
    });
  }
})();
</script>
<?php include __DIR__ . '/includes/layout_bottom.php'; ?>
