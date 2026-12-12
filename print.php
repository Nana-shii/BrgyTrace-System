<?php
require_once __DIR__ . '/includes/auth.php';
require_secretary();

$json = static function (int $status, array $data): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') !== 'record_print') {
        $json(400, ['ok' => false, 'error' => 'Invalid print action.']);
    }
    $id = (int)filter_var($_POST['id'] ?? 0, FILTER_VALIDATE_INT);
    $st = $pdo->prepare('SELECT c.id, c.control_no, c.cert_type, r.first_name, r.middle_name, r.last_name, r.suffix
                         FROM certificates c JOIN residents r ON r.id = c.resident_id WHERE c.id = ? AND c.status = "Issued"');
    $st->execute([$id]);
    $c = $st->fetch();
    if (!$c) {
        $json(404, ['ok' => false, 'error' => 'Issued certificate not found.']);
    }
    $reason = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);
    $printedAt = now();
    $pdo->beginTransaction();
    $n = $pdo->prepare('SELECT COALESCE(MAX(print_no), 0) FROM certificate_prints WHERE certificate_id = ? FOR UPDATE');
    $n->execute([$id]);
    $printNo = (int)$n->fetchColumn() + 1;
    if ($printNo > 1 && $reason === '') {
        $pdo->rollBack();
        $json(422, ['ok' => false, 'error' => 'A reprint needs a reason.']);
    }
    $pdo->prepare('INSERT INTO certificate_prints (certificate_id, print_no, reason, printed_by, printed_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $printNo, $printNo > 1 ? $reason : null, current_user()['id'], $printedAt]);
    $pdo->prepare('UPDATE certificates SET printed_at = ? WHERE id = ?')->execute([$printedAt, $id]);
    $pdo->commit();
    $label = cert_number($c) . ' · ' . $c['cert_type'] . ' · ' . full_name($c);
    audit($pdo, $printNo > 1 ? 'Certificate reprinted' : 'Certificate printed',
        $label . ($printNo > 1 ? ' · print no. ' . $printNo . ' · reason: ' . $reason : ''));
    $json(200, ['ok' => true, 'print_no' => $printNo, 'reprint' => $printNo > 1, 'printed_at' => date('M j, Y, g:i A', strtotime($printedAt))]);
}

redirect('template.php?id=' . (int)($_GET['id'] ?? 0));
