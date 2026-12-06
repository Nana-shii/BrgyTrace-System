-- BrgyTrace database (MySQL / MariaDB in XAMPP) — schema version 3
-- Import this file in phpMyAdmin for a new installation. An older BrgyTrace database is
-- upgraded automatically the first time the system is opened (see includes/db.php).
CREATE DATABASE IF NOT EXISTS brgytrace_legacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE brgytrace_legacy;

SET FOREIGN_KEY_CHECKS = 0;
DROP TRIGGER IF EXISTS audit_log_no_update;
DROP TRIGGER IF EXISTS audit_log_no_delete;
DROP TABLE IF EXISTS audit_log, app_settings, certificate_prints, certificates, payments, certificate_templates,
                     blotter_parties, blotters, residents, users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(50) NOT NULL UNIQUE,
  full_name VARCHAR(100) NOT NULL,
  role ENUM('secretary','treasurer','admin') NOT NULL DEFAULT 'secretary',
  password_hash VARCHAR(255) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,   -- 0 = disabled; accounts are never deleted
  failed_attempts INT NOT NULL DEFAULT 0,
  failed_attempt_at DATETIME NULL,
  locked_until DATETIME NULL,
  last_login DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE app_settings (
  setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
  setting_value TEXT NOT NULL,
  updated_at DATETIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE certificate_templates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  template_name VARCHAR(100) NOT NULL,
  cert_type VARCHAR(40) NOT NULL,
  file_name VARCHAR(40) NOT NULL UNIQUE,
  is_active TINYINT(1) NOT NULL DEFAULT 1,     -- can be chosen when issuing
  is_default TINYINT(1) NOT NULL DEFAULT 0,    -- loaded first for its certificate type
  uploaded_by INT NULL,
  created_at DATETIME NOT NULL,
  INDEX (cert_type)
) ENGINE=InnoDB;

CREATE TABLE residents (
  id INT AUTO_INCREMENT PRIMARY KEY,
  last_name VARCHAR(60) NOT NULL,
  first_name VARCHAR(60) NOT NULL,
  middle_name VARCHAR(60) NULL,
  suffix VARCHAR(10) NULL,
  birthdate DATE NOT NULL,
  sex ENUM('Male','Female') NOT NULL,
  civil_status ENUM('Single','Married','Widowed','Separated') NOT NULL DEFAULT 'Single',
  purok VARCHAR(40) NOT NULL,
  address VARCHAR(150) NULL,
  contact VARCHAR(30) NULL,
  source ENUM('DILG','BrgyTrace') NOT NULL DEFAULT 'BrgyTrace',  -- where the record was first created
  last_synced_at DATETIME NULL,                                -- last DILG re-import that matched this resident
  exported_at DATETIME NULL,                                   -- last export of this resident for encoding in the DILG system
  created_at DATETIME NOT NULL,
  INDEX (last_name, first_name)
) ENGINE=InnoDB;

CREATE TABLE blotters (
  id INT AUTO_INCREMENT PRIMARY KEY,
  complainant VARCHAR(120) NULL,         -- kept for older records; parties are in blotter_parties
  respondent_id INT NULL,                -- kept for older records; parties are in blotter_parties
  incident_date DATE NOT NULL,
  incident_time TIME NULL,
  summary TEXT NOT NULL,
  stage ENUM('Filed','Under Mediation','Under Conciliation','Under Arbitration','Settled','Dismissed','CFA Issued') NOT NULL DEFAULT 'Filed',
  status ENUM('Pending','Settled','Dismissed','Closed') NOT NULL DEFAULT 'Pending',  -- short form of stage
  created_by INT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE blotter_parties (
  id INT AUTO_INCREMENT PRIMARY KEY,
  blotter_id INT NOT NULL,
  party_role ENUM('Complainant','Respondent') NOT NULL,
  resident_id INT NULL,                  -- NULL when the party is not (or not yet) a resident record
  party_name VARCHAR(160) NOT NULL,      -- name as written in the complaint
  INDEX (resident_id),
  INDEX (party_name),
  CONSTRAINT fk_parties_blotter FOREIGN KEY (blotter_id) REFERENCES blotters(id) ON DELETE CASCADE,
  CONSTRAINT fk_parties_resident FOREIGN KEY (resident_id) REFERENCES residents(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  resident_id INT NOT NULL,
  receipt_type ENUM('OR','Cash ticket') NOT NULL,
  series VARCHAR(30) NOT NULL DEFAULT '',   -- cash-ticket booklet or series; empty for an OR
  no_start BIGINT UNSIGNED NOT NULL,        -- OR number, or first ticket (as a number)
  no_end BIGINT UNSIGNED NULL,              -- last ticket (cash ticket only)
  no_text VARCHAR(40) NOT NULL,             -- number as written, with leading zeros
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
) ENGINE=InnoDB;

CREATE TABLE form_movements (                -- treasurer: beginning balance, stock received, forms used for other fees
  id INT AUTO_INCREMENT PRIMARY KEY,
  form_type ENUM('Cash ticket','OR','LBP check') NOT NULL,
  movement ENUM('Beginning balance','Received','Issued for other fees') NOT NULL,
  move_date DATE NOT NULL,
  qty INT NOT NULL,
  serial_from VARCHAR(40) NULL,                -- ORs and checks; cash tickets have no printed numbers
  serial_to VARCHAR(40) NULL,
  amount DECIMAL(10,2) NULL,                   -- other fees only
  nature VARCHAR(120) NULL,                    -- nature of collection (other fees only)
  recorded_by INT NULL,
  recorded_at DATETIME NOT NULL,
  INDEX (move_date)
) ENGINE=InnoDB;

CREATE TABLE bank_deposits (                 -- treasurer: each deposit with its deposit slip number
  id INT AUTO_INCREMENT PRIMARY KEY,
  deposit_date DATE NOT NULL,
  slip_no VARCHAR(40) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  recorded_by INT NULL,
  recorded_at DATETIME NOT NULL,
  UNIQUE KEY uq_slip_no (slip_no),
  INDEX (deposit_date)
) ENGINE=InnoDB;

CREATE TABLE certificates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  control_no VARCHAR(30) NULL,           -- printed on the certificate, e.g. TWL-2026-000001
  resident_id INT NOT NULL,
  cert_type VARCHAR(40) NOT NULL,
  template_id INT NULL,
  purpose VARCHAR(120) NOT NULL,
  fee DECIMAL(8,2) NOT NULL DEFAULT 0,
  waiver_reason VARCHAR(255) NULL,
  has_pending_case TINYINT(1) NOT NULL DEFAULT 0,
  needs_official_review TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('Waiting for receipt','Waiting for certificate type','Ready to print','Issued') NOT NULL DEFAULT 'Waiting for receipt',
  receipt_type ENUM('OR','Cash ticket') NULL,   -- copy of the payment, for lists and the certificate text
  receipt_no VARCHAR(40) NULL,
  receipt_no_end VARCHAR(40) NULL,
  receipt_series VARCHAR(30) NULL,
  receipt_date DATE NULL,
  payment_id INT NULL,
  generated_text MEDIUMTEXT NULL,        -- text as filled in by the system
  certificate_text MEDIUMTEXT NULL,      -- final text after the secretary's edits
  signer_name VARCHAR(100) NULL,         -- signing official chosen when printing
  signer_position VARCHAR(100) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL,
  issued_at DATETIME NULL,
  printed_at DATETIME NULL,
  UNIQUE KEY uq_control_no (control_no),
  INDEX (template_id),
  INDEX (payment_id),
  FOREIGN KEY (resident_id) REFERENCES residents(id),
  CONSTRAINT fk_certificates_template_id FOREIGN KEY (template_id) REFERENCES certificate_templates(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE certificate_prints (
  id INT AUTO_INCREMENT PRIMARY KEY,
  certificate_id INT NOT NULL,
  print_no INT NOT NULL,                 -- 1 = first print; 2 or more = reprint
  reason VARCHAR(255) NULL,
  printed_by INT NULL,
  printed_at DATETIME NOT NULL,
  UNIQUE KEY uq_cert_print (certificate_id, print_no),
  CONSTRAINT fk_prints_certificate FOREIGN KEY (certificate_id) REFERENCES certificates(id)
) ENGINE=InnoDB;

CREATE TABLE audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(60) NOT NULL,
  detail TEXT NULL,
  created_at DATETIME NOT NULL,
  prev_hash CHAR(64) NULL,               -- row_hash of the previous entry
  row_hash CHAR(64) NULL                 -- SHA-256 of prev_hash and this entry
) ENGINE=InnoDB;

-- The audit log is insert-only: the database refuses changes and deletions.
CREATE TRIGGER audit_log_no_update BEFORE UPDATE ON audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is insert-only';
CREATE TRIGGER audit_log_no_delete BEFORE DELETE ON audit_log FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_log is insert-only';

INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('schema_version', '5', NOW());

-- Accounts (change the passwords after the first sign-in):
--   secretary / secretary123    treasurer / treasurer123    admin / admin123
INSERT INTO users (username, full_name, role, password_hash) VALUES
('secretary','Secretary','secretary','$2y$10$sQwppRFRIe6ayqnPMBWgteArWBGeYUmnqBuy598b5JteMW2z/EqF2'),
('admin','Admin','admin','$2y$10$CTtXgYf5DMY7XIXzANX5buuYQoAQ4EWPgOo5DQ8dAC5wi10ccZRiq'),
('treasurer','Treasurer','treasurer','$2y$10$pd.YjLs15oDBwGTstoE1/elTEtH7gVdc2IZbXfluWM8Zbwdv82bcG');

-- Sample data (delete when you start using the system)
INSERT INTO residents (last_name, first_name, middle_name, birthdate, sex, civil_status, purok, address, contact, source, created_at) VALUES
('Dela Cruz','Juan','Santos','1988-03-12','Male','Married','Purok 1','Purok 1, Tanwalang','0917 000 0001','DILG',NOW()),
('Reyes','Ana','Lopez','1995-07-21','Female','Single','Purok 2','Purok 2, Tanwalang','0917 000 0002','DILG',NOW()),
('Santos','Pedro','Garcia','1990-01-30','Male','Single','Purok 3','Purok 3, Tanwalang','0917 000 0003','DILG',NOW()),
('Santos','Maria','Cruz','1990-05-04','Female','Married','Purok 1','Purok 1, Tanwalang','0917 000 0004','DILG',NOW()),
('Garcia','Rosa','Mendoza','1962-11-09','Female','Widowed','Purok 4','Purok 4, Tanwalang',NULL,'BrgyTrace',NOW());

-- Case 1: respondent linked to a resident record. Case 2: two respondents, one written by name only
-- with a spelling variant ("Ana L. Reyez"), which the blotter check lists as a possible match.
INSERT INTO blotters (incident_date, summary, stage, status, created_by, created_at) VALUES
(CURDATE(),'[Sample summary of the case]','Filed','Pending',1,NOW()),
(CURDATE(),'[Sample summary of a case with two respondents]','Under Mediation','Pending',1,NOW());
INSERT INTO blotter_parties (blotter_id, party_role, resident_id, party_name) VALUES
(1,'Complainant',NULL,'[Sample complainant]'),
(1,'Respondent',3,'Pedro Garcia Santos'),
(2,'Complainant',NULL,'[Sample complainant]'),
(2,'Respondent',4,'Maria Cruz Santos'),
(2,'Respondent',NULL,'Ana L. Reyez');

INSERT INTO payments (resident_id, receipt_type, series, no_start, no_end, no_text, no_end_text, amount, date_paid, recorded_by, recorded_at, treasurer_status) VALUES
(4,'OR','',2626512,NULL,'2626512',NULL,100,CURDATE(),1,NOW(),'Pending'),
(1,'OR','',2626511,NULL,'2626511',NULL,100,DATE_SUB(CURDATE(),INTERVAL 1 DAY),1,DATE_SUB(NOW(),INTERVAL 1 DAY),'Confirmed'),
(4,'Cash ticket','1',1,10,'Stub 1 · pcs 1–10',NULL,100,DATE_SUB(CURDATE(),INTERVAL 3 DAY),1,DATE_SUB(NOW(),INTERVAL 3 DAY),'Confirmed');

INSERT INTO certificates (control_no, resident_id, cert_type, purpose, fee, has_pending_case, status, receipt_type, receipt_no, receipt_no_end, receipt_series, receipt_date, payment_id, created_by, created_at, issued_at) VALUES
(NULL,1,'Barangay Clearance','Employment',100,0,'Waiting for receipt',NULL,NULL,NULL,NULL,NULL,NULL,1,NOW(),NULL),
(NULL,3,'Barangay Clearance','Employment',200,1,'Waiting for receipt',NULL,NULL,NULL,NULL,NULL,NULL,1,NOW(),NULL),
(CONCAT('TWL-',YEAR(CURDATE()),'-000001'),4,'Barangay Certification','Employment',100,0,'Ready to print','OR','2626512',NULL,NULL,CURDATE(),1,1,NOW(),NULL),
(CONCAT('TWL-',YEAR(CURDATE()),'-000002'),5,'Certificate of Indigency','Medical assistance',0,0,'Ready to print',NULL,NULL,NULL,NULL,NULL,NULL,1,NOW(),NULL),
(CONCAT('TWL-',YEAR(CURDATE()),'-000003'),1,'Barangay Certification','Bank',100,0,'Issued','OR','2626511',NULL,NULL,DATE_SUB(CURDATE(),INTERVAL 1 DAY),2,1,DATE_SUB(NOW(),INTERVAL 1 DAY),DATE_SUB(NOW(),INTERVAL 1 DAY)),
(CONCAT('TWL-',YEAR(CURDATE()),'-000004'),4,'Barangay Clearance','Travel',100,0,'Issued','Cash ticket','Stub 1 · pcs 1–10',NULL,NULL,DATE_SUB(CURDATE(),INTERVAL 3 DAY),3,1,DATE_SUB(NOW(),INTERVAL 3 DAY),DATE_SUB(NOW(),INTERVAL 3 DAY));

-- The treasurer's beginning balance of accountable forms (sample)
INSERT INTO form_movements (form_type, movement, move_date, qty, serial_from, serial_to, amount, nature, recorded_by, recorded_at) VALUES
('Cash ticket','Beginning balance',DATE_FORMAT(DATE_SUB(CURDATE(),INTERVAL 1 MONTH),'%Y-%m-01'),200,NULL,NULL,NULL,NULL,3,NOW()),
('OR','Beginning balance',DATE_FORMAT(DATE_SUB(CURDATE(),INTERVAL 1 MONTH),'%Y-%m-01'),50,'2626501','2626550',NULL,NULL,3,NOW());
