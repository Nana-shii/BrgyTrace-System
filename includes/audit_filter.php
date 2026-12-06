<?php
// Reads the Audit log filter (month, action, user, search) from $_GET.
// Used by audit.php (screen list) and audit_print.php (full printout) so both show the same entries.

function audit_filter_from_get(PDO $pdo): array {
    $month  = trim((string)($_GET['month'] ?? ''));    // format: YYYY-MM
    $action = trim((string)($_GET['action'] ?? ''));
    $user   = trim((string)($_GET['user'] ?? ''));     // user id, or "none"
    $q      = trim((string)($_GET['q'] ?? ''));
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) { $month = ''; }
    if ($user !== 'none' && !ctype_digit($user)) { $user = ''; }
    if (mb_strlen($q) > 80) { $q = mb_substr($q, 0, 80); }

    $where = [];
    $params = [];
    if ($month !== '') {
        $start = $month . '-01 00:00:00';
        $end   = date('Y-m-d H:i:s', strtotime($start . ' +1 month'));
        $where[] = 'a.created_at >= ? AND a.created_at < ?';
        array_push($params, $start, $end);
    }
    if ($action !== '') {
        $where[] = 'a.action = ?';
        $params[] = $action;
    }
    $userName = '';
    if ($user === 'none') {
        $where[] = 'a.user_id IS NULL';
        $userName = 'Not signed in';
    } elseif ($user !== '') {
        $where[] = 'a.user_id = ?';
        $params[] = (int)$user;
        $un = $pdo->prepare('SELECT username FROM users WHERE id = ?');
        $un->execute([(int)$user]);
        $userName = (string)$un->fetchColumn();
    }
    if ($q !== '') {
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $where[] = '(a.action LIKE ? OR a.detail LIKE ?)';
        array_push($params, $like, $like);
    }

    // Plain-language description of the filter, for the screen and the printed header.
    $parts = [];
    if ($action !== '')   { $parts[] = 'Action: ' . $action; }
    if ($userName !== '') { $parts[] = 'User: ' . $userName; }
    if ($q !== '')        { $parts[] = 'Search: "' . $q . '"'; }

    return [
        'month' => $month, 'action' => $action, 'user' => $user, 'q' => $q,
        'has_filter' => $month !== '' || $action !== '' || $user !== '' || $q !== '',
        'sql_where' => $where ? ' WHERE ' . implode(' AND ', $where) : '',
        'params' => $params,
        'month_label' => $month !== '' ? date('F Y', strtotime($month . '-01')) : '',
        'filter_label' => implode(' · ', $parts),
        'query' => array_filter(['month' => $month, 'action' => $action, 'user' => $user, 'q' => $q], fn($v) => $v !== ''),
    ];
}
