<?php
// Official print header and signature block shared by Reports and the Audit log.
// The look comes from the .report-print-* / .rp-head-* / .rp-sign rules in assets/css/style.css.

function print_header_info(PDO $pdo): array {
    $logo = function (string $key) use ($pdo): string {
        $file = app_setting($pdo, $key, '');
        $dir = dirname(__DIR__) . '/assets/uploads/barangay-seals/';
        return preg_match('/\A[a-f0-9]{32}\.(?:png|jpg|webp)\z/i', $file) && is_file($dir . $file)
            ? 'assets/uploads/barangay-seals/' . $file : '';
    };
    $role = current_user()['role'] ?? '';
    return [
        'barangay'     => app_setting($pdo, 'barangay_name', BRGY_NAME),
        'municipality' => app_setting($pdo, 'barangay_municipality', BRGY_MUNI),
        'province'     => app_setting($pdo, 'barangay_province', BRGY_PROVINCE),
        'punong'       => app_setting($pdo, 'barangay_punong_barangay', ''),
        'prepared_by'  => (string)(current_user()['full_name'] ?? ''),
        'prepared_role'=> $role === 'admin' ? 'Administrator' : ($role === 'treasurer' ? 'Barangay Treasurer' : 'Barangay Secretary'),
        'seal_url'     => $logo('barangay_seal'),
        'left_logo_url'=> $logo('barangay_municipality_logo'),
    ];
}

/** Print-only header. $lines are already-plain text lines shown under the titles. */
function render_print_header(array $info, string $title, string $subtitle, array $lines = []): void { ?>
  <div class="report-print-header">
    <div class="rp-head-row">
      <div class="rp-head-logo"><?php if ($info['left_logo_url'] !== ''): ?><img src="<?= e($info['left_logo_url']) ?>" alt="Municipality Logo"><?php endif; ?></div>
      <div class="report-print-government">
        <div>REPUBLIC OF THE PHILIPPINES</div>
        <div>Province of <?= e($info['province']) ?></div>
        <div>Municipality of <?= e($info['municipality']) ?></div>
        <h2>BARANGAY <?= e(strtoupper($info['barangay'])) ?></h2>
      </div>
      <div class="rp-head-logo"><?php if ($info['seal_url'] !== ''): ?><img src="<?= e($info['seal_url']) ?>" alt="Barangay Logo"><?php endif; ?></div>
    </div>
    <div class="report-print-divider"></div>
    <h1><?= e($title) ?></h1>
    <h2><?= e($subtitle) ?></h2>
    <?php foreach ($lines as $line): ?><p><?= e($line) ?></p><?php endforeach; ?>
  </div>
<?php }

/** Print-only "Prepared by / Noted by" signature lines. */
function render_print_signatures(array $info): void { ?>
    <div class="rp-sign">
      <div>
        <div class="rp-sign-line"></div>
        <strong><?= e($info['prepared_by'] !== '' ? $info['prepared_by'] : ' ') ?></strong>
        <span>Prepared by &middot; <?= e($info['prepared_role']) ?></span>
      </div>
      <div>
        <div class="rp-sign-line"></div>
        <strong><?= e($info['punong'] !== '' ? $info['punong'] : ' ') ?></strong>
        <span>Punong Barangay · Noted by</span>
      </div>
    </div>
<?php }
