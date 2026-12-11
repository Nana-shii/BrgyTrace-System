-- BrgyTrace: least-privilege MySQL account for the application (Section 5.6 and Table 20).
-- BrgyTrace creates this account by itself the first time it is opened (includes/db.php, db_ensure_app_user),
-- using DB_PASS from includes/config.php, and grants again during each database upgrade (never on an
-- ordinary page open). Run this file in phpMyAdmin (SQL tab, as root) only to create the account by hand;
-- then use the same password as DB_PASS.
-- DB_ADMIN_USER stays 'root' (upgrades, triggers and restoring backups only).

CREATE USER IF NOT EXISTS 'brgytrace_app'@'localhost' IDENTIFIED BY 'BrgyTrace-App-ChangeMe';   -- same as DB_PASS in includes/config.php

-- Read every table: the daily backup copies the whole database. A table that is not one of the
-- ten below is read-only for the application (SELECT for the backup, never INSERT, UPDATE or DELETE).
-- SHOW VIEW and LOCK TABLES are also used by the backup.
GRANT SELECT, SHOW VIEW, LOCK TABLES ON brgytrace_legacy.* TO 'brgytrace_app'@'localhost';

-- Everyday work: write to the ten tables of Table 12 only.
GRANT INSERT, UPDATE         ON brgytrace_legacy.users                 TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON brgytrace_legacy.app_settings          TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON brgytrace_legacy.residents             TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON brgytrace_legacy.blotters              TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON brgytrace_legacy.blotter_parties       TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE, DELETE ON brgytrace_legacy.certificate_templates TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE         ON brgytrace_legacy.payments              TO 'brgytrace_app'@'localhost';
GRANT INSERT, UPDATE         ON brgytrace_legacy.certificates          TO 'brgytrace_app'@'localhost';
GRANT INSERT                 ON brgytrace_legacy.certificate_prints    TO 'brgytrace_app'@'localhost';

-- The audit log is insert-only for the application: SELECT (from the line above) and INSERT,
-- no UPDATE and no DELETE. The triggers audit_log_no_update and audit_log_no_delete also refuse them.
GRANT INSERT ON brgytrace_legacy.audit_log TO 'brgytrace_app'@'localhost';

FLUSH PRIVILEGES;
