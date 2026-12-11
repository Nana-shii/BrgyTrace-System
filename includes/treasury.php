<?php
require_once __DIR__ . '/print_header.php';
// Cash tickets are counted by piece within each stub; official receipts by their serial number.
// The treasurer sets the stub in use, because the same tickets are also used for fees other than certificates.

function ticket_price(PDO $pdo): int {
    return max(1, (int)app_setting($pdo, 'cash_ticket_price', '10'));
}

function ticket_stub_size(PDO $pdo): int {
    return max(1, (int)app_setting($pdo, 'cash_ticket_stub_size', '200'));
}

/** Stub in use, as set by the treasurer: ['stub' => int, 'first_piece' => int, 'saved_at' => string, 'set' => bool]. */
function ticket_stub_setting(PDO $pdo): array {
    $j = json_decode((string)app_setting($pdo, 'cash_ticket_stub', ''), true);
    if (is_array($j) && (int)($j['stub'] ?? 0) > 0) {
        return ['stub' => (int)$j['stub'], 'first_piece' => max(1, (int)($j['first_piece'] ?? 1)),
                'saved_at' => (string)($j['saved_at'] ?? ''), 'set' => true];
    }
    return ['stub' => 1, 'first_piece' => 1, 'saved_at' => '', 'set' => false];
}

/** Text of a range of pieces: "Stub 2 · pcs 21–30", or "Stub 1 · pcs 196–200; Stub 2 · pcs 1–5" across two stubs. */
function ticket_text(array $segments): string {
    $parts = [];
    foreach ($segments as [$stub, $a, $b]) {
        $parts[] = 'Stub ' . $stub . ' · ' . ($a === $b ? 'pc ' . $a : 'pcs ' . $a . '–' . $b);
    }
    return implode('; ', $parts);
}

/**
 * Pieces of a range that starts at $piece of $stub, as [[stub, first, last], ...].
 * A range that passes the last piece of the stub continues at piece 1 of the next stub.
 */
function ticket_segments(int $stub, int $piece, int $pieces, int $size): array {
    $segments = [];
    while ($pieces > 0) {
        $last = min($size, $piece + $pieces - 1);
        $segments[] = [$stub, $piece, $last];
        $pieces -= $last - $piece + 1;
        $stub++; $piece = 1;
    }
    return $segments;
}

/** Pieces held by a cash-ticket payment, as [[stub, first, last], ...]. Series "1→2" means it crosses from stub 1 into stub 2. */
function payment_segments(array $p): array {
    if (($p['receipt_type'] ?? '') !== 'Cash ticket' || !preg_match('/\A(\d+)(?:→(\d+))?\z/u', (string)$p['series'], $m)) {
        return [];
    }
    $start = (int)$p['no_start'];
    $end = (int)($p['no_end'] ?? $p['no_start']);
    if (empty($m[2])) {
        return [[(int)$m[1], $start, $end]];
    }
    $pieces = (int)($p['pieces'] ?? 0);
    $firstLast = $start + ($pieces - $end) - 1;   // pieces in the first stub = all pieces - pieces in the second
    return [[(int)$m[1], $start, $firstLast], [(int)$m[2], 1, $end]];
}

/** Number of pieces of a cash-ticket payment. */
function payment_pieces(array $p): int {
    if (!empty($p['pieces'])) { return (int)$p['pieces']; }
    $n = 0;
    foreach (payment_segments($p) as [, $a, $b]) { $n += $b - $a + 1; }
    return $n ?: max(1, (int)($p['no_end'] ?? $p['no_start']) - (int)$p['no_start'] + 1);
}

/** All cash-ticket pieces already recorded, as [[stub, first, last, date_paid, payment id], ...]. */
function ticket_recorded(PDO $pdo): array {
    $rows = $pdo->query("SELECT id, receipt_type, series, no_start, no_end, pieces, date_paid, recorded_at
                         FROM payments WHERE receipt_type = 'Cash ticket'")->fetchAll();
    $out = [];
    foreach ($rows as $p) {
        foreach (payment_segments($p) as [$s, $a, $b]) {
            $out[] = [$s, $a, $b, $p['date_paid'], (int)$p['id'], (string)$p['recorded_at']];
        }
    }
    return $out;
}

/**
 * Suggested first piece for the next cash-ticket payment: ['stub' => int|null, 'piece' => int, 'used_up' => int|null].
 * The stub comes from the treasurer's setting; it moves to the next stub only when a payment already continued into it.
 * The piece is one after the highest piece recorded in that stub, or the treasurer's first piece if that is later.
 * When the stub is used up and the treasurer has not set a new one, stub is null and the secretary is asked for it.
 */
function ticket_suggestion(PDO $pdo): array {
    $set = ticket_stub_setting($pdo);
    $size = ticket_stub_size($pdo);
    $recorded = ticket_recorded($pdo);
    $stub = $set['stub'];
    if (!$set['set'] && $recorded) {
        $stub = max(array_column($recorded, 0));   // no setting yet: continue in the last stub used
    }
    // A payment that crossed into the next stub after the treasurer's setting means that stub is now in use.
    for ($guard = 0; $guard < 50; $guard++) {
        $moved = false;
        foreach ($recorded as [$s, , , , , $at]) {
            if ($s === $stub + 1 && $at >= $set['saved_at']) { $stub++; $moved = true; break; }
        }
        if (!$moved) { break; }
    }
    $last = 0;
    foreach ($recorded as [$s, , $b]) {
        if ($s === $stub) { $last = max($last, $b); }
    }
    $piece = $last + 1;
    if ($stub === $set['stub']) { $piece = max($piece, $set['first_piece']); }
    if ($piece > $size) {
        return ['stub' => null, 'piece' => 1, 'used_up' => $stub];
    }
    return ['stub' => $stub, 'piece' => $piece, 'used_up' => null];
}

/** The first recorded range that overlaps one of $segments in the same stub, as [stub, x, y, a, b, date] or null. */
function ticket_overlap(PDO $pdo, array $segments): ?array {
    foreach ($segments as [$stub, $x, $y]) {
        foreach (ticket_recorded($pdo) as [$s, $a, $b, $date]) {
            if ($s === $stub && $a <= $y && $b >= $x) {
                return [$stub, $x, $y, $a, $b, $date];
            }
        }
    }
    return null;
}

/** Digits of a serial number as an integer (spaces and dashes are ignored); null when it has no digits. */
/** OR number as compared for duplicates: digits only (spaces and dashes removed), without leading zeros. */
function or_norm(?string $s): ?string {
    $d = preg_replace('/\D/', '', (string)$s);
    if ($d === '' || strlen($d) > 24) {
        return null;
    }
    $d = ltrim($d, '0');
    return $d === '' ? '0' : $d;
}

/**
 * The certificate an OR number was already used for (control number, or request number if it has none),
 * or null. Any recorded OR counts, whether or not its certificate is printed.
 */
function or_used_by(PDO $pdo, string $orNorm, ?int $orInt): ?string {
    $st = $pdo->prepare("SELECT p.id, p.date_paid, c.id AS cert_id, c.control_no, r.first_name, r.middle_name, r.last_name, r.suffix
                         FROM payments p LEFT JOIN certificates c ON c.payment_id = p.id LEFT JOIN residents r ON r.id = p.resident_id
                         WHERE p.receipt_type = 'OR' AND (p.or_number_norm = ? OR (p.or_number_norm IS NULL AND p.no_start = ?))
                         ORDER BY p.id LIMIT 1");
    $st->execute([$orNorm, $orInt ?? -1]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }
    $cert = $r['control_no'] ?: ($r['cert_id'] ? 'BT-' . str_pad((string)$r['cert_id'], 4, '0', STR_PAD_LEFT) : 'another payment');
    $who = $r['last_name'] !== null ? full_name($r) . ', ' : '';
    return $cert . ' (' . $who . date('M j, Y', strtotime((string)$r['date_paid'])) . ')';
}

function or_used_message(string $orNo, string $usedFor): string {
    return 'OR ' . $orNo . ' was already used for certificate ' . $usedFor . '. Check the receipt from the treasurer.';
}

function serial_int(?string $s): ?int {
    $d = preg_replace('/\D/', '', (string)$s);
    return ($d === '' || strlen($d) > 18) ? null : (int)$d;
}
