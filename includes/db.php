<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/treasury.php';

const BRGYTRACE_SCHEMA_VERSION = 14;

function db_connect(string $user, string $pass): PDO {
    return new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/** Connection with the rights to change the schema, create triggers and restore backups. */
function db_admin_pdo(): PDO {
    static $admin = null;
    if ($admin === null) {
        $admin = (DB_ADMIN_USER === DB_USER && DB_ADMIN_PASS === DB_PASS) ? $GLOBALS['pdo'] : db_connect(DB_ADMIN_USER, DB_ADMIN_PASS);
    }
    return $admin;
}

/**
 * Creates the least-privilege application account (same grants as sql/app_user.sql) with the admin account.
 * Records can be read and written; the audit log only read and added to; no table can be changed or dropped.
 */
/** The ten tables of the database (Table 12 of the paper) and the application's write rights on each. */
const BRGYTRACE_TABLE_WRITES = [
    'app_settings'          => 'INSERT, UPDATE, DELETE',
    'audit_log'             => 'INSERT',                    // insert-only: no UPDATE, no DELETE
    'blotter_parties'       => 'INSERT, UPDATE, DELETE',
    'blotters'              => 'INSERT, UPDATE, DELETE',
    'certificate_prints'    => 'INSERT',
    'certificate_templates' => 'INSERT, UPDATE, DELETE',
    'certificates'          => 'INSERT, UPDATE',
    'payments'              => 'INSERT, UPDATE',
    'residents'             => 'INSERT, UPDATE, DELETE',
    'users'                 => 'INSERT, UPDATE',
];

/**
 * The everyday application account (Section 5.6). Called by root only when the account is first
 * created and during the database upgrade step, never on an ordinary page open.
 * - SELECT, SHOW VIEW, LOCK TABLES on the whole database: the backup reads every table.
 * - Write rights only on the ten tables above. Any other table is read-only (SELECT for the backup).
 * - Table grants left from older versions (other tables, or rights beyond the list) are revoked.
 */
function db_ensure_app_user(PDO $admin): void {
    if (DB_USER === DB_ADMIN_USER) { return; }
    $user = $admin->quote(DB_USER) . '@' . $admin->quote('localhost');
    $admin->exec('CREATE USER IF NOT EXISTS ' . $user . ' IDENTIFIED BY ' . $admin->quote(DB_PASS));
    $admin->exec('ALTER USER ' . $user . ' IDENTIFIED BY ' . $admin->quote(DB_PASS));
    $q = static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`';
    $db = $q(DB_NAME);

    // Remove every table-level grant first, so nothing from an older version is left behind.
    $old = $admin->prepare('SELECT Table_name FROM mysql.tables_priv WHERE User = ? AND Host = ? AND Db = ?');
    $old->execute([DB_USER, 'localhost', DB_NAME]);
    foreach ($old->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $admin->exec("REVOKE ALL PRIVILEGES ON $db." . $q($table) . " FROM $user");
    }

    $admin->exec("GRANT SELECT, SHOW VIEW, LOCK TABLES ON $db.* TO $user");
    $st = $admin->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE'");
    $st->execute([DB_NAME]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (isset(BRGYTRACE_TABLE_WRITES[$table])) {
            $admin->exec('GRANT ' . BRGYTRACE_TABLE_WRITES[$table] . " ON $db." . $q($table) . " TO $user");
        }
    }
}

/** Writes one hash-chained audit entry (the same chain as audit() in auth.php). */
function db_audit_insert(PDO $pdo, ?int $userId, string $action, string $detail): void {
    $pdo->query("SELECT GET_LOCK('brgytrace_audit', 10)");
    try {
        $prev = $pdo->query('SELECT row_hash FROM audit_log ORDER BY id DESC LIMIT 1')->fetchColumn();
        $prev = is_string($prev) && $prev !== '' ? $prev : str_repeat('0', 64);
        $row = ['user_id' => $userId, 'action' => $action, 'detail' => $detail, 'created_at' => date('Y-m-d H:i:s')];
        $pdo->prepare('INSERT INTO audit_log (user_id, action, detail, created_at, prev_hash, row_hash) VALUES (?,?,?,?,?,?)')
            ->execute([$userId, $row['action'], $row['detail'], $row['created_at'], $prev, audit_row_hash($prev, $row)]);
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('brgytrace_audit')");
    }
}

/** Adds payments.or_number_norm (OR digits) with a UNIQUE index. ORs already recorded twice are flagged, not changed. */
function db_add_or_number_norm(PDO $db): void {
    if (!db_has_column($db, 'payments', 'or_number_norm')) {
        $db->exec('ALTER TABLE payments ADD COLUMN or_number_norm VARCHAR(25) NULL AFTER no_text');
    }
    if (db_has_index($db, 'payments', 'uq_or_number_norm')) {
        return;
    }
    $rows = $db->query("SELECT p.id, p.no_text, c.control_no, c.id AS cert_id FROM payments p
                        LEFT JOIN certificates c ON c.payment_id = p.id
                        WHERE p.receipt_type = 'OR' ORDER BY p.id")->fetchAll();
    $db->exec('UPDATE payments SET or_number_norm = NULL');
    $set = $db->prepare('UPDATE payments SET or_number_norm = ? WHERE id = ?');
    $flag = $db->prepare("UPDATE payments SET treasurer_status = 'Flagged', treasurer_note = ? WHERE id = ?");
    $seen = [];
    foreach ($rows as $r) {
        $norm = or_norm($r['no_text']);
        if ($norm === null) {
            continue;
        }
        $label = $r['control_no'] ?: ($r['cert_id'] ? 'BT-' . str_pad((string)$r['cert_id'], 4, '0', STR_PAD_LEFT) : 'payment ' . $r['id']);
        if (isset($seen[$norm])) {
            $note = 'OR ' . $r['no_text'] . ' is the same number as the OR already recorded for certificate ' . $seen[$norm] . '. Check the OR.';
            $flag->execute([mb_substr($note, 0, 255), (int)$r['id']]);
            db_audit_insert($db, null, 'Duplicate OR found', $label . ' · ' . $note);
            continue;
        }
        $seen[$norm] = $label;
        $set->execute([$norm, (int)$r['id']]);
    }
    $db->exec('ALTER TABLE payments ADD UNIQUE KEY uq_or_number_norm (or_number_norm)');
}

/** Unlinks case parties whose only link came from a confirmed near-name match on a certificate request. */
function db_unlink_confirmed_parties(PDO $db): void {
    $rows = $db->query("SELECT detail FROM audit_log WHERE action = 'Blotter match confirmed'")->fetchAll(PDO::FETCH_COLUMN);
    $find = $db->prepare('SELECT id FROM blotter_parties WHERE blotter_id = ? AND party_name = ? AND resident_id IS NOT NULL');
    $linkedOnPage = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'Blotter party linked' AND detail LIKE ?");
    $unlink = $db->prepare('UPDATE blotter_parties SET resident_id = NULL WHERE id = ?');
    foreach ($rows as $detail) {
        if (!preg_match('/ is "(.*)" in BL-0*(\d+)$/u', (string)$detail, $m)) {
            continue;
        }
        $caseNo = 'BL-' . str_pad($m[2], 4, '0', STR_PAD_LEFT);
        $find->execute([(int)$m[2], $m[1]]);
        foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $partyId) {
            $linkedOnPage->execute(['%' . $caseNo . ' · party ' . (int)$partyId . ' →%']);
            if ((int)$linkedOnPage->fetchColumn() > 0) {
                continue;
            }
            $unlink->execute([(int)$partyId]);
            db_audit_insert($db, null, 'Blotter party unlinked',
                $caseNo . ' · "' . $m[1] . '" was linked only by a confirmed match; it is asked about again on each request');
        }
    }
}

/**
 * Upgrade step 8: bank_deposits (from an older treasurer module) is no longer used.
 * It is exported once as a .sql file to DB_ARCHIVE_DIR, then dropped. If the export cannot be
 * written, the table is kept and the upgrade stops with a message.
 */
function db_retire_bank_deposits(PDO $db): void {
    db_retire_table($db, 'bank_deposits', 8);
}

/**
 * Removes a table that BrgyTrace no longer uses: exports it (structure and rows) to DB_ARCHIVE_DIR first,
 * drops it only if the export was saved, and records it in the audit log.
 */
function db_retire_table(PDO $db, string $table, int $schema): void {
    $st = $db->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $st->execute([$table]);
    if ((int)$st->fetchColumn() === 0) { return; }

    $q = '`' . str_replace('`', '``', $table) . '`';
    $create = $db->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM);
    $sql = "-- BrgyTrace: export of $table before it was removed (upgrade to schema $schema), " . date('Y-m-d H:i:s') . "\n"
         . "-- Kept for safekeeping only. The table is not used by BrgyTrace.\n"
         . "SET NAMES utf8mb4;\nDROP TABLE IF EXISTS $q;\n" . $create[1] . ";\n";
    $rows = 0;
    foreach ($db->query("SELECT * FROM $q", PDO::FETCH_ASSOC) as $r) {
        $values = array_map(static fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), array_values($r));
        $cols = array_map(static fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($r));
        $sql .= "INSERT INTO $q (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $values) . ");\n";
        $rows++;
    }

    $dir = DB_ARCHIVE_DIR;
    $file = $dir . DIRECTORY_SEPARATOR . $table . '_' . date('Ymd_His') . '.sql';
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) || @file_put_contents($file, $sql, LOCK_EX) !== strlen($sql)) {
        throw new RuntimeException('The upgrade could not save the export of the unused table ' . $table . ' to ' . $dir
            . '. Create that folder (or make it writable) and open BrgyTrace again. Nothing was removed.');
    }
    $db->exec("DROP TABLE $q");
    db_audit_insert($db, null, 'Unused table removed', "$table ($rows rows) exported to $file, then dropped (upgrade to schema $schema).");
}

function db_schema_version(PDO $pdo): int {
    try {
        $st = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'schema_version'");
        return (int)($st->fetchColumn() ?: 0);
    } catch (PDOException $ex) {
        return 0;
    }
}

function db_has_column(PDO $pdo, string $table, string $column): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return (int)$st->fetchColumn() > 0;
}

function db_has_index(PDO $pdo, string $table, string $index): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $st->execute([$table, $index]);
    return (int)$st->fetchColumn() > 0;
}

function db_column_type(PDO $pdo, string $table, string $column): string {
    $st = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    return (string)$st->fetchColumn();
}

/** The audit log cannot be changed: UPDATE and DELETE are refused by the database itself. */
function db_ensure_audit_triggers(PDO $db): void {
    $db->exec('DROP TRIGGER IF EXISTS audit_log_no_update');
    $db->exec('DROP TRIGGER IF EXISTS audit_log_no_delete');
    $db->exec("CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW
               SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is insert-only'");
    $db->exec("CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW
               SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is insert-only'");
}

function audit_row_hash(string $prevHash, array $row): string {
    return hash('sha256', implode("\x1f", [
        $prevHash,
        (string)($row['user_id'] ?? ''),
        (string)$row['action'],
        (string)($row['detail'] ?? ''),
        (string)$row['created_at'],
    ]));
}

/** Upgrades an existing database (version 1 or 2 of the schema) to version 3. Safe to run more than once. */
function db_migrate(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value TEXT NOT NULL,
        updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB");
    if (stripos(db_column_type($db, 'app_settings', 'setting_value'), 'text') === false) {
        $db->exec('ALTER TABLE app_settings MODIFY setting_value TEXT NOT NULL');
    }
    $db->exec("CREATE TABLE IF NOT EXISTS certificate_templates (
        id INT AUTO_INCREMENT PRIMARY KEY,
        template_name VARCHAR(100) NOT NULL,
        cert_type VARCHAR(40) NOT NULL,
        file_name VARCHAR(40) NOT NULL UNIQUE,
        uploaded_by INT NULL,
        created_at DATETIME NOT NULL,
        INDEX (cert_type)
    ) ENGINE=InnoDB");

    // ---- users: treasurer role ----
    if (strpos(db_column_type($db, 'users', 'role'), "'treasurer'") === false) {
        $db->exec("ALTER TABLE users MODIFY role ENUM('secretary','treasurer','admin') NOT NULL DEFAULT 'secretary'");
    }
    if (!db_has_column($db, 'users', 'failed_attempt_at')) {
        $db->exec('ALTER TABLE users ADD COLUMN failed_attempt_at DATETIME NULL AFTER failed_attempts');
    }
    // Accounts are disabled, never deleted, so the audit log and records keep pointing to them.
    if (!db_has_column($db, 'users', 'is_active')) {
        $db->exec('ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER role');
    }

    // ---- residents: link with the DILG resident list ----
    if (!db_has_column($db, 'residents', 'source')) {
        $db->exec("ALTER TABLE residents ADD COLUMN source ENUM('DILG','BrgyTrace') NOT NULL DEFAULT 'BrgyTrace' AFTER contact");
    }
    if (!db_has_column($db, 'residents', 'last_synced_at')) {
        $db->exec('ALTER TABLE residents ADD COLUMN last_synced_at DATETIME NULL AFTER source');
    }
    if (!db_has_column($db, 'residents', 'exported_at')) {
        $db->exec('ALTER TABLE residents ADD COLUMN exported_at DATETIME NULL AFTER last_synced_at');
    }

    // ---- blotters: Katarungang Pambarangay stage and every party of the case ----
    if (!db_has_column($db, 'blotters', 'incident_time')) {
        $db->exec('ALTER TABLE blotters ADD COLUMN incident_time TIME NULL AFTER incident_date');
    }
    if (strpos(db_column_type($db, 'blotters', 'status'), "'Closed'") === false) {
        $db->exec("ALTER TABLE blotters MODIFY status ENUM('Pending','Settled','Dismissed','Closed') NOT NULL DEFAULT 'Pending'");
    }
    if (!db_has_column($db, 'blotters', 'stage')) {
        $db->exec("ALTER TABLE blotters ADD COLUMN stage ENUM('Filed','Under Mediation','Under Conciliation','Under Arbitration','Settled','Dismissed','CFA Issued') NOT NULL DEFAULT 'Filed' AFTER summary");
        $db->exec("UPDATE blotters SET stage = CASE status WHEN 'Settled' THEN 'Settled' WHEN 'Dismissed' THEN 'Dismissed' ELSE 'Filed' END");
    }
    $db->exec('ALTER TABLE blotters MODIFY complainant VARCHAR(120) NULL');
    $db->exec('ALTER TABLE blotters MODIFY respondent_id INT NULL');
    $db->exec("CREATE TABLE IF NOT EXISTS blotter_parties (
        id INT AUTO_INCREMENT PRIMARY KEY,
        blotter_id INT NOT NULL,
        party_role ENUM('Complainant','Respondent') NOT NULL,
        resident_id INT NULL,
        party_name VARCHAR(160) NOT NULL,
        INDEX (resident_id),
        INDEX (party_name),
        CONSTRAINT fk_parties_blotter FOREIGN KEY (blotter_id) REFERENCES blotters(id) ON DELETE CASCADE,
        CONSTRAINT fk_parties_resident FOREIGN KEY (resident_id) REFERENCES residents(id) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    if ((int)$db->query('SELECT COUNT(*) FROM blotter_parties')->fetchColumn() === 0) {
        $db->exec("INSERT INTO blotter_parties (blotter_id, party_role, resident_id, party_name)
                   SELECT b.id, 'Respondent', b.respondent_id,
                          TRIM(CONCAT(r.first_name, ' ', IFNULL(CONCAT(r.middle_name, ' '), ''), r.last_name))
                   FROM blotters b JOIN residents r ON r.id = b.respondent_id");
        $db->exec("INSERT INTO blotter_parties (blotter_id, party_role, resident_id, party_name)
                   SELECT id, 'Complainant', NULL, complainant FROM blotters
                   WHERE complainant IS NOT NULL AND complainant <> ''");
    }

    // ---- payments: one OR, or cash-ticket pieces counted per stub, for one certificate ----
    $db->exec("CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        resident_id INT NOT NULL,
        receipt_type ENUM('OR','Cash ticket') NOT NULL,
        series VARCHAR(30) NOT NULL DEFAULT '',
        no_start BIGINT UNSIGNED NOT NULL,
        no_end BIGINT UNSIGNED NULL,
        no_text VARCHAR(40) NOT NULL,
        no_end_text VARCHAR(40) NULL,
        amount DECIMAL(10,2) NOT NULL,
        date_paid DATE NOT NULL,
        recorded_by INT NULL,
        recorded_at DATETIME NOT NULL,
        treasurer_status ENUM('Pending','Confirmed','Flagged') NOT NULL DEFAULT 'Pending',
        treasurer_note VARCHAR(255) NULL,
        confirmed_by INT NULL,
        confirmed_at DATETIME NULL,
        UNIQUE KEY uq_payment_receipt (receipt_type, series, no_start),
        INDEX (resident_id),
        INDEX (treasurer_status)
    ) ENGINE=InnoDB");

    // ---- templates: default and active flags (one default per type) ----
    if (!db_has_column($db, 'certificate_templates', 'is_active')) {
        $db->exec('ALTER TABLE certificate_templates ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1 AFTER file_name');
    }
    if (!db_has_column($db, 'certificate_templates', 'is_default')) {
        $db->exec('ALTER TABLE certificate_templates ADD COLUMN is_default TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active');
        // the oldest template of each type becomes its default
        $db->exec('UPDATE certificate_templates t JOIN (SELECT cert_type, MIN(id) AS first_id FROM certificate_templates GROUP BY cert_type) f
                   ON f.first_id = t.id SET t.is_default = 1');
    }

    // ---- certificates ----
    foreach ([
        'template_id'           => 'ADD COLUMN template_id INT NULL AFTER cert_type, ADD INDEX (template_id)',
        'printed_at'            => 'ADD COLUMN printed_at DATETIME NULL AFTER issued_at',
        'receipt_date'          => 'ADD COLUMN receipt_date DATE NULL AFTER receipt_no',
        'receipt_no_end'        => 'ADD COLUMN receipt_no_end VARCHAR(40) NULL AFTER receipt_no',
        'receipt_series'        => "ADD COLUMN receipt_series VARCHAR(30) NULL AFTER receipt_no_end",
        'payment_id'            => 'ADD COLUMN payment_id INT NULL AFTER receipt_date, ADD INDEX (payment_id)',
        'control_no'            => 'ADD COLUMN control_no VARCHAR(30) NULL AFTER id, ADD UNIQUE KEY uq_control_no (control_no)',
        'waiver_reason'         => 'ADD COLUMN waiver_reason VARCHAR(255) NULL AFTER fee',
        'needs_official_review' => 'ADD COLUMN needs_official_review TINYINT(1) NOT NULL DEFAULT 0 AFTER has_pending_case',
        'generated_text'        => 'ADD COLUMN generated_text MEDIUMTEXT NULL',
        'certificate_text'      => 'ADD COLUMN certificate_text MEDIUMTEXT NULL',
        'signer_name'           => 'ADD COLUMN signer_name VARCHAR(100) NULL',
        'signer_position'       => 'ADD COLUMN signer_position VARCHAR(100) NULL',
    ] as $column => $ddl) {
        if (!db_has_column($db, 'certificates', $column)) {
            $db->exec('ALTER TABLE certificates ' . $ddl);
        }
    }
    if (strpos(db_column_type($db, 'certificates', 'status'), "'Ready to print'") === false) {
        $db->exec("ALTER TABLE certificates MODIFY status ENUM('Waiting for receipt','Waiting for certificate type','Ready to print','Issued') NOT NULL DEFAULT 'Waiting for receipt'");
    }
    // One OR may now cover several certificates, so receipt numbers are unique in payments instead.
    foreach (['receipt_no', 'uq_receipt_type_no'] as $oldIndex) {
        if (db_has_index($db, 'certificates', $oldIndex)) {
            $db->exec('ALTER TABLE certificates DROP INDEX ' . $oldIndex);
        }
    }
    $fk = $db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'certificates'
                        AND COLUMN_NAME = 'template_id' AND REFERENCED_TABLE_NAME = 'certificate_templates'")->fetchColumn();
    if (!(int)$fk) {
        $db->exec('ALTER TABLE certificates ADD CONSTRAINT fk_certificates_template_id FOREIGN KEY (template_id) REFERENCES certificate_templates(id) ON DELETE RESTRICT');
    }
    // Move existing receipts into payments (numbers that are not digits keep their text and get number 0).
    $old = $db->query("SELECT id, resident_id, receipt_type, receipt_no, receipt_no_end, fee, receipt_date, created_by, created_at
                       FROM certificates WHERE receipt_no IS NOT NULL AND receipt_no <> '' AND payment_id IS NULL ORDER BY id")->fetchAll();
    $find = $db->prepare('SELECT id FROM payments WHERE receipt_type = ? AND series = ? AND no_text = ?');
    $insert = $db->prepare('INSERT INTO payments (resident_id, receipt_type, series, no_start, no_end, no_text, no_end_text, amount, date_paid, recorded_by, recorded_at)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $link = $db->prepare('UPDATE certificates SET payment_id = ? WHERE id = ?');
    foreach ($old as $c) {
        $type = $c['receipt_type'] === 'Cash ticket' ? 'Cash ticket' : 'OR';
        $series = ctype_digit((string)$c['receipt_no']) ? '' : 'legacy';
        $find->execute([$type, $series, $c['receipt_no']]);
        $paymentId = $find->fetchColumn();
        if (!$paymentId) {
            $start = ctype_digit((string)$c['receipt_no']) ? (int)$c['receipt_no'] : (int)$c['id'];
            $end = ($type === 'Cash ticket' && ctype_digit((string)$c['receipt_no_end'])) ? (int)$c['receipt_no_end'] : null;
            $insert->execute([$c['resident_id'], $type, $series, $start, $end, $c['receipt_no'], $c['receipt_no_end'],
                $c['fee'], $c['receipt_date'] ?: substr((string)$c['created_at'], 0, 10), $c['created_by'], $c['created_at']]);
            $paymentId = $db->lastInsertId();
        }
        $link->execute([(int)$paymentId, $c['id']]);
    }

    $db->exec("CREATE TABLE IF NOT EXISTS certificate_prints (
        id INT AUTO_INCREMENT PRIMARY KEY,
        certificate_id INT NOT NULL,
        print_no INT NOT NULL,
        reason VARCHAR(255) NULL,
        printed_by INT NULL,
        printed_at DATETIME NOT NULL,
        UNIQUE KEY uq_cert_print (certificate_id, print_no),
        CONSTRAINT fk_prints_certificate FOREIGN KEY (certificate_id) REFERENCES certificates(id)
    ) ENGINE=InnoDB");
    if ((int)$db->query('SELECT COUNT(*) FROM certificate_prints')->fetchColumn() === 0) {
        $db->exec('INSERT INTO certificate_prints (certificate_id, print_no, printed_by, printed_at)
                   SELECT id, 1, created_by, printed_at FROM certificates WHERE printed_at IS NOT NULL');
    }

    // ---- audit log: insert-only and hash-chained ----
    if (stripos(db_column_type($db, 'audit_log', 'detail'), 'text') === false) {
        $db->exec('DROP TRIGGER IF EXISTS audit_log_no_update');
        $db->exec('ALTER TABLE audit_log MODIFY detail TEXT NULL');
    }
    if (!db_has_column($db, 'audit_log', 'row_hash')) {
        $db->exec('DROP TRIGGER IF EXISTS audit_log_no_update');
        $db->exec('ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL, ADD COLUMN row_hash CHAR(64) NULL');
        $prev = str_repeat('0', 64);
        $rows = $db->query('SELECT id, user_id, action, detail, created_at FROM audit_log ORDER BY id')->fetchAll();
        $set = $db->prepare('UPDATE audit_log SET prev_hash = ?, row_hash = ? WHERE id = ?');
        foreach ($rows as $row) {
            $hash = audit_row_hash($prev, $row);
            $set->execute([$prev, $hash, $row['id']]);
            $prev = $hash;
        }
    }
    db_ensure_audit_triggers($db);

    // ---- version 6: where the resident list comes from, and the summons rule of the revenue code ----
    if (strpos(db_column_type($db, 'residents', 'source'), "'Import'") === false) {
        $db->exec("ALTER TABLE residents MODIFY source ENUM('DILG','BrgyTrace','Import') NOT NULL DEFAULT 'BrgyTrace'");
    }
    if ((int)$db->query("SELECT COUNT(*) FROM app_settings WHERE setting_key = 'resident_source'")->fetchColumn() === 0) {
        // A database that already holds residents from BIMS keeps the BIMS exchange; any other starts with its own list.
        $usesBims = (int)$db->query("SELECT COUNT(*) FROM residents WHERE source = 'DILG'")->fetchColumn() > 0;
        $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('resident_source', ?, NOW())")
           ->execute([$usesBims ? 'bims' : 'own']);
    }
    if (!db_has_column($db, 'blotter_parties', 'missed_summon')) {
        $db->exec('ALTER TABLE blotter_parties ADD COLUMN missed_summon DATE NULL AFTER party_name');
    }
    if (!db_has_column($db, 'certificates', 'review_reason')) {
        $db->exec('ALTER TABLE certificates ADD COLUMN review_reason VARCHAR(255) NULL AFTER needs_official_review');
    }

    // ---- version 7: cash tickets as stub + piece (the treasurer sets the stub in use) ----
    if (!db_has_column($db, 'payments', 'pieces')) {
        $db->exec('ALTER TABLE payments ADD COLUMN pieces INT UNSIGNED NULL AFTER no_end');
    }
    if (stripos(db_column_type($db, 'payments', 'no_text'), 'varchar(80)') === false) {
        $db->exec('ALTER TABLE payments MODIFY no_text VARCHAR(80) NOT NULL');
    }
    if (stripos(db_column_type($db, 'certificates', 'receipt_no'), 'varchar(80)') === false) {
        $db->exec('ALTER TABLE certificates MODIFY receipt_no VARCHAR(80) NULL');
    }
    // Earlier cash-ticket payments kept one running count over all stubs; convert them to stub + piece once.
    $size = max(1, (int)($db->query("SELECT setting_value FROM app_settings WHERE setting_key = 'cash_ticket_stub_size'")->fetchColumn() ?: 200));
    $oldTickets = $db->query("SELECT * FROM payments WHERE receipt_type = 'Cash ticket' AND pieces IS NULL AND series <> 'legacy' ORDER BY id")->fetchAll();
    $setTicket = $db->prepare('UPDATE payments SET series = ?, no_start = ?, no_end = ?, pieces = ?, no_text = ? WHERE id = ?');
    $setCopy = $db->prepare('UPDATE certificates SET receipt_no = ? WHERE payment_id = ?');
    foreach ($oldTickets as $p) {
        $start = max(1, (int)$p['no_start']);
        $end = max($start, (int)($p['no_end'] ?? $start));
        $pieces = $end - $start + 1;
        $segments = ticket_segments(intdiv($start - 1, $size) + 1, ($start - 1) % $size + 1, $pieces, $size);
        $firstStub = $segments[0][0];
        $lastSeg = $segments[count($segments) - 1];
        $series = count($segments) > 1 ? $firstStub . '→' . $lastSeg[0] : (string)$firstStub;
        $text = ticket_text($segments);
        try {
            $setTicket->execute([$series, $segments[0][1], $lastSeg[2], $pieces, $text, $p['id']]);
            $setCopy->execute([$text, $p['id']]);
        } catch (PDOException $ex) {
            $db->prepare('UPDATE payments SET pieces = ? WHERE id = ?')->execute([$pieces, $p['id']]);   // keep as it was
        }
    }

    // v8: only the ten tables of Table 12 remain.
    db_retire_bank_deposits($db);
    $db->exec("DELETE FROM app_settings WHERE setting_key = 'app_grants_version'");
    // v9: certificates carry no QR code (verified by control number, saved record and REPRINT mark).
    $db->exec("DELETE FROM app_settings WHERE setting_key = 'certificate_qr'");
    // v10: a confirmed near-name match no longer links the case party. Undo links made only by a confirmation
    // (not by "Link" on the case page), so those parties are asked about again on every request.
    db_unlink_confirmed_parties($db);
    // v11: OR numbers are unique in the database by their digits, so "2026 26512" and "202626512" cannot both be saved.
    db_add_or_number_norm($db);
    // v12: form_movements (stock of accountable forms, from the removed treasurer forms screen) is not used either.
    db_retire_table($db, 'form_movements', 12);
    // v13: one active session per account (Section 5.7.4): which device holds the account, and when it was last seen.
    foreach ([
        'session_token'       => 'CHAR(64) NULL',
        'session_device_hash' => 'CHAR(64) NULL',
        'session_device'      => 'VARCHAR(120) NULL',
        'session_started_at'  => 'DATETIME NULL',
        'session_seen_at'     => 'DATETIME NULL',
        'session_active_at'   => 'DATETIME NULL',
    ] as $column => $type) {
        if (!db_has_column($db, 'users', $column)) {
            $db->exec("ALTER TABLE users ADD COLUMN $column $type");
        }
    }
    // v14: address or purok of a party written by name only, to tell same-name people apart.
    if (!db_has_column($db, 'blotter_parties', 'party_address')) {
        $db->exec('ALTER TABLE blotter_parties ADD COLUMN party_address VARCHAR(150) NULL AFTER party_name');
    }

    $db->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('schema_version', ?, NOW())
                  ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)")
       ->execute([(string)BRGYTRACE_SCHEMA_VERSION]);
}

try {
    try {
        $pdo = db_connect(DB_USER, DB_PASS);
    } catch (PDOException $ex) {
        // First run: the application account does not exist yet (or its password was changed in config.php).
        if ((int)($ex->errorInfo[1] ?? 0) !== 1045 || DB_USER === DB_ADMIN_USER) { throw $ex; }
        db_ensure_app_user(db_admin_pdo());
        $pdo = db_connect(DB_USER, DB_PASS);
    }
    if (db_schema_version($pdo) < BRGYTRACE_SCHEMA_VERSION) {
        $admin = db_admin_pdo();
        db_migrate($admin);
        db_ensure_app_user($admin);   // grants follow the tables after the upgrade
    }
} catch (PDOException $ex) {
    exit('Cannot connect to or initialize the database. Check MySQL and database permissions. (' . htmlspecialchars($ex->getMessage()) . ')');
} catch (RuntimeException $ex) {
    exit(htmlspecialchars($ex->getMessage()));
}
