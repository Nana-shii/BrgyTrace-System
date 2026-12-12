# BrgyTrace (PHP + MySQL + Bootstrap 5)

## Install with XAMPP
1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Copy the `brgytrace` folder to `C:\xampp\htdocs\`.
3. Open **http://localhost/phpmyadmin** → *Import* → choose `database.sql` → *Go*.
   (This creates the `brgytrace_legacy` database, the tables, the audit-log triggers and sample data.)
   An older BrgyTrace database is upgraded automatically the first time the system is opened.
4. Database account (hall computer). The application signs in to MySQL as **`brgytrace_app`**, a least-privilege
   account: it can read every table (for the backup), write only to the ten tables of Table 12, can only add to the
   audit log (no UPDATE, no DELETE), and cannot change or drop tables. Any other table is read-only for it.
   `root` (`DB_ADMIN_USER`) is used only when the account is first created, for upgrades (which also re-apply the
   grants) and for restoring backups, never on an ordinary page open.
   The upgrades to schema 8 and 12 remove the unused tables `bank_deposits` and `form_movements` (from an older
   treasurer screen), after exporting each once to `C:\BrgyTrace\archive\<table>_YYYYMMDD_HHMMSS.sql`. A table is
   dropped only if its export was saved. Keep those files with the other records.
   1. Open `includes/config.php` and change `DB_PASS` to a new password (keep `DB_USER = 'brgytrace_app'`).
   2. Open the system once. If `brgytrace_app` does not exist yet, BrgyTrace creates it with `root` and gives it
      the grants of `sql/app_user.sql`. (Or run `sql/app_user.sql` in phpMyAdmin yourself, with the same password.)
   3. To change the password later: change `DB_PASS` in `config.php`; the next time the system is opened it updates
      the account with `root`. If `root` has a password, set `DB_ADMIN_PASS` too.
   4. Check: in phpMyAdmin, *User accounts* shows `brgytrace_app@localhost` with rights on `brgytrace_legacy` only.
5. Open **http://localhost/brgytrace/**. As admin, open Settings and enter the officers and signing officials,
   the fee table from the revenue ordinance, and upload a .docx template for each certificate type.
6. Backup key (Settings → Backup → Backup key): type a passphrase of at least 12 characters twice and press
   **Create the key and download the private key**. The public key is saved in `C:\BrgyTrace\keys\backup_public.pem`
   (outside htdocs; `BACKUP_PUBLIC_KEY_PATH` in `config.php`). Save the downloaded private key file on the
   Punong Barangay's USB drive and write the passphrase on paper, kept apart. No backup is saved until the key is set up.
7. Make `upload_max_filesize` and `post_max_size` in `C:\xampp\php\php.ini` at least 40M (the XAMPP default), so a
   backup file from the drive can be uploaded for a restore.

## Sign in (change these after the first login)
| Role      | Username    | Password       |
|-----------|-------------|----------------|
| Secretary | `secretary` | `secretary123` |
| Treasurer | `treasurer` | `treasurer123` |
| Admin     | `admin`     | `admin123`     |

## Settings (admin)
- Officers and signing officials, logos and watermark: Settings → Barangay information.
- Fee table (regular rate, rate with a pending case, which types are issued, which speak of conduct), revenue ordinance,
  and control-number prefix: Settings → Fee table. `CERT_TYPE_DEFAULTS` in `includes/config.php` holds the starting values.
- Fee waiver reasons: `FEE_WAIVER_REASONS` in `includes/config.php`.
- Templates: upload, make default, activate or deactivate. A type without an active template cannot be printed.
- Backup time and folders, and the backup key pair (RSA-3072; every backup sealed with AES-256 and the public key): Settings → Backup.
- Blotter retention (years) and removal of old closed cases: Settings → Blotter retention.

## Pages
| File | What it does |
|------|--------------|
| `issue.php` → `receipt.php` → `template.php` | Type, purpose, blotter check of every party of every open case (with near-name matches to confirm), fee from the fee table or waiver with reason → OR (one per certificate) or cash-ticket pieces (stub + first piece; the last piece is counted), control number → template with locked record fields, signer, edit, print; reprint with reason |
| `print.php` | Records each print (print no. 1, then reprints with reason) |
| `treasurer.php` | Treasurer: confirm or flag each receipt; set the cash-ticket stub in use; monthly list of certificate receipts to check against the treasurer's own RCD |
| `blotter.php`, `blotter_add.php`, `blotter_case.php`, `blotter_pending_print.php` | Cases with several complainants and respondents, KP stage, linking parties to residents, weekly printed pending-case list |
| `residents.php`, `resident_add.php`, `resident_view.php`, `residents_export.php` | Residents; CSV upload with a preview of every row (error, same person, possible match, new) saved only after Confirm; export of residents first registered in BrgyTrace |
| `certificates.php` | All certificates; search by name, receipt or control number |
| `audit.php` | Audit log and Audit Verification Report (hash chain, anchor check) |
| `backup.php` | Sealed backups, download, restore with the private key file and its passphrase |
| `users.php`, `settings.php`, `reports.php`, `dashboard.php`, `account.php`, `help.php` | Users (secretary, treasurer, admin), settings, reports, dashboards, password, how-to |

## Integrity controls
- Audit log: SHA-256 hash chain (`prev_hash`, `row_hash`), BEFORE UPDATE/DELETE triggers, insert-only application account,
  latest hash written to `backup-log.txt` with every backup (daily anchor).
- Certificates: record fields are locked in the editor and checked again on the server; generated and final text are saved
  and the difference is logged; control number `PREFIX-YYYY-NNNNNN` (no QR code); reprints are marked "REPRINT".
- Receipts: `payments` table, OR numbers unique (spaces ignored); cash-ticket pieces checked for overlap within the same stub.
- Backups: sealed with the public key only; the private key is not on the computer or in the database.
- All database queries use PDO prepared statements; forms use a CSRF token; passwords are hashed.
- Bootstrap is included locally in `assets/vendor/`, so the system works without internet.
