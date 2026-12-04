<?php
// Folder picker for the Backup settings: lists folders on this computer and can create a new one.
require_once __DIR__ . '/includes/auth.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');

function fb_reply(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$isWindows = DIRECTORY_SEPARATOR === '\\';

function fb_list(string $path, bool $isWindows): array {
    // Empty path = top level: drives on Windows, "/" elsewhere.
    if ($path === '' && $isWindows) {
        $dirs = [];
        foreach (range('A', 'Z') as $letter) {
            $root = $letter . ':\\';
            if (@is_dir($root)) { $dirs[] = ['name' => $letter . ':', 'path' => $root]; }
        }
        return ['path' => '', 'parent' => null, 'dirs' => $dirs, 'writable' => false];
    }
    if ($path === '') { $path = '/'; }
    $real = realpath($path);
    if ($real === false || !is_dir($real)) {
        fb_reply(['error' => 'That folder was not found.'], 404);
    }
    $dirs = [];
    foreach (@scandir($real) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name[0] === '$') { continue; }
        $full = rtrim($real, '\\/') . DIRECTORY_SEPARATOR . $name;
        if (@is_dir($full)) { $dirs[] = ['name' => $name, 'path' => $full]; }
    }
    usort($dirs, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    $parent = dirname($real);
    if ($parent === $real) { $parent = $isWindows ? '' : null; }
    return ['path' => $real, 'parent' => $parent, 'dirs' => $dirs, 'writable' => is_writable($real)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        fb_reply(['error' => 'Invalid form token. Refresh the page and try again.'], 400);
    }
    $parent = realpath((string)($_POST['path'] ?? ''));
    $name = trim((string)($_POST['name'] ?? ''));
    if ($parent === false || !is_dir($parent)) { fb_reply(['error' => 'Open a folder first.'], 400); }
    if ($name === '' || strlen($name) > 80 || $name === '.' || $name === '..' || preg_match('/[\\\\\/:*?"<>|]/', $name)) {
        fb_reply(['error' => 'Use a simple folder name (no \ / : * ? " < > |).'], 400);
    }
    $new = rtrim($parent, '\\/') . DIRECTORY_SEPARATOR . $name;
    if (file_exists($new)) { fb_reply(['error' => 'A folder with that name already exists.'], 400); }
    if (!@mkdir($new, 0775)) { fb_reply(['error' => 'Could not create the folder here. Try another location.'], 400); }
    fb_reply(fb_list($new, $isWindows));
}

fb_reply(fb_list(trim((string)($_GET['path'] ?? '')), $isWindows));
