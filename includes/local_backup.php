<?php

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

function local_backup_is_due(PDO $pdo, DateTimeImmutable $now): bool {
    if (app_setting($pdo, 'backup_enabled', '1') !== '1') {
        return false;
    }

    $time = app_setting($pdo, 'backup_time', '20:00');
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time)) {
        $time = '20:00';
    }

    $scheduledDate = new DateTimeImmutable($now->format('Y-m-d'));
    $scheduledAt = new DateTimeImmutable($scheduledDate->format('Y-m-d') . ' ' . $time);
    if ($now < $scheduledAt) {
        return false;
    }

    $scheduleUpdated = app_setting($pdo, 'backup_schedule_updated_at', '1970-01-01 00:00:00');
    $scheduleUpdatedTimestamp = strtotime($scheduleUpdated);
    if ($scheduleUpdatedTimestamp !== false && $scheduledAt->getTimestamp() < $scheduleUpdatedTimestamp) {
        return false;
    }

    $lastRun = app_setting($pdo, 'backup_last_run', '');
    if ($lastRun === '' || strtotime($lastRun) === false) {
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

    return $path;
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
            audit($pdo, 'Scheduled local backup created', basename($path));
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

function local_backup_keep_daily(PDO $pdo): int {
    $keep = (int)app_setting($pdo, 'backup_keep_daily', '14');
    return ($keep >= 1 && $keep <= 90) ? $keep : 14;
}

function local_backup_list(): array {
    $directory = local_backup_directory();
    $files = [];
    foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
        if (preg_match('/\Abrgytrace_legacy_\d{8}_\d{6}\.sql\z/', $name)) {
            $type = 'Daily';
        } elseif (preg_match('/\Amonthly_\d{6}\.sql\z/', $name)) {
            $type = 'Monthly';
        } else {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        $files[] = [
            'name' => $name,
            'type' => $type,
            'time' => (int)filemtime($path),
            'size' => (int)filesize($path),
            'has_files' => is_file(local_backup_files_zip_path($path)),
        ];
    }
    usort($files, static function (array $a, array $b): int { return $b['time'] <=> $a['time']; });
    return $files;
}

function finish_local_backup(PDO $pdo, string $path): void {
    $directory = local_backup_directory();
    // Monthly copy: one file per month, always holding the latest backup of that month.
    $monthly = $directory . DIRECTORY_SEPARATOR . 'monthly_' . date('Ym') . '.sql';
    @copy($path, $monthly);
    if (is_file(local_backup_files_zip_path($path))) {
        @copy(local_backup_files_zip_path($path), local_backup_files_zip_path($monthly));
    }

    // Keep only the newest daily backups (7 or 14).
    $daily = array_values(array_filter(local_backup_list(), static function (array $file): bool {
        return $file['type'] === 'Daily';
    }));
    foreach (array_slice($daily, local_backup_keep_daily($pdo)) as $old) {
        @unlink($directory . DIRECTORY_SEPARATOR . $old['name']);
        @unlink(local_backup_files_zip_path($directory . DIRECTORY_SEPARATOR . $old['name']));
    }

    // Copy 1: external drive folder (works with no internet).
    $drive = trim(app_setting($pdo, 'backup_drive_folder', ''));
    if ($drive === '') {
        save_app_setting($pdo, 'backup_drive_status', 'Not set up');
    } elseif (is_dir($drive) && is_writable($drive)
        && @copy($path, rtrim($drive, '\\/') . DIRECTORY_SEPARATOR . basename($path))
        && (!is_file(local_backup_files_zip_path($path))
            || @copy(local_backup_files_zip_path($path), rtrim($drive, '\\/') . DIRECTORY_SEPARATOR . basename(local_backup_files_zip_path($path))))) {
             save_app_setting($pdo, 'backup_drive_status', 'Saved');
        save_app_setting($pdo, 'backup_drive_last_copy', date('Y-m-d H:i:s'));
    } else {
        save_app_setting($pdo, 'backup_drive_status', 'Drive not found');
    }

    // Copy 2: cloud storage. Sending needs internet and an account, so only the status is kept here.
    $cloud = trim(app_setting($pdo, 'backup_cloud_account', ''));
    save_app_setting($pdo, 'backup_cloud_status', $cloud === '' ? 'Not set up' : 'Waiting for connection');
}

function restore_local_backup(PDO $pdo, string $name): void {
    if (!preg_match('/\A(?:brgytrace_legacy_\d{8}_\d{6}|monthly_\d{6})\.sql\z/', $name)) {
        throw new RuntimeException('Choose a backup from the list.');
    }
    $path = local_backup_directory() . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path)) {
        throw new RuntimeException('That backup file was not found.');
    }
    $sql = file_get_contents($path);
    if ($sql === false || strpos($sql, '-- BrgyTrace local database backup') !== 0) {
        throw new RuntimeException('That file is not a BrgyTrace backup.');
    }
    $filesZip = local_backup_files_zip_path($path);
    create_local_backup($pdo);   // safety copy of the current data and uploaded files before they are replaced
    $statement = $pdo->query($sql);
    if ($statement) {
        do { /* run every statement so an error is reported */ } while ($statement->nextRowset());
    }
    if (is_file($filesZip)) {
        restore_local_backup_files($filesZip);   // logos, watermark and Word templates
    }
}

function local_backup_send_download(PDO $pdo, string $name): void {
    if (!preg_match('/\A(?:brgytrace_legacy_\d{8}_\d{6}|monthly_\d{6})\.sql\z/', $name)) {
        throw new RuntimeException('Choose a backup from the list.');
    }
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('The PHP zip extension is not enabled, so the backup cannot be downloaded.');
    }
    $sqlPath = local_backup_directory() . DIRECTORY_SEPARATOR . $name;
    if (!is_file($sqlPath)) {
        throw new RuntimeException('That backup file was not found.');
    }

    $temporary = tempnam(sys_get_temp_dir(), 'brgy');
    if ($temporary === false) {
        throw new RuntimeException('Could not prepare the download.');
    }
    $zip = new ZipArchive();
    if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        unlink($temporary);
        throw new RuntimeException('Could not prepare the download.');
    }

    $zip->addFile($sqlPath, $name);
    $filesPath = local_backup_files_zip_path($sqlPath);
    if (is_file($filesPath)) {
        $zip->addFile($filesPath, basename($filesPath));
    }
    $zip->addFromString(
        'HOW-TO-RESTORE.txt',
        "BrgyTrace backup\r\n\r\n"
        . "To restore this backup:\r\n"
        . "1. Unzip this file.\r\n"
        . "2. Copy the .sql file and the .files.zip file (if there is one) into the BrgyTraceBackups folder (usually C:\\BrgyTraceBackups). Create the folder if it does not exist.\r\n"
        . "3. Sign in as admin, open Backup and download, and press Restore on that backup.\r\n"
    );
    if (!$zip->close()) {
        if (is_file($temporary)) {
            unlink($temporary);
        }
        throw new RuntimeException('Could not prepare the download.');
    }

    $downloadName = (string)preg_replace('/\.sql\z/', '.zip', $name);
    audit($pdo, 'Backup downloaded', $name);

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    header('Content-Length: ' . filesize($temporary));
    header('Cache-Control: no-store');
    readfile($temporary);
    unlink($temporary);
    exit;
}