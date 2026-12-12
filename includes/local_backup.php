<?php

/**
 * True when BrgyTrace can really save a file in $dir: writes a small test file, reads it back and removes it.
 * (is_writable() is not reliable on Windows, especially for USB drives.)
 */
function local_backup_can_write(string $dir): bool {
    if ($dir === '' || !@is_dir($dir)) { return false; }
    $file = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . '.brgytrace-write-test-' . bin2hex(random_bytes(4));
    $ok = @file_put_contents($file, 'BrgyTrace write test') === 20 && @filesize($file) === 20;
    @unlink($file);
    return $ok && !file_exists($file);
}

function local_backup_default_directory(): string {
    return rtrim(dirname(__DIR__, 4), '\\/') . DIRECTORY_SEPARATOR . 'BrgyTraceBackups';
}

/** The main backup folder: the one chosen in Settings, or the default one. */
function local_backup_directory(): string {
    $chosen = '';
    try {
        if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $chosen = trim(app_setting($GLOBALS['pdo'], 'backup_main_folder', ''));
        }
    } catch (Throwable $ex) {
        $chosen = '';
    }
    return $chosen === '' ? local_backup_default_directory() : rtrim($chosen, '\\/');
}

/* ---- Uploaded files (logos, watermark and Word templates) ---- */

function local_backup_seals_directory(): string {
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'barangay-seals';
}

function local_backup_templates_directory(): string {
    return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'BrgyTraceCertificateTemplates';
}

/** The uploaded-files zip that goes with a database backup: same name, ending .files.zip */
function local_backup_files_zip_path(string $sqlPath): string {
    return (string)preg_replace('/\.sql\z/', '.files.zip', $sqlPath);
}

function create_local_backup_files(string $sqlPath): void {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is not enabled, so uploaded files cannot be backed up.');
    }
    $zipPath = local_backup_files_zip_path($sqlPath);
    $temporaryZip = $zipPath . '.tmp';
    if (is_file($temporaryZip)) {
        unlink($temporaryZip);
    }

    $zip = new ZipArchive();
    if ($zip->open($temporaryZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the uploaded-files backup.');
    }

    $folders = [
        'seals'     => [local_backup_seals_directory(), '/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i'],
        'templates' => [local_backup_templates_directory(), '/\A[a-f0-9]{32}\.docx\z/i'],
    ];
    foreach ($folders as $prefix => $folder) {
        [$directory, $pattern] = $folder;
        if (!is_dir($directory)) {
            continue;
        }
        foreach (scandir($directory) ?: [] as $name) {
            $file = $directory . DIRECTORY_SEPARATOR . $name;
            if (preg_match($pattern, $name) && is_file($file)) {
                $zip->addFile($file, $prefix . '/' . $name);
            }
        }
    }
    // A zip without entries is not written, so always include a small note.
    $zip->addFromString('README.txt', "BrgyTrace uploaded files backup (logos, watermark and certificate templates)\n");

    if (!$zip->close()) {
        if (is_file($temporaryZip)) {
            unlink($temporaryZip);
        }
        throw new RuntimeException('Could not finish the uploaded-files backup.');
    }
    if (!rename($temporaryZip, $zipPath)) {
        if (is_file($temporaryZip)) {
            unlink($temporaryZip);
        }
        throw new RuntimeException('Could not finalize the uploaded-files backup.');
    }
}

function restore_local_backup_files(string $zipPath): void {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is not enabled, so uploaded files cannot be restored.');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('The uploaded-files backup could not be opened.');
    }

    $targets = [
        'seals'     => [local_backup_seals_directory(), '/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', 0755, 0644],
        'templates' => [local_backup_templates_directory(), '/\A[a-f0-9]{32}\.docx\z/i', 0700, 0600],
    ];
    try {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string)$zip->getNameIndex($i);
            if (!preg_match('#\A(seals|templates)/([^/]+)\z#', $entry, $parts)) {
                continue;
            }
            [$directory, $pattern, $directoryMode, $fileMode] = $targets[$parts[1]];
            if (!preg_match($pattern, $parts[2])) {
                continue;
            }
            $stat = $zip->statIndex($i);
            if (!$stat || $stat['size'] < 1 || $stat['size'] > 12 * 1024 * 1024) {
                continue;
            }
            if (!is_dir($directory) && !mkdir($directory, $directoryMode, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create a folder for the restored uploaded files.');
            }
            $contents = $zip->getFromIndex($i);
            if ($contents === false) {
                throw new RuntimeException('Could not read an uploaded file from the backup.');
            }
            $target = $directory . DIRECTORY_SEPARATOR . $parts[2];
            if (file_put_contents($target, $contents) === false) {
                throw new RuntimeException('Could not restore an uploaded file.');
            }
            @chmod($target, $fileMode);
        }
    } finally {
        $zip->close();
    }
}

/** The latest daily backup time that has already passed: today's, or yesterday's if today's is still ahead. */
function local_backup_last_slot(PDO $pdo, DateTimeImmutable $now): DateTimeImmutable {
    $time = app_setting($pdo, 'backup_time', '20:00');
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
        $time = '20:00';
    }
    $slot = new DateTimeImmutable($now->format('Y-m-d') . ' ' . $time);
    return $now < $slot ? $slot->modify('-1 day') : $slot;
}

function local_backup_is_due(PDO $pdo, DateTimeImmutable $now): bool {
    if (app_setting($pdo, 'backup_enabled', '1') !== '1') {
        return false;
    }

    // A backup missed while the computer was off or asleep runs the next time BrgyTrace is opened.
    $scheduledAt = local_backup_last_slot($pdo, $now);

    $scheduleUpdated = app_setting($pdo, 'backup_schedule_updated_at', '1970-01-01 00:00:00');
    $scheduleUpdatedTimestamp = strtotime($scheduleUpdated);
    if ($scheduleUpdatedTimestamp !== false && $scheduledAt->getTimestamp() < $scheduleUpdatedTimestamp) {
        return false;
    }

    // Only a sealed file in this BrgyTrace's backup folder counts as a backup.
    $lastRun = local_backup_last_time($pdo);
    if ($lastRun === '') {
        return true;
    }
    return new DateTimeImmutable($lastRun) < $scheduledAt;
}

function create_local_backup(PDO $pdo): string {
    $directory = local_backup_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the local backup folder.');
    }

    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if (!$tables) {
        throw new RuntimeException('No database tables were found to back up.');
    }
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') {
        throw new RuntimeException('Could not determine which database to back up.');
    }

    $stamp = date('Ymd_His');
    $filename = 'brgytrace_legacy_' . $stamp . '.sql';
    $path = $directory . DIRECTORY_SEPARATOR . $filename;
    $temporaryPath = $path . '.tmp';
    $handle = fopen($temporaryPath, 'xb');
    if ($handle === false) {
        throw new RuntimeException('Could not create a local backup file.');
    }

    $complete = false;
    try {
        $write = static function (string $contents) use ($handle): void {
            $length = strlen($contents);
            $offset = 0;
            while ($offset < $length) {
                $written = fwrite($handle, substr($contents, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Could not write the local backup file.');
                }
                $offset += $written;
            }
        };

        $write("-- BrgyTrace local database backup\n");
        $quotedDatabase = '`' . str_replace('`', '``', $database) . '`';
        $write("SET NAMES utf8mb4;\nUSE {$quotedDatabase};\nSET FOREIGN_KEY_CHECKS=0;\n\n");

        foreach ($tables as $table) {
            $quotedTable = '`' . str_replace('`', '``', $table) . '`';
            $create = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_NUM);
            if (!$create || !isset($create[1])) {
                throw new RuntimeException('Could not read the schema for a database table.');
            }
            $write('DROP TABLE IF EXISTS ' . $quotedTable . ";\n" . $create[1] . ";\n\n");
        }

        foreach ($tables as $table) {
            $quotedTable = '`' . str_replace('`', '``', $table) . '`';
            $columns = $pdo->query('SHOW COLUMNS FROM ' . $quotedTable)->fetchAll(PDO::FETCH_COLUMN);
            $quotedColumns = array_map(static function ($column): string {
                return '`' . str_replace('`', '``', $column) . '`';
            }, $columns);
            $statement = $pdo->query('SELECT * FROM ' . $quotedTable);
            while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
                $values = [];
                foreach ($row as $value) {
                    if ($value === null) {
                        $values[] = 'NULL';
                    } else {
                        $quotedValue = $pdo->quote((string)$value);
                        if ($quotedValue === false) {
                            throw new RuntimeException('Could not encode a database value for the backup.');
                        }
                        $values[] = $quotedValue;
                    }
                }
                $write('INSERT INTO ' . $quotedTable . ' (' . implode(', ', $quotedColumns) . ') VALUES (' . implode(', ', $values) . ");\n");
            }
            $write("\n");
        }

        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        if (!fclose($handle)) {
            $handle = null;
            throw new RuntimeException('Could not finish writing the local backup file.');
        }
        $handle = null;
        if (!rename($temporaryPath, $path)) {
            throw new RuntimeException('Could not finalize the local backup file.');
        }
        $complete = true;
    } finally {
        if (is_resource($handle)) {
            fclose($handle);
        }
        if (!$complete && is_file($temporaryPath)) {
            unlink($temporaryPath);
        }
    }

    // Logos, watermark and Word templates go into a companion .files.zip with the same name.
    try {
        create_local_backup_files($path);
    } catch (Throwable $ex) {
        if (is_file($path)) {
            unlink($path);
        }
        throw $ex;
    }

    // Seal the database dump and the files zip into one .backup.enc with the public key; the plain files are deleted.
    return local_backup_seal_set($path);
}

function run_due_local_backup(PDO $pdo): ?string {
    $now = new DateTimeImmutable();
    if (!local_backup_is_due($pdo, $now)) {
        return null;
    }

    $directory = local_backup_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('Could not create the local backup folder.');
    }
    $lockPath = $directory . DIRECTORY_SEPARATOR . '.backup.lock';
    $lock = fopen($lockPath, 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not lock the local backup folder.');
    }

    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }
        $now = new DateTimeImmutable();
        if (!local_backup_is_due($pdo, $now)) {
            return null;
        }

        $path = create_local_backup($pdo);
        finish_local_backup($pdo, $path);
        $pdo->beginTransaction();
        try {
            save_app_setting($pdo, 'backup_last_run', $now->format('Y-m-d H:i:s'));
            $slot = local_backup_last_slot($pdo, $now);
            if ($now->getTimestamp() - $slot->getTimestamp() > 30 * 60) {
                save_app_setting($pdo, 'backup_last_missed', json_encode(['scheduled' => $slot->format('Y-m-d H:i:s'), 'done' => $now->format('Y-m-d H:i:s')]));
                audit($pdo, 'Scheduled local backup created', basename($path) . ' · missed backup of ' . $slot->format('M j, Y, g:i A') . ' (the computer was off or asleep)');
            } else {
                audit($pdo, 'Scheduled local backup created', basename($path));
            }
            $pdo->commit();
        } catch (PDOException $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
        return $path;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}


/* ---- Backup page helpers: keep rules, monthly copy, external drive, list, restore ---- */

/** Status of the second copy (USB drive) of the newest backup. */
function local_backup_drive_status(PDO $pdo): string {
    if (trim(app_setting($pdo, 'backup_drive_folder', '')) === '') {
        return 'Not set up';
    }
    $result = json_decode(app_setting($pdo, 'backup_drive_result', ''), true);
    return is_array($result) && isset($result['status']) ? (string)$result['status'] : 'Not copied yet';
}

function local_backup_keep_daily(PDO $pdo): int {
    $keep = (int)app_setting($pdo, 'backup_keep_daily', '14');
    return ($keep >= 1 && $keep <= 90) ? $keep : 14;
}

/** Time of the newest sealed backup file in the backup folder ('' when there is none). */
function local_backup_last_time(PDO $pdo): string {
    foreach (local_backup_list() as $file) {
        if (strpos($file['type'], 'Old') !== 0) {
            return date('Y-m-d H:i:s', $file['time']);
        }
    }
    return '';
}

/**
 * A backup recorded in the database (backup_last_run) with no matching file in the backup folder, for example one
 * made by an old copy of BrgyTrace on the same database. Returns the recorded time, or ''.
 */
function local_backup_unlisted_run(PDO $pdo): string {
    $recorded = app_setting($pdo, 'backup_last_run', '');
    $recordedTs = $recorded !== '' ? strtotime($recorded) : false;
    if ($recordedTs === false) {
        return '';
    }
    $last = local_backup_last_time($pdo);
    return ($last === '' || $recordedTs - strtotime($last) > 120) ? $recorded : '';
}

/** Backup files in the main folder, newest first. Sealed backups (.backup.enc) are the current kind. */
function local_backup_list(): array {
    $directory = local_backup_directory();
    $files = [];
    foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
        if (preg_match('/\Abrgytrace_\d{8}_\d{6}\.backup\.enc\z/', $name)) {
            $type = 'Daily';
        } elseif (preg_match('/\Amonthly_\d{6}\.backup\.enc\z/', $name)) {
            $type = 'Monthly';
        } elseif (preg_match('/\A(?:brgytrace_legacy_\d{8}_\d{6}|monthly_\d{6})\.sql\.enc\z/', $name)) {
            $type = 'Old (passphrase)';
        } elseif (preg_match('/\A(?:brgytrace_legacy_\d{8}_\d{6}|monthly_\d{6})\.sql\z/', $name)) {
            $type = 'Old (not sealed)';
        } else {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        // A daily backup's time is the time in its file name (when it was made), not the file's modified time.
        $time = preg_match('/_(\d{8}_\d{6})\./', $name, $m) && ($t = DateTimeImmutable::createFromFormat('Ymd_His', $m[1])) ? $t->getTimestamp() : (int)filemtime($path);
        $files[] = ['name' => $name, 'type' => $type, 'time' => $time, 'size' => (int)filesize($path)];
    }
    usort($files, static function (array $a, array $b): int { return $b['time'] <=> $a['time']; });
    return $files;
}

function finish_local_backup(PDO $pdo, string $path): void {
    $directory = local_backup_directory();
    // Monthly copy: one sealed file per month, always holding the latest backup of that month.
    @copy($path, $directory . DIRECTORY_SEPARATOR . 'monthly_' . date('Ym') . '.backup.enc');

    // Keep only the newest daily backups (7 or 14).
    $daily = array_values(array_filter(local_backup_list(), static fn(array $file): bool => $file['type'] === 'Daily'));
    foreach (array_slice($daily, local_backup_keep_daily($pdo)) as $old) {
        @unlink($directory . DIRECTORY_SEPARATOR . $old['name']);
    }

    // Copy 1: external drive folder (works with no internet). The file is already sealed with the public key.
    $drive = trim(app_setting($pdo, 'backup_drive_folder', ''));
    if ($drive === '') {
        $driveStatus = 'Not set up';
    } elseif (is_dir($drive) && is_writable($drive)) {
        // The second copy is the same file, already sealed with the public key: no passphrase is used.
        $driveStatus = @copy($path, rtrim($drive, '\\/') . DIRECTORY_SEPARATOR . basename($path)) ? 'Saved (encrypted)' : 'Drive copy failed';
        if ($driveStatus === 'Saved (encrypted)') {
            save_app_setting($pdo, 'backup_drive_last_copy', date('Y-m-d H:i:s'));
        }
    } else {
        $driveStatus = 'Drive not found';
    }
    save_app_setting($pdo, 'backup_drive_result', json_encode(['file' => basename($path), 'status' => $driveStatus, 'at' => date('Y-m-d H:i:s')]));
    // Settings left by the old passphrase design are not used and are removed.
    $pdo->exec("DELETE FROM app_settings WHERE setting_key IN ('backup_drive_status', 'backup_passphrase')");
    local_backup_write_anchor($pdo, basename($path), [$directory, $drive]);

    // Copy 2: cloud storage is off by default (Section 5.7.4). It may be turned on only for encrypted
    // archives with the Punong Barangay's written approval; sending needs internet, so only the status is kept here.
    $cloud = trim(app_setting($pdo, 'backup_cloud_account', ''));
    save_app_setting($pdo, 'backup_cloud_status', $cloud === '' ? 'Off' : 'Waiting for connection (encrypted copy only)');
}

/**
 * Restores a sealed backup. $sealedPath is a file from the list or an uploaded .backup.enc; the private key file and its
 * passphrase are given by the admin for this restore only and are not kept.
 */
function restore_local_backup(PDO $pdo, string $sealedPath, string $privateKeyPem, string $passphrase): void {
    [$sql, $filesZip] = local_backup_open_file($sealedPath, $privateKeyPem, $passphrase);
    if (strpos($sql, '-- BrgyTrace local database backup') !== 0) {
        throw new RuntimeException('That file is not a BrgyTrace backup.');
    }
    // On a new computer the public key may not be set up yet: it comes from the private key of the same pair.
    if (!is_file(BACKUP_PUBLIC_KEY_PATH)) {
        $key = openssl_pkey_get_private($privateKeyPem, $passphrase);
        local_backup_save_public_key((string)openssl_pkey_get_details($key)['key']);
    }
    create_local_backup($pdo);   // sealed safety copy of the current data and uploaded files before they are replaced
    // Restoring drops and re-creates tables, which needs the admin database account; the audit-log triggers
    // are dropped with the table and are created again afterwards.
    $admin = db_admin_pdo();
    $admin->exec('DROP TRIGGER IF EXISTS audit_log_no_update');
    $admin->exec('DROP TRIGGER IF EXISTS audit_log_no_delete');
    $statement = $admin->query($sql);
    if ($statement) {
        do { /* run every statement so an error is reported */ } while ($statement->nextRowset());
        $statement->closeCursor();
    }
    db_ensure_audit_triggers($admin);
    if ((int)db_schema_version($admin) < BRGYTRACE_SCHEMA_VERSION) {
        db_migrate($admin);
    }
    if ($filesZip !== '') {
        $temporary = tempnam(sys_get_temp_dir(), 'brgy');
        file_put_contents($temporary, $filesZip);
        try { restore_local_backup_files($temporary); } finally { @unlink($temporary); }
    }
}

/** Sends a backup file from the list as it is. Sealed backups can be opened only with the private key. */
function local_backup_send_download(PDO $pdo, string $name): void {
    $path = local_backup_path_of($name);
    audit($pdo, 'Backup downloaded', $name);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

/** Full path of a backup chosen from the list; refuses any other name. */
function local_backup_path_of(string $name): string {
    $known = array_column(local_backup_list(), 'name');
    if (!in_array($name, $known, true)) {
        throw new RuntimeException('Choose a backup from the list.');
    }
    return local_backup_directory() . DIRECTORY_SEPARATOR . $name;
}

/* ---- Sealing with the backup key pair (RSA-3072 public key + AES-256-CBC, Section 5.7.4 e) ---- */

const BACKUP_SEAL_MAGIC = "BRGYSEAL1\n";

function local_backup_has_key(): bool {
    return is_file(BACKUP_PUBLIC_KEY_PATH) && openssl_pkey_get_public((string)file_get_contents(BACKUP_PUBLIC_KEY_PATH)) !== false;
}

function local_backup_save_public_key(string $pem): void {
    $dir = dirname(BACKUP_PUBLIC_KEY_PATH);
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the key folder ' . $dir . '.');
    }
    if (file_put_contents(BACKUP_PUBLIC_KEY_PATH, $pem) === false) {
        throw new RuntimeException('Could not save the public key in ' . $dir . '.');
    }
}

/** OpenSSL settings; XAMPP on Windows needs the path of openssl.cnf to make keys. */
function local_backup_openssl_config(array $extra = []): array {
    $config = $extra;
    foreach ([getenv('OPENSSL_CONF') ?: '', 'C:\\xampp\\apache\\conf\\openssl.cnf', 'C:\\xampp\\php\\extras\\openssl\\openssl.cnf'] as $cnf) {
        if ($cnf !== '' && is_file($cnf)) { $config['config'] = $cnf; break; }
    }
    return $config;
}

/**
 * Makes a new RSA-3072 key pair. The public key is saved outside the web folder; the private key is returned
 * encrypted with $passphrase (AES-256) for a one-time download, and is not kept on this computer.
 */
function local_backup_create_key_pair(string $passphrase): string {
    $key = openssl_pkey_new(local_backup_openssl_config(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]));
    if ($key === false) {
        throw new RuntimeException('Could not create the key pair. Check that the PHP OpenSSL extension is enabled.');
    }
    $privatePem = '';
    if (!openssl_pkey_export($key, $privatePem, $passphrase, local_backup_openssl_config(['encrypt_key_cipher' => OPENSSL_CIPHER_AES_256_CBC]))) {
        throw new RuntimeException('Could not protect the private key with the passphrase.');
    }
    local_backup_save_public_key((string)openssl_pkey_get_details($key)['key']);
    return $privatePem;
}

/** Seals plain bytes into one file: magic, key length, sealed key, IV, ciphertext. */
function local_backup_seal_bytes(string $plain, string $target): void {
    $public = local_backup_has_key() ? openssl_pkey_get_public((string)file_get_contents(BACKUP_PUBLIC_KEY_PATH)) : false;
    if ($public === false) {
        throw new RuntimeException('Set up the backup key first (Settings → Backup). Backups are saved only sealed.');
    }
    $iv = random_bytes(16);
    $sealed = '';
    $keys = [];
    if (openssl_seal($plain, $sealed, $keys, [$public], 'AES-256-CBC', $iv) === false) {
        throw new RuntimeException('Could not seal the backup.');
    }
    $data = BACKUP_SEAL_MAGIC . pack('n', strlen($keys[0])) . $keys[0] . $iv . $sealed;
    if (file_put_contents($target . '.tmp', $data) === false || !rename($target . '.tmp', $target)) {
        @unlink($target . '.tmp');
        throw new RuntimeException('Could not write the sealed backup.');
    }
}

/** Puts the plain dump and its files zip into one sealed .backup.enc and deletes the plain files. */
function local_backup_seal_set(string $sqlPath, ?string $target = null): string {
    $sql = file_get_contents($sqlPath);
    $zipPath = local_backup_files_zip_path($sqlPath);
    $files = is_file($zipPath) ? (string)file_get_contents($zipPath) : '';
    if ($sql === false) {
        throw new RuntimeException('Could not read the backup to seal it.');
    }
    $target ??= preg_replace('/brgytrace_legacy_(\d{8}_\d{6})\.sql\z/', 'brgytrace_$1.backup.enc', $sqlPath);
    try {
        local_backup_seal_bytes(local_backup_pack($sql, $files), $target);
    } finally {
        @unlink($sqlPath);
        @unlink($zipPath);
    }
    return $target;
}

/** Payload of a sealed backup: the database dump and the files zip, each with its length. */
function local_backup_pack(string $sql, string $files): string {
    return pack('J', strlen($sql)) . $sql . pack('J', strlen($files)) . $files;
}

/** Opens a sealed backup with the private key; returns [database dump, files zip]. Nothing is written to disk. */
function local_backup_open_file(string $path, string $privateKeyPem, string $passphrase): array {
    $data = is_file($path) ? file_get_contents($path) : false;
    $m = strlen(BACKUP_SEAL_MAGIC);
    if ($data === false || strncmp($data, BACKUP_SEAL_MAGIC, $m) !== 0 || strlen($data) < $m + 2 + 16) {
        throw new RuntimeException('That file is not a sealed BrgyTrace backup (.backup.enc).');
    }
    $private = openssl_pkey_get_private($privateKeyPem, $passphrase);
    if ($private === false) {
        throw new RuntimeException('The private key file or its passphrase is wrong.');
    }
    $keyLength = unpack('n', substr($data, $m, 2))[1];
    $sealedKey = substr($data, $m + 2, $keyLength);
    $iv = substr($data, $m + 2 + $keyLength, 16);
    $plain = '';
    if (!openssl_open(substr($data, $m + 2 + $keyLength + 16), $plain, $sealedKey, $private, 'AES-256-CBC', $iv)) {
        throw new RuntimeException('This backup was sealed with a different key, or the file is damaged.');
    }
    $sqlLength = unpack('J', substr($plain, 0, 8))[1];
    $sql = substr($plain, 8, $sqlLength);
    $filesLength = unpack('J', substr($plain, 8 + $sqlLength, 8))[1];
    return [$sql, substr($plain, 16 + $sqlLength, $filesLength)];
}

/**
 * One-time step: seals the backups made before the key pair (plain .sql files, and .sql.enc files locked with the old
 * passphrase) with the public key, then deletes the old files. Returns [sealed, failed].
 */
function local_backup_seal_old(string $oldPassphrase): array {
    $directory = local_backup_directory();
    $sealed = 0;
    $failed = 0;
    foreach (local_backup_list() as $file) {
        if (strpos($file['type'], 'Old') !== 0) { continue; }
        $path = $directory . DIRECTORY_SEPARATOR . $file['name'];
        $base = preg_replace('/\.sql(?:\.enc)?\z/', '', $file['name']);
        $target = $directory . DIRECTORY_SEPARATOR . (strpos($base, 'monthly_') === 0 ? $base : str_replace('brgytrace_legacy_', 'brgytrace_', $base)) . '.backup.enc';
        try {
            if ($file['type'] === 'Old (not sealed)') {
                local_backup_seal_set($path, $target);
            } else {
                if ($oldPassphrase === '') { throw new RuntimeException('needs the old passphrase'); }
                $zipEnc = $directory . DIRECTORY_SEPARATOR . $base . '.files.zip.enc';
                $files = is_file($zipEnc) ? local_backup_legacy_decrypt($zipEnc, $oldPassphrase) : '';
                local_backup_seal_bytes(local_backup_pack(local_backup_legacy_decrypt($path, $oldPassphrase), $files), $target);
                @unlink($path);
                @unlink($zipEnc);
            }
            @touch($target, $file['time']);
            $sealed++;
        } catch (RuntimeException $ex) {
            $failed++;
        }
    }
    // Leftover uploaded-files copies whose database backup is now sealed (or gone) are removed too.
    foreach (scandir($directory) ?: [] as $name) {
        if (preg_match('/\A((?:brgytrace_legacy_\d{8}_\d{6}|monthly_\d{6}))\.files\.zip(?:\.enc)?\z/', $name, $m)
            && !is_file($directory . DIRECTORY_SEPARATOR . $m[1] . '.sql') && !is_file($directory . DIRECTORY_SEPARATOR . $m[1] . '.sql.enc')) {
            @unlink($directory . DIRECTORY_SEPARATOR . $name);
        }
    }
    return [$sealed, $failed];
}

/** Reads a backup locked with the old passphrase (AES-256-GCM), only to seal it again with the key pair. */
function local_backup_legacy_decrypt(string $source, string $passphrase): string {
    $data = file_get_contents($source);
    if ($data === false || strncmp($data, 'BRGYENC1', 8) !== 0 || strlen($data) < 52) {
        throw new RuntimeException('That file is not an old encrypted BrgyTrace backup.');
    }
    $key = hash_pbkdf2('sha256', $passphrase, substr($data, 8, 16), 200000, 32, true);
    $plain = openssl_decrypt(substr($data, 52), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($data, 24, 12), substr($data, 36, 16));
    if ($plain === false) {
        throw new RuntimeException('Wrong old passphrase, or the old backup is damaged.');
    }
    return $plain;
}

/** Daily anchor: the latest audit hash, kept in the settings and in backup-log.txt for the Punong Barangay to sign. */
function local_backup_write_anchor(PDO $pdo, string $backupName, array $folders): void {
    $last = $pdo->query('SELECT id, row_hash FROM audit_log ORDER BY id DESC LIMIT 1')->fetch();
    if (!$last) {
        return;
    }
    $anchor = ['at' => date('Y-m-d H:i'), 'file' => $backupName, 'id' => (int)$last['id'], 'hash' => (string)$last['row_hash']];
    $list = json_decode(app_setting($pdo, 'audit_anchors', '[]'), true) ?: [];
    $list[] = $anchor;
    save_app_setting($pdo, 'audit_anchors', json_encode(array_slice($list, -60)));
    $line = $anchor['at'] . "\t" . $backupName . "\taudit entry " . $anchor['id'] . "\t" . $anchor['hash'] . "\tSigned: ______________\r\n";
    foreach ($folders as $folder) {
        if ($folder !== '' && is_dir($folder) && is_writable($folder)) {
            @file_put_contents(rtrim($folder, '\\/') . DIRECTORY_SEPARATOR . 'backup-log.txt', $line, FILE_APPEND);
        }
    }
}
