<?php
const RESIDENT_IMPORT_MAX_BYTES = 5 * 1024 * 1024;
const RESIDENT_IMPORT_MAX_ROWS  = 20000;

function residents_import_columns(): array {
    return ['last_name', 'first_name', 'middle_name', 'suffix', 'birthdate', 'sex', 'civil_status', 'purok', 'address', 'contact'];
}

function residents_import_template_csv(): string {
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, residents_import_columns(), ',', '"', '');
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return "\xEF\xBB\xBF" . $csv;
}

/** Birthdate from the CSV: mm/dd/yyyy (the template), or yyyy-mm-dd from older files. Null when it is not a real date. */
function residents_import_parse_date(string $value): ?DateTime {
    $value = trim($value);
    if (preg_match('#\A(\d{1,2})/(\d{1,2})/(\d{4})\z#', $value, $m)) {
        [$mo, $d, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('#\A(\d{4})[-/](\d{1,2})[-/](\d{1,2})\z#', $value, $m)) {
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } else {
        return null;
    }
    if (!checkdate($mo, $d, $y)) { return null; }
    return new DateTime(sprintf('%04d-%02d-%02d', $y, $mo, $d));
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
    $result = ['error' => '', 'added' => 0, 'updated' => 0, 'existing' => 0, 'possible' => 0, 'invalid' => 0, 'problems' => []];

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
    $missing = array_values(array_diff(['last_name', 'first_name', 'birthdate', 'sex', 'civil_status', 'purok'], array_keys($columnIndex)));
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
        foreach (['last_name', 'first_name', 'birthdate', 'sex', 'civil_status', 'purok'] as $required) {
            if ($row[$required] === '') { $missingFields[] = $required; }
        }
        if ($missingFields) { $addProblem($rowNumber, 'missing ' . implode(', ', $missingFields)); continue; }

        $tooLong = '';
        foreach ($limits as $column => $max) {
            if (mb_strlen($row[$column]) > $max) { $tooLong = $column . ' is longer than ' . $max . ' characters'; break; }
        }
        if ($tooLong !== '') { $addProblem($rowNumber, $tooLong); continue; }

        $birth = residents_import_parse_date($row['birthdate']);
        if (!$birth) {
            $addProblem($rowNumber, 'birthdate "' . $row['birthdate'] . '" must be mm/dd/yyyy (for example 01/31/1990)');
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
        if (isset($statuses[$statusKey])) {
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

    // Match-and-merge rules for the BIMS export (Table 19 of the paper):
    //  1. same last name, first name and birthdate  -> same person: empty fields are filled, differing fields go to review
    //  2. same birthdate and a near match of the name -> possible match: the secretary merges or keeps both
    //  3. no match                                   -> added with source = BIMS (or Excel import when the barangay has no BIMS)
    //  4. residents registered in BrgyTrace that are not in the export stay, and are included in the next export
    $keyOf = static function (string $last, string $first, string $birth): string {
        return mb_strtolower($last . '|' . $first . '|' . $birth);
    };
    $known = [];
    $byBirth = [];
    foreach ($pdo->query('SELECT * FROM residents') as $existing) {
        $known[$keyOf((string)$existing['last_name'], (string)$existing['first_name'], (string)$existing['birthdate'])] = $existing;
        $byBirth[(string)$existing['birthdate']][] = $existing;
    }
    $fields = ['middle_name', 'suffix', 'sex', 'civil_status', 'purok', 'address', 'contact'];
    $review = json_decode(app_setting($pdo, 'dilg_review', '[]'), true) ?: [];

    $insert = $pdo->prepare(
        "INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, last_synced_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $source = resident_uses_bims($pdo) ? 'DILG' : 'Import';
    $synced = $pdo->prepare('UPDATE residents SET last_synced_at = ? WHERE id = ?');

    $pdo->beginTransaction();
    try {
        foreach ($valid as $row) {
            $key = $keyOf($row['last_name'], $row['first_name'], $row['birthdate']);
            if (isset($known[$key])) {
                $existing = $known[$key];
                $fill = [];
                $differs = [];
                foreach ($fields as $f) {
                    $old = trim((string)($existing[$f] ?? ''));
                    $newValue = trim((string)$row[$f]);
                    if ($newValue === '' || $newValue === $old) { continue; }
                    if ($old === '') { $fill[$f] = $newValue; } else { $differs[$f] = ['brgytrace' => $old, 'dilg' => $newValue]; }
                }
                if ($fill && $updateExisting) {
                    $sets = implode(', ', array_map(static fn($f) => "$f = ?", array_keys($fill)));
                    $pdo->prepare("UPDATE residents SET $sets WHERE id = ?")->execute([...array_values($fill), (int)$existing['id']]);
                }
                if ($differs && $updateExisting) {
                    $review[] = ['kind' => 'differs', 'resident_id' => (int)$existing['id'], 'name' => full_name($existing), 'fields' => $differs];
                }
                $synced->execute([now(), (int)$existing['id']]);
                $fill || $differs ? $result['updated']++ : $result['existing']++;
                continue;
            }
            $near = null;
            foreach ($byBirth[$row['birthdate']] ?? [] as $candidate) {
                if (function_exists('name_may_match') && name_may_match($candidate, trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']))) {
                    $near = $candidate;
                    break;
                }
            }
            if ($near && $updateExisting) {
                $review[] = ['kind' => 'possible', 'resident_id' => (int)$near['id'], 'name' => full_name($near), 'row' => $row];
                $result['possible'] = ($result['possible'] ?? 0) + 1;
                continue;
            }
            $insert->execute([
                $row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null,
                $row['birthdate'], $row['sex'], $row['civil_status'], $row['purok'],
                $row['address'] ?: null, $row['contact'] ?: null, $source, now(), now(),
            ]);
            $row['id'] = (int)$pdo->lastInsertId();
            $known[$key] = $row;
            $byBirth[$row['birthdate']][] = $row;
            $result['added']++;
        }
        save_app_setting($pdo, 'dilg_review', json_encode(array_slice($review, -500)));
        save_app_setting($pdo, 'dilg_last_import_at', now());
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
    $result['problems'] = $problems;
    return $result;
}

/** CSV in the same columns as the BIMS export, for residents first registered in BrgyTrace. */
function residents_export_csv(array $rows): string {
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, residents_import_columns(), ',', '"', '');
    foreach ($rows as $r) {
        $line = [];
        foreach (residents_import_columns() as $column) {
            $value = (string)($r[$column] ?? '');
            if ($column === 'birthdate' && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $m)) {
                $value = $m[2] . '/' . $m[3] . '/' . $m[1];   // mm/dd/yyyy, as in the template
            }
            // keep spreadsheet programs from treating a value as a formula
            $line[] = preg_match('/\A[=+\-@]/', $value) ? "'" . $value : $value;
        }
        fputcsv($handle, $line, ',', '"', '');
    }
    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);
    return "\xEF\xBB\xBF" . $csv;
}
