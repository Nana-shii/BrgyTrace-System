<?php
const RESIDENT_IMPORT_MAX_BYTES = 5 * 1024 * 1024;
const RESIDENT_IMPORT_MAX_ROWS  = 20000;

function residents_import_columns(): array {
    return ['last_name', 'first_name', 'middle_name', 'suffix', 'birthdate', 'sex', 'civil_status', 'purok', 'address', 'contact'];
}

function residents_import_template_csv(): string {
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, residents_import_columns(), ',', '"', '');
    fputcsv($handle, ['Dela Cruz', 'Juan', 'Santos', '', '1990-01-31', 'Male', 'Single', 'Purok 1', 'Purok 1, Tanwalang', '0917 000 0001'], ',', '"', '');
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return "\xEF\xBB\xBF" . $csv;
}

function residents_import_header_key(string $header): string {
    $key = strtolower(trim(str_replace("\xEF\xBB\xBF", '', $header)));
    $key = preg_replace('/[\s\-]+/', '_', $key);
    $aliases = [
        'lastname' => 'last_name', 'surname' => 'last_name', 'family_name' => 'last_name',
        'firstname' => 'first_name', 'given_name' => 'first_name',
        'middlename' => 'middle_name',
        'birth_date' => 'birthdate', 'date_of_birth' => 'birthdate', 'dob' => 'birthdate', 'birthday' => 'birthdate',
        'gender' => 'sex',
        'civilstatus' => 'civil_status',
        'contact_number' => 'contact', 'contact_no' => 'contact', 'mobile' => 'contact',
    ];
    return $aliases[$key] ?? $key;
}

function residents_import_csv(PDO $pdo, string $path, bool $updateExisting): array {
    $result = ['error' => '', 'added' => 0, 'updated' => 0, 'existing' => 0, 'invalid' => 0, 'problems' => []];

    $content = file_get_contents($path);
    if ($content === false || trim($content) === '') {
        $result['error'] = 'The CSV file is empty.';
        return $result;
    }
    if (substr($content, 0, 2) === 'PK' || strpos($content, "\0") !== false) {
        $result['error'] = 'This looks like an Excel file, not a CSV. In Excel use File → Save As → CSV UTF-8 (Comma delimited), then upload that file.';
        return $result;
    }
    if (!preg_match('//u', $content)) {
        if (function_exists('mb_convert_encoding')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        } elseif (function_exists('iconv')) {
            $content = (string)iconv('Windows-1252', 'UTF-8//IGNORE', $content);
        } else {
            $result['error'] = 'The CSV is not UTF-8. Save it from Excel as CSV UTF-8 and try again.';
            return $result;
        }
    }
    $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
    $content = preg_replace('/\r\n?/', "\n", $content);

    $firstLine = strtok($content, "\n");
    $delimiter = ',';
    $best = substr_count((string)$firstLine, ',');
    foreach ([';', "\t"] as $candidate) {
        $count = substr_count((string)$firstLine, $candidate);
        if ($count > $best) { $best = $count; $delimiter = $candidate; }
    }

    $stream = fopen('php://temp', 'r+');
    fwrite($stream, $content);
    rewind($stream);

    $header = null;
    $rowNumber = 0;
    while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
        $rowNumber++;
        if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') { continue; }
        $header = $cells;
        break;
    }
    if ($header === null) {
        fclose($stream);
        $result['error'] = 'The CSV file is empty.';
        return $result;
    }
    $columnIndex = [];
    foreach ($header as $index => $name) {
        $key = residents_import_header_key((string)$name);
        if ($key !== '' && !isset($columnIndex[$key])) { $columnIndex[$key] = $index; }
    }
    $missing = array_values(array_diff(['last_name', 'first_name', 'birthdate', 'sex', 'purok'], array_keys($columnIndex)));
    if ($missing) {
        fclose($stream);
        $result['error'] = 'Missing column(s): ' . implode(', ', $missing) . '. Use "Download CSV template" for the correct headings.';
        return $result;
    }

    $limits = ['last_name' => 60, 'first_name' => 60, 'middle_name' => 60, 'suffix' => 10, 'purok' => 40, 'address' => 150, 'contact' => 30];
    $statuses = ['single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed', 'widow' => 'Widowed', 'widower' => 'Widowed', 'separated' => 'Separated'];
    $sexes = ['male' => 'Male', 'm' => 'Male', 'lalaki' => 'Male', 'female' => 'Female', 'f' => 'Female', 'babae' => 'Female'];

    $problems = [];
    $addProblem = static function (int $row, string $message) use (&$problems, &$result): void {
        $result['invalid']++;
        if (count($problems) < 15) { $problems[] = 'Row ' . $row . ': ' . $message; }
    };

    $valid = [];
    $dataRows = 0;
    while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
        $rowNumber++;
        if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') { continue; }
        if (++$dataRows > RESIDENT_IMPORT_MAX_ROWS) {
            fclose($stream);
            $result['error'] = 'The file has more than ' . number_format(RESIDENT_IMPORT_MAX_ROWS) . ' rows. Split it into smaller files.';
            return $result;
        }
        $row = [];
        foreach (residents_import_columns() as $column) {
            $row[$column] = isset($columnIndex[$column], $cells[$columnIndex[$column]])
                ? trim((string)$cells[$columnIndex[$column]]) : '';
        }

        $missingFields = [];
        foreach (['last_name', 'first_name', 'purok'] as $required) {
            if ($row[$required] === '') { $missingFields[] = $required; }
        }
        if ($missingFields) { $addProblem($rowNumber, 'missing ' . implode(', ', $missingFields)); continue; }

        $tooLong = '';
        foreach ($limits as $column => $max) {
            if (mb_strlen($row[$column]) > $max) { $tooLong = $column . ' is longer than ' . $max . ' characters'; break; }
        }
        if ($tooLong !== '') { $addProblem($rowNumber, $tooLong); continue; }

        $birth = DateTime::createFromFormat('!Y-m-d', str_replace('/', '-', $row['birthdate']));
        $birthErrors = DateTime::getLastErrors();
        if (!$birth || ($birthErrors && ($birthErrors['warning_count'] > 0 || $birthErrors['error_count'] > 0))) {
            $addProblem($rowNumber, 'birthdate "' . $row['birthdate'] . '" must be YYYY-MM-DD (for example 1990-01-31)');
            continue;
        }
        if ($birth > new DateTime('today') || (int)$birth->format('Y') < 1900) {
            $addProblem($rowNumber, 'birthdate "' . $row['birthdate'] . '" is not a valid date');
            continue;
        }
        $row['birthdate'] = $birth->format('Y-m-d');

        $sexKey = strtolower($row['sex']);
        if (!isset($sexes[$sexKey])) { $addProblem($rowNumber, 'sex must be Male or Female'); continue; }
        $row['sex'] = $sexes[$sexKey];

        $statusKey = strtolower($row['civil_status']);
        if ($statusKey === '') {
            $row['civil_status'] = 'Single';
        } elseif (isset($statuses[$statusKey])) {
            $row['civil_status'] = $statuses[$statusKey];
        } else {
            $addProblem($rowNumber, 'civil_status must be Single, Married, Widowed or Separated');
            continue;
        }
        $valid[] = $row;
    }
    fclose($stream);

    if (!$valid) {
        $result['error'] = $result['invalid'] > 0
            ? 'No rows could be imported. ' . implode(' ', array_slice($problems, 0, 3))
            : 'No resident rows were found below the header row.';
        $result['problems'] = $problems;
        return $result;
    }

    $keyOf = static function (string $last, string $first, string $birth): string {
        return mb_strtolower($last . '|' . $first . '|' . $birth);
    };
    $known = [];
    foreach ($pdo->query('SELECT id, last_name, first_name, birthdate FROM residents') as $existing) {
        $known[$keyOf((string)$existing['last_name'], (string)$existing['first_name'], (string)$existing['birthdate'])] = (int)$existing['id'];
    }

    $insert = $pdo->prepare(
        'INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $update = $pdo->prepare(
        'UPDATE residents SET middle_name = ?, suffix = ?, sex = ?, civil_status = ?, purok = ?, address = ?, contact = ? WHERE id = ?'
    );

    $pdo->beginTransaction();
    try {
        foreach ($valid as $row) {
            $key = $keyOf($row['last_name'], $row['first_name'], $row['birthdate']);
            if (isset($known[$key])) {
                if ($updateExisting) {
                    $update->execute([
                        $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['sex'], $row['civil_status'],
                        $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, $known[$key],
                    ]);
                    $result['updated']++;
                } else {
                    $result['existing']++;
                }
                continue;
            }
            $insert->execute([
                $row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null,
                $row['birthdate'], $row['sex'], $row['civil_status'], $row['purok'],
                $row['address'] ?: null, $row['contact'] ?: null, now(),
            ]);
            $known[$key] = (int)$pdo->lastInsertId();
            $result['added']++;
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
    $result['problems'] = $problems;
    return $result;
}