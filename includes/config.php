<?php
// ---- Database (XAMPP defaults) ----
// DB_USER is the least-privilege account the application uses every day (sql/app_user.sql): it can read and write
// records but cannot change tables, and can only add to the audit log. If the account does not exist yet, BrgyTrace
// creates it on first run with the admin account below, using DB_PASS. Change DB_PASS at installation (README.md).
const DB_HOST = 'localhost';
const DB_NAME = 'brgytrace_legacy';
const DB_USER = 'brgytrace_app';
const DB_PASS = 'BrgyTrace-App-ChangeMe';
// Account used only for schema upgrades, audit-log triggers and restoring backups.
// With XAMPP defaults this is root with no password.
const DB_ADMIN_USER = 'root';
const DB_ADMIN_PASS = '';

// ---- Backup key (Section 5.7.4 e) ----
// Only the PUBLIC key is kept on this computer, outside the web folder. Backups are sealed with it.
// The private key is given once to the Punong Barangay (USB drive) and is needed only to restore.
define('BACKUP_PUBLIC_KEY_PATH', DIRECTORY_SEPARATOR === '\\'
    ? 'C:\\BrgyTrace\\keys\\backup_public.pem'
    : dirname(__DIR__, 2) . '/BrgyTraceKeys/backup_public.pem');
// Tables retired by an upgrade are exported here once (plain .sql), outside the web folder.
define('DB_ARCHIVE_DIR', DIRECTORY_SEPARATOR === '\\'
    ? 'C:\\BrgyTrace\\archive'
    : dirname(__DIR__, 2) . '/BrgyTraceArchive');

// ---- Barangay information ----
const BRGY_NAME     = 'Tanwalang';
const BRGY_MUNI     = 'Sulop';
const BRGY_PROVINCE = 'Davao del Sur';

// ---- Certificate types ----
// Default fee table. The administrator changes the fees and turns types on or off in
// Settings → Fees, from the barangay's revenue ordinance; these values are used only
// until the fee table is saved there.
//   regular   = fee without a pending case
//   pending   = fee when the resident has a pending case (same as regular if the ordinance has no higher rate)
//   enabled   = shown when issuing (only the four types named by the barangay are on at deployment)
//   conduct   = the certificate speaks of the resident's conduct; a pending case is flagged for the signing official
// Starting fees (Settings > Fees changes them). Barangay Tax Ordinance No. 02, Series of 2026 of Tanwalang sets one
// fee for each certificate, with no higher fee for a pending case, so the two start equal.
const CERT_TYPE_DEFAULTS = [
    'Barangay Clearance'       => ['regular' => 100, 'pending' => 100, 'enabled' => true,  'conduct' => false],
    'Barangay Certification'   => ['regular' => 100, 'pending' => 100, 'enabled' => true,  'conduct' => false],
    'Certificate of Ownership' => ['regular' => 100, 'pending' => 100, 'enabled' => true,  'conduct' => false],
    'Certificate of Indigency' => ['regular' => 0,   'pending' => 0,   'enabled' => true,  'conduct' => false],
    'Residency'                => ['regular' => 100, 'pending' => 100, 'enabled' => false, 'conduct' => false],
    'Good Moral Character'     => ['regular' => 100, 'pending' => 100, 'enabled' => false, 'conduct' => true],
    'Business Clearance'       => ['regular' => 300, 'pending' => 300, 'enabled' => false, 'conduct' => false],
    'Solo Parent'              => ['regular' => 100, 'pending' => 100, 'enabled' => false, 'conduct' => false],
];
// Every type the system knows (used for filters, template upload and old records).
const CERT_TYPES = [
    'Barangay Clearance'       => 100,
    'Barangay Certification'   => 100,
    'Certificate of Ownership' => 100,
    'Certificate of Indigency' => 0,
    'Residency'                => 100,
    'Good Moral Character'     => 100,
    'Business Clearance'       => 100,
    'Solo Parent'              => 100,
];

// Reasons for waiving a fee. Every waiver is written to the audit log.
const FEE_WAIVER_REASONS = [
    'First-time jobseeker (RA 11261)',
    'Other reason (write it in the note)',
];

// ---- Login lock ----
const MAX_FAILED_LOGINS = 5;
const LOCK_MINUTES      = 5;

date_default_timezone_set('Asia/Manila');
if (session_status() === PHP_SESSION_NONE && PHP_SAPI !== 'cli') {
    // Keep session files long enough for the longest inactivity timeout (60 minutes)
    ini_set('session.gc_maxlifetime', '7200');
    session_start();
}
