# BrgyTrace (PHP + MySQL + Bootstrap 5) — version 3

## Install with XAMPP
1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Copy the `brgytrace` folder to `C:\xampp\htdocs\`.
3. Open **http://localhost/phpmyadmin** → *Import* → choose `database.sql` → *Go*.
   (This creates the `brgytrace_legacy` database, the ten tables, the audit-log triggers and sample data.)
   An older BrgyTrace database is upgraded automatically the first time the system is opened.
4. Recommended: run `sql/app_user.sql` (change its password first) and set `DB_USER`/`DB_PASS` in
   `includes/config.php` to that account. The application then has no right to change or delete audit entries.
   `DB_ADMIN_USER` stays `root`; it is used only for upgrades, triggers and restoring backups.
5. Open **http://localhost/brgytrace/**. As admin, open Settings and enter the officers and signing officials,
   the fee table from the revenue ordinance, the backup passphrase, and upload a .docx template for each certificate type.

## Sign in (change these after the first login)
| Role      | Username    | Password       |
|-----------|-------------|----------------|
| Secretary | `secretary` | `secretary123` |
| Treasurer | `treasurer` | `treasurer123` |
| Admin     | `admin`     | `admin123`     |

## Settings (admin)
- Officers and signing officials, logos and watermark: Settings → Barangay information.
- Fee table (regular rate, rate with a pending case, which types are issued, which speak of conduct), revenue ordinance,
  control-number prefix and QR code: Settings → Fee table. `CERT_TYPE_DEFAULTS` in `includes/config.php` holds the starting values.
- Fee waiver reasons: `FEE_WAIVER_REASONS` in `includes/config.php`.
- Templates: upload, make default, activate or deactivate. A type without an active template cannot be printed.
- Backup time and folders, backup passphrase (AES-256 encryption of drive copies and downloads): Settings → Backup.
- Blotter retention (years) and removal of old closed cases: Settings → Blotter retention.

## Pages
| File | What it does |
|------|--------------|
| `issue.php` → `receipt.php` → `template.php` | Type, purpose, blotter check of every party of every open case (with near-name matches to confirm), fee from the fee table or waiver with reason → OR or cash-ticket range (booklet series), shared OR, control number → template with locked record fields, signer, edit, print; reprint with reason |
| `print.php` | Records each print (print no. 1, then reprints with reason) |
| `treasurer.php` | Treasurer: confirm or flag each receipt; monthly list of certificate receipts to check against the treasurer's own RCD |
| `blotter.php`, `blotter_add.php`, `blotter_case.php`, `blotter_pending_print.php` | Cases with several complainants and respondents, KP stage, linking parties to residents, weekly printed pending-case list |
| `residents.php`, `resident_add.php`, `resident_view.php`, `residents_export.php` | Residents; DILG re-import with match-and-merge rules and export of residents first registered in BrgyTrace |
| `certificates.php` | All certificates; search by name, receipt or control number |
| `audit.php` | Audit log and Audit Verification Report (hash chain, anchor check) |
| `backup.php` | Backups, encrypted copies, download, restore |
| `users.php`, `settings.php`, `reports.php`, `dashboard.php`, `account.php`, `help.php` | Users (secretary, treasurer, admin), settings, reports, dashboards, password, how-to |

## Integrity controls
- Audit log: SHA-256 hash chain (`prev_hash`, `row_hash`), BEFORE UPDATE/DELETE triggers, insert-only application account,
  latest hash written to `backup-log.txt` with every backup (daily anchor).
- Certificates: record fields are locked in the editor and checked again on the server; generated and final text are saved
  and the difference is logged; control number `PREFIX-YYYY-NNNNNN` and optional QR; reprints are marked "REPRINT".
- Receipts: `payments` table, OR numbers unique, cash-ticket ranges compared as integers within the same booklet series.
- All database queries use PDO prepared statements; forms use a CSRF token; passwords are hashed.
- Bootstrap and the QR library are included locally in `assets/vendor/`, so the system works without internet.
