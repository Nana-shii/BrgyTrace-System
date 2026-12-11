<?php

const CERTIFICATE_TEMPLATE_MAX_BYTES = 10485760;
const CERTIFICATE_TEMPLATE_MAX_EXPANDED_BYTES = 52428800;

function certificate_template_directory(): string {
    return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'BrgyTraceCertificateTemplates';
}

function certificate_template_path(string $fileName): string {
    if (!preg_match('/\A[a-f0-9]{32}\.docx\z/i', $fileName)) {
        throw new RuntimeException('The certificate template file name is invalid.');
    }
    return certificate_template_directory() . DIRECTORY_SEPARATOR . $fileName;
}

function certificate_template_is_valid_docx(string $path): bool {
    if (!is_file($path) || filesize($path) < 1 || filesize($path) > CERTIFICATE_TEMPLATE_MAX_BYTES) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CHECKCONS) !== true) {
        return false;
    }

    try {
        if ($zip->numFiles < 3 || $zip->numFiles > 2000) {
            return false;
        }
        $expandedBytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false || !isset($entry['size'])) {
                return false;
            }
            $expandedBytes += (int)$entry['size'];
            if ($expandedBytes > CERTIFICATE_TEMPLATE_MAX_EXPANDED_BYTES) {
                return false;
            }
        }

        $contentTypes = $zip->getFromName('[Content_Types].xml');
        $documentXml = $zip->getFromName('word/document.xml');
        if (!is_string($contentTypes) || strpos($contentTypes, 'wordprocessingml.document.main+xml') === false
            || !is_string($documentXml)) {
            return false;
        }

        $document = new DOMDocument();
        $document->resolveExternals = false;
        $document->substituteEntities = false;
        if (!@$document->loadXML($documentXml, LIBXML_NONET | LIBXML_COMPACT)) {
            return false;
        }
        return $document->documentElement !== null
            && $document->documentElement->localName === 'document'
            && $document->documentElement->namespaceURI === 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    } finally {
        $zip->close();
    }
}

function certificate_template_placeholders(): array {
    return [
        'resident_name' => 'Resident full name',
        'resident_first_name' => 'Resident first name',
        'resident_middle_name' => 'Resident middle name',
        'resident_last_name' => 'Resident last name',
        'resident_suffix' => 'Resident suffix',
        'resident_age' => 'Resident age',
        'sex' => 'Resident sex',
        'civil_status' => 'Civil status',
        'purok' => 'Purok',
        'address' => 'Resident address',
        'certificate_type' => 'Certificate type',
        'purpose' => 'Certificate purpose',
        'reference_number' => 'Certificate reference number',
        'control_number' => 'Control number (printed on the certificate)',
        'issue_date' => 'Issue date',
        'issue_day' => 'Day of issue as an ordinal, e.g. 6th',
        'issue_month_year' => 'Month and year of issue, e.g. December 2026',
        'he_she' => 'he or she, from the resident\'s sex',
        'him_her' => 'him or her',
        'his_her' => 'his or her',
        'fee' => 'Fee',
        'receipt_type' => 'Receipt type',
        'receipt_number' => 'Receipt number',
        'receipt_date' => 'Receipt date paid',
        'barangay_name' => 'Barangay name',
        'municipality' => 'Municipality',
        'province' => 'Province',
        'punong_barangay' => 'Punong Barangay',
        'signer_name' => 'Name of the signing official chosen when printing',
        'signer_position' => 'Position of the signing official',
        'by_authority' => 'BY AUTHORITY OF THE PUNONG BARANGAY: (blank when the Punong Barangay signs)',
        'barangay_secretary' => 'Barangay Secretary',
        'barangay_treasurer' => 'Barangay Treasurer',
        'left_logo' => 'Left logo from Settings (municipality), as a picture',
        'right_logo' => 'Right logo from Settings (barangay seal), as a picture',
        'watermark_seal' => 'Watermark seal from Settings, faint behind the text',
    ];
}

/** Settings logos that a template can place with {{left_logo}}, {{right_logo}} or {{watermark_seal}}. */
function certificate_template_logo_marker(PDO $pdo, string $field, string $settingKey): string {
    $file = app_setting($pdo, $settingKey, '');
    if (!preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $file) || !is_file(dirname(__DIR__) . '/assets/uploads/barangay-seals/' . $file)) {
        return '';
    }
    return "\u{E003}" . $field . '|' . $file . "\u{E004}";
}

/** Turns the logo markers into pictures. The file name was checked against the upload pattern. */
function certificate_template_logo_markers(string $escapedText): string {
    if (strpos($escapedText, "\u{E003}") === false) {
        return $escapedText;
    }
    return (string)preg_replace_callback('/\x{E003}(left_logo|right_logo|watermark_seal)\|([a-f0-9]{32}\.(?:png|jpg|webp))\x{E004}/iu', static function (array $m): string {
        $src = 'assets/uploads/barangay-seals/' . $m[2];
        if ($m[1] === 'watermark_seal') {
            // Faint, centered on the page and behind the text.
            certificate_template_page_picture('<img class="docx-picture docx-settings-watermark" contenteditable="false" draggable="false"'
                . ' data-pic="' . certificate_template_picture_id($src . '|watermark') . '" src="' . $src . '" alt="">');
            return '';
        }
        // Fixed default height (2.5 cm); the width follows the picture.
        return '<img class="docx-picture docx-settings-logo" contenteditable="false" draggable="false"'
            . ' data-pic="' . certificate_template_picture_id($src . '|' . $m[1]) . '" src="' . $src . '" alt="'
            . ($m[1] === 'left_logo' ? 'Municipality logo' : 'Barangay seal') . '">';
    }, $escapedText);
}

/** Turns the private-use markers placed around record fields into non-editable spans. */
function certificate_template_lock_markers(string $escapedText): string {
    if (strpos($escapedText, "\u{E000}") === false) {
        return $escapedText;
    }
    return (string)preg_replace_callback('/\x{E000}([a-z_]+)\x{E001}(.*?)\x{E002}/u', static function (array $m): string {
        return locked_span($m[1], $m[2]);
    }, $escapedText);
}

function certificate_template_render_html(string $sourcePath, array $values): string {
    if (!is_file($sourcePath)) {
        throw new RuntimeException('The selected certificate template is unavailable.');
    }

    $zip = new ZipArchive();
    if ($zip->open($sourcePath, ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('Could not open the selected certificate template.');
    }

    try {
        $documentXml = $zip->getFromName('word/document.xml');
        if (!is_string($documentXml)) {
            throw new RuntimeException('The selected certificate template has no document content.');
        }
        $state = &certificate_template_state();
        $state = ['page' => certificate_template_page_geometry($documentXml), 'page_pictures' => [], 'pictures' => 0, 'indent' => 0.0, 'cell' => 0,
                  'file' => basename($sourcePath)];
        $headerHtml = '';
        $footerHtml = '';
        foreach (certificate_template_active_parts($zip, $documentXml) as $kind => $partName) {
            $xml = $zip->getFromName($partName);
            if (!is_string($xml)) {
                continue;
            }
            $partHtml = certificate_template_render_part(
                $xml,
                $zip,
                'word/_rels/' . basename($partName) . '.rels',
                $values
            );
            if ($kind === 'header') {
                $headerHtml .= $partHtml;
            } else {
                $footerHtml .= $partHtml;
            }
        }
        $bodyHtml = certificate_template_render_part($documentXml, $zip, 'word/_rels/document.xml.rels', $values, true);

        // One page with the size and margins of the Word file. The header starts at its distance from the
        // top and the body never starts above the top margin, as in Word; the same for the footer.
        $g = $state['page'];
        $px = static fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . 'px';
        return '<div class="docx-page" data-page-w="' . round($g['w'] / 96, 3) . '" data-page-h="' . round($g['h'] / 96, 3) . '"'
            . ' style="--page-h:' . $px($g['h']) . ';width:' . $px($g['w']) . ';min-height:' . $px($g['h']) . ';padding:0 ' . $px($g['mr']) . ' 0 ' . $px($g['ml']) . '">'
            . implode('', $state['page_pictures'])
            . '<header class="docx-header" style="min-height:' . $px($g['mt']) . ';padding-top:' . $px(min($g['hd'], $g['mt'])) . '">' . $headerHtml . '</header>'
            . '<div class="docx-body">' . $bodyHtml . '</div>'
            . '<footer class="docx-footer" style="min-height:' . $px($g['mb']) . ';padding-bottom:' . $px(min($g['fd'], $g['mb'])) . '">' . $footerHtml . '</footer>'
            . '</div>';
    } finally {
        $zip->close();
    }
}

function certificate_template_render_part(
    string $xml,
    ZipArchive $zip,
    string $relationshipsPath,
    array $values,
    bool $documentPart = false
): string {
    $replacements = [];
    $locked = defined('CERT_LOCKED_FIELDS') ? CERT_LOCKED_FIELDS : [];
    foreach ($values as $placeholder => $value) {
        $isLogo = in_array($placeholder, ['left_logo', 'right_logo', 'watermark_seal'], true);
        $cleanValue = preg_replace($isLogo ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{E000}-\x{E002}]/u' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{E000}-\x{E004}]/u', '', (string)$value);
        $cleanValue = $cleanValue === null ? '' : $cleanValue;
        // Fields filled from the records are wrapped in private-use markers; they become locked spans in the HTML.
        if (in_array($placeholder, $locked, true)) {
            $cleanValue = "\u{E000}" . $placeholder . "\u{E001}" . $cleanValue . "\u{E002}";
        }
        $replacements['{{' . $placeholder . '}}'] = htmlspecialchars($cleanValue, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
    $xml = str_replace(array_keys($replacements), array_values($replacements), $xml);

    $document = new DOMDocument();
    $document->resolveExternals = false;
    $document->substituteEntities = false;
    if (!@$document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
        throw new RuntimeException('The selected certificate template contains invalid Word document content.');
    }
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
    $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $xpath->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
    $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');
    $xpath->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');
    $images = certificate_template_part_images($zip, $relationshipsPath);
    $root = $documentPart ? $xpath->query('/w:document/w:body')->item(0) : $document->documentElement;
    if (!$root instanceof DOMNode) {
        return '';
    }
    return certificate_template_render_nodes($root, $xpath, $images);
}

function certificate_template_part_images(ZipArchive $zip, string $relationshipsPath): array {
    $relationshipXml = $zip->getFromName($relationshipsPath);
    if (!is_string($relationshipXml)) {
        return [];
    }

    $relationships = new DOMDocument();
    $relationships->resolveExternals = false;
    $relationships->substituteEntities = false;
    if (!@$relationships->loadXML($relationshipXml, LIBXML_NONET | LIBXML_COMPACT)) {
        return [];
    }
    $images = [];
    foreach ($relationships->documentElement->childNodes as $relationship) {
        if (!$relationship instanceof DOMElement || $relationship->localName !== 'Relationship'
            || $relationship->getAttribute('TargetMode') === 'External'
            || substr($relationship->getAttribute('Type'), -6) !== '/image') {
            continue;
        }
        $relationshipId = $relationship->getAttribute('Id');
        $target = str_replace('\\', '/', rawurldecode($relationship->getAttribute('Target')));
        if ($relationshipId === '' || $target === '' || preg_match('/\A[a-z][a-z0-9+.-]*:/i', $target)) {
            continue;
        }

        $segments = strpos($target, '/') === 0 ? [] : ['word'];
        foreach (explode('/', ltrim($target, '/')) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if (!$segments) {
                    continue 2;
                }
                array_pop($segments);
            } else {
                $segments[] = $segment;
            }
        }
        $entryName = implode('/', $segments);
        $extension = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
        $mimeTypes = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
        if (!isset($mimeTypes[$extension])) {
            continue;
        }
        $stat = $zip->statName($entryName);
        if ($stat === false || $stat['size'] > 5 * 1024 * 1024) {
            continue;
        }
        // Served from the template file (template_image.php): the certificate keeps a link, not a copy of the picture.
        $file = (string)(certificate_template_state()['file'] ?? '');
        if (preg_match('/\A[a-f0-9]{32}\.docx\z/i', $file) && preg_match('#\Aword/[A-Za-z0-9_./-]{1,150}\z#', $entryName)) {
            $images[$relationshipId] = 'template_image.php?f=' . rawurlencode($file) . '&amp;e=' . rawurlencode($entryName);
        } else {
            $contents = $zip->getFromName($entryName);
            if (!is_string($contents)) { continue; }
            $images[$relationshipId] = 'data:' . $mimeTypes[$extension] . ';base64,' . base64_encode($contents);
        }
    }
    return $images;
}

function certificate_template_render_nodes(DOMNode $parent, DOMXPath $xpath, array $images): string {
    $html = '';
    foreach ($parent->childNodes as $child) {
        $html .= certificate_template_render_node($child, $xpath, $images);
    }
    return $html;
}

function certificate_template_render_node(DOMNode $node, DOMXPath $xpath, array $images): string {
    // Word saves text boxes and floating pictures twice (modern + fallback). Use the modern copy only.
    if ($node instanceof DOMElement && $node->localName === 'AlternateContent'
        && $node->namespaceURI === 'http://schemas.openxmlformats.org/markup-compatibility/2006') {
        foreach (['Choice', 'Fallback'] as $branch) {
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === $branch) {
                    return certificate_template_render_nodes($child, $xpath, $images);
                }
            }
        }
        return '';
    }
    if (!$node instanceof DOMElement
        || $node->namespaceURI !== 'http://schemas.openxmlformats.org/wordprocessingml/2006/main') {
        return '';
    }

    switch ($node->localName) {
        case 'p':
            $state = &certificate_template_state();
            $paragraphStyle = certificate_template_paragraph_style($node, $xpath);
            $state['indent'] = preg_match('/margin-left:([0-9.]+)pt/', $paragraphStyle, $im) ? (float)$im[1] * 96 / 72 : 0.0;
            return '<p style="' . $paragraphStyle . '">' . certificate_template_render_nodes($node, $xpath, $images) . '</p>';
        case 'tbl':
            $rows = '';
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'tr') {
                    $rows .= certificate_template_render_node($child, $xpath, $images);
                }
            }
            return '<table class="docx-table"><tbody>' . $rows . '</tbody></table>';
        case 'tr':
            $cells = '';
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'tc') {
                    $cells .= certificate_template_render_node($child, $xpath, $images);
                }
            }
            return '<tr>' . $cells . '</tr>';
        case 'tc':
            $cellWidth = $xpath->query('./w:tcPr/w:tcW', $node)->item(0);
            $cellStyle = '';
            if ($cellWidth instanceof DOMElement && $cellWidth->getAttribute('w:type') === 'dxa'
                && ctype_digit($cellWidth->getAttribute('w:w'))) {
                $cellStyle = ' style="width:' . round(min(20000, (int)$cellWidth->getAttribute('w:w')) / 20, 1) . 'pt"';
            }
            $state = &certificate_template_state();
            $state['cell']++;
            $cellHtml = certificate_template_render_nodes($node, $xpath, $images);
            $state['cell']--;
            return '<td' . $cellStyle . '>' . $cellHtml . '</td>';
        case 'r':
            return certificate_template_render_run($node, $xpath, $images);
        case 't':
            return certificate_template_logo_markers(certificate_template_lock_markers(htmlspecialchars($node->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
        case 'tab':
            return '&emsp;';
        case 'br':
        case 'cr':
            return $node->getAttribute('w:type') === 'page' ? '<br class="docx-page-break">' : '<br>';
        case 'drawing':
            return certificate_template_render_drawing($node, $xpath, $images);
        case 'pict':
            return certificate_template_render_pict($node, $xpath, $images);
        case 'del':
        case 'pPr':
        case 'rPr':
        case 'tblPr':
        case 'tblGrid':
        case 'trPr':
        case 'tcPr':
        case 'sectPr':
        case 'proofErr':
        case 'bookmarkStart':
        case 'bookmarkEnd':
        case 'commentRangeStart':
        case 'commentRangeEnd':
        case 'lastRenderedPageBreak':
            return '';
        default:
            return certificate_template_render_nodes($node, $xpath, $images);
    }
}

function certificate_template_render_run(DOMElement $run, DOMXPath $xpath, array $images): string {
    $properties = $xpath->query('./w:rPr', $run)->item(0);
    $styles = [];
    if ($properties instanceof DOMElement) {
        foreach (['b' => 'font-weight:bold', 'i' => 'font-style:italic', 'strike' => 'text-decoration:line-through'] as $tag => $style) {
            $property = $xpath->query('./w:' . $tag, $properties)->item(0);
            if ($property instanceof DOMElement && $property->getAttribute('w:val') !== '0') {
                $styles[] = $style;
            }
        }
        $underline = $xpath->query('./w:u', $properties)->item(0);
        if ($underline instanceof DOMElement && $underline->getAttribute('w:val') !== 'none') {
            $styles[] = 'text-decoration:underline';
        }
        $fontSize = $xpath->query('./w:sz', $properties)->item(0);
        if ($fontSize instanceof DOMElement && ctype_digit($fontSize->getAttribute('w:val'))) {
            $size = max(6, min(96, (int)$fontSize->getAttribute('w:val') / 2));
            $styles[] = 'font-size:' . $size . 'pt';
        }
        $color = $xpath->query('./w:color', $properties)->item(0);
        if ($color instanceof DOMElement && preg_match('/\A[0-9a-f]{6}\z/i', $color->getAttribute('w:val'))) {
            $styles[] = 'color:#' . $color->getAttribute('w:val');
        }
        $font = $xpath->query('./w:rFonts', $properties)->item(0);
        if ($font instanceof DOMElement) {
            $fontName = $font->getAttribute('w:ascii');
            if (preg_match('/\A[A-Za-z0-9 ,._-]{1,60}\z/', $fontName)) {
                $styles[] = 'font-family:' . $fontName;
            }
        }
    }
    $content = certificate_template_render_nodes($run, $xpath, $images);
    return $styles ? '<span style="' . implode(';', $styles) . '">' . $content . '</span>' : $content;
}

function certificate_template_paragraph_style(DOMElement $paragraph, DOMXPath $xpath): string {
    $properties = $xpath->query('./w:pPr', $paragraph)->item(0);
    if (!$properties instanceof DOMElement) {
        return '';
    }
    $styles = [];
    $alignment = $xpath->query('./w:jc', $properties)->item(0);
    if ($alignment instanceof DOMElement) {
        $alignments = ['left' => 'left', 'center' => 'center', 'right' => 'right', 'both' => 'justify'];
        $value = $alignment->getAttribute('w:val');
        if (isset($alignments[$value])) {
            $styles[] = 'text-align:' . $alignments[$value];
        }
    }
    $spacing = $xpath->query('./w:spacing', $properties)->item(0);
    if ($spacing instanceof DOMElement) {
        foreach (['before' => 'margin-top', 'after' => 'margin-bottom'] as $attribute => $style) {
            $value = $spacing->getAttribute('w:' . $attribute);
            if (ctype_digit($value)) {
                $styles[] = $style . ':' . min(1440, (int)$value) / 20 . 'pt';
            }
        }
    }
    $indent = $xpath->query('./w:ind', $properties)->item(0);
    if ($indent instanceof DOMElement) {
        $left = $indent->getAttribute('w:left');
        if (ctype_digit($left)) {
            $styles[] = 'margin-left:' . min(2880, (int)$left) / 20 . 'pt';
        }
        $firstLine = $indent->getAttribute('w:firstLine');
        if (ctype_digit($firstLine)) {
            $styles[] = 'text-indent:' . min(2880, (int)$firstLine) / 20 . 'pt';
        }
    }
    return implode(';', $styles);
}



/* ---- Logos, seals and watermarks copied from the uploaded Word file ---- */

function certificate_template_active_parts(ZipArchive $zip, string $documentXml): array {
    $parts = [];
    $document = new DOMDocument();
    $document->resolveExternals = false;
    $document->substituteEntities = false;
    $relationshipsXml = $zip->getFromName('word/_rels/document.xml.rels');
    if (@$document->loadXML($documentXml, LIBXML_NONET | LIBXML_COMPACT) && is_string($relationshipsXml)) {
        $relationships = new DOMDocument();
        $relationships->resolveExternals = false;
        $relationships->substituteEntities = false;
        if (@$relationships->loadXML($relationshipsXml, LIBXML_NONET | LIBXML_COMPACT)) {
            $targets = [];
            foreach ($relationships->documentElement->childNodes as $relationship) {
                if ($relationship instanceof DOMElement && $relationship->localName === 'Relationship') {
                    $targets[$relationship->getAttribute('Id')] = ltrim(str_replace('\\', '/', $relationship->getAttribute('Target')), '/');
                }
            }
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $section = $xpath->query('/w:document/w:body/w:sectPr')->item(0);
            if (!$section instanceof DOMElement) {
                $section = $xpath->query('//w:sectPr')->item(0);
            }
            if ($section instanceof DOMElement) {
                $firstPage = $xpath->query('./w:titlePg', $section)->length > 0;
                foreach (['header' => 'headerReference', 'footer' => 'footerReference'] as $kind => $tag) {
                    $chosen = [];
                    foreach ($xpath->query('./w:' . $tag, $section) as $reference) {
                        $type = $reference->getAttribute('w:type');
                        $id = $reference->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
                        if (isset($targets[$id])) {
                            $target = $targets[$id];
                            $chosen[$type === '' ? 'default' : $type] = strpos($target, 'word/') === 0 ? $target : 'word/' . $target;
                        }
                    }
                    $wanted = $firstPage && isset($chosen['first']) ? 'first' : 'default';
                    if (isset($chosen[$wanted]) && $zip->locateName($chosen[$wanted]) !== false) {
                        $parts[$kind] = $chosen[$wanted];
                    }
                }
            }
        }
    }
    if ($parts) {
        return $parts;
    }
    // No usable references: fall back to the first header and footer file in the package.
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $partName = $zip->getNameIndex($index);
        if (!is_string($partName)) {
            continue;
        }
        if (!isset($parts['header']) && preg_match('#\Aword/header\d*\.xml\z#', $partName)) {
            $parts['header'] = $partName;
        } elseif (!isset($parts['footer']) && preg_match('#\Aword/footer\d*\.xml\z#', $partName)) {
            $parts['footer'] = $partName;
        }
    }
    return $parts;
}

/* ---- Pictures: printed at the size and position saved in the Word file, and locked ---- */

/** Render state of the template being turned into HTML (page size, pictures placed on the page). */
function &certificate_template_state(): array {
    static $state = ['page' => null, 'page_pictures' => [], 'pictures' => 0, 'indent' => 0.0, 'cell' => 0, 'file' => ''];
    if ($state['page'] === null) {
        $state['page'] = certificate_template_page_geometry('');
    }
    return $state;
}

/** Page size and margins of the Word file in CSS pixels (96 per inch). Letter with 1-inch margins if missing. */
function certificate_template_page_geometry(string $documentXml): array {
    $twips = ['w' => 12240, 'h' => 15840, 'mt' => 1440, 'mr' => 1440, 'mb' => 1440, 'ml' => 1440, 'hd' => 720, 'fd' => 720];
    if ($documentXml !== '' && preg_match_all('/<w:sectPr\b.*?<\/w:sectPr>/s', $documentXml, $sections)) {
        $section = end($sections[0]);
        if (preg_match('/<w:pgSz\b([^>]*)>/', $section, $m)) {
            foreach (['w' => 'w', 'h' => 'h'] as $key => $attr) {
                if (preg_match('/\bw:' . $attr . '="(\d+)"/', $m[1], $v)) { $twips[$key] = (int)$v[1]; }
            }
        }
        if (preg_match('/<w:pgMar\b([^>]*)>/', $section, $m)) {
            foreach (['mt' => 'top', 'mr' => 'right', 'mb' => 'bottom', 'ml' => 'left', 'hd' => 'header', 'fd' => 'footer'] as $key => $attr) {
                if (preg_match('/\bw:' . $attr . '="-?(\d+)"/', $m[1], $v)) { $twips[$key] = (int)$v[1]; }
            }
        }
    }
    $twips['w'] = max(2880, min(31680, $twips['w']));
    $twips['h'] = max(2880, min(31680, $twips['h']));
    return array_map(static fn($t) => $t / 15, $twips);   // 1440 twips = 96 px
}

/** Stable id of a picture, used to check on the server that template pictures were not changed. */
function certificate_template_picture_id(string $fingerprint): string {
    $state = &certificate_template_state();
    $state['pictures']++;
    return 'pic-' . $state['pictures'] . '-' . substr(sha1($fingerprint), 0, 12);
}

/** Adds a picture placed relative to the page (drawn on the page itself, not in a paragraph). */
function certificate_template_page_picture(string $html): void {
    $state = &certificate_template_state();
    $state['page_pictures'][] = $html;
}

function certificate_template_px(float $value): string {
    return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . 'px';
}

/**
 * One picture of the template. $place: null = in the line of text (inline); otherwise
 * ['to' => 'page'|'paragraph', 'left' => px, 'top' => px, 'behind' => bool, 'opacity' => 0..1].
 * Width and height are the size saved in the Word file: the picture is never stretched or shrunk.
 */
function certificate_template_picture_html(string $src, float $width, float $height, ?array $place): string {
    $id = certificate_template_picture_id($src . '|' . round($width, 2) . '|' . round($height, 2) . '|' . json_encode($place));
    $size = ($width > 0 ? 'width:' . certificate_template_px($width) . ';' : '') . ($height > 0 ? 'height:' . certificate_template_px($height) . ';' : '');
    if ($place === null) {
        return '<img class="docx-picture" contenteditable="false" draggable="false" data-pic="' . $id . '" src="' . $src . '" alt="" style="' . $size . '">';
    }
    $style = 'left:' . certificate_template_px($place['left']) . ';top:' . certificate_template_px($place['top']) . ';' . $size
        . 'z-index:' . ($place['behind'] ? '-1' : '1') . ';'
        . (($place['opacity'] ?? 1) < 1 ? 'opacity:' . round((float)$place['opacity'], 2) . ';' : '');
    $html = '<img class="docx-picture docx-anchored" contenteditable="false" draggable="false" data-pic="' . $id . '" src="' . $src . '" alt="" style="' . $style . '">';
    if ($place['to'] === 'page') {
        certificate_template_page_picture($html);
        return '';
    }
    return $html;
}

/**
 * Where a floating picture goes. Horizontal and vertical positions are measured as Word does
 * (from the page, the margins or the paragraph); positions on the page are drawn on the page,
 * positions from the paragraph are drawn in the paragraph.
 */
function certificate_template_place(string $hFrom, ?float $hOffset, string $hAlign, string $vFrom, ?float $vOffset, string $vAlign,
                                    float $width, float $height, bool $behind, float $opacity): array {
    $state = &certificate_template_state();
    $g = $state['page'];
    $inCell = $state['cell'] > 0;
    $areaH = match ($hFrom) {
        'page' => [0.0, $g['w']],
        'leftMargin', 'insideMargin' => [0.0, $g['ml']],
        'rightMargin', 'outsideMargin' => [$g['w'] - $g['mr'], $g['mr']],
        default => [$g['ml'], $g['w'] - $g['ml'] - $g['mr']],   // margin, column, character
    };
    $x = $hOffset !== null ? $areaH[0] + $hOffset : match ($hAlign) {
        'center' => $areaH[0] + ($areaH[1] - $width) / 2,
        'right', 'outside' => $areaH[0] + $areaH[1] - $width,
        default => $areaH[0],
    };
    $pageV = in_array($vFrom, ['page', 'margin', 'topMargin', 'bottomMargin', 'insideMargin', 'outsideMargin'], true);
    if ($pageV && !$inCell) {
        $areaV = match ($vFrom) {
            'page' => [0.0, $g['h']],
            'topMargin' => [0.0, $g['mt']],
            'bottomMargin' => [$g['h'] - $g['mb'], $g['mb']],
            default => [$g['mt'], $g['h'] - $g['mt'] - $g['mb']],
        };
        $y = $vOffset !== null ? $areaV[0] + $vOffset : match ($vAlign) {
            'center' => $areaV[0] + ($areaV[1] - $height) / 2,
            'bottom', 'outside' => $areaV[0] + $areaV[1] - $height,
            default => $areaV[0],
        };
        return ['to' => 'page', 'left' => $x, 'top' => $y, 'behind' => $behind, 'opacity' => $opacity];
    }
    // From the paragraph: the paragraph starts at the left margin plus its indent (in a table cell, at the cell).
    $left = ($inCell && in_array($hFrom, ['column', 'character'], true)) ? ($hOffset ?? 0.0) : $x - $g['ml'] - $state['indent'];
    return ['to' => 'paragraph', 'left' => $left, 'top' => $vOffset ?? 0.0, 'behind' => $behind, 'opacity' => $opacity];
}

function certificate_template_render_drawing(DOMElement $drawing, DOMXPath $xpath, array $images): string {
    $emu = static fn(string $v): float => is_numeric($v) ? (float)$v / 9525 : 0.0;   // 914400 EMU = 1 inch = 96 px
    $anchor = $xpath->query('./wp:anchor', $drawing)->item(0);
    $extent = $xpath->query('./wp:anchor/wp:extent | ./wp:inline/wp:extent', $drawing)->item(0);
    $width = $extent instanceof DOMElement ? $emu($extent->getAttribute('cx')) : 0.0;
    $height = $extent instanceof DOMElement ? $emu($extent->getAttribute('cy')) : 0.0;

    $html = '';
    foreach ($xpath->query('.//a:blip', $drawing) as $blip) {
        if (!$blip instanceof DOMElement) {
            continue;
        }
        $relationshipId = $blip->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'embed');
        if (!isset($images[$relationshipId])) {
            continue;
        }
        $place = null;
        if ($anchor instanceof DOMElement) {
            // Transparency and "Washout" set on the picture in Word.
            $opacity = 1.0;
            $alpha = $xpath->query('./a:alphaModFix', $blip)->item(0);
            if ($alpha instanceof DOMElement && is_numeric($alpha->getAttribute('amt'))) {
                $opacity = max(0.05, min(1, (float)$alpha->getAttribute('amt') / 100000));
            }
            $lum = $xpath->query('./a:lum', $blip)->item(0);
            if ($lum instanceof DOMElement && (float)$lum->getAttribute('bright') > 0) {
                $opacity = min($opacity, max(0.15, 1 - (float)$lum->getAttribute('bright') / 100000));
            }
            $behind = $anchor->getAttribute('behindDoc') === '1';
            if ($anchor->getAttribute('simplePos') === '1' && ($simple = $xpath->query('./wp:simplePos', $anchor)->item(0)) instanceof DOMElement) {
                $place = certificate_template_place('page', $emu($simple->getAttribute('x')), '', 'page', $emu($simple->getAttribute('y')), '',
                    $width, $height, $behind, $opacity);
            } else {
                $pos = [];
                foreach (['H' => 'positionH', 'V' => 'positionV'] as $axis => $tag) {
                    $node = $xpath->query('./wp:' . $tag, $anchor)->item(0);
                    $offset = $node instanceof DOMElement ? $xpath->query('./wp:posOffset', $node)->item(0) : null;
                    $align = $node instanceof DOMElement ? $xpath->query('./wp:align', $node)->item(0) : null;
                    $pos[$axis] = [
                        $node instanceof DOMElement ? $node->getAttribute('relativeFrom') : 'column',
                        $offset instanceof DOMNode ? $emu(trim($offset->textContent)) : null,
                        $align instanceof DOMNode ? trim($align->textContent) : 'left',
                    ];
                }
                $place = certificate_template_place($pos['H'][0], $pos['H'][1], $pos['H'][2], $pos['V'][0], $pos['V'][1], $pos['V'][2],
                    $width, $height, $behind, $opacity);
            }
        }
        $html .= certificate_template_picture_html($images[$relationshipId], $width, $height, $place);
    }
    foreach ($xpath->query('.//w:txbxContent', $drawing) as $textBox) {
        $html .= '<span class="docx-textbox">' . certificate_template_render_nodes($textBox, $xpath, $images) . '</span>';
    }
    return $html;
}

function certificate_template_vml_points(string $style, string $property): int {
    if (!preg_match('/(?:\A|;)\s*' . preg_quote($property, '/') . '\s*:\s*(-?[0-9.]+)\s*(pt|px|in|cm)?/i', $style, $match)) {
        return 0;
    }
    $factor = ['pt' => 96 / 72, 'px' => 1, 'in' => 96, 'cm' => 96 / 2.54][strtolower($match[2] ?? 'pt')] ?? 1;
    return (int)round((float)$match[1] * $factor);
}

function certificate_template_vml_value(string $style, string $property): string {
    return preg_match('/(?:\A|;)\s*' . preg_quote($property, '/') . '\s*:\s*([^;]+)/i', $style, $m) ? strtolower(trim($m[1])) : '';
}

function certificate_template_render_pict(DOMElement $pict, DOMXPath $xpath, array $images): string {
    $html = '';
    foreach ($xpath->query('.//v:shape', $pict) as $shape) {
        if (!$shape instanceof DOMElement) {
            continue;
        }
        $style = $shape->getAttribute('style');
        $widthPx = certificate_template_vml_points($style, 'width');
        $heightPx = certificate_template_vml_points($style, 'height');

        $imageData = $xpath->query('./v:imagedata', $shape)->item(0);
        if ($imageData instanceof DOMElement) {
            $relationshipId = $imageData->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if (isset($images[$relationshipId])) {
                $place = null;
                if (certificate_template_vml_value($style, 'position') === 'absolute') {
                    // Word's picture watermark and other floating VML pictures.
                    $from = static fn(string $v, string $default): string => match ($v) {
                        'page' => 'page', 'margin' => 'margin', 'left-margin-area' => 'leftMargin', 'right-margin-area' => 'rightMargin',
                        'top-margin-area' => 'topMargin', 'bottom-margin-area' => 'bottomMargin', 'line' => 'line', 'char' => 'character',
                        'text' => $default, default => $default,
                    };
                    $hAlign = certificate_template_vml_value($style, 'mso-position-horizontal');
                    $vAlign = certificate_template_vml_value($style, 'mso-position-vertical');
                    $washout = $imageData->getAttribute('gain') !== '' || $imageData->getAttribute('blacklevel') !== '';
                    $place = certificate_template_place(
                        $from(certificate_template_vml_value($style, 'mso-position-horizontal-relative'), 'column'),
                        in_array($hAlign, ['left', 'center', 'right', 'inside', 'outside'], true) ? null : (float)certificate_template_vml_points($style, 'margin-left'),
                        $hAlign ?: 'left',
                        $from(certificate_template_vml_value($style, 'mso-position-vertical-relative'), 'paragraph'),
                        in_array($vAlign, ['top', 'center', 'bottom', 'inside', 'outside'], true) ? null : (float)certificate_template_vml_points($style, 'margin-top'),
                        $vAlign ?: 'top',
                        (float)$widthPx, (float)$heightPx,
                        preg_match('/z-index\s*:\s*-/i', $style) === 1,
                        $washout ? 0.3 : 1.0
                    );
                }
                $html .= certificate_template_picture_html($images[$relationshipId], (float)$widthPx, (float)$heightPx, $place);
            }
        }
        $textPath = $xpath->query('./v:textpath', $shape)->item(0);
        if ($textPath instanceof DOMElement && trim($textPath->getAttribute('string')) !== '') {
            $color = ltrim($shape->getAttribute('fillcolor'), '#');
            $color = preg_match('/\A[0-9a-f]{6}\z/i', $color) ? '#' . $color : '#c0c0c0';
            $rotation = preg_match('/rotation\s*:\s*(-?[0-9.]+)/i', $style, $match) ? (float)$match[1] : 315.0;
            // Word's text watermark: centered on the page, behind the text.
            certificate_template_page_picture('<span class="docx-watermark docx-watermark-text" contenteditable="false" style="color:' . $color
                . ';transform:translate(-50%,-50%) rotate(' . $rotation . 'deg)">'
                . htmlspecialchars($textPath->getAttribute('string'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>');
        }
        foreach ($xpath->query('.//w:txbxContent', $shape) as $textBox) {
            $html .= '<span class="docx-textbox">' . certificate_template_render_nodes($textBox, $xpath, $images) . '</span>';
        }
    }
    return $html;
}
