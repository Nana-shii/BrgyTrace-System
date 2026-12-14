<?php
// Barangay rules used by several pages: fee table, blotter stages and matching,
// control numbers, payments and certificate text.

/* ------------------------------------------------------------------
   Fee table (from the barangay's revenue ordinance, set in Settings)
------------------------------------------------------------------- */

/**
 * Fee table: the built-in types (CERT_TYPE_DEFAULTS) plus the types the administrator added in
 * Settings. Each row: regular, pending, enabled, conduct, custom (true for a type added in Settings).
 */
function cert_fee_table(PDO $pdo): array {
    static $cache = [];
    $raw = app_setting($pdo, 'fee_table', '');
    if (isset($cache[$raw])) { return $cache[$raw]; }
    $table = [];
    foreach (CERT_TYPE_DEFAULTS as $type => $row) { $table[$type] = $row + ['custom' => false]; }
    $saved = json_decode($raw, true);
    if (is_array($saved)) {
        foreach ($saved as $type => $row) {
            if (!is_array($row) || !is_string($type) || trim($type) === '') {
                continue;
            }
            if (!isset($table[$type])) {
                if (empty($row['custom'])) { continue; }
                $table[$type] = ['regular' => 0.0, 'pending' => 0.0, 'enabled' => true, 'conduct' => false, 'custom' => true];
            }
            foreach (['regular', 'pending'] as $k) {
                if (isset($row[$k]) && is_numeric($row[$k]) && $row[$k] >= 0) {
                    $table[$type][$k] = (float)$row[$k];
                }
            }
            foreach (['enabled', 'conduct'] as $k) {
                if (isset($row[$k])) {
                    $table[$type][$k] = (bool)$row[$k];
                }
            }
        }
    }
    return $cache[$raw] = $table;
}

/** Every certificate type name: the fee table plus names found on older certificates and templates. */
function cert_type_names(PDO $pdo): array {
    $names = array_keys(cert_fee_table($pdo));
    foreach ($pdo->query("SELECT DISTINCT cert_type FROM certificates WHERE cert_type <> ''
                          UNION SELECT DISTINCT cert_type FROM certificate_templates") as $row) {
        if (!in_array($row['cert_type'], $names, true)) { $names[] = $row['cert_type']; }
    }
    return $names;
}

/** Same name ignoring capital letters and extra spaces, to stop near-duplicate types. */
function cert_type_key(string $name): string {
    return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $name)));
}

/** How many certificates and templates use a type (a used type cannot be removed). */
function cert_type_usage(PDO $pdo, string $type): int {
    $st = $pdo->prepare('SELECT (SELECT COUNT(*) FROM certificates WHERE cert_type = ?) + (SELECT COUNT(*) FROM certificate_templates WHERE cert_type = ?)');
    $st->execute([$type, $type]);
    return (int)$st->fetchColumn();
}

/**
 * Choices for a certificate-type filter: the types offered in Settings, then (apart) any type
 * no longer offered that still has certificates on record, so old records can still be found.
 */
function cert_type_filter_options(PDO $pdo): array {
    $offered = array_keys(cert_enabled_types($pdo));
    $old = [];
    foreach ($pdo->query("SELECT DISTINCT cert_type FROM certificates WHERE cert_type <> '' ORDER BY cert_type") as $row) {
        if (!in_array($row['cert_type'], $offered, true)) { $old[] = $row['cert_type']; }
    }
    return ['offered' => $offered, 'old' => $old];
}

/** <option> list for a certificate-type filter, with "All types" first. */
function cert_type_filter_select_options(PDO $pdo, string $selected): string {
    $o = cert_type_filter_options($pdo);
    $html = '<option value="">All types</option>';
    foreach ($o['offered'] as $t) {
        $html .= '<option value="' . e($t) . '"' . ($selected === $t ? ' selected' : '') . '>' . e($t) . '</option>';
    }
    if ($o['old']) {
        $html .= '<optgroup label="No longer offered">';
        foreach ($o['old'] as $t) {
            $html .= '<option value="' . e($t) . '"' . ($selected === $t ? ' selected' : '') . '>' . e($t) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

/** Where the resident list comes from (Settings, Resident list): 'bims' or 'own' (an Excel list or RBI kept in BrgyTrace). */
function resident_source_mode(PDO $pdo): string {
    return app_setting($pdo, 'resident_source', 'own') === 'bims' ? 'bims' : 'own';
}

function resident_uses_bims(PDO $pdo): bool {
    return resident_source_mode($pdo) === 'bims';
}

/** How often the resident template is uploaded again, in days. */
function bims_sync_days(PDO $pdo): int {
    return max(1, min(730, (int)app_setting($pdo, 'dilg_sync_days', '180')));
}

function resident_source_label(string $source): string {
    return ['DILG' => 'BIMS', 'Import' => 'Excel import', 'BrgyTrace' => 'Registered here'][$source] ?? $source;
}

/** Types that can be chosen when issuing, with their fee rows. */
function cert_enabled_types(PDO $pdo): array {
    return array_filter(cert_fee_table($pdo), static fn(array $row): bool => $row['enabled']);
}

function cert_fee_for(PDO $pdo, string $type, bool $hasPendingCase): float {
    $table = cert_fee_table($pdo);
    if (!isset($table[$type])) {
        return 0.0;
    }
    return (float)($hasPendingCase ? $table[$type]['pending'] : $table[$type]['regular']);
}

function fee_ordinance_label(PDO $pdo): string {
    $label = trim(app_setting($pdo, 'fee_ordinance', ''));
    return $label === '' ? 'Revenue ordinance not yet entered in Settings' : $label;
}

/* ------------------------------------------------------------------
   Blotter: Katarungang Pambarangay stages
------------------------------------------------------------------- */

const BLOTTER_STAGES = ['Filed', 'Under Mediation', 'Under Conciliation', 'Under Arbitration', 'Settled', 'Dismissed', 'CFA Issued'];
const BLOTTER_OPEN_STAGES = ['Filed', 'Under Mediation', 'Under Conciliation', 'Under Arbitration'];

/** The short status kept in blotters.status for lists and reports. */
function blotter_status_for_stage(string $stage): string {
    if (in_array($stage, BLOTTER_OPEN_STAGES, true)) {
        return 'Pending';
    }
    return $stage === 'Settled' ? 'Settled' : ($stage === 'Dismissed' ? 'Dismissed' : 'Closed');
}

function blotter_stage_label(string $stage): string {
    return $stage === 'CFA Issued' ? 'Certificate to File Action issued' : $stage;
}

function blotter_case_no($id): string {
    return 'BL-' . str_pad((string)$id, 4, '0', STR_PAD_LEFT);
}

/* ------------------------------------------------------------------
   Name matching (finds respondents written with a different spelling)
------------------------------------------------------------------- */

function name_tokens(string $name): array {
    $name = strtolower(trim($name));
    if (function_exists('iconv')) {
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $name);
        if (is_string($ascii) && $ascii !== '') {
            $name = $ascii;
        }
    }
    $name = str_replace(['ñ', 'Ñ'], 'n', $name);
    $name = preg_replace('/[^a-z\s]/', ' ', $name);
    $raw = preg_split('/\s+/', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
    // Join surname particles: "de la cruz" -> "delacruz", "dela cruz" -> "delacruz"
    $particles = ['de', 'del', 'dela', 'delos', 'de los', 'la', 'las', 'los', 'san', 'santa', 'sta', 'sto', 'santo', 'van', 'von', 'di', 'da'];
    $tokens = [];
    $carry = '';
    foreach ($raw as $t) {
        if (in_array($t, ['jr', 'sr', 'ii', 'iii', 'iv'], true)) {
            continue;
        }
        if (in_array($t, $particles, true)) {
            $carry .= $t;
            continue;
        }
        $tokens[] = $carry . $t;
        $carry = '';
    }
    if ($carry !== '') {
        $tokens[] = $carry;
    }
    return $tokens;
}

function name_token_similar(string $a, string $b, int $maxDistance): bool {
    if ($a === '' || $b === '') {
        return false;
    }
    if ($a === $b) {
        return true;
    }
    if (strlen($a) === 1 || strlen($b) === 1) {
        return $a[0] === $b[0];   // an initial matches a name with that first letter
    }
    if (levenshtein($a, $b) <= $maxDistance) {
        return true;
    }
    return metaphone($a) === metaphone($b) && levenshtein($a, $b) <= $maxDistance + 1;
}

/**
 * True if the free-text name of a blotter party may refer to this resident:
 * the surname matches closely and the first name, or its initial, appears.
 */
function name_may_match(array $resident, string $partyName): bool {
    $party = name_tokens($partyName);
    $lastTokens = name_tokens((string)$resident['last_name']);
    $last = implode('', $lastTokens);
    $firstTokens = name_tokens((string)$resident['first_name']);
    if ($last === '' || !$firstTokens || !$party) {
        return false;
    }
    $lastIndex = null;
    $n = count($party);
    for ($i = 0; $i < $n && $lastIndex === null; $i++) {
        foreach ([$party[$i], $i + 1 < $n ? $party[$i] . $party[$i + 1] : null] as $j => $candidate) {
            if ($candidate !== null && name_token_similar($candidate, $last, strlen($last) > 5 ? 2 : 1) && strlen($candidate) > 1) {
                $lastIndex = [$i, $j === 1 ? $i + 1 : $i];
                break;
            }
        }
    }
    if ($lastIndex === null) {
        return false;
    }
    foreach ($party as $k => $token) {
        if ($k >= $lastIndex[0] && $k <= $lastIndex[1]) {
            continue;
        }
        foreach ($firstTokens as $first) {
            if (name_token_similar($token, $first, strlen($first) > 4 ? 2 : 1)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Open cases that involve the resident.
 *  'linked'   = the resident is linked to a party of an open case (certain)
 *  'possible' = an open-case party written by name only looks like the resident (secretary confirms)
 */
/** Resident as shown in pick lists: "Payan, Reynch J. Jr. · Purok 1 · born 05/14/2003". */
function resident_pick_label(array $r): string {
    $middle = name_part($r['middle_name'] ?? '');
    $suffix = name_part($r['suffix'] ?? '');
    $name = $r['last_name'] . ', ' . $r['first_name'] . ($middle !== '' ? ' ' . mb_substr($middle, 0, 1) . '.' : '') . ($suffix !== '' ? ' ' . $suffix : '');
    $born = !empty($r['birthdate']) ? ' · born ' . date('m/d/Y', strtotime($r['birthdate'])) : '';
    return $name . ' · ' . $r['purok'] . $born;
}

/** Ids of residents who share their first and last name with another resident. */
function residents_same_name_ids(array $residents): array {
    $groups = [];
    foreach ($residents as $r) {
        $key = mb_strtolower(trim((string)$r['first_name'])) . '|' . mb_strtolower(trim((string)$r['last_name']));
        $groups[$key][] = (int)$r['id'];
    }
    $ids = [];
    foreach ($groups as $members) {
        if (count($members) > 1) { foreach ($members as $id) { $ids[$id] = true; } }
    }
    return $ids;
}

function blotter_open_matches(PDO $pdo, array $resident): array {
    $openList = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
    $linked = $pdo->prepare(
        "SELECT p.id AS party_id, p.party_role, p.party_name, p.party_address, p.missed_summon, b.id, b.incident_date, b.summary, b.stage
         FROM blotter_parties p JOIN blotters b ON b.id = p.blotter_id
         WHERE p.resident_id = ? AND b.stage IN ($openList)
         ORDER BY b.incident_date DESC, b.id DESC"
    );
    $linked->execute([(int)$resident['id']]);
    $possible = [];
    foreach (blotter_open_unlinked_parties($pdo) as $party) {
        if (name_may_match($resident, $party['party_name'])) {
            $possible[] = $party;
        }
    }
    return ['linked' => $linked->fetchAll(), 'possible' => $possible];
}

function blotter_open_unlinked_parties(PDO $pdo): array {
    static $cache = null;
    if ($cache === null) {
        $openList = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
        $cache = $pdo->query(
            "SELECT p.id AS party_id, p.party_role, p.party_name, p.party_address, p.missed_summon, b.id, b.incident_date, b.summary, b.stage
             FROM blotter_parties p JOIN blotters b ON b.id = p.blotter_id
             WHERE p.resident_id IS NULL AND b.stage IN ($openList)
             ORDER BY b.incident_date DESC, b.id DESC"
        )->fetchAll();
    }
    return $cache;
}

/** Number of open cases in which the resident is a linked party. */
function resident_open_case_count(PDO $pdo, int $residentId): int {
    $openList = "'" . implode("','", BLOTTER_OPEN_STAGES) . "'";
    $st = $pdo->prepare("SELECT COUNT(DISTINCT b.id) FROM blotter_parties p JOIN blotters b ON b.id = p.blotter_id
                         WHERE p.resident_id = ? AND b.stage IN ($openList)");
    $st->execute([$residentId]);
    return (int)$st->fetchColumn();
}

/* ------------------------------------------------------------------
   Control numbers
------------------------------------------------------------------- */

function control_prefix(PDO $pdo): string {
    $prefix = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', app_setting($pdo, 'control_prefix', 'TWL')));
    return $prefix === '' ? 'TWL' : substr($prefix, 0, 8);
}

/**
 * Named database lock, so two computers saving at the same moment take turns (Section 5.7.4).
 * Released by app_unlock(), or by MySQL when the request ends.
 */
function app_lock(PDO $pdo, string $name, int $waitSeconds = 15): void {
    $st = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $st->execute(['brgytrace_' . $name, $waitSeconds]);
    if ((int)$st->fetchColumn() !== 1) {
        throw new RuntimeException('Another computer is saving at the same moment. Wait a few seconds and try again.');
    }
}
function app_unlock(PDO $pdo, string $name): void {
    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(['brgytrace_' . $name]);
}

/** Gives the certificate its control number (once). Format: PREFIX-YYYY-NNNNNN. */
function cert_assign_control_no(PDO $pdo, int $certificateId): string {
    $current = $pdo->prepare('SELECT control_no FROM certificates WHERE id = ?');
    $current->execute([$certificateId]);
    $existing = (string)($current->fetchColumn() ?: '');
    if ($existing !== '') {
        return $existing;
    }
    $base = control_prefix($pdo) . '-' . date('Y') . '-';
    // Callers take app_lock($pdo, 'receipt') before their transaction, so numbers are given one at a time
    // across all computers; the unique index on control_no is the last guard.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $st = $pdo->prepare('SELECT MAX(CAST(SUBSTRING(control_no, ?) AS UNSIGNED)) FROM certificates WHERE control_no LIKE ?');
        $st->execute([strlen($base) + 1, $base . '%']);
        $next = (int)$st->fetchColumn() + 1;
        $controlNo = $base . str_pad((string)$next, 6, '0', STR_PAD_LEFT);
        try {
            $pdo->prepare('UPDATE certificates SET control_no = ? WHERE id = ? AND control_no IS NULL')->execute([$controlNo, $certificateId]);
            return $controlNo;
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
        }
    }
    throw new RuntimeException('Could not assign a control number. Try again.');
}

/** Number shown on lists: the control number, or the old reference number for older records. */
function cert_number(array $c): string {
    return !empty($c['control_no']) ? (string)$c['control_no'] : ref_no($c['cid'] ?? $c['id']);
}

/* ------------------------------------------------------------------
   Certificate text
------------------------------------------------------------------- */

/** Fields that BrgyTrace fills from the records; they are locked in the editor. */
const CERT_LOCKED_FIELDS = [
    'resident_name', 'resident_first_name', 'resident_middle_name', 'resident_last_name', 'resident_suffix',
    'resident_age', 'sex', 'civil_status', 'purok', 'address', 'certificate_type', 'purpose',
    'reference_number', 'control_number', 'issue_date', 'fee', 'receipt_type', 'receipt_number', 'receipt_date',
    'signer_name', 'signer_position',
];

/** Locked fields in certificate HTML, as [field, text] pairs in document order. */
function cert_locked_values(string $html): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $out = [];
    foreach ((new DOMXPath($doc))->query('//span[@data-field]') as $span) {
        $out[] = [$span->getAttribute('data-field'), trim((string)preg_replace('/\s+/u', ' ', $span->textContent))];
    }
    return $out;
}

/**
 * Checks the locked fields of an edited certificate against the certificate generated from the records.
 * Returns '' when every locked field is unchanged and visible, or a short description for the audit log.
 * A field counts as changed when its text, its attributes or its content differ, or when it or a box around it
 * is hidden (hidden attribute, display:none, tiny or white text, no-print, and the like), so a hidden copy of
 * the right name cannot sit next to a typed one.
 */
function cert_locked_problem(string $final, string $generated): string {
    $load = static function (string $html): DOMXPath {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="cert-root">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        return new DOMXPath($doc);
    };
    $attrs = static function (DOMElement $el): array {
        $out = [];
        foreach ($el->attributes as $a) {
            $out[strtolower($a->name)] = trim((string)preg_replace('/\s+/', ' ', $a->value));
        }
        ksort($out);
        return $out;
    };
    $hidden = static function (DOMElement $el): string {
        $tag = strtolower($el->tagName);
        if (in_array($tag, ['template', 'noscript', 'del', 's', 'strike', 'title', 'head'], true)) {
            return 'inside <' . $tag . '>';
        }
        if ($el->hasAttribute('hidden') || strtolower($el->getAttribute('aria-hidden')) === 'true') {
            return 'hidden attribute';
        }
        $classes = preg_split('/\s+/', strtolower($el->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
        if (array_intersect($classes, ['d-none', 'hidden', 'invisible', 'visually-hidden', 'sr-only', 'no-print', 'd-print-none'])) {
            return 'hidden by class';
        }
        $style = strtolower((string)preg_replace('/\s+/', '', $el->getAttribute('style')));
        if ($style === '') {
            return '';
        }
        if (preg_match('/(^|;)(display:none|visibility:(hidden|collapse)|content-visibility:hidden)/', $style)
            || preg_match('/(^|;)opacity:(0(\.[0-2]\d*)?|\.[0-2]\d*)(;|$|!)/', $style)
            || preg_match('/(^|;)color:(#fff\b|#ffffff\b|white\b|transparent\b|rgba?\(255,255,255(,1)?\)|rgba\([^)]*,0(\.0*)?\))/', $style)
            || preg_match('/(^|;)(clip|clip-path):/', $style)
            || preg_match('/(^|;)(width|height|max-width|max-height):0(px|pt|em|%)?(;|$|!)/', $style)
            || preg_match('/(^|;)(left|top|margin-left|margin-top):-\d{4,}/', $style)) {
            return 'hidden by style';
        }
        if (preg_match('/(^|;)font-size:([\d.]+)(px|pt|em|rem|%)?/', $style, $m)) {
            $size = (float)$m[2];
            $unit = $m[3] ?? 'px';
            $min = ['px' => 6, 'pt' => 5, 'em' => 0.5, 'rem' => 0.5, '%' => 50][$unit !== '' ? $unit : 'px'];
            if ($size < $min) {
                return 'hidden by a tiny font';
            }
        }
        return '';
    };

    $genX = $load($generated);
    $finX = $load($final);
    $genSpans = iterator_to_array($genX->query('//span[@data-field]'));
    $finSpans = iterator_to_array($finX->query('//span[@data-field]'));
    if (count($genSpans) !== count($finSpans)) {
        return count($finSpans) < count($genSpans) ? 'a locked field was removed' : 'a locked field was added';
    }
    foreach ($genSpans as $i => $g) {
        $f = $finSpans[$i];
        $field = $g->getAttribute('data-field');
        $text = static fn(DOMElement $e): string => trim((string)preg_replace('/\s+/u', ' ', $e->textContent));
        if ($f->getAttribute('data-field') !== $field || $text($f) !== $text($g)) {
            return $field . ' changed to "' . mb_substr($text($f), 0, 80) . '"';
        }
        if ($attrs($f) !== $attrs($g)) {
            return $field . ': attributes changed';
        }
        foreach ($f->childNodes as $child) {
            if ($child->nodeType !== XML_TEXT_NODE) {
                return $field . ': markup put inside the field';
            }
        }
        $chain = static function (DOMElement $span) use ($hidden): string {
            for ($el = $span; $el instanceof DOMElement && $el->getAttribute('id') !== 'cert-root'; $el = $el->parentNode) {
                $why = $hidden($el);
                if ($why !== '') {
                    return $why;
                }
            }
            return '';
        };
        $why = $chain($f);
        if ($why !== '' && $why !== $chain($g)) {   // hidden now, but not in the certificate as generated
            return $field . ' ' . $why;
        }
    }
    return '';
}

/**
 * Checks the pictures of an edited certificate against the certificate generated from the template and Settings.
 * Every picture must be there once, with the same file and the same attributes (size, place, layer, opacity),
 * inside boxes with the same attributes (a box squeezed or cropped around a logo counts as a change), and no
 * picture may be added. Returns '' when all is the same, or a short description for the audit log.
 */
function cert_picture_problem(string $final, string $generated): string {
    $load = static function (string $html): DOMXPath {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="cert-root">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        return new DOMXPath($doc);
    };
    $attrs = static function (DOMElement $el): array {
        $out = [];
        foreach ($el->attributes as $a) {
            $value = trim((string)preg_replace('/\s+/', ' ', $a->value));
            if (strtolower($a->name) === 'style') {
                $value = rtrim(strtolower((string)preg_replace('/\s+/', '', $value)), ';');
            }
            $out[strtolower($a->name)] = $value;
        }
        ksort($out);
        return $out;
    };
    // The picture and the boxes around it, up to the page: tag and attributes of each.
    $chain = static function (DOMElement $img) use ($attrs): array {
        $out = [];
        for ($el = $img; $el instanceof DOMElement && $el->getAttribute('id') !== 'cert-root'; $el = $el->parentNode) {
            $out[] = [strtolower($el->tagName), $attrs($el)];
        }
        return $out;
    };
    $gen = $load($generated);
    $fin = $load($final);
    $genImgs = iterator_to_array($gen->query('//img | //picture | //svg | //canvas | //object | //video'));
    $finImgs = iterator_to_array($fin->query('//img | //picture | //svg | //canvas | //object | //video'));
    if (count($finImgs) > count($genImgs)) {
        return 'a picture was added';
    }
    if (count($finImgs) < count($genImgs)) {
        return 'a picture was removed';
    }
    foreach ($genImgs as $i => $g) {
        $f = $finImgs[$i];
        $name = $g->getAttribute('data-pic') ?: ('picture ' . ($i + 1));
        if ($f->getAttribute('data-pic') !== $g->getAttribute('data-pic')) {
            return $name . ' was replaced or moved';
        }
        if ($attrs($f) !== $attrs($g)) {
            $changed = array_keys(array_diff_assoc($attrs($f), $attrs($g)) + array_diff_assoc($attrs($g), $attrs($f)));
            return $name . ' changed (' . implode(', ', $changed) . ')';
        }
        if ($chain($f) !== $chain($g)) {
            return $name . ': the box around the picture was changed';
        }
    }
    return '';
}

/** Pictures from the template in certificate HTML, as [id, picture hash, size and place] in document order. */
function cert_locked_pictures(string $html): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $out = [];
    foreach ((new DOMXPath($doc))->query('//*[@data-pic]') as $picture) {
        $style = strtolower((string)preg_replace('/\s+/', '', $picture->getAttribute('style')));
        $out[] = [$picture->getAttribute('data-pic'), sha1($picture->getAttribute('src')), rtrim($style, ';')];
    }
    return $out;
}

/** Officials who may sign certificates (Settings), each ['name' => ..., 'position' => ...]. */
const DUTY_DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** Turns "Mon,Wed" into a clean list of duty days. */
function duty_days_parse(string $text): array {
    $days = [];
    foreach (explode(',', $text) as $d) {
        $d = ucfirst(strtolower(trim($d)));
        if (in_array($d, DUTY_DAYS, true) && !in_array($d, $days, true)) { $days[] = $d; }
    }
    return array_values(array_intersect(DUTY_DAYS, $days));
}

/** Officials who may sign: the Punong Barangay first, then the rows set in Settings ("Name | Position | Mon,Tue"). */
/** The secretary and the treasurer may not sign certificates (confirmed with the barangay). */
function signer_not_allowed(string $name, string $position, string $secretary = '', string $treasurer = ''): bool {
    if (preg_match('/secretary|treasurer|kalihim|ingat-?yaman/i', $position)) { return true; }
    $n = mb_strtolower(preg_replace('/\s+/', ' ', trim($name)));
    foreach ([$secretary, $treasurer] as $staff) {
        $staff = mb_strtolower(preg_replace('/\s+/', ' ', trim($staff)));
        if ($n !== '' && $staff !== '' && $n === $staff) { return true; }
    }
    return false;
}

function signing_officials(PDO $pdo): array {
    $list = [];
    $captain = trim(app_setting($pdo, 'barangay_punong_barangay', ''));
    if ($captain !== '') {
        $list[] = ['name' => $captain, 'position' => 'Punong Barangay',
            'days' => duty_days_parse(app_setting($pdo, 'punong_barangay_days', ''))];
    }
    foreach (preg_split('/\R/', app_setting($pdo, 'signing_officials', '')) as $line) {
        $parts = array_map('trim', explode('|', $line, 3));
        if ($parts[0] !== '' && !signer_not_allowed($parts[0], $parts[1] ?? '',
                app_setting($pdo, 'barangay_secretary', ''), app_setting($pdo, 'barangay_treasurer', ''))) {
            $list[] = ['name' => mb_substr($parts[0], 0, 100), 'position' => mb_substr($parts[1] ?? 'Barangay Kagawad', 0, 100),
                'days' => duty_days_parse($parts[2] ?? '')];
        }
    }
    return $list;
}

/** Index of the official to suggest: the Punong Barangay when the person has a pending case, else the first officer of the day. */
function signer_suggestion(array $signers, bool $pendingCase, ?int $timestamp = null): int {
    if (!$signers) { return -1; }
    if ($pendingCase) { return 0; }
    $today = date('D', $timestamp ?? time());
    foreach ($signers as $i => $s) {
        if (in_array($today, $s['days'] ?? [], true)) { return $i; }
    }
    return 0;
}

/** Ordinal day of the month, e.g. 1st, 2nd, 23rd. */
function ordinal_day(int $n): string {
    $suffix = ($n % 100 >= 11 && $n % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');
    return $n . $suffix;
}

function locked_span(string $field, string $escapedValue): string {
    return '<span class="locked-field" contenteditable="false" data-field="' . e($field) . '">' . $escapedValue . '</span>';
}

/** Keeps the formatting the editor produces and removes anything that could run code. */
function cert_sanitize_html(string $html): string {
    $html = (string)preg_replace('#<(script|style|iframe|object|embed|form|input|button|textarea|select|link|meta|base)\b[^>]*>.*?</\1\s*>#is', '', $html);
    $html = (string)preg_replace('#<(script|style|iframe|object|embed|form|input|button|textarea|select|link|meta|base)\b[^>]*/?>#is', '', $html);
    $html = (string)preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
    $html = (string)preg_replace('/(href|src)\s*=\s*("|\')\s*javascript:[^"\']*\2/i', '$1="#"', $html);
    return $html;
}

function cert_plain_text(string $html): string {
    $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>'], ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string)preg_replace('/\s+/u', ' ', $text));
}

/** Short word-level summary of what the secretary changed, for the audit log. */
function cert_text_diff(string $generatedHtml, string $finalHtml, int $limit = 900): string {
    $a = preg_split('/\s+/u', cert_plain_text($generatedHtml), -1, PREG_SPLIT_NO_EMPTY);
    $b = preg_split('/\s+/u', cert_plain_text($finalHtml), -1, PREG_SPLIT_NO_EMPTY);
    if ($a === $b) {
        return '';
    }
    // trim common start and end, then report the changed middle part
    $start = 0;
    while ($start < count($a) && $start < count($b) && $a[$start] === $b[$start]) {
        $start++;
    }
    $endA = count($a) - 1;
    $endB = count($b) - 1;
    while ($endA >= $start && $endB >= $start && $a[$endA] === $b[$endB]) {
        $endA--;
        $endB--;
    }
    $removed = implode(' ', array_slice($a, $start, $endA - $start + 1));
    $added = implode(' ', array_slice($b, $start, $endB - $start + 1));
    $summary = 'Removed: "' . $removed . '" · Added: "' . $added . '"';
    return mb_strlen($summary) > $limit ? mb_substr($summary, 0, $limit) . '…' : $summary;
}

/* ------------------------------------------------------------------
   Payments
------------------------------------------------------------------- */

function payment_label(array $p): string {
    if (($p['receipt_type'] ?? '') === 'Cash ticket') {
        $pcs = payment_pieces($p);
        return 'Cash tickets · ' . $p['no_text'] . ' (' . $pcs . ' pcs)';
    }
    return 'OR ' . $p['no_text'];
}

/** Receipt of a certificate as printed in lists and on the certificate ("OR 2026 26512", "Cash tickets · Stub 1 · pcs 1–10"). */
/** Receipt of a certificate as text; without the type for the {{receipt_number}} field, which sits after {{receipt_type}}. */
function cert_receipt_text(array $c, bool $withType = true): string {
    if (empty($c['receipt_no'])) { return ''; }
    if (($c['receipt_type'] ?? '') === 'OR') { return ($withType ? 'OR ' : '') . $c['receipt_no']; }
    return ($withType ? 'Cash tickets · ' : '') . (!empty($c['receipt_series']) ? $c['receipt_series'] . ' · ' : '') . $c['receipt_no']
        . (!empty($c['receipt_no_end']) ? ' to ' . $c['receipt_no_end'] : '');
}

/** Icon for a notice box: "warning" (amber), "danger" (red) or "info" (teal). */
function notice_icon(string $tone): string {
    $path = $tone === 'info'
        ? '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>'
        : '<path d="M12 3.5 2.8 19.5h18.4z"/><path d="M12 10v4.5M12 17h.01"/>';
    return '<span class="notice-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg></span>';
}

function treasurer_status_pill(string $status): string {
    $class = $status === 'Confirmed' ? 'pill-green' : ($status === 'Flagged' ? 'pill-red' : 'pill-amber');
    return '<span class="pill ' . $class . '">' . e($status === 'Pending' ? 'Waiting for treasurer' : $status) . '</span>';
}


/** The Issue certificate stepper. $current = 1, 2 or 3; $allDone marks every step done (certificate issued). */
function issue_stepper(int $current, bool $allDone = false): string {
    $steps = [['Request', 'Blotter check and fee'], ['Receipt', 'OR or cash tickets'], ['Print', 'Template, edit and print']];
    $html = '<ol class="certificate-progress no-print" aria-label="Steps to issue a certificate">';
    foreach ($steps as $i => [$title, $hint]) {
        $n = $i + 1;
        $state = ($allDone || $n < $current) ? 'is-done' : ($n === $current ? 'is-current' : 'is-todo');
        $html .= '<li class="' . $state . '"' . ($state === 'is-current' ? ' aria-current="step"' : '') . '>'
            . '<span class="step-dot" aria-hidden="true">' . ($state === 'is-done' ? '&#10003;' : sprintf('%02d', $n)) . '</span>'
            . '<span class="step-title">' . $title . '</span><span class="step-hint">' . $hint . '</span>'
            . '<span class="visually-hidden">' . ($state === 'is-done' ? ' (done)' : ($state === 'is-current' ? ' (current step)' : '')) . '</span></li>';
    }
    return $html . '</ol>';
}
