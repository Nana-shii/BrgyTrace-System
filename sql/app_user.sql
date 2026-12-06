-- BrgyTrace: least-privilege MySQL account for the application (Section 5.6 and Table 20).
-- Run once in phpMyAdmin (SQL tab) as root after importing database.sql, then set in includes/config.php:
--   DB_USER = 'brgytrace_app', DB_PASS = '<the password below>'
-- and keep DB_ADMIN_USER = 'root' (used only for upgrades, triggers and restoring backups).
-- Change the password before running.

CREATE USER IF NOT EXISTS 'brgytrace_app'@'localhost' IDENTIFIED BY 'CHANGE-THIS-PASSWORD';

-- Everyday work: read and write the working tables.
GRANT SELECT, INSERT, UPDATE ON brgytrace_legacy.users                         TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON brgytrace_legacy.app_settings          TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON brgytrace_legacy.residents             TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON brgytrace_legacy.blotters              TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON brgytrace_legacy.blotter_parties       TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON brgytrace_legacy.certificate_templates TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON brgytrace_legacy.payments              TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, UPDATE         ON brgytrace_legacy.certificates          TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT                 ON brgytrace_legacy.certificate_prints    TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, DELETE         ON brgytrace_legacy.form_movements        TO 'brgytrace_app'@'localhost';
GRANT SELECT, INSERT, DELETE         ON brgytrace_legacy.bank_deposits         TO 'brgytrace_app'@'localhost';

-- The audit log is insert-only for the application: no UPDATE and no DELETE.
GRANT SELECT, INSERT ON brgytrace_legacy.audit_log TO 'brgytrace_app'@'localhost';

-- Needed for SHOW TABLES / SHOW CREATE TABLE in the daily backup.
GRANT SHOW VIEW, LOCK TABLES ON brgytrace_legacy.* TO 'brgytrace_app'@'localhost';

FLUSH PRIVILEGES;
