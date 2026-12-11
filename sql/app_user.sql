-- BrgyTrace: least-privilege MySQL account for the application (Section 5.6 and Table 20).
-- BrgyTrace creates this account by itself the first time it is opened (includes/db.php, db_ensure_app_user),
-- using DB_PASS from includes/config.php. Run this file in phpMyAdmin (SQL tab, as root) only to create it by hand;
-- then use the same password as DB_PASS. DB_ADMIN_USER stays 'root' (upgrades, triggers and restoring backups only).

CREATE USER IF NOT EXISTS 'brgytrace_app'@'localhost' IDENTIFIED BY 'BrgyTrace-App-ChangeMe';   -- same as DB_PASS in includes/config.php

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

-- The audit log is insert-only for the application: no UPDATE and no DELETE.
GRANT SELECT, INSERT ON brgytrace_legacy.audit_log TO 'brgytrace_app'@'localhost';

-- Needed for SHOW TABLES / SHOW CREATE TABLE in the daily backup.
GRANT SHOW VIEW, LOCK TABLES ON brgytrace_legacy.* TO 'brgytrace_app'@'localhost';

FLUSH PRIVILEGES;
