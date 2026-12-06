<?php
require_once __DIR__ . '/print_header.php';
// Cash tickets counted by piece per stub, the treasurer's own entries, and the monthly RCD and RAAF.

const TREASURY_FORMS = ['Cash ticket' => 'Cash tickets', 'OR' => 'Official receipts (AF 51)', 'LBP check' => 'LBP checks'];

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

// ---------------------------------------------------------------------
// Monthly figures
// ---------------------------------------------------------------------

/** Splits a list of integer ranges [[a, b], ...] after removing the numbers in $used; returns the remaining ranges. */
function ranges_subtract(array $ranges, array $used): array {
    sort($used);
    $out = [];
    foreach ($ranges as [$a, $b]) {
        $cur = $a;
        foreach ($used as $u) {
            if ($u < $cur || $u > $b) { continue; }
            if ($u > $cur) { $out[] = [$cur, $u - 1]; }
            $cur = $u + 1;
        }
        if ($cur <= $b) { $out[] = [$cur, $b]; }
    }
    return $out;
}

function ranges_summary(array $ranges): array {
    if (!$ranges) { return ['qty' => 0, 'from' => null, 'to' => null]; }
    $qty = 0; $from = PHP_INT_MAX; $to = 0;
    foreach ($ranges as [$a, $b]) { $qty += $b - $a + 1; $from = min($from, $a); $to = max($to, $b); }
    return ['qty' => $qty, 'from' => $from, 'to' => $to];
}

function numbers_summary(array $nums): array {
    if (!$nums) { return ['qty' => 0, 'from' => null, 'to' => null]; }
    return ['qty' => count($nums), 'from' => min($nums), 'to' => max($nums)];
}

/** Expands ranges to numbers (forms are issued one by one, so the lists stay small). */
function ranges_numbers(array $ranges): array {
    $out = [];
    foreach ($ranges as [$a, $b]) {
        if ($b - $a > 20000) { $b = $a + 20000; }
        for ($n = $a; $n <= $b; $n++) { $out[] = $n; }
    }
    return $out;
}

/**
 * Everything the RCD and RAAF of one month need.
 * Flagged receipts are left out until the secretary and treasurer correct them.
 */
function treasury_month(PDO $pdo, string $month): array {
    $start = $month . '-01';
    $end = date('Y-m-t', strtotime($start));
    $price = ticket_price($pdo);

    $payments = $pdo->prepare('SELECT p.*, (SELECT GROUP_CONCAT(c.cert_type SEPARATOR ", ") FROM certificates c WHERE c.payment_id = p.id) AS certs
                               FROM payments p WHERE p.date_paid <= ? AND p.treasurer_status <> "Flagged" ORDER BY p.date_paid, p.no_start');
    $payments->execute([$end]);
    $payments = $payments->fetchAll();
    $moves = $pdo->prepare('SELECT * FROM form_movements WHERE move_date <= ? ORDER BY move_date, id');
    $moves->execute([$end]);
    $moves = $moves->fetchAll();
    $deposits = $pdo->prepare('SELECT * FROM bank_deposits WHERE deposit_date <= ? ORDER BY deposit_date, id');
    $deposits->execute([$end]);
    $deposits = $deposits->fetchAll();

    $in = static fn(string $d): bool => $d >= $start && $d <= $end;
    $before = static fn(string $d): bool => $d < $start;

    // ---- A. collections of the month ----
    $collections = [];
    $byDay = [];
    foreach ($payments as $p) {
        if (!$in($p['date_paid'])) { continue; }
        $key = $p['date_paid'] . '|' . $p['receipt_type'];
        if (!isset($byDay[$key])) {
            $byDay[$key] = ['date' => $p['date_paid'], 'type' => $p['receipt_type'], 'pcs' => 0, 'nums' => [], 'amount' => 0.0];
        }
        $byDay[$key]['amount'] += (float)$p['amount'];
        if ($p['receipt_type'] === 'Cash ticket') {
            $byDay[$key]['pcs'] += (int)$p['no_end'] - (int)$p['no_start'] + 1;
        } else {
            $byDay[$key]['nums'][] = (int)$p['no_start'];
        }
    }
    foreach ($byDay as $d) {
        if ($d['type'] === 'Cash ticket') {
            $collections[] = ['date' => $d['date'], 'form' => 'Cash tickets coll. ' . $d['pcs'] . ' pcs @ ' . number_format($price, 2) . ' (certificate fees)',
                              'from' => '', 'to' => '', 'amount' => $d['amount']];
        } else {
            $collections[] = ['date' => $d['date'], 'form' => 'Official receipts (certificate fees)',
                              'from' => (string)min($d['nums']), 'to' => (string)max($d['nums']), 'amount' => $d['amount']];
        }
    }
    foreach ($moves as $m) {
        if ($m['movement'] !== 'Issued for other fees' || !$in($m['move_date'])) { continue; }
        $label = $m['form_type'] === 'Cash ticket' ? 'Cash tickets coll. ' . (int)$m['qty'] . ' pcs @ ' . number_format($price, 2)
            : ($m['form_type'] === 'OR' ? 'Official receipts' : 'LBP checks');
        $collections[] = ['date' => $m['move_date'], 'form' => $label . ($m['nature'] ? ' (' . $m['nature'] . ')' : ''),
                          'from' => (string)($m['serial_from'] ?? ''), 'to' => (string)($m['serial_to'] ?? ''), 'amount' => (float)$m['amount']];
    }
    usort($collections, static fn($a, $b) => strcmp($a['date'], $b['date']));
    $collected = array_sum(array_column($collections, 'amount'));

    // ---- B. deposits and C. summary ----
    $monthDeposits = array_values(array_filter($deposits, static fn($d) => $in($d['deposit_date'])));
    $deposited = array_sum(array_map(static fn($d) => (float)$d['amount'], $monthDeposits));
    $priorCollected = 0.0;
    foreach ($payments as $p) { if ($before($p['date_paid'])) { $priorCollected += (float)$p['amount']; } }
    foreach ($moves as $m) { if ($m['movement'] === 'Issued for other fees' && $before($m['move_date'])) { $priorCollected += (float)$m['amount']; } }
    $priorDeposited = 0.0;
    foreach ($deposits as $d) { if ($before($d['deposit_date'])) { $priorDeposited += (float)$d['amount']; } }
    $beginningCash = round($priorCollected - $priorDeposited, 2);

    // ---- RAAF: one row per accountable form ----
    $raaf = [];
    // Cash tickets are counted by piece only.
    $tk = ['beg' => 0, 'rec' => 0, 'iss' => 0];
    foreach ($moves as $m) {
        if ($m['form_type'] !== 'Cash ticket') { continue; }
        $q = (int)$m['qty'];
        if ($m['movement'] === 'Beginning balance') { $tk['beg'] += $q; }
        elseif ($m['movement'] === 'Received') { if ($before($m['move_date'])) { $tk['beg'] += $q; } else { $tk['rec'] += $q; } }
        else { if ($before($m['move_date'])) { $tk['beg'] -= $q; } else { $tk['iss'] += $q; } }
    }
    foreach ($payments as $p) {
        if ($p['receipt_type'] !== 'Cash ticket') { continue; }
        $q = (int)$p['no_end'] - (int)$p['no_start'] + 1;
        if ($before($p['date_paid'])) { $tk['beg'] -= $q; } else { $tk['iss'] += $q; }
    }
    $tk['end'] = $tk['beg'] + $tk['rec'] - $tk['iss'];
    $raaf['Cash ticket'] = ['qty' => $tk, 'value' => $price];

    // Official receipts and checks are counted by serial number.
    foreach (['OR', 'LBP check'] as $form) {
        $stockBefore = []; $received = [];
        $usedBefore = []; $usedIn = [];
        foreach ($moves as $m) {
            if ($m['form_type'] !== $form) { continue; }
            $a = serial_int($m['serial_from']); $b = serial_int($m['serial_to']);
            if ($a === null) { continue; }
            $b = ($b === null || $b < $a) ? $a : $b;
            if ($m['movement'] === 'Beginning balance' || ($m['movement'] === 'Received' && $before($m['move_date']))) { $stockBefore[] = [$a, $b]; }
            elseif ($m['movement'] === 'Received') { $received[] = [$a, $b]; }
            else {
                foreach (ranges_numbers([[$a, $b]]) as $n) {
                    if ($before($m['move_date'])) { $usedBefore[] = $n; } else { $usedIn[] = $n; }
                }
            }
        }
        if ($form === 'OR') {
            foreach ($payments as $p) {
                if ($p['receipt_type'] !== 'OR') { continue; }
                if ($before($p['date_paid'])) { $usedBefore[] = (int)$p['no_start']; } else { $usedIn[] = (int)$p['no_start']; }
            }
        }
        $begRanges = ranges_subtract($stockBefore, $usedBefore);
        $endRanges = ranges_subtract(array_merge($begRanges, $received), $usedIn);
        $raaf[$form] = [
            'beg' => ranges_summary($begRanges),
            'rec' => ranges_summary($received),
            'iss' => numbers_summary($usedIn),
            'end' => ranges_summary($endRanges),
        ];
    }

    return [
        'month' => $month, 'start' => $start, 'end' => $end, 'price' => $price,
        'collections' => $collections, 'collected' => $collected,
        'deposits' => $monthDeposits, 'deposited' => $deposited,
        'beginning_cash' => $beginningCash, 'ending_cash' => round($beginningCash + $collected - $deposited, 2),
        'raaf' => $raaf,
        'unconfirmed' => (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE treasurer_status = 'Pending' AND date_paid BETWEEN '$start' AND '$end'")->fetchColumn(),
        'flagged' => (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE treasurer_status = 'Flagged' AND date_paid BETWEEN '$start' AND '$end'")->fetchColumn(),
    ];
}

function treasury_num(?int $n): string {
    return $n === null ? '' : (string)$n;
}

function treasury_money(float $v, bool $blankZero = false): string {
    return ($blankZero && abs($v) < 0.005) ? '' : number_format($v, 2);
}

// ---------------------------------------------------------------------
// Printed forms (portrait). Same layout as the treasurer's paper forms.
// ---------------------------------------------------------------------

function treasury_form_head(PDO $pdo, string $title, array $data, string $numberLabel): void {
    $info = print_header_info($pdo);
    $treasurer = app_setting($pdo, 'barangay_treasurer', '');
    ?>
    <div class="tf-head">
      <?php if ($info['seal_url'] !== ''): ?><img class="tf-logo" src="<?= e($info['seal_url']) ?>" alt=""><?php endif; ?>
      <div class="tf-title"><?= e($title) ?></div>
      <div class="tf-brgy">Barangay <?= e(strtoupper($info['barangay'])) ?></div>
      <div class="tf-month">For the Month of <?= e(strtoupper(date('F', strtotime($data['start'])))) ?> 1–<?= e(date('t, Y', strtotime($data['start']))) ?></div>
    </div>
    <table class="tf-meta">
      <tr><td>Accountable Officer: <strong><?= e(strtoupper($treasurer)) ?></strong></td><td class="text-end"><?= e($numberLabel) ?>: <span class="tf-blank"></span></td></tr>
      <tr><td>Barangay: <strong><?= e(strtoupper($info['barangay'])) ?></strong> · Municipality: <strong><?= e(strtoupper($info['municipality'])) ?></strong> · Province: <strong><?= e(strtoupper($info['province'])) ?></strong></td>
          <td class="text-end">Date: <strong><?= e(date('F j, Y', strtotime($data['end']))) ?></strong></td></tr>
    </table>
    <?php
}

function render_raaf(PDO $pdo, array $data): void {
    $treasurer = app_setting($pdo, 'barangay_treasurer', '');
    $tk = $data['raaf']['Cash ticket']['qty'];
    $v = $data['raaf']['Cash ticket']['value'];
    $cell = static fn($s) => '<td>' . e((string)$s) . '</td>';
    $pcs = static fn(int $q) => $q ? $q . ' pcs' : '';
    ?>
    <div class="tf-sheet tf-raaf">
      <?php treasury_form_head($pdo, 'Report of Accountability for Accountable Forms', $data, 'RAAF No.'); ?>
      <table class="tf-table">
        <thead>
          <tr><th colspan="3">Accountable Forms</th><th colspan="3">Beginning Balance</th><th colspan="3">Receipt</th><th colspan="3">Issuance</th><th colspan="3">Ending Balance</th></tr>
          <tr><th rowspan="2">Name of Form</th><th rowspan="2">Face Value</th><th rowspan="2"></th>
              <th rowspan="2">Qty.</th><th colspan="2">Inclusive Serial Nos.</th>
              <th rowspan="2">Qty.</th><th colspan="2">Inclusive Serial Nos.</th>
              <th rowspan="2">Qty.</th><th colspan="2">Inclusive Serial Nos.</th>
              <th rowspan="2">Qty.</th><th colspan="2">Inclusive Serial Nos.</th></tr>
          <tr><th>From</th><th>To</th><th>From</th><th>To</th><th>From</th><th>To</th><th>From</th><th>To</th></tr>
        </thead>
        <tbody>
          <tr class="tf-group"><td colspan="15">A. With face value</td></tr>
          <tr><td>Cash tickets</td><td><?= number_format($v, 2) ?></td><td></td>
              <?= $cell($pcs($tk['beg'])) ?><td colspan="2" class="text-end"><?= treasury_money($tk['beg'] * $v, true) ?></td>
              <?= $cell($pcs($tk['rec'])) ?><td colspan="2" class="text-end"><?= treasury_money($tk['rec'] * $v, true) ?></td>
              <?= $cell($pcs($tk['iss'])) ?><td colspan="2" class="text-end"><?= treasury_money($tk['iss'] * $v, true) ?></td>
              <?= $cell($pcs($tk['end'])) ?><td colspan="2" class="text-end"><?= treasury_money($tk['end'] * $v, true) ?></td></tr>
          <tr class="tf-group"><td colspan="15">B. Without face value</td></tr>
          <?php foreach (['OR' => 'AF 51 (Official Receipt)', 'LBP check' => 'LBP checks'] as $form => $label): $r = $data['raaf'][$form]; ?>
          <tr><td><?= e($label) ?></td><td></td><td></td>
            <?php foreach (['beg', 'rec', 'iss', 'end'] as $k): ?>
              <?= $cell($pcs($r[$k]['qty'])) ?><?= $cell(treasury_num($r[$k]['from'])) ?><?= $cell(treasury_num($r[$k]['to'])) ?>
            <?php endforeach; ?></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <table class="tf-sign">
        <tr>
          <td><strong>A. Certification</strong><p>I hereby certify that the foregoing is a true statement of all accountable forms received and issued during the period above stated and that the beginning and ending balances are correct.</p>
            <div class="tf-sigline"><span></span>Deputized Barangay Collector</div><div class="tf-sigline tf-date"><span></span>Date</div></td>
          <td><strong>B. Certification</strong><p>I hereby certify to the correctness of the above entries and that the ending balances physically exist per count made on ____________. I further certify that all the items enumerated in the “receipt” portion are the only items issued by this Office.</p>
            <div class="tf-sigline"><span><?= e(strtoupper($treasurer)) ?></span>Barangay Treasurer</div><div class="tf-sigline tf-date"><span><?= e(date('m/d/Y', strtotime($data['end']))) ?></span>Date</div></td>
        </tr>
      </table>
    </div>
    <?php
}

function render_rcd(PDO $pdo, array $data): void {
    $treasurer = app_setting($pdo, 'barangay_treasurer', '');
    $rows = max(6, count($data['collections']));
    $depRows = max(4, count($data['deposits']));
    $tk = $data['raaf']['Cash ticket']['qty'];
    ?>
    <div class="tf-sheet tf-rcd">
      <?php treasury_form_head($pdo, 'Report on Collections and Deposits', $data, 'RCD No.'); ?>
      <table class="tf-table">
        <thead><tr class="tf-group"><td colspan="5">A. Collections</td></tr>
          <tr><th style="width:14%">Date</th><th>Type of Form</th><th style="width:13%">From</th><th style="width:13%">To</th><th style="width:16%">Amount</th></tr></thead>
        <tbody>
        <?php for ($i = 0; $i < $rows; $i++): $c = $data['collections'][$i] ?? null; ?>
          <tr><td><?= $c ? e(date('m/d/Y', strtotime($c['date']))) : '&nbsp;' ?></td><td><?= $c ? e($c['form']) : '' ?></td>
              <td><?= $c ? e($c['from']) : '' ?></td><td><?= $c ? e($c['to']) : '' ?></td><td class="text-end"><?= $c ? treasury_money($c['amount']) : '' ?></td></tr>
        <?php endfor; ?>
          <tr class="tf-total"><td colspan="4" class="text-end">TOTAL</td><td class="text-end"><?= treasury_money($data['collected']) ?></td></tr>
        </tbody>
      </table>
      <table class="tf-table">
        <thead><tr class="tf-group"><td colspan="3">B. Remittances / Deposits</td></tr>
          <tr><th style="width:14%">Date</th><th>Reference (deposit slip no.)</th><th style="width:16%">Amount</th></tr></thead>
        <tbody>
        <?php for ($i = 0; $i < $depRows; $i++): $d = $data['deposits'][$i] ?? null; ?>
          <tr><td><?= $d ? e(date('m/d/Y', strtotime($d['deposit_date']))) : '&nbsp;' ?></td><td><?= $d ? e($d['slip_no']) : '' ?></td><td class="text-end"><?= $d ? treasury_money((float)$d['amount']) : '' ?></td></tr>
        <?php endfor; ?>
          <tr class="tf-total"><td colspan="2" class="text-end">TOTAL</td><td class="text-end"><?= treasury_money($data['deposited']) ?></td></tr>
        </tbody>
      </table>
      <table class="tf-table tf-summary">
        <thead><tr class="tf-group"><td colspan="2">C. Summary of Collections and Remittances / Deposits</td></tr></thead>
        <tbody>
          <tr><td>Beginning Balance</td><td class="text-end">₱ <?= treasury_money($data['beginning_cash']) ?></td></tr>
          <tr><td>Add: Collections — Cash</td><td class="text-end">₱ <?= treasury_money($data['collected']) ?></td></tr>
          <tr><td class="ps-4">Checks</td><td class="text-end">₱</td></tr>
          <tr class="tf-total"><td>Total</td><td class="text-end">₱ <?= treasury_money($data['beginning_cash'] + $data['collected']) ?></td></tr>
          <tr><td>Less: Remittance / Deposits to Cashier, Treasurer / Depository Bank</td><td class="text-end">₱ <?= treasury_money($data['deposited']) ?></td></tr>
          <tr class="tf-total"><td>Balance</td><td class="text-end">₱ <?= treasury_money($data['ending_cash']) ?></td></tr>
        </tbody>
      </table>
      <table class="tf-table">
        <thead><tr class="tf-group"><td colspan="5">D. Accountability for Accountable Forms</td></tr>
          <tr><th>Name of Form</th><th>Beginning Balance</th><th>Receipt</th><th>Issued</th><th>Ending Balance</th></tr></thead>
        <tbody>
          <tr><td>Cash tickets (<?= number_format($data['price'], 2) ?>)</td><td><?= $tk['beg'] ?> pcs</td><td><?= $tk['rec'] ?> pcs</td><td><?= $tk['iss'] ?> pcs</td><td><?= $tk['end'] ?> pcs</td></tr>
          <?php foreach (['OR' => 'AF 51 (Official Receipt)', 'LBP check' => 'LBP checks'] as $form => $label): $r = $data['raaf'][$form]; ?>
            <tr><td><?= e($label) ?></td>
              <?php foreach (['beg', 'rec', 'iss', 'end'] as $k): $x = $r[$k]; ?>
                <td><?= $x['qty'] ? e($x['from'] . '–' . $x['to'] . ' (' . $x['qty'] . ')') : '' ?></td>
              <?php endforeach; ?></tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <table class="tf-sign">
        <tr>
          <td><strong>Certification</strong><p>I hereby certify that the foregoing report of collection, deposits and accountability for accountable forms is true and correct.</p>
            <div class="tf-sigline"><span><?= e(strtoupper($treasurer)) ?></span>Name and Signature, Accountable Officer</div><div class="tf-sigline tf-date"><span><?= e(date('m/d/Y', strtotime($data['end']))) ?></span>Date</div></td>
          <td><strong>Verification and Acknowledgement</strong><p>I hereby certify that the foregoing report of collections has been verified and acknowledgement receipt of ____________.</p>
            <div class="tf-sigline"><span></span>Name and Signature</div><div class="tf-sigline tf-date"><span></span>Date</div></td>
        </tr>
      </table>
    </div>
    <?php
}
