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
$lastBackup = local_backup_last_time($pdo);
$cashTicketPrice = max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
$ticketStubSize = ticket_stub_size($pdo);
$templateName = '';
$templateCertType = array_key_first(cert_enabled_types($pdo)) ?? array_key_first(cert_fee_table($pdo));
$error = '';
$errorSection = '';
$postString = static function (string $key): string {
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim($value) : '';
};

// "Allow other devices" (default off): device approval, one session per account and the heartbeat (item AB).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['section'] ?? '') === 'other_devices') {
    csrf_check();
    $turnOn = ($_POST['allow_other_devices'] ?? '') === '1';
    $wasOn = app_setting($pdo, 'allow_other_devices', '0') === '1';
    if ($turnOn !== $wasOn) {
        save_app_setting($pdo, 'allow_other_devices', $turnOn ? '1' : '0');
        if ($turnOn) {
            // This browser starts the account's session, so the admin is not signed out by the new check.
            account_session_start($pdo, (int)current_user()['id']);
        }
        audit($pdo, 'Other devices ' . ($turnOn ? 'allowed' : 'turned off'), 'Allow other devices: ' . ($turnOn ? 'on' : 'off'));
        flash($turnOn ? 'Other devices are allowed. Approve each computer on Devices.' : 'Other devices are turned off. BrgyTrace is used on this computer only.');
    }
    redirect('settings.php#security');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['section'] ?? '') === 'backup_key') {
    csrf_check();
    // Backup key pair (Section 5.7.4 e): RSA-3072. Only the public key stays on this computer; the private key,
    // locked with the passphrase typed here, is downloaded once for the Punong Barangay's USB drive.
    $keyPass = (string)($_POST['key_passphrase'] ?? '');
    $replace = ($_POST['replace_key'] ?? '') === 'REPLACE';
    if (strlen($keyPass) < 12) {
        flash('The passphrase of the private key must have at least 12 characters.', 'warning');
    } elseif ($keyPass !== (string)($_POST['key_passphrase_confirm'] ?? '')) {
        flash('The two passphrases are not the same. Type the passphrase again in both boxes.', 'warning');
    } elseif (local_backup_has_key() && !$replace) {
        flash('A backup key is already set up. To make a new one, type REPLACE.', 'warning');
    } else {
        try {
            $privatePem = local_backup_create_key_pair($keyPass);
            // One time: backups made before the key pair are sealed with the new public key, and the old
            // backup passphrase is removed from the database.
            $oldPass = (string)($pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'backup_passphrase'")->fetchColumn() ?: '');
            [$sealedOld, $failedOld] = local_backup_seal_old($oldPass);
            $pdo->exec("DELETE FROM app_settings WHERE setting_key = 'backup_passphrase'");
            save_app_setting($pdo, 'backup_key_created_at', now());
            audit($pdo, $replace ? 'Backup key replaced' : 'Backup key created', 'RSA-3072; public key saved at ' . BACKUP_PUBLIC_KEY_PATH
                . '; private key downloaded for the Punong Barangay' . ($sealedOld ? '; ' . $sealedOld . ' old backup(s) sealed with the new key' : '')
                . ($failedOld ? '; ' . $failedOld . ' old backup(s) could not be sealed' : ''));
            flash('Backup key set up. Keep the private key file on the Punong Barangay’s USB drive.' . ($failedOld ? ' ' . $failedOld . ' old backup(s) could not be sealed: see Backup page.' : ''));
            header('Content-Type: application/x-pem-file');
            header('Content-Disposition: attachment; filename="brgytrace-backup-private-key-' . date('Y-m-d') . '.pem"');
            header('Cache-Control: no-store');
            echo $privatePem;
            exit;
        } catch (RuntimeException $ex) {
            flash($ex->getMessage(), 'danger');
        }
    }
    redirect('settings.php#backups');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $sectionValue = $_POST['section'] ?? '';
    $section = is_string($sectionValue) ? $sectionValue : '';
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
        // Signing officials come as rows of name and position; they are stored as "Name | Position" lines.
        if (isset($_POST['signer_row_name']) && is_array($_POST['signer_row_name'])) {
            $signerLines = [];
            $positions = is_array($_POST['signer_row_position'] ?? null) ? $_POST['signer_row_position'] : [];
            $dayRows = is_array($_POST['signer_row_days'] ?? null) ? $_POST['signer_row_days'] : [];
            foreach ($_POST['signer_row_name'] as $i => $signerName) {
                $signerName = trim(str_replace('|', ' ', (string)$signerName));
                $signerPosition = trim(str_replace('|', ' ', (string)($positions[$i] ?? '')));
                if ($signerName === '' && $signerPosition === '') { continue; }
                if ($signerName === '' || $signerPosition === '') {
                    $error = 'Enter both the name and the position of each signing official, or remove the row.';
                    break;
                }
                if (signer_not_allowed($signerName, $signerPosition, $barangay['secretary'], $barangay['treasurer'])) {
                    $error = 'The secretary and the treasurer cannot sign certificates. Remove ' . $signerName . ' from the signing officials.';
                    break;
                }
                $signerDays = implode(',', duty_days_parse((string)($dayRows[$i] ?? '')));
                $signerLines[] = mb_substr($signerName, 0, 100) . ' | ' . mb_substr($signerPosition, 0, 100)
                    . ($signerDays !== '' ? ' | ' . $signerDays : '');
            }
            $barangay['signers'] = implode("\n", $signerLines);
        }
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
                    'punong_barangay_days' => implode(',', duty_days_parse((string)($_POST['punong_barangay_days'] ?? ''))),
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
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $backupTime)) {
            $error = 'Enter a valid daily backup time.';
        } elseif ($keepInput === false || $keepInput < 1 || $keepInput > 90) {
            $error = 'Enter how many days to keep backups (1 to 90).';
        } elseif (strlen($backupMain) > 200) {
            $error = 'The main backup folder name is too long.';
        } elseif ($backupMain !== '' && !is_dir($backupMain) && !@mkdir($backupMain, 0775, true)) {
            $error = 'The main backup folder could not be created. Choose another folder.';
        } elseif ($backupMain !== '' && !local_backup_can_write($backupMain)) {
            $error = 'BrgyTrace could not save a test file in the main backup folder (' . $backupMain . '). Choose another folder.';
        } elseif (strlen($backupDrive) > 200 || strlen($backupCloud) > 100) {
            $error = 'The drive folder or cloud account is too long.';
        } elseif ($backupDrive !== '' && !is_dir($backupDrive)) {
            $error = 'The external drive folder was not found. Plug in the drive and check the folder name.';
        } elseif ($backupDrive !== '' && !local_backup_can_write($backupDrive)) {
            $error = 'BrgyTrace could not save a test file in the second-copy folder (' . $backupDrive . '). Check that the USB is plugged in, is not write-protected and has free space, or choose another folder.';
        } else {
            $backupKeep = (int)$keepInput;
            $settingsToSave = $backupTime !== app_setting($pdo, 'backup_time', '20:00') ? ['backup_schedule_updated_at' => now()] : [];
            $settingsToSave += [
                'backup_enabled' => '1',
                'backup_frequency' => 'daily',
                'backup_time' => $backupTime,
                'backup_keep_daily' => (string)$backupKeep,
                'backup_main_folder' => (rtrim($backupMain, '\\/') === rtrim(local_backup_default_directory(), '\\/')) ? '' : $backupMain,
                'backup_drive_folder' => $backupDrive,
                'backup_cloud_account' => $backupCloud,
            ];
            $auditDetail = "Backup settings changed: daily at {$backupTime}, keep {$backupKeep} daily";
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
        $oldFeeTable = cert_fee_table($pdo);
        $table = [];
        $typeNotes = [];
        $removeKey = (string)($_POST['remove_type'] ?? '');
        foreach (cert_fee_table($pdo) as $type => $row) {
            $key = md5($type);
            if ($removeKey !== '' && $removeKey === $key) {
                // Only a type the administrator added, and only while no certificate or template uses it.
                if (empty($row['custom'])) {
                    $error = $type . ' is a built-in type. Switch off "Offered" instead.';
                    break;
                }
                if (cert_type_usage($pdo, $type) > 0) {
                    $error = $type . ' is already used by a certificate or template, so it cannot be removed. Switch off "Offered" instead.';
                    break;
                }
                $typeNotes[] = 'removed type ' . $type;
                continue;
            }
            $regular = filter_var($_POST['fee_regular'][$key] ?? '', FILTER_VALIDATE_FLOAT);
            $pending = filter_var($_POST['fee_pending'][$key] ?? '', FILTER_VALIDATE_FLOAT);
            if ($regular === false || $pending === false || $regular < 0 || $pending < 0 || $regular > 100000 || $pending > 100000) {
                $error = 'Enter a fee from 0 to 100,000 for ' . $type . '.';
                break;
            }
            if ($pending < $regular) {
                $error = 'The fee with a pending case for ' . $type . ' cannot be lower than its regular fee.';
                break;
            }
            $table[$type] = ['regular' => round($regular, 2), 'pending' => round($pending, 2),
                             'enabled' => !empty($_POST['fee_enabled'][$key]), 'conduct' => !empty($_POST['fee_conduct'][$key]),
                             'custom' => !empty($row['custom'])];
        }
        // A new certificate type added by the administrator
        $newTypeName = trim((string)preg_replace('/\s+/u', ' ', $postString('new_type_name')));
        if ($error === '' && $removeKey === '' && $newTypeName !== '') {
            $newRegular = filter_var($postString('new_type_regular'), FILTER_VALIDATE_FLOAT);
            $newPendingText = $postString('new_type_pending');
            $newPending = $newPendingText === '' ? $newRegular : filter_var($newPendingText, FILTER_VALIDATE_FLOAT);
            $existingKeys = array_map('cert_type_key', cert_type_names($pdo));
            if (mb_strlen($newTypeName) < 3 || mb_strlen($newTypeName) > 40) {
                $error = 'The certificate name must be 3 to 40 characters.';
            } elseif (!preg_match("/\\A[\\p{L}\\p{N} .,'()\\/&-]+\\z/u", $newTypeName)) {
                $error = 'Use only letters, numbers, spaces and . , \' ( ) / & - in the certificate name.';
            } elseif (in_array(cert_type_key($newTypeName), $existingKeys, true)) {
                $error = 'There is already a certificate type named "' . $newTypeName . '".';
            } elseif ($newRegular === false || $newPending === false || $newRegular < 0 || $newPending < 0 || $newRegular > 100000 || $newPending > 100000) {
                $error = 'Enter a fee from 0 to 100,000 for the new certificate type.';
            } elseif ($newPending < $newRegular) {
                $error = 'The fee with a pending case for the new certificate type cannot be lower than its regular fee.';
            } else {
                $table[$newTypeName] = ['regular' => round($newRegular, 2), 'pending' => round($newPending, 2), 'enabled' => true,
                                        'conduct' => !empty($_POST['new_type_conduct']), 'custom' => true];
                $typeNotes[] = 'added type ' . $newTypeName . ' ' . round($newRegular, 2) . '/' . round($newPending, 2);
            }
        }
        $ordinanceKindIn = trim((string)preg_replace('/\s+/u', ' ', $postString('ordinance_kind')));
        if ($ordinanceKindIn === '') { $ordinanceKindIn = 'Revenue Ordinance'; }
        $ordinanceNoIn = $postString('ordinance_no');
        $ordinanceYearIn = $postString('ordinance_year');
        if (isset($_POST['ordinance_no']) || isset($_POST['ordinance_year'])) {
            if ($ordinanceNoIn === '' && $ordinanceYearIn === '') {
                $ordinance = '';
            } elseif ($ordinanceNoIn === '' || $ordinanceYearIn === '') {
                $ordinance = '';
                $error = $error ?: 'Enter both the ordinance number and the year (Series of), or leave both empty.';
            } elseif (!preg_match('/\A[A-Za-z0-9-]{1,20}\z/', $ordinanceNoIn)) {
                $ordinance = '';
                $error = $error ?: 'The ordinance number may have only letters, numbers and dashes, for example 3 or 2024-05.';
            } elseif (mb_strlen($ordinanceKindIn) > 60 || !preg_match("/\A[\p{L} .'-]+\z/u", $ordinanceKindIn)) {
                $ordinance = '';
                $error = $error ?: 'The kind of ordinance may have only letters and spaces, for example Barangay Tax Ordinance.';
            } elseif (!ctype_digit($ordinanceYearIn) || (int)$ordinanceYearIn < 1950 || (int)$ordinanceYearIn > (int)date('Y') + 1) {
                $ordinance = '';
                $error = $error ?: 'Enter the year of the ordinance, for example ' . date('Y') . '.';
            } else {
                $ordinance = $ordinanceKindIn . ' No. ' . $ordinanceNoIn . ', Series of ' . $ordinanceYearIn;
            }
        } else {
            $ordinance = $postString('fee_ordinance');
        }
        $prefix = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $postString('control_prefix')));
        $ticketInput = isset($_POST['cash_ticket_price']) ? filter_var($postString('cash_ticket_price'), FILTER_VALIDATE_INT) : $cashTicketPrice;
        if ($error === '' && ($ticketInput === false || $ticketInput < 1 || $ticketInput > 1000)) {
            $error = 'The cash ticket price must be a whole number from 1 to 1000.';
        }
        $stubInput = isset($_POST['cash_ticket_stub_size']) ? filter_var($postString('cash_ticket_stub_size'), FILTER_VALIDATE_INT) : $ticketStubSize;
        if ($error !== '') {
            // keep the first error
        } elseif (($stubInput === false || $stubInput < 10 || $stubInput > 5000)) {
            $error = 'The pieces per cash-ticket stub must be a whole number from 10 to 5000.';
        } elseif ($error === '' && !array_filter($table, static fn($r) => $r['enabled'])) {
            $error = 'Turn on at least one certificate type.';
        } elseif ($error === '' && ($prefix === '' || strlen($prefix) > 8 || mb_strlen($ordinance) > 200)) {
            $error = 'The control-number prefix must be 1 to 8 letters or numbers, and the ordinance at most 200 characters.';
        } elseif ($error === '') {
            $settingsToSave = [
                'fee_table' => json_encode($table),
                'fee_ordinance' => $ordinance,
                'control_prefix' => $prefix,
                'cash_ticket_price' => (string)(int)$ticketInput,
                'cash_ticket_stub_size' => (string)(int)$stubInput,
            ];
            $cashTicketPrice = (int)$ticketInput;
            $ticketStubSize = (int)$stubInput;
            $parts = [];
            foreach ($table as $type => $r) {
                if ($r['enabled']) { $parts[] = $type . ' ' . $r['regular'] . '/' . $r['pending']; }
            }
            // Every fee change, with the old and the new amount.
            $feeChanges = [];
            foreach ($oldFeeTable as $type => $old) {
                if (!isset($table[$type])) { continue; }
                foreach (['regular' => 'regular fee', 'pending' => 'fee with a pending case'] as $col => $what) {
                    if (round((float)$old[$col], 2) !== round((float)$table[$type][$col], 2)) {
                        $feeChanges[] = $type . ' ' . $what . ' ' . peso($old[$col]) . ' → ' . peso($table[$type][$col]);
                    }
                }
            }
            foreach ($table as $type => $r) {
                if (!isset($oldFeeTable[$type])) {
                    $feeChanges[] = $type . ' (new) regular fee ' . peso($r['regular']) . ', fee with a pending case ' . peso($r['pending']);
                }
            }
            $auditAction = $typeNotes ? 'Certificate types changed' : 'Fee table updated';
            $auditDetail = mb_substr(($feeChanges ? 'Changed: ' . implode('; ', $feeChanges) . ' · ' : '') . ($typeNotes ? implode('; ', $typeNotes) . ' · ' : '') . ($ordinance !== '' ? $ordinance . ' · ' : '') . implode('; ', $parts) . ' · prefix ' . $prefix . ' · cash ticket ' . (int)$ticketInput . ' · ' . (int)$stubInput . ' pcs per stub', 0, 900);
        }
    } elseif ($section === 'retention') {
        $years = filter_var($_POST['retention_years'] ?? '', FILTER_VALIDATE_INT);
        if ($years === false || $years < 0 || $years > 50) {
            $error = 'Enter how many years to keep closed cases (0 to 50; 0 keeps every case).';
        } else {
            $settingsToSave = ['blotter_retention_years' => (string)$years];
            $auditDetail = $years === 0 ? 'Closed blotter cases are kept with no time limit' : 'Closed blotter cases are kept ' . $years . ' years';
            if ($years > 0 && !empty($_POST['purge'])) {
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
    } elseif ($section === 'resident_source') {
        $mode = $postString('resident_source') === 'bims' ? 'bims' : 'own';
        $days = filter_var($postString('dilg_sync_days'), FILTER_VALIDATE_INT);
        if ($mode === 'bims' && ($days === false || $days < 30 || $days > 730)) {
            $error = 'Enter how often to upload the resident template again: 30 to 730 days.';
        } else {
            $settingsToSave = ['resident_source' => $mode];
            if ($mode === 'bims') { $settingsToSave['dilg_sync_days'] = (string)$days; }
            $auditAction = 'Resident list source changed';
            $auditDetail = $mode === 'bims' ? 'BIMS · upload the resident template again every ' . $days . ' days' : 'Own list (Excel / RBI), no BIMS';
        }
    } elseif ($section === 'templates') {
        $templateAction = $postString('template_action');
        if ($templateAction === 'upload') {
            $templateName = $postString('template_name');
            $templateCertType = $postString('template_cert_type');
            $upload = $_FILES['template_file'] ?? null;
            if ($templateName === '' || strlen($templateName) > 100) {
                $error = 'Enter a template name of 1–100 characters.';
            } elseif (!isset(cert_enabled_types($pdo)[$templateCertType])) {
                $error = 'Choose a certificate type that is offered (see Certificate fees).';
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
        $sectionAnchors = ['barangay' => 'barangay-info', 'fees' => 'fees', 'receipts' => 'fees', 'templates' => 'certificate-templates',
                           'residents' => 'resident-import', 'resident_source' => 'resident-import', 'backups' => 'backups', 'security' => 'security', 'retention' => 'retention'];
        redirect('settings.php#' . ($sectionAnchors[$section] ?? ''));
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
$lastBackup = local_backup_last_time($pdo);
?>
<?php
  $signerRows = [];
  foreach (preg_split('/\n/', (string)$barangay['signers']) as $line) {
      if (trim($line) === '') { continue; }
      $parts = array_map('trim', explode('|', $line, 3));
      $signerRows[] = ['name' => $parts[0], 'position' => $parts[1] ?? '', 'days' => duty_days_parse($parts[2] ?? '')];
  }
  if (!$signerRows) { $signerRows[] = ['name' => '', 'position' => '', 'days' => []]; }
  $captainDays = duty_days_parse(app_setting($pdo, 'punong_barangay_days', ''));
  $dayPicker = function (array $chosen, string $label): string {
      $html = '<div class="duty-days" role="group" aria-label="' . e($label) . '">';
      foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $d) {
          $html .= '<label class="duty-day"><input type="checkbox" value="' . $d . '"' . (in_array($d, $chosen, true) ? ' checked' : '') . '><span>' . $d . '</span></label>';
      }
      return $html . '</div>';
  };
  $retentionYears = max(0, (int)app_setting($pdo, 'blotter_retention_years', '0'));   // 0 = keep every case
  $purgeCount = 0;
  if ($retentionYears > 0) {
      $openListSql = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
      $purgeCount = $pdo->prepare("SELECT COUNT(*) FROM blotters WHERE stage NOT IN ($openListSql) AND incident_date < ?");
      $purgeCount->execute([date('Y-m-d', strtotime('-' . $retentionYears . ' years'))]);
      $purgeCount = (int)$purgeCount->fetchColumn();
  }
  $driveStatus = local_backup_drive_status($pdo);
  $hasBackupKey = local_backup_has_key();
  $keyCreatedAt = app_setting($pdo, 'backup_key_created_at', '');
  $settingsNav = [
      'barangay-info' => 'Barangay', 'fees' => 'Fees', 'certificate-templates' => 'Templates',
      'resident-import' => 'Residents', 'backups' => 'Backup', 'security' => 'Security', 'retention' => 'Old blotters',
  ];
?>
<nav class="settings-nav card-box" aria-label="Settings sections">
  <?php $n = 0; foreach ($settingsNav as $anchor => $label): $n++; ?>
    <a href="#<?= $anchor ?>"><span><?= $n ?></span><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<div class="settings-stack">

  <!-- 1 -->
  <section class="card-box settings-card" id="barangay-info">
    <div class="settings-head"><span class="settings-num">1</span><div><h2>Barangay and officials<?= help_link('set-barangay', 'Barangay information') ?></h2><p>Printed on certificates and reports.</p></div></div>
    <?php if ($error && $errorSection === 'barangay'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <?php if (trim($barangay['punong_barangay']) === ''): ?>
      <div class="alert alert-warning py-2 small" role="alert">Enter the Punong Barangay. The name is needed for the &ldquo;Noted by&rdquo; line on reports.</div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="barangay">

      <h3 class="settings-sub">Location</h3>
      <div class="settings-form-grid settings-cols-3">
        <div>
          <label class="form-label" for="barangay_province">Province</label>
          <input class="form-control" id="barangay_province" name="barangay_province" maxlength="80" value="<?= e($barangay['province']) ?>" placeholder="Davao del Sur" required>
        </div>
        <div>
          <label class="form-label" for="barangay_municipality">Municipality</label>
          <select class="form-select" id="barangay_municipality" name="barangay_municipality" required>
            <option value="">Choose…</option>
            <?php foreach ($municipalities as $municipality): ?>
              <option value="<?= e($municipality) ?>" <?= $barangay['municipality'] === $municipality ? 'selected' : '' ?>><?= e($municipality) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="barangay_name">Barangay</label>
          <select class="form-select" id="barangay_name" name="barangay_name" aria-describedby="barangay-list-note" required <?= $barangay['municipality'] === 'Sulop' ? '' : 'disabled' ?>>
            <option value="">Choose…</option>
            <?php if ($barangay['municipality'] === 'Sulop'): ?>
              <?php foreach ($sulopBarangays as $name): ?>
                <option value="<?= e($name) ?>" <?= $barangay['name'] === $name ? 'selected' : '' ?>><?= e($name) ?></option>
              <?php endforeach; ?>
            <?php endif; ?>
          </select>
          <p class="form-text mb-0" id="barangay-list-note" <?= $barangay['municipality'] === 'Sulop' ? 'hidden' : '' ?>>The barangay list is available for Sulop only.</p>
        </div>
      </div>

      <h3 class="settings-sub">Officials</h3>
      <div class="settings-form-grid settings-cols-3">
        <div>
          <label class="form-label" for="barangay_punong_barangay">Punong Barangay <span class="text-danger">*</span></label>
          <input class="form-control" id="barangay_punong_barangay" name="barangay_punong_barangay" maxlength="100" value="<?= e($barangay['punong_barangay']) ?>" placeholder="Full name, e.g. Hon. Juan Dela Cruz" required>
        </div>
        <div>
          <label class="form-label" for="barangay_secretary">Barangay Secretary</label>
          <input class="form-control" id="barangay_secretary" name="barangay_secretary" maxlength="100" value="<?= e($barangay['secretary']) ?>" placeholder="Full name">
        </div>
        <div>
          <label class="form-label" for="barangay_treasurer">Barangay Treasurer</label>
          <input class="form-control" id="barangay_treasurer" name="barangay_treasurer" maxlength="100" value="<?= e($barangay['treasurer']) ?>" placeholder="Full name">
        </div>
      </div>
      <div class="mt-3">
        <span class="form-label d-block">Punong Barangay is officer of the day on</span>
        <div class="captain-days mb-3">
          <input type="hidden" name="punong_barangay_days" value="<?= e(implode(',', $captainDays)) ?>">
          <?= $dayPicker($captainDays, 'Punong Barangay is officer of the day on') ?>
        </div>
        <span class="form-label d-block">Other officials who may sign certificates <span class="fw-normal text-secondary">(optional)</span></span>
        <p class="small text-secondary mb-2">Tick the days each official is officer of the day. When printing, BrgyTrace suggests today's officer, or the Punong Barangay when the person has a pending case. A certificate signed by anyone else carries “BY AUTHORITY OF THE PUNONG BARANGAY”. The secretary and the treasurer cannot sign.</p>
        <div id="signer-rows">
          <?php foreach ($signerRows as $row): ?>
            <div class="signer-row">
              <input class="form-control" name="signer_row_name[]" maxlength="100" value="<?= e($row['name']) ?>" placeholder="Name, e.g. Juan Dela Cruz" aria-label="Name">
              <input class="form-control" name="signer_row_position[]" maxlength="100" value="<?= e($row['position']) ?>" placeholder="Position, e.g. Barangay Kagawad" aria-label="Position">
              <button type="button" class="btn btn-outline-danger signer-remove" aria-label="Remove this official">&times;</button>
              <input type="hidden" name="signer_row_days[]" value="<?= e(implode(',', $row['days'])) ?>">
              <?= $dayPicker($row['days'], 'Officer of the day on') ?>
            </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-sm btn-outline-teal mt-2" id="signer-add">+ Add an official</button>
      </div>

      <h3 class="settings-sub">Logos <span class="fw-normal text-secondary small">(optional · PNG, JPEG or WebP, up to 2 MB each)</span></h3>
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
      <button class="btn btn-teal px-4 mt-3" type="submit">Save barangay and officials</button>
    </form>
  </section>

  <!-- 2 -->
  <section class="card-box settings-card" id="fees">
    <div class="settings-head"><span class="settings-num">2</span><div><h2>Fees and receipts<?= help_link('set-fees', 'Fee table') ?></h2><p>Copy the fees from the barangay&rsquo;s revenue ordinance.</p></div></div>
    <?php if ($error && in_array($errorSection, ['fees', 'receipts'], true)): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" data-confirm-builder="fee-table">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="fees">
      <?php
        // The ordinance is entered as its number and year; older free-text values are read back when they follow the usual form.
        $ordinanceSaved = trim(app_setting($pdo, 'fee_ordinance', ''));
        $ordinanceNo = ''; $ordinanceYear = ''; $ordinanceKind = 'Revenue Ordinance';
        if (preg_match('/\A\s*(.*?)\s*No\.?\s*([A-Za-z0-9-]+)\s*,?\s*(?:Series\s+of|s\.)\s*(\d{4})/i', $ordinanceSaved, $om)) {
            [$ordinanceNo, $ordinanceYear] = [$om[2], $om[3]];
            if (trim($om[1]) !== '') { $ordinanceKind = trim($om[1]); }
        }
        if ($error !== '' && $errorSection === 'fees') { $ordinanceNo = $postString('ordinance_no'); $ordinanceYear = $postString('ordinance_year'); $ordinanceKind = $postString('ordinance_kind') ?: 'Revenue Ordinance'; }
      ?>
      <fieldset class="ordinance-box">
        <legend class="form-label">Where the fees come from</legend>
        <div class="ordinance-fields">
          <label for="ordinance_kind" class="visually-hidden">Kind of ordinance</label>
          <input class="form-control" id="ordinance_kind" name="ordinance_kind" maxlength="60" list="ordinance-kinds" value="<?= e($ordinanceKind) ?>" placeholder="Revenue Ordinance" aria-label="Kind of ordinance, as written on its title">
          <datalist id="ordinance-kinds"><option value="Barangay Tax Ordinance"><option value="Revenue Ordinance"><option value="Tax Ordinance"></datalist>
          <label for="ordinance_no">No.</label>
          <input class="form-control" type="text" id="ordinance_no" name="ordinance_no" maxlength="20" value="<?= e($ordinanceNo) ?>" placeholder="02" autocomplete="off" spellcheck="false">
          <label for="ordinance_year">Series of</label>
          <input class="form-control" id="ordinance_year" name="ordinance_year" type="number" min="1950" max="<?= (int)date('Y') + 1 ?>" value="<?= e($ordinanceYear) ?>" placeholder="<?= date('Y') ?>">
        </div>
        <p class="form-text mb-0">Copy the title of the barangay&rsquo;s revenue (tax) ordinance that sets the certificate fees, for example Barangay Tax Ordinance No. 02, Series of 2026. The secretary sees: <strong id="ordinance-preview"><?= e($ordinanceNo !== '' && $ordinanceYear !== '' ? $ordinanceKind . ' No. ' . $ordinanceNo . ', Series of ' . $ordinanceYear : 'Revenue ordinance not yet entered') ?></strong></p>
        <?php if ($ordinanceSaved !== '' && $ordinanceNo === ''): ?><p class="form-text mb-0">Saved before: <?= e($ordinanceSaved) ?></p><?php endif; ?>
      </fieldset>
      <div class="table-responsive mt-3">
      <table class="table align-middle fee-table">
        <thead><tr>
          <th>Certificate</th>
          <th class="text-center">Offered<span class="th-sub">can be requested</span></th>
          <th>Regular fee</th>
          <th>Fee if with a pending case<span class="th-sub">resident is a party in an open blotter case</span></th>
          <th class="text-center">About good conduct<span class="th-sub">official decides if a case is pending</span></th>
          <th></th>
        </tr></thead>
        <tbody>
        <?php foreach (cert_fee_table($pdo) as $type => $row): $k = md5($type); ?>
          <tr>
            <td class="fw-semibold"><?= e($type) ?><?= $row['custom'] ? ' <span class="pill pill-grey">Added</span>' : '' ?></td>
            <td class="text-center"><div class="form-check form-switch d-inline-block m-0"><input class="form-check-input" type="checkbox" role="switch" name="fee_enabled[<?= $k ?>]" value="1" <?= $row['enabled'] ? 'checked' : '' ?> aria-label="<?= e($type) ?> offered"></div></td>
            <td><div class="input-group input-group-sm fee-input"><span class="input-group-text">₱</span><input class="form-control" type="number" min="0" step="1" name="fee_regular[<?= $k ?>]" value="<?= e((string)$row['regular']) ?>" aria-label="<?= e($type) ?> regular fee"></div></td>
            <td><div class="input-group input-group-sm fee-input"><span class="input-group-text">₱</span><input class="form-control" type="number" min="0" step="1" name="fee_pending[<?= $k ?>]" value="<?= e((string)$row['pending']) ?>" aria-label="<?= e($type) ?> fee with a pending case"></div></td>
            <td class="text-center"><input class="form-check-input" type="checkbox" name="fee_conduct[<?= $k ?>]" value="1" <?= $row['conduct'] ? 'checked' : '' ?> aria-label="<?= e($type) ?> is about good conduct"></td>
            <td class="text-end">
              <?php if ($row['custom']): ?>
                <?php if (cert_type_usage($pdo, $type) === 0): ?>
                  <button class="btn btn-sm btn-outline-danger" type="submit" name="remove_type" value="<?= $k ?>" data-type-name="<?= e($type) ?>" formnovalidate>Remove</button>
                <?php else: ?>
                  <span class="small text-secondary text-nowrap" title="Used by a certificate or template. Switch off Offered instead.">In use</span>
                <?php endif; ?>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr class="fee-new-row" id="fee-new-row" <?= $error !== '' && $errorSection === 'fees' && $postString('new_type_name') !== '' ? '' : 'hidden' ?>>
            <td><input class="form-control form-control-sm" id="new_type_name" name="new_type_name" maxlength="40" placeholder="Name, e.g. Certificate of Late Registration" value="<?= e($errorSection === 'fees' ? $postString('new_type_name') : '') ?>" aria-label="New certificate name"></td>
            <td class="text-center"><span class="small text-secondary">on</span></td>
            <td><div class="input-group input-group-sm fee-input"><span class="input-group-text">₱</span><input class="form-control" type="number" min="0" step="1" name="new_type_regular" placeholder="100" aria-label="New certificate regular fee"></div></td>
            <td><div class="input-group input-group-sm fee-input"><span class="input-group-text">₱</span><input class="form-control" type="number" min="0" step="1" name="new_type_pending" placeholder="same" aria-label="New certificate fee with a pending case"></div></td>
            <td class="text-center"><input class="form-check-input" type="checkbox" name="new_type_conduct" value="1" aria-label="New certificate is about good conduct"></td>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-teal" id="fee-new-cancel">Cancel</button></td>
          </tr>
        </tfoot>
      </table>
      </div>
      <div class="fee-add-wrap"><button type="button" class="btn btn-sm btn-outline-teal" id="fee-new-open">+ Add certificate type</button></div>

      <h3 class="settings-sub">Control number and receipts</h3>
      <div class="settings-form-grid settings-cols-3">
        <div>
          <label class="form-label" for="control_prefix">Control-number prefix</label>
          <input class="form-control text-uppercase" id="control_prefix" name="control_prefix" maxlength="8" value="<?= e(control_prefix($pdo)) ?>" placeholder="TWL">
          <p class="form-text mb-0">Example: <strong id="control-preview"><?= e(control_prefix($pdo)) ?>-<?= date('Y') ?>-000001</strong></p>
        </div>
        <div>
          <label class="form-label" for="cash_ticket_price">Price of one cash ticket</label>
          <div class="input-group"><span class="input-group-text">₱</span>
            <input class="form-control" id="cash_ticket_price" name="cash_ticket_price" type="number" min="1" max="1000" step="1" value="<?= (int)$cashTicketPrice ?>" required></div>
          <p class="form-text mb-0">A ₱100 certificate is <strong id="ticket-preview"><?= (int)floor(100 / $cashTicketPrice) ?></strong> tickets.</p>
        </div>
        <div>
          <label class="form-label" for="cash_ticket_stub_size">Pieces per cash-ticket stub</label>
          <input class="form-control" id="cash_ticket_stub_size" name="cash_ticket_stub_size" type="number" min="10" max="5000" step="1" value="<?= (int)$ticketStubSize ?>" required>
          <p class="form-text mb-0">Cash tickets have no printed numbers; BrgyTrace counts the pieces in each stub.</p>
        </div>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save fees and receipts</button>
    </form>
  </section>

  <!-- 3 -->
  <section class="card-box settings-card" id="certificate-templates">
    <div class="settings-head"><span class="settings-num">3</span><div><h2>Certificate templates<?= help_link('set-templates', 'Certificate templates') ?></h2><p>One Word file for each certificate that is offered.</p></div></div>
    <?php if ($error && $errorSection === 'templates'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <?php
      $typesWithTemplate = [];
      foreach ($certificateTemplates as $t) { if ($t['is_active']) { $typesWithTemplate[$t['cert_type']] = true; } }
      $missingTemplates = array_keys(array_filter(cert_fee_table($pdo), static fn($r, $type) => $r['enabled'] && empty($typesWithTemplate[$type]), ARRAY_FILTER_USE_BOTH));
    ?>
    <?php if ($missingTemplates): ?>
      <div class="alert alert-warning py-2 small">No active template yet for: <strong><?= e(implode(', ', $missingTemplates)) ?></strong>. These cannot be printed until one is uploaded.</div>
    <?php endif; ?>
    <form method="post" enctype="multipart/form-data" class="certificate-template-upload">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="templates">
      <input type="hidden" name="template_action" value="upload">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="template_cert_type">For which certificate?</label>
          <select class="form-select" id="template_cert_type" name="template_cert_type" required>
            <?php foreach (cert_enabled_types($pdo) as $type => $feeRow): ?>
              <option value="<?= e($type) ?>" <?= $templateCertType === $type ? 'selected' : '' ?>><?= e($type) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="template_name">Template name</label>
          <input class="form-control" id="template_name" name="template_name" maxlength="100" value="<?= e($templateName) ?>" placeholder="e.g. Barangay Clearance 2026" required>
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="template_file">Word file (.docx, up to 10 MB)</label>
          <div class="template-dropzone" id="template-dropzone">
            <p>Choose a .docx file or drag it here.</p>
            <input class="form-control" type="file" id="template_file" name="template_file" accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document" required>
            <span class="form-text" id="template-file-name">No file selected</span>
          </div>
          <p class="form-text mb-0">In the Word file, type placeholders such as <code>{{resident_name}}</code> where the details go. <a href="help.php#set-templates">See all placeholders</a></p>
        </div>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Upload template</button>
    </form>

    <div class="certificate-template-list">
      <h3>Uploaded templates</h3>
      <?php if (!$certificateTemplates): ?>
        <p class="small text-secondary mb-0">No templates uploaded yet.</p>
      <?php else: ?>
        <?php foreach ($certificateTemplates as $template): ?>
          <div class="certificate-template-row">
            <div class="certificate-template-info">
              <strong><?= e($template['template_name']) ?></strong>
              <span><?= e($template['cert_type']) ?> · Added <?= e(date('M j, Y', strtotime($template['created_at']))) ?></span>
            </div>
            <div class="certificate-template-badges">
              <?= $template['is_default'] ? '<span class="pill pill-green">Default</span>' : '' ?>
              <?= $template['is_active'] ? '' : '<span class="pill pill-grey">Inactive</span>' ?>
            </div>
            <div class="certificate-template-actions">
              <div class="certificate-template-slot certificate-template-slot-default">
              <?php if (!$template['is_default']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="section" value="templates"><input type="hidden" name="template_action" value="set_default"><input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>"><button class="btn btn-sm btn-outline-teal">Make default</button></form>
              <?php endif; ?>
              </div>
              <form method="post" class="certificate-template-slot certificate-template-slot-active"><?= csrf_field() ?><input type="hidden" name="section" value="templates"><input type="hidden" name="template_action" value="toggle_active"><input type="hidden" name="template_id" value="<?= (int)$template['id'] ?>"><button class="btn btn-sm btn-outline-teal"><?= $template['is_active'] ? 'Deactivate' : 'Activate' ?></button></form>
              <div class="certificate-template-slot certificate-template-slot-remove">
            <?php if ((int)$template['usage_count'] > 0): ?>
              <span class="certificate-template-used">Used by <?= (int)$template['usage_count'] ?> certificate<?= (int)$template['usage_count'] === 1 ? '' : 's' ?></span>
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
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </section>

  <!-- 4 -->
  <section class="card-box settings-card" id="resident-import">
    <div class="settings-head"><span class="settings-num">4</span><div><h2>Resident list<?= help_link('set-residents', 'Resident list') ?></h2><p>Residents now in BrgyTrace: <strong><?= number_format($residentCount) ?></strong></p></div></div>
    <?php $rsMode = resident_source_mode($pdo); ?>
    <form method="post" class="resident-source-form" data-confirm-title="Change where the resident list comes from?" data-confirm="With BIMS, the secretary is reminded to upload the resident template again and to export new residents for BIMS. With its own list, there are no BIMS reminders: residents are imported from Excel and added in BrgyTrace." data-confirm-ok="Save">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="resident_source">
      <fieldset class="ordinance-box">
        <legend class="form-label">Where does the resident list come from?</legend>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="resident_source" id="rs-own" value="own" <?= $rsMode === 'own' ? 'checked' : '' ?>>
          <label class="form-check-label" for="rs-own"><strong>Own list</strong> &middot; the barangay&rsquo;s Excel list or RBI, kept in BrgyTrace. No BIMS.</label>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="resident_source" id="rs-bims" value="bims" <?= $rsMode === 'bims' ? 'checked' : '' ?>>
          <label class="form-check-label" for="rs-bims"><strong>BIMS</strong> &middot; upload the resident template again every
            <input class="form-control form-control-sm d-inline-block mx-1" style="width:80px" type="number" min="30" max="730" step="1" name="dilg_sync_days" value="<?= bims_sync_days($pdo) ?>" aria-label="Days between template uploads"> days, and export new residents to BIMS.</label>
        </div>
        <p class="form-text mb-0">With <em>Own list</em>, the secretary sees no BIMS reminders, and residents imported from a file are labelled &ldquo;Excel import&rdquo;.</p>
      </fieldset>
      <button class="btn btn-teal px-4 mt-2 mb-3" type="submit">Save</button>
    </form>
    <?php if ($error && in_array($errorSection, ['residents', 'resident_source'], true)): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <p class="small mb-2">The secretary uploads the resident list CSV in <b>Residents → Resident list file</b>. Every row is shown first, and nothing is saved until the secretary presses Confirm.</p>
    <a class="btn btn-outline-teal" href="settings.php?download=residents_template">Download a blank template</a>
    <form method="post" action="residents_export.php" enctype="multipart/form-data" class="settings-csv-upload mt-3">
      <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="from" value="settings">
      <label class="form-label fw-semibold mb-1" for="settings-residents-csv">Upload resident list (.csv)</label>
      <div class="d-flex flex-wrap gap-2 align-items-center">
        <input class="form-control" style="max-width:420px" id="settings-residents-csv" type="file" name="residents_csv" accept=".csv,text/csv" required>
        <button class="btn btn-teal">Upload and preview</button>
      </div>
      <p class="form-text mb-0">Use the blank template&rsquo;s columns, saved as CSV, at most 2 MB. You see every row first; nothing is saved until you press Confirm.</p>
      <?php if (!empty($_SESSION['settings_csv_error'])): ?><div class="alert alert-warning py-2 small mt-2 mb-0" role="alert"><?= e($_SESSION['settings_csv_error']) ?></div><?php unset($_SESSION['settings_csv_error']); endif; ?>
    </form>
  </section>

  <!-- 5 -->
  <section class="card-box settings-card" id="backups">
    <div class="settings-head"><span class="settings-num">5</span><div><h2>Backup<?= help_link('set-backup', 'Backup') ?></h2><p>A copy of all records is saved every day.<?= $lastBackup !== '' ? ' Last backup: ' . e(date('M j, Y, g:i A', strtotime($lastBackup))) . '.' : '' ?></p></div></div>
    <?php if ($error && $errorSection === 'backups'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" data-confirm-builder="backup-settings">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="backups">
      <h3 class="settings-sub">When</h3>
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="backup_time">Back up every day at</label>
          <input class="form-control" type="time" id="backup_time" name="backup_time" value="<?= e($backupTime) ?>" required>
        </div>
        <div>
          <label class="form-label" for="backup_keep_daily">Keep daily backups for</label>
          <div class="input-group">
            <input class="form-control" type="number" id="backup_keep_daily" name="backup_keep_daily" min="1" max="90" step="1" value="<?= (int)$backupKeep ?>" required>
            <span class="input-group-text">days</span>
          </div>
        </div>
      </div>
      <h3 class="settings-sub">Where</h3>
      <div class="settings-form-grid">
        <div class="settings-form-full">
          <label class="form-label" for="backup_main_folder">Folder on this computer</label>
          <div class="input-group">
            <input class="form-control" id="backup_main_folder" name="backup_main_folder" maxlength="200" value="<?= e(local_backup_directory()) ?>">
            <button class="btn btn-outline-teal" type="button" data-browse="backup_main_folder">Browse</button>
          </div>
        </div>
        <div class="settings-form-full">
          <label class="form-label" for="backup_drive_folder">Second copy on a USB drive or cloud folder <span class="fw-normal text-secondary">(optional)</span></label>
          <div class="input-group">
            <input class="form-control" id="backup_drive_folder" name="backup_drive_folder" maxlength="200" value="<?= e($backupDrive) ?>" placeholder="e.g. E:\BrgyTraceBackups">
            <button class="btn btn-outline-teal" type="button" data-browse="backup_drive_folder">Browse</button>
          </div>
          <p class="form-text mb-0">Status: <span class="pill <?= str_starts_with($driveStatus, 'Saved') ? 'pill-green' : ($driveStatus === 'Not set up' ? 'pill-grey' : 'pill-amber') ?>"><?= e($driveStatus) ?></span></p>
        </div>
      </div>
      <p class="form-text">Every backup is sealed with the backup key below before it is saved here or copied to the drive.</p>
      <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-teal px-4" type="submit">Save backup settings</button>
        <a class="btn btn-outline-teal" href="backup.php">Open Backup page</a>
      </div>
    </form>
    <h3 class="settings-sub mt-4" id="backup-key">Backup key <span class="fw-normal small"><?= $hasBackupKey ? '<span class="pill pill-green">Set up</span>' : '<span class="pill pill-amber">Not set up</span>' ?></span></h3>
    <p class="small mb-2">Backups are sealed with a key pair. The <b>public key</b> stays on this computer (<code><?= e(BACKUP_PUBLIC_KEY_PATH) ?></code>) and can only lock backups. The <b>private key</b> is needed to restore a backup. It is downloaded once, locked with the passphrase you type here, and is not kept on this computer or in the database.<?= $hasBackupKey && $keyCreatedAt !== '' ? ' Set up on ' . e(date('M j, Y', strtotime($keyCreatedAt))) . '.' : '' ?></p>
    <?php if (!$hasBackupKey): ?><div class="alert alert-warning py-2 small">No backup can be saved until the backup key is set up.</div><?php endif; ?>
    <form method="post" id="backup-key-form" data-confirm-title="<?= $hasBackupKey ? 'Replace the backup key?' : 'Create the backup key?' ?>" data-confirm-ok="Create and download"
          data-confirm="<?= $hasBackupKey ? 'Backups made from now on need the NEW private key. Keep the old private key too: older backups still need it.' : 'The private key file downloads now. Save it on the Punong Barangay’s USB drive.' ?>">
      <?= csrf_field() ?><input type="hidden" name="section" value="backup_key">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="key_passphrase">Passphrase of the private key <span class="fw-normal text-secondary">(at least 12 characters)</span></label>
          <input class="form-control" type="password" id="key_passphrase" name="key_passphrase" minlength="12" autocomplete="new-password" required>
        </div>
        <div>
          <label class="form-label" for="key_passphrase_confirm">Type it again</label>
          <input class="form-control" type="password" id="key_passphrase_confirm" name="key_passphrase_confirm" minlength="12" autocomplete="new-password" required>
        </div>
        <?php if ($hasBackupKey): ?>
        <div>
          <label class="form-label" for="replace_key">To make a new key, type REPLACE</label>
          <input class="form-control" id="replace_key" name="replace_key" autocomplete="off" required pattern="REPLACE">
        </div>
        <?php endif; ?>
      </div>
      <p class="form-text fw-semibold mb-0" style="color:var(--attn-text)">Save this file on the Punong Barangay's USB drive. It is needed to restore a backup and is not kept on this computer. Write the passphrase on paper and keep it with the Punong Barangay, apart from the drive.</p>
      <button class="btn btn-teal px-4 mt-3" type="submit"><?= $hasBackupKey ? 'Make a new key and download the private key' : 'Create the key and download the private key' ?></button>
    </form>
  </section>

  <!-- 6 -->
  <section class="card-box settings-card" id="security">
    <div class="settings-head"><span class="settings-num">6</span><div><h2>Sign-in security<?= help_link('set-security', 'Security') ?></h2><p>Protects accounts when someone guesses passwords or leaves the computer.</p></div></div>
    <?php if ($error && $errorSection === 'security'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="form-check form-switch mb-3">
      <?= csrf_field() ?><input type="hidden" name="section" value="other_devices"><input type="hidden" name="allow_other_devices" value="0">
      <input class="form-check-input" type="checkbox" role="switch" id="allow-other-devices" name="allow_other_devices" value="1" <?= devices_enabled($pdo) ? 'checked' : '' ?> onchange="this.form.submit()">
      <label class="form-check-label fw-semibold" for="allow-other-devices">Allow other devices</label>
      <div class="form-text">Off: BrgyTrace is used on this computer only. On: approved barangay computers may open it over the hall network, and each account can be signed in on one device at a time.</div>
    </form>
    <?php if (devices_enabled($pdo)): $serverAddresses = server_addresses(); ?>
    <div class="card-box p-3 mb-3 settings-address">
      <strong>Address to type on other barangay computers</strong>
      <?php if ($serverAddresses): ?>
        <?php foreach ($serverAddresses as $address): ?><div><code class="fs-6"><?= e($address) ?></code></div><?php endforeach; ?>
      <?php else: ?>
        <div class="text-secondary">This computer has no network address yet. Connect it to the barangay network.</div>
      <?php endif; ?>
      <div class="form-text">Desktop and laptop computers only. A new computer must be approved first on <a href="devices.php">Devices</a>.</div>
    </div>
    <?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="security">
      <div class="settings-form-grid settings-cols-3">
        <div>
          <label class="form-label" for="session_timeout_minutes">Sign out a user who is idle for</label>
          <select class="form-select" id="session_timeout_minutes" name="session_timeout_minutes" required>
            <?php foreach ($sessionTimeoutOptions as $minutes): ?>
              <option value="<?= $minutes ?>" <?= $sessionTimeoutMinutes === $minutes ? 'selected' : '' ?>><?= $minutes ?> minutes</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="max_failed_logins">Lock an account after</label>
          <select class="form-select" id="max_failed_logins" name="max_failed_logins" required>
            <?php foreach ($failedAttemptOptions as $attempts): ?>
              <option value="<?= $attempts ?>" <?= $maxFailedLogins === $attempts ? 'selected' : '' ?>><?= $attempts ?> wrong passwords</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="form-label" for="lock_minutes">Keep it locked for</label>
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

  <!-- 7 -->
  <section class="card-box settings-card" id="retention">
    <div class="settings-head"><span class="settings-num">7</span><div><h2>Old blotter records<?= help_link('set-retention', 'Blotter retention') ?></h2><p>Pending cases are never removed.</p></div></div>
    <?php if ($error && $errorSection === 'retention'): ?><div class="alert alert-warning py-2 small"><?= e($error) ?></div><?php endif; ?>
    <form method="post" data-confirm-builder="retention" data-purge-count="<?= $purgeCount ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="section" value="retention">
      <div class="settings-form-grid">
        <div>
          <label class="form-label" for="retention_years">Keep settled, dismissed and closed cases for</label>
          <div class="input-group">
            <input class="form-control" type="number" min="0" max="50" id="retention_years" name="retention_years" value="<?= $retentionYears ?>">
            <span class="input-group-text">years</span>
          </div>
          <div class="form-text">0 keeps every case, with no time limit.</div>
        </div>
        <div class="d-flex align-items-end">
          <div class="form-check mb-2">
            <input class="form-check-input" type="checkbox" id="purge" name="purge" value="1" <?= $purgeCount ? '' : 'disabled' ?>>
            <label class="form-check-label" for="purge"><?= $purgeCount ? 'Also remove the ' . $purgeCount . ' older closed case' . ($purgeCount === 1 ? '' : 's') . ' now' : ($retentionYears === 0 ? 'Every case is kept' : 'No closed cases are older than this') ?></label>
          </div>
        </div>
      </div>
      <button class="btn btn-teal px-4 mt-3" type="submit">Save</button>
    </form>
  </section>
</div>
<script>
// Signing officials: add and remove rows; live examples for the control number and ticket count
(() => {
  const rows = document.getElementById('signer-rows');
  const bind = row => row.querySelector('.signer-remove').addEventListener('click', () => {
    if (rows.children.length > 1) { row.remove(); } else { row.querySelectorAll('input').forEach(i => { if (i.type === 'checkbox') { i.checked = false; } else { i.value = ''; } }); }
  });
  rows.querySelectorAll('.signer-row').forEach(bind);
  document.getElementById('signer-add').addEventListener('click', () => {
    const row = rows.firstElementChild.cloneNode(true);
    row.querySelectorAll('input').forEach(i => { if (i.type === 'checkbox') { i.checked = false; } else { i.value = ''; } });
    rows.appendChild(row); bind(row); row.querySelector('input').focus();
  });
  // Duty-day ticks are copied into the hidden field next to them ("Mon,Tue").
  document.addEventListener('change', ev => {
    const box = ev.target.closest('.duty-days input[type=checkbox]');
    if (!box) { return; }
    const group = box.closest('.duty-days');
    const hidden = group.parentElement.querySelector('input[type=hidden]');
    hidden.value = [...group.querySelectorAll('input:checked')].map(i => i.value).join(',');
  });
  const newRow = document.getElementById('fee-new-row'), openNew = document.getElementById('fee-new-open');
  const showNew = on => { newRow.hidden = !on; openNew.hidden = on;
    if (on) { newRow.querySelector('input').focus(); } else { newRow.querySelectorAll('input').forEach(i => { i.type === 'checkbox' ? i.checked = false : i.value = ''; }); } };
  openNew.addEventListener('click', () => showNew(true));
  document.getElementById('fee-new-cancel').addEventListener('click', () => showNew(false));
  if (!newRow.hidden) { openNew.hidden = true; }
  const ordNo = document.getElementById('ordinance_no'), ordYr = document.getElementById('ordinance_year'), ordPrev = document.getElementById('ordinance-preview');
  const ordKind = document.getElementById('ordinance_kind');
  const ordUpdate = () => { ordPrev.textContent = ordNo.value.trim() && ordYr.value.trim()
    ? (ordKind.value.trim() || 'Revenue Ordinance') + ' No. ' + ordNo.value.trim() + ', Series of ' + ordYr.value.trim() : 'Revenue ordinance not yet entered'; };
  ordNo.addEventListener('input', ordUpdate); ordYr.addEventListener('input', ordUpdate); ordKind.addEventListener('input', ordUpdate);
  const prefix = document.getElementById('control_prefix'), preview = document.getElementById('control-preview');
  prefix.addEventListener('input', () => {
    preview.textContent = (prefix.value.toUpperCase().replace(/[^A-Z0-9]/g, '') || 'PREFIX') + '-<?= date('Y') ?>-000001';
  });
  const price = document.getElementById('cash_ticket_price'), tickets = document.getElementById('ticket-preview');
  price.addEventListener('input', () => { const p = parseInt(price.value, 10); tickets.textContent = p > 0 ? Math.floor(100 / p) : '—'; });
})();
</script>
<script>
// Popups before saving settings that are hard to undo
(() => {
  const B = window.BrgyConfirmBuilders = window.BrgyConfirmBuilders || {};
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const peso = v => '₱' + Number(v || 0).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  // Fee boxes: the arrows move by ₱1; the mouse wheel never changes a fee; a fee with centavos can still be
  // saved after the warning (its box accepts centavos only for that save).
  const FEE_BOXES = 'input[name^="fee_regular"], input[name^="fee_pending"], input[name="new_type_regular"], input[name="new_type_pending"]';
  document.querySelectorAll(FEE_BOXES).forEach(box => {
    box.addEventListener('wheel', ev => { if (document.activeElement === box) { ev.preventDefault(); box.blur(); } }, { passive: false });
    box.addEventListener('input', () => { box.step = '1'; });
  });
  document.addEventListener('click', ev => {
    const button = ev.target.closest && ev.target.closest('button[type="submit"], button:not([type]), input[type="submit"]');
    const form = button && button.form;
    if (!form || form.dataset.confirmBuilder !== 'fee-table') return;
    form.querySelectorAll(FEE_BOXES).forEach(box => {
      box.step = box.value !== '' && !Number.isInteger(Number(box.value)) ? 'any' : '1';
    });
  }, true);
  B['fee-table'] = (form, submitter) => {
    if (submitter && submitter.name === 'remove_type') {
      return { title: 'Remove this certificate type?', ok: 'Remove', tone: 'danger',
        html: `<p><strong>${esc(submitter.dataset.typeName)}</strong> will no longer appear in the certificate list.</p><div class="confirm-warn">It has not been used by any certificate or template. Other changes in the fee table are saved at the same time.</div>` };
    }
    const changes = [];
    const nn = form.elements.new_type_name;
    if (nn && nn.value.trim() !== '') {
      const reg = form.elements.new_type_regular.value, pen = form.elements.new_type_pending.value;
      if (reg === '') { form.elements.new_type_regular.setCustomValidity('Enter the regular fee.'); form.elements.new_type_regular.reportValidity();
        form.elements.new_type_regular.addEventListener('input', e => e.target.setCustomValidity(''), { once: true }); return false; }
      changes.push(['New certificate type', '', '—', nn.value.trim() + ' · ' + peso(reg) + ' / ' + peso(pen === '' ? reg : pen) + ' with a pending case']);
    }
    form.querySelectorAll('tbody tr').forEach(tr => {
      const type = tr.cells[0].textContent.trim();
      if (tr.closest('tfoot')) return;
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
    const ordText = (k, no, yr) => (no.trim() && yr.trim()) ? (k.trim() || 'Revenue Ordinance') + ' No. ' + no.trim() + ', Series of ' + yr.trim() : '(none)';
    const on = form.elements.ordinance_no, oy = form.elements.ordinance_year, ok = form.elements.ordinance_kind;
    if (on && oy && ok && (on.value.trim() !== on.defaultValue.trim() || oy.value.trim() !== oy.defaultValue.trim() || ok.value.trim() !== ok.defaultValue.trim())) {
      changes.push(['Revenue ordinance', '', ordText(ok.defaultValue, on.defaultValue, oy.defaultValue), ordText(ok.value, on.value, oy.value)]);
    }
    ['control_prefix'].forEach(n => {
      const i = form.elements[n];
      const norm = v => n === 'control_prefix' ? v.toUpperCase().replace(/[^A-Z0-9]/g, '') : v.trim();
      if (i && norm(i.value) !== norm(i.defaultValue)) changes.push([n === 'fee_ordinance' ? 'Revenue ordinance' : 'Control-number prefix', '', norm(i.defaultValue) || '(none)', norm(i.value) || '(none)']);
    });
    const tp = form.elements.cash_ticket_price;
    if (tp && Number(tp.value) !== Number(tp.defaultValue)) changes.push(['Price of one cash ticket', '', peso(tp.defaultValue), peso(tp.value)]);
    // The fee with a pending case cannot be lower than the regular fee.
    for (const tr of form.querySelectorAll('.fee-table tbody tr')) {
      const reg = tr.querySelector('input[name^="fee_regular"]'), pen = tr.querySelector('input[name^="fee_pending"]');
      if (reg && pen && pen.value !== '' && reg.value !== '' && Number(pen.value) < Number(reg.value)) {
        pen.setCustomValidity('The fee with a pending case cannot be lower than the regular fee (' + peso(reg.value) + ').');
        pen.reportValidity(); pen.addEventListener('input', () => pen.setCustomValidity(''), { once: true }); return false;
      }
    }
    // Fees with centavos are allowed, but barangay fees are usually whole pesos: ask first.
    const centavos = Array.from(form.querySelectorAll(FEE_BOXES))
      .filter(i => i.value !== '' && !Number.isInteger(Math.round(Number(i.value) * 100) / 100)).map(i => peso(i.value));
    const centavoWarn = centavos.length
      ? `<div class="confirm-warn"><strong>Fees are usually whole pesos. Save ${esc([...new Set(centavos)].join(', '))}?</strong></div>` : '';
    if (!changes.length && !centavos.length) return null;
    const rows = changes.map(([a, b, o, n]) => `<tr><th>${esc(a)}${b ? '<br><span class="fw-normal">' + esc(b) + '</span>' : ''}</th><td><span class="confirm-change-old">${esc(o)}</span> → ${esc(n)}</td></tr>`).join('');
    return { title: 'Save these fee changes?', ok: 'Save fee table',
      html: `${centavoWarn}<table class="confirm-summary">${rows}</table><div class="confirm-warn">New requests use the new values. Certificates already requested keep their fee. Check that the values match the revenue ordinance.</div>` };
  };
  B['backup-settings'] = () => null;
  // After the private key downloads the page stays; reload it so the key shows as set up.
  const keyForm = document.getElementById('backup-key-form');
  if (keyForm) keyForm.addEventListener('submit', () => {
    const a = keyForm.elements.key_passphrase, b = keyForm.elements.key_passphrase_confirm;
    if (a.value !== b.value || keyForm.dataset.confirmed !== '1') return;   // only the confirmed submit downloads
    setTimeout(() => location.reload(), 2500);
  });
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
    <div style="padding:0 16px 10px;">
      <div class="d-flex align-items-center gap-2 flex-wrap">
        <span class="small fw-semibold">Drives:</span>
        <span id="fp-drives" class="d-flex gap-2 flex-wrap"></span>
        <button class="btn btn-outline-secondary btn-sm ms-auto" type="button" id="fp-refresh">Refresh</button>
      </div>
      <div id="fp-drives-note" class="small mt-1" style="color:var(--attn)" hidden></div>
    </div>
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
  let targetInput = null, current = '', canSelect = false, canWrite = false;
  const drivesBox = document.getElementById('fp-drives');
  const drivesNote = document.getElementById('fp-drives-note');

  // Drives are checked again every time the picker opens and when Refresh is pressed.
  async function loadDrives() {
    drivesBox.replaceChildren();
    drivesNote.hidden = true;
    try {
      const res = await fetch('folder_browser.php?drives=1&t=' + Date.now(), { credentials: 'same-origin', cache: 'no-store' });
      const data = await res.json();
      (data.drives || []).forEach(d => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + (d.usb ? 'btn-teal' : 'btn-outline-teal');
        b.textContent = d.label;
        b.addEventListener('click', () => load(d.path));
        drivesBox.append(b);
      });
      drivesNote.textContent = data.note || '';
      drivesNote.hidden = !data.note;
    } catch (e) { drivesNote.textContent = 'Could not check the drives. Press Refresh.'; drivesNote.hidden = false; }
  }

  const showError = msg => { errorBox.textContent = msg || ''; errorBox.hidden = !msg; };

  async function load(path) {
    showError('');
    try {
      const res = await fetch('folder_browser.php?path=' + encodeURIComponent(path) + '&t=' + Date.now(), { credentials: 'same-origin', cache: 'no-store' });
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
    canWrite = !!data.writable;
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
    loadDrives();
    load(input.value.trim());
  }
  const close = () => { picker.style.display = 'none'; picker.hidden = true; };

  document.querySelectorAll('[data-browse]').forEach(btn => {
    btn.addEventListener('click', () => open(document.getElementById(btn.dataset.browse)));
  });
  document.getElementById('fp-refresh').addEventListener('click', () => { loadDrives(); load(current); });
  document.getElementById('fp-cancel').addEventListener('click', close);
  picker.addEventListener('click', e => { if (e.target === picker) close(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && picker.style.display === 'flex') close(); });
  document.getElementById('fp-select').addEventListener('click', () => {
    if (!canSelect) return;
    if (!canWrite) { showError('BrgyTrace cannot save files in this folder. The USB may be write-protected or full. Choose another folder.'); return; }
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
