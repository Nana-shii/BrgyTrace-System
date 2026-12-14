-- BrgyTrace: 50 SAMPLE residents for testing (fictional names, not real people).
-- Import in phpMyAdmin: select the brgytrace database > Import > choose this file > Import.
-- Safe to run again: a resident with the same last name, first name and birthdate is skipped.
-- Delete these sample residents before the system is used with real records.
SET NAMES utf8mb4;

INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Manalo', 'Joel', 'Dizon', NULL, '1999-01-08', 'Male', 'Married', 'Purok 6', 'Purok 6, Tanwalang', '0998 661 1411', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Manalo' AND first_name = 'Joel' AND birthdate = '1999-01-08');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Bacus', 'Danilo', 'Alcantara', 'III', '2004-09-14', 'Male', 'Single', 'Purok 2', 'Purok 2, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Bacus' AND first_name = 'Danilo' AND birthdate = '2004-09-14');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Ibanez', 'Arnel', 'Jimenez', 'Jr.', '1994-06-15', 'Male', 'Separated', 'Purok 5', 'Purok 5, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Ibanez' AND first_name = 'Arnel' AND birthdate = '1994-06-15');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Manalo', 'Edgar', 'Dizon', NULL, '1982-11-23', 'Male', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0998 620 7615', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Manalo' AND first_name = 'Edgar' AND birthdate = '1982-11-23');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Escano', 'Elena', 'Mercado', NULL, '1964-10-24', 'Female', 'Separated', 'Purok 1', 'Purok 1, Tanwalang', '0955 447 3855', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Escano' AND first_name = 'Elena' AND birthdate = '1964-10-24');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Fernandez', 'Jose', 'Cortes', NULL, '1967-06-21', 'Male', 'Married', 'Purok 5', 'Purok 5, Tanwalang', '0998 863 4915', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Fernandez' AND first_name = 'Jose' AND birthdate = '1967-06-21');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Alonzo', 'Marites', 'Rivera', NULL, '1976-10-27', 'Female', 'Married', 'Purok 4', 'Purok 4, Tanwalang', '0935 825 3848', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Alonzo' AND first_name = 'Marites' AND birthdate = '1976-10-27');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Salvador', 'Ronnie', 'Perez', NULL, '1978-01-10', 'Male', 'Married', 'Purok 6', 'Purok 6, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Salvador' AND first_name = 'Ronnie' AND birthdate = '1978-01-10');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Sabado', 'Teresita', 'Ilagan', NULL, '1974-10-28', 'Female', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0917 449 6726', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Sabado' AND first_name = 'Teresita' AND birthdate = '1974-10-28');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Estrada', 'Kristine', 'Hernandez', NULL, '1987-04-07', 'Female', 'Separated', 'Purok 5', 'Purok 5, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Estrada' AND first_name = 'Kristine' AND birthdate = '1987-04-07');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Villanueva', 'Rolando', 'Tolentino', NULL, '1981-08-08', 'Male', 'Married', 'Purok 7', 'Purok 7, Tanwalang', '0926 382 9756', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Villanueva' AND first_name = 'Rolando' AND birthdate = '1981-08-08');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Gonzaga', 'Cherry', 'Alcantara', NULL, '2004-11-20', 'Female', 'Single', 'Purok 4', 'Purok 4, Tanwalang', '0935 211 2883', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Gonzaga' AND first_name = 'Cherry' AND birthdate = '2004-11-20');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Villanueva', 'Jocelyn', 'Perez', NULL, '1991-06-21', 'Female', 'Separated', 'Purok 6', 'Purok 6, Tanwalang', '0918 167 9562', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Villanueva' AND first_name = 'Jocelyn' AND birthdate = '1991-06-21');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Montejo', 'Nenita', 'Hernandez', NULL, '1960-01-06', 'Female', 'Widowed', 'Purok 4', 'Purok 4, Tanwalang', '0955 325 2694', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Montejo' AND first_name = 'Nenita' AND birthdate = '1960-01-06');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Pacaña', 'Ronnie', 'Cortes', NULL, '1997-05-20', 'Male', 'Married', 'Purok 3', 'Purok 3, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Pacaña' AND first_name = 'Ronnie' AND birthdate = '1997-05-20');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Macaraeg', 'Jerome', 'Mercado', NULL, '1975-12-14', 'Male', 'Married', 'Purok 1', 'Purok 1, Tanwalang', '0918 196 7690', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Macaraeg' AND first_name = 'Jerome' AND birthdate = '1975-12-14');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Navarro', 'Nenita', 'Jimenez', NULL, '1982-01-02', 'Female', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0955 959 6961', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Navarro' AND first_name = 'Nenita' AND birthdate = '1982-01-02');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Rosales', 'Jun', 'Cortes', NULL, '1973-02-09', 'Male', 'Single', 'Purok 5', 'Purok 5, Tanwalang', '0918 206 6529', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Rosales' AND first_name = 'Jun' AND birthdate = '1973-02-09');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Ramos', 'Mark', 'Mercado', NULL, '1982-05-04', 'Male', 'Married', 'Purok 6', 'Purok 6, Tanwalang', '0998 452 5287', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Ramos' AND first_name = 'Mark' AND birthdate = '1982-05-04');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Malinao', 'Cristina', 'Rivera', NULL, '2001-12-04', 'Female', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0955 110 7445', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Malinao' AND first_name = 'Cristina' AND birthdate = '2001-12-04');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Jumawan', 'Rowena', 'Cortes', NULL, '1949-04-12', 'Female', 'Married', 'Purok 6', 'Purok 6, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Jumawan' AND first_name = 'Rowena' AND birthdate = '1949-04-12');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Yap', 'Ramon', 'Santiago', NULL, '1973-10-07', 'Male', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0918 462 8551', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Yap' AND first_name = 'Ramon' AND birthdate = '1973-10-07');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Abad', 'Grace', 'Gomez', NULL, '1992-08-12', 'Female', 'Single', 'Purok 1', 'Purok 1, Tanwalang', '0935 245 5056', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Abad' AND first_name = 'Grace' AND birthdate = '1992-08-12');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Yap', 'Liza', 'Tolentino', NULL, '1960-08-06', 'Female', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0935 267 8271', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Yap' AND first_name = 'Liza' AND birthdate = '1960-08-06');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Aquino', 'Elena', 'Bacalso', NULL, '1951-05-26', 'Female', 'Separated', 'Purok 4', 'Purok 4, Tanwalang', '0955 155 2787', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Aquino' AND first_name = 'Elena' AND birthdate = '1951-05-26');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Labrador', 'Rolando', 'Nuñez', NULL, '2004-03-01', 'Male', 'Single', 'Purok 5', 'Purok 5, Tanwalang', '0998 628 8599', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Labrador' AND first_name = 'Rolando' AND birthdate = '2004-03-01');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Aquino', 'Jun', 'Flores', NULL, '1954-12-07', 'Male', 'Separated', 'Purok 3', 'Purok 3, Tanwalang', '0926 408 7505', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Aquino' AND first_name = 'Jun' AND birthdate = '1954-12-07');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Malinao', 'Nenita', 'Rivera', NULL, '1979-01-24', 'Female', 'Separated', 'Purok 6', 'Purok 6, Tanwalang', '0917 143 4281', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Malinao' AND first_name = 'Nenita' AND birthdate = '1979-01-24');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Pacaña', 'Edgar', 'Bacalso', NULL, '1951-03-20', 'Male', 'Separated', 'Purok 5', 'Purok 5, Tanwalang', '0917 474 5698', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Pacaña' AND first_name = 'Edgar' AND birthdate = '1951-03-20');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Salvador', 'Lorna', 'Ortega', NULL, '1961-03-01', 'Female', 'Married', 'Purok 3', 'Purok 3, Tanwalang', NULL, 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Salvador' AND first_name = 'Lorna' AND birthdate = '1961-03-01');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Abad', 'Marites', 'Lopez', NULL, '1995-12-12', 'Female', 'Married', 'Purok 5', 'Purok 5, Tanwalang', '0935 178 7423', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Abad' AND first_name = 'Marites' AND birthdate = '1995-12-12');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Panes', 'Christian', 'Bacalso', NULL, '1974-06-24', 'Male', 'Married', 'Purok 5', 'Purok 5, Tanwalang', '0998 853 7987', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Panes' AND first_name = 'Christian' AND birthdate = '1974-06-24');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Panes', 'Ricardo', 'Flores', NULL, '1956-03-15', 'Male', 'Widowed', 'Purok 2', 'Purok 2, Tanwalang', '0998 225 2025', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Panes' AND first_name = 'Ricardo' AND birthdate = '1956-03-15');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Zamora', 'Leonora', 'Mercado', NULL, '1966-02-23', 'Female', 'Separated', 'Purok 4', 'Purok 4, Tanwalang', '0998 608 1892', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Zamora' AND first_name = 'Leonora' AND birthdate = '1966-02-23');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Malinao', 'Kenneth', 'Cortes', NULL, '1959-02-11', 'Male', 'Separated', 'Purok 6', 'Purok 6, Tanwalang', '0926 990 4047', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Malinao' AND first_name = 'Kenneth' AND birthdate = '1959-02-11');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Malinao', 'Jerome', 'Alcantara', NULL, '1961-02-26', 'Male', 'Married', 'Purok 7', 'Purok 7, Tanwalang', '0935 443 4561', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Malinao' AND first_name = 'Jerome' AND birthdate = '1961-02-26');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Bautista', 'Cristina', 'Hernandez', NULL, '1987-10-23', 'Female', 'Separated', 'Purok 3', 'Purok 3, Tanwalang', '0926 373 4285', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Bautista' AND first_name = 'Cristina' AND birthdate = '1987-10-23');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Ibanez', 'Carlo', 'Vergara', NULL, '1954-09-03', 'Male', 'Separated', 'Purok 3', 'Purok 3, Tanwalang', '0926 772 1411', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Ibanez' AND first_name = 'Carlo' AND birthdate = '1954-09-03');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Fernandez', 'Grace', 'Flores', NULL, '2006-11-09', 'Female', 'Single', 'Purok 7', 'Purok 7, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Fernandez' AND first_name = 'Grace' AND birthdate = '2006-11-09');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Bautista', 'Divina', 'Cortes', NULL, '1963-03-21', 'Female', 'Separated', 'Purok 3', 'Purok 3, Tanwalang', '0998 686 6897', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Bautista' AND first_name = 'Divina' AND birthdate = '1963-03-21');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Fernandez', 'Divina', 'Alcantara', NULL, '1952-08-27', 'Female', 'Widowed', 'Purok 2', 'Purok 2, Tanwalang', '0918 561 5473', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Fernandez' AND first_name = 'Divina' AND birthdate = '1952-08-27');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Gonzaga', 'Leonora', 'Hernandez', NULL, '1994-10-15', 'Female', 'Married', 'Purok 2', 'Purok 2, Tanwalang', '0998 284 3778', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Gonzaga' AND first_name = 'Leonora' AND birthdate = '1994-10-15');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Abad', 'Shiela', 'Ilagan', NULL, '1973-12-24', 'Female', 'Married', 'Purok 2', 'Purok 2, Tanwalang', '0998 674 9205', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Abad' AND first_name = 'Shiela' AND birthdate = '1973-12-24');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Navarro', 'Elena', 'Nuñez', NULL, '2004-07-05', 'Female', 'Single', 'Purok 4', 'Purok 4, Tanwalang', '0935 536 4368', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Navarro' AND first_name = 'Elena' AND birthdate = '2004-07-05');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Dagohoy', 'Kenneth', 'Cortes', NULL, '2006-04-22', 'Male', 'Single', 'Purok 4', 'Purok 4, Tanwalang', '0955 198 2813', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Dagohoy' AND first_name = 'Kenneth' AND birthdate = '2006-04-22');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Salvador', 'Divina', 'Jimenez', NULL, '1962-01-23', 'Female', 'Single', 'Purok 3', 'Purok 3, Tanwalang', '0998 276 6323', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Salvador' AND first_name = 'Divina' AND birthdate = '1962-01-23');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Dagohoy', 'Grace', 'Gomez', NULL, '2005-10-13', 'Female', 'Single', 'Purok 5', 'Purok 5, Tanwalang', NULL, 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Dagohoy' AND first_name = 'Grace' AND birthdate = '2005-10-13');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Tabanao', 'Carlo', 'Vergara', NULL, '1953-02-13', 'Male', 'Married', 'Purok 2', 'Purok 2, Tanwalang', '0926 174 2490', 'BrgyTrace', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Tabanao' AND first_name = 'Carlo' AND birthdate = '1953-02-13');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Gonzaga', 'Christian', 'Enriquez', NULL, '1944-08-27', 'Male', 'Married', 'Purok 3', 'Purok 3, Tanwalang', '0926 798 1214', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Gonzaga' AND first_name = 'Christian' AND birthdate = '1944-08-27');
INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, created_at)
  SELECT 'Manalo', 'Jerome', 'Hernandez', NULL, '1973-07-28', 'Male', 'Single', 'Purok 6', 'Purok 6, Tanwalang', '0998 405 9279', 'DILG', NOW() FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM residents WHERE last_name = 'Manalo' AND first_name = 'Jerome' AND birthdate = '1973-07-28');
