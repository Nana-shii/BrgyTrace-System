<?php
require_once __DIR__ . '/print_header.php';
// Cash tickets counted by piece per stub, and serial numbers of official receipts.

function ticket_price(PDO $pdo): int {
    return max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
}

function ticket_stub_size(PDO $pdo): int {
    return max(1, (int)app_setting($pdo, 'cash_ticket_stub_size', '200'));
}

/** Converts a running piece number (1, 2, 3, ...) to [stub, piece in stub]. */
function ticket_position(int $n, int $size): array {
    return [intdiv($n - 1, $size) + 1, ($n - 1) % $size + 1];
}

/** Running piece number of a piece in a stub. */
function ticket_running(int $stub, int $piece, int $size): int {
    return ($stub - 1) * $size + $piece;
}

/** "Stub 2 · pcs 21–30", or "Stub 1 · pc 196 to stub 2 · pc 5" when the payment crosses into the next stub. */
function ticket_text(int $start, int $end, int $size): string {
    [$s1, $p1] = ticket_position($start, $size);
    [$s2, $p2] = ticket_position($end, $size);
    if ($s1 === $s2) {
        return 'Stub ' . $s1 . ' · pcs ' . $p1 . '–' . $p2;
    }
    return 'Stub ' . $s1 . ' · pc ' . $p1 . ' to stub ' . $s2 . ' · pc ' . $p2;
}

/** The next free piece after the last cash-ticket payment, as [running number, stub, piece]. */
function ticket_next(PDO $pdo): array {
    $last = (int)$pdo->query('SELECT COALESCE(MAX(no_end), 0) FROM payments WHERE receipt_type = "Cash ticket"')->fetchColumn();
    $size = ticket_stub_size($pdo);
    [$stub, $piece] = ticket_position($last + 1, $size);
    return [$last + 1, $stub, $piece];
}

/** Digits of a serial number as an integer (spaces and dashes are ignored); null when it has no digits. */
function serial_int(?string $s): ?int {
    $d = preg_replace('/\D/', '', (string)$s);
    return ($d === '' || strlen($d) > 18) ? null : (int)$d;
}
