<?php
// A picture inside an uploaded certificate template (.docx), for the certificate on screen and on paper.
// Pictures are read from the template file, so certificates do not carry copies of them.
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/certificate_templates.php';
require_login();

$file = (string)($_GET['f'] ?? '');
$entry = (string)($_GET['e'] ?? '');
$types = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif'];
$extension = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
if (!preg_match('/\A[a-f0-9]{32}\.docx\z/i', $file) || !preg_match('#\Aword/[A-Za-z0-9_./-]{1,150}\z#', $entry)
    || strpos($entry, '..') !== false || !isset($types[$extension])) {
    http_response_code(404);
    exit;
}
$zip = new ZipArchive();
$path = certificate_template_path($file);
if (!is_file($path) || $zip->open($path) !== true) {
    http_response_code(404);
    exit;
}
$bytes = $zip->getFromName($entry);
$zip->close();
if (!is_string($bytes) || strlen($bytes) > 5 * 1024 * 1024) {
    http_response_code(404);
    exit;
}
// Template files never change (their name is their content hash), so the picture can be cached.
header('Content-Type: ' . $types[$extension]);
header('Cache-Control: private, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
echo $bytes;
