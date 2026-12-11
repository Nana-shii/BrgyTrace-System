<?php
// Folder picker for the Backup settings: lists drives and folders on this computer and can create a new one.
// Runs only plain PHP file checks: no Windows dialog is opened (Apache runs in the background).
require_once __DIR__ . '/includes/auth.php';
require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function fb_reply(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$isWindows = DIRECTORY_SEPARATOR === '\\';

/** Drive type and volume name per letter (Windows), when Windows can tell: ['E' => ['type' => 2, 'label' => 'KINGSTON']]. */
function fb_drive_details(): array {
    $details = [];
    if (class_exists('COM')) {
        try {
            $fso = new COM('Scripting.FileSystemObject');
            foreach ($fso->Drives as $d) {
                $label = '';
                try { if ($d->IsReady) { $label = (string)$d->VolumeName; } } catch (Throwable $e) {}
                // FileSystemObject: 1 removable, 2 fixed, 3 network, 4 CD/DVD, 5 RAM disk
                $map = [1 => 2, 2 => 3, 3 => 4, 4 => 5, 5 => 6];
                $details[strtoupper(substr((string)$d->DriveLetter, 0, 1))] = ['type' => $map[(int)$d->DriveType] ?? 0, 'label' => $label];
            }
            return $details;
        } catch (Throwable $e) {
            $details = [];
        }
    }
    if (function_exists('shell_exec')) {
        // Win32_LogicalDisk DriveType: 2 removable (USB), 3 local disk, 4 network, 5 CD/DVD, 6 RAM disk
        $out = (string)@shell_exec('wmic logicaldisk get DeviceID,DriveType,VolumeName /format:csv 2>NUL');
        foreach (preg_split('/\r\n|\r|\n/', $out) as $line) {
            $cols = str_getcsv(trim($line));
            if (count($cols) >= 4 && preg_match('/^([A-Z]):$/i', $cols[1], $m)) {
                $details[strtoupper($m[1])] = ['type' => (int)$cols[2], 'label' => trim($cols[3])];
            }
        }
    }
    return $details;
}

/** True when the root of a drive can be opened (several checks: is_dir alone misses some USB drives). */
function fb_drive_ready(string $letter): bool {
    $root = $letter . ':\\';
    return @is_dir($root) || @is_dir($letter . ':') || @scandir($root) !== false || (@disk_total_space($root) ?: 0) > 0;
}

/** Every drive found right now, each with a plain label such as "E: (USB)". */
function fb_drives(bool $isWindows): array {
    $kinds = [2 => 'USB', 3 => 'This computer', 4 => 'Network', 5 => 'CD/DVD', 6 => 'RAM disk'];
    $drives = [];
    if ($isWindows) {
        $details = fb_drive_details();
        foreach (range('A', 'Z') as $letter) {
            if (!fb_drive_ready($letter)) { continue; }
            $type = $details[$letter]['type'] ?? 0;
            $label = $details[$letter]['label'] ?? '';
            $kind = $kinds[$type] ?? ($letter === 'C' ? 'This computer' : 'Drive');
            $drives[] = [
                'name' => $letter . ':',
                'path' => $letter . ':\\',
                'label' => $letter . ': ' . ($label !== '' ? $label . ' ' : '') . '(' . $kind . ')',
                'usb' => $type === 2 || ($type === 0 && $letter !== 'C'),
            ];
        }
    } else {
        $drives[] = ['name' => '/', 'path' => '/', 'label' => '/ (This computer)', 'usb' => false];
        foreach (array_merge(glob('/media/*/*', GLOB_ONLYDIR) ?: [], glob('/media/*', GLOB_ONLYDIR) ?: [], glob('/mnt/*', GLOB_ONLYDIR) ?: []) as $mount) {
            if (is_dir($mount) && @scandir($mount) !== false) {
                $drives[] = ['name' => basename($mount), 'path' => $mount, 'label' => basename($mount) . ' (USB)', 'usb' => true];
            }
        }
    }
    return $drives;
}

function fb_drives_reply(bool $isWindows): array {
    $drives = fb_drives($isWindows);
    $usb = array_values(array_filter($drives, static fn($d) => $d['usb']));
    return [
        'drives' => $drives,
        'note' => $usb ? '' : 'No USB drive found. Plug in the USB, then press Refresh.',
    ];
}

function fb_list(string $path, bool $isWindows): array {
    // Empty path = top level: the drives.
    if ($path === '') {
        $dirs = array_map(static fn($d) => ['name' => $d['label'], 'path' => $d['path']], fb_drives($isWindows));
        return ['path' => '', 'parent' => null, 'dirs' => $dirs, 'writable' => false];
    }
    // Drive roots are opened directly: realpath() fails on the root of some USB drives.
    if ($isWindows && preg_match('/^([A-Za-z]):[\\\\\/]?$/', $path, $m)) {
        $real = strtoupper($m[1]) . ':\\';
        if (!fb_drive_ready(strtoupper($m[1]))) { fb_reply(['error' => 'That drive is not ready. Plug in the USB, then press Refresh.'], 404); }
    } else {
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            fb_reply(['error' => 'That folder was not found.'], 404);
        }
    }
    $dirs = [];
    foreach (@scandir($real) ?: [] as $name) {
        if ($name === '.' || $name === '..' || $name[0] === '$' || $name === 'System Volume Information') { continue; }
        $full = rtrim($real, '\\/') . DIRECTORY_SEPARATOR . $name;
        if (@is_dir($full)) { $dirs[] = ['name' => $name, 'path' => $full]; }
    }
    usort($dirs, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
    $isRoot = $isWindows ? (bool)preg_match('/^[A-Z]:\\\\$/', $real) : $real === '/';
    $parent = $isRoot ? ($isWindows ? '' : null) : dirname($real);
    return ['path' => $real, 'parent' => $parent, 'dirs' => $dirs, 'writable' => local_backup_can_write($real)];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        fb_reply(['error' => 'Invalid form token. Refresh the page and try again.'], 400);
    }
    $parentPath = (string)($_POST['path'] ?? '');
    $parent = ($isWindows && preg_match('/^([A-Za-z]):[\\\\\/]?$/', $parentPath, $m)) ? strtoupper($m[1]) . ':\\' : realpath($parentPath);
    $name = trim((string)($_POST['name'] ?? ''));
    if ($parent === false || !@is_dir($parent)) { fb_reply(['error' => 'Open a folder first.'], 400); }
    if ($name === '' || strlen($name) > 80 || $name === '.' || $name === '..' || preg_match('/[\\\\\/:*?"<>|]/', $name)) {
        fb_reply(['error' => 'Use a simple folder name (no \ / : * ? " < > |).'], 400);
    }
    $new = rtrim($parent, '\\/') . DIRECTORY_SEPARATOR . $name;
    if (file_exists($new)) { fb_reply(['error' => 'A folder with that name already exists.'], 400); }
    if (!@mkdir($new, 0775)) { fb_reply(['error' => 'Could not create the folder here. The drive may be write-protected or full. Try another location.'], 400); }
    fb_reply(fb_list($new, $isWindows));
}

if (isset($_GET['drives'])) {
    fb_reply(fb_drives_reply($isWindows));
}
fb_reply(fb_list(trim((string)($_GET['path'] ?? '')), $isWindows));
