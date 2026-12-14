<?php
const RESIDENT_IMPORT_MAX_BYTES = 2 * 1024 * 1024;
const RESIDENT_IMPORT_NOT_TEMPLATE = 'This file is not a BrgyTrace resident template (.csv). Download the blank template and use its columns.';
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

/**
 * Reads a resident CSV and sorts every row, without saving anything (Section 5.7.1, step 1):
 *   error    - missing required field, bad date, bad sex or civil status
 *   same     - same last name, first name and birthdate as a saved resident: empty fields are filled, differing fields are listed
 *   possible - same birthdate and a near name: the secretary chooses Merge or Keep both
 *   new      - no match: added as a new resident
 * Returns ['error' => '', 'rows' => [...], 'counts' => [...]]; each row has 'line', 'status', 'row', 'message', 'resident', 'fill', 'differs'.
 */
function residents_import_preview(PDO $pdo, string $path): array {
    $result = ['error' => '', 'rows' => [], 'counts' => ['error' => 0, 'same' => 0, 'possible' => 0, 'new' => 0]];

    $content = file_get_contents($path);
    if ($content === false || trim($content) === '') {
        $result['error'] = 'The CSV file is empty.';
        $result['not_template'] = true;
        return $result;
    }
    if (substr($content, 0, 2) === 'PK' || strpos($content, "\0") !== false) {
        $result['error'] = 'This looks like an Excel file, not a CSV. In Excel use File → Save As → CSV UTF-8 (Comma delimited), then upload that file.';
        $result['not_template'] = true;
        return $result;
    }
    $converted = false;
    if (!preg_match('//u', $content)) {
        // Not UTF-8: read it as Windows-1252 (Excel's plain "CSV"), which keeps ñ.
        if (function_exists('mb_convert_encoding')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        } elseif (function_exists('iconv')) {
            $content = (string)iconv('Windows-1252', 'UTF-8//IGNORE', $content);
        } else {
            $result['error'] = 'The CSV is not UTF-8. Save it from Excel as CSV UTF-8 and try again.';
            return $result;
        }
        $converted = true;
    }
    $result['converted'] = $converted;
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
        $result['not_template'] = true;
        return $result;
    }
    $columnIndex = [];
    foreach ($header as $index => $name) {
        $key = residents_import_header_key((string)$name);
        if ($key !== '' && !isset($columnIndex[$key])) { $columnIndex[$key] = $index; }
    }
    $required = ['last_name', 'first_name', 'birthdate', 'sex', 'civil_status', 'purok'];
    $missing = array_values(array_diff($required, array_keys($columnIndex)));
    if ($missing) {
        fclose($stream);
        $result['error'] = 'Missing column(s): ' . implode(', ', $missing) . '. Use "Download CSV template" for the correct headings.';
        $result['not_template'] = true;
        return $result;
    }

    $limits = ['last_name' => 60, 'first_name' => 60, 'middle_name' => 60, 'suffix' => 10, 'purok' => 40, 'address' => 150, 'contact' => 30];
    $statuses = ['single' => 'Single', 'married' => 'Married', 'widowed' => 'Widowed', 'widow' => 'Widowed', 'widower' => 'Widowed', 'separated' => 'Separated'];
    $sexes = ['male' => 'Male', 'm' => 'Male', 'lalaki' => 'Male', 'female' => 'Female', 'f' => 'Female', 'babae' => 'Female'];

    $keyOf = static fn(string $last, string $first, string $birth): string => mb_strtolower(trim($last) . '|' . trim($first) . '|' . $birth);
    $known = [];
    $byBirth = [];
    foreach ($pdo->query('SELECT * FROM residents') as $existing) {
        $known[$keyOf((string)$existing['last_name'], (string)$existing['first_name'], (string)$existing['birthdate'])] = $existing;
        $byBirth[(string)$existing['birthdate']][] = $existing;
    }
    $fields = ['middle_name', 'suffix', 'sex', 'civil_status', 'purok', 'address', 'contact'];
    $inFile = [];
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
            $row[$column] = isset($columnIndex[$column], $cells[$columnIndex[$column]]) ? trim((string)$cells[$columnIndex[$column]]) : '';
        }
        $row['middle_name'] = name_part($row['middle_name']);   // "none", "N/A", "-" mean empty
        $row['suffix'] = name_part($row['suffix']);
        $item = ['line' => $rowNumber, 'status' => 'error', 'row' => $row, 'message' => '', 'resident' => null, 'fill' => [], 'differs' => []];

        $message = '';
        $missingFields = array_values(array_filter($required, static fn($f) => $row[$f] === ''));
        if ($missingFields) {
            $message = 'Missing ' . str_replace('_', ' ', implode(', ', $missingFields)) . '.';
        }
        if ($message === '') {
            foreach ($limits as $column => $max) {
                if (mb_strlen($row[$column]) > $max) { $message = ucfirst(str_replace('_', ' ', $column)) . ' is longer than ' . $max . ' characters.'; break; }
            }
        }
        if ($message === '') {
            $birth = residents_import_parse_date($row['birthdate']);
            if (!$birth || $birth > new DateTime('today') || (int)$birth->format('Y') < 1900) {
                $message = 'Birthdate "' . $row['birthdate'] . '" is not a valid date. Use mm/dd/yyyy, for example 01/31/1990.';
            } else {
                $row['birthdate'] = $birth->format('Y-m-d');
            }
        }
        if ($message === '') {
            $sexKey = strtolower($row['sex']);
            $statusKey = strtolower($row['civil_status']);
            if (!isset($sexes[$sexKey])) {
                $message = 'Sex "' . $row['sex'] . '" must be Male or Female.';
            } elseif (!isset($statuses[$statusKey])) {
                $message = 'Civil status "' . $row['civil_status'] . '" must be Single, Married, Widowed or Separated.';
            } else {
                $row['sex'] = $sexes[$sexKey];
                $row['civil_status'] = $statuses[$statusKey];
            }
        }
        $key = $message === '' ? $keyOf($row['last_name'], $row['first_name'], $row['birthdate']) : '';
        if ($message === '' && isset($inFile[$key])) {
            $message = 'Same person as row ' . $inFile[$key] . ' of this file.';
        }
        $item['row'] = $row;
        if ($message !== '') {
            $item['message'] = $message;
            $result['rows'][] = $item;
            $result['counts']['error']++;
            continue;
        }
        $inFile[$key] = $rowNumber;

        if (isset($known[$key])) {
            $existing = $known[$key];
            foreach ($fields as $f) {
                $old = trim((string)($existing[$f] ?? ''));
                $newValue = trim((string)$row[$f]);
                if ($newValue === '' || $newValue === $old) { continue; }
                if ($old === '') { $item['fill'][$f] = $newValue; } else { $item['differs'][$f] = ['saved' => $old, 'file' => $newValue]; }
            }
            $item['status'] = 'same';
            $item['resident'] = ['id' => (int)$existing['id'], 'name' => full_name($existing), 'purok' => (string)$existing['purok']];
        } else {
            $near = null;
            foreach ($byBirth[$row['birthdate']] ?? [] as $candidate) {
                if (name_may_match($candidate, trim($row['first_name'] . ' ' . $row['middle_name'] . ' ' . $row['last_name']))) {
                    $near = $candidate;
                    break;
                }
            }
            if ($near) {
                $item['status'] = 'possible';
                $item['resident'] = ['id' => (int)$near['id'], 'name' => full_name($near), 'purok' => (string)$near['purok']];
            } else {
                $item['status'] = 'new';
            }
        }
        $result['counts'][$item['status']]++;
        $result['rows'][] = $item;
    }
    fclose($stream);
    if (!$result['rows']) {
        $result['error'] = 'No resident rows were found below the header row.';
        $result['not_template'] = true;
    }
    return $result;
}

/**
 * Saves a previewed file after the secretary confirms. $choices:
 *   'diff'  => [line => [field => 'file'|'keep']]  for a same person whose fields differ (default keep)
 *   'match' => [line => 'merge'|'keep_both']        for every possible match (required)
 * Rows with errors are skipped. Returns the counts, or ['error' => ...] when a choice is missing.
 */
function residents_import_apply(PDO $pdo, array $preview, array $choices, string $source): array {
    $done = ['added' => 0, 'filled' => 0, 'unchanged' => 0, 'merged' => 0, 'kept_both' => 0, 'skipped' => 0, 'error' => ''];
    foreach ($preview['rows'] as $item) {
        if ($item['status'] === 'possible' && !in_array($choices['match'][$item['line']] ?? '', ['merge', 'keep_both'], true)) {
            $done['error'] = 'Choose Merge or Keep both for row ' . $item['line'] . ' (' . $item['row']['first_name'] . ' ' . $item['row']['last_name'] . ').';
            return $done;
        }
    }
    $insert = $pdo->prepare(
        'INSERT INTO residents (last_name, first_name, middle_name, suffix, birthdate, sex, civil_status, purok, address, contact, source, last_synced_at, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $allowed = ['middle_name', 'suffix', 'sex', 'civil_status', 'purok', 'address', 'contact'];
    $pdo->beginTransaction();
    try {
        foreach ($preview['rows'] as $item) {
            $row = $item['row'];
            $line = $item['line'];
            if ($item['status'] === 'error') { $done['skipped']++; continue; }
            if ($item['status'] === 'new' || ($item['status'] === 'possible' && $choices['match'][$line] === 'keep_both')) {
                $insert->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null,
                    $row['birthdate'], $row['sex'], $row['civil_status'], $row['purok'], $row['address'] ?: null, $row['contact'] ?: null,
                    $source, now(), now()]);
                $item['status'] === 'new' ? $done['added']++ : $done['kept_both']++;
                continue;
            }
            $residentId = (int)$item['resident']['id'];
            if ($item['status'] === 'possible') {
                // Merge: the saved resident takes the file's spelling and details; empty file values keep what was saved.
                $pdo->prepare('UPDATE residents SET last_name = ?, first_name = ?, middle_name = COALESCE(?, middle_name), suffix = COALESCE(?, suffix),
                               sex = ?, civil_status = ?, purok = ?, address = COALESCE(?, address), contact = COALESCE(?, contact), last_synced_at = ? WHERE id = ?')
                    ->execute([$row['last_name'], $row['first_name'], $row['middle_name'] ?: null, $row['suffix'] ?: null, $row['sex'], $row['civil_status'],
                               $row['purok'], $row['address'] ?: null, $row['contact'] ?: null, now(), $residentId]);
                $done['merged']++;
                continue;
            }
            // Same person: fill empty fields, and take the file's value where the secretary chose it.
            $sets = $item['fill'];
            foreach ($item['differs'] as $f => $pair) {
                if (($choices['diff'][$line][$f] ?? 'keep') === 'file') { $sets[$f] = $pair['file']; }
            }
            $sets = array_intersect_key($sets, array_flip($allowed));
            $sql = 'UPDATE residents SET last_synced_at = ?' . implode('', array_map(static fn($f) => ", $f = ?", array_keys($sets))) . ' WHERE id = ?';
            $pdo->prepare($sql)->execute([now(), ...array_values($sets), $residentId]);
            $sets ? $done['filled']++ : $done['unchanged']++;
        }
        save_app_setting($pdo, 'dilg_last_import_at', now());
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $ex;
    }
    return $done;
}

/** Private folder for an uploaded CSV between the preview and the Confirm (outside the web folder). */
function residents_import_temp_path(string $token): string {
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'brgytrace-import-' . preg_replace('/[^a-f0-9]/', '', $token) . '.csv';
}

/** CSV in the resident template columns, for residents first registered in BrgyTrace (export for BIMS). */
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
