<?php
require_once __DIR__ . '/includes/auth.php';
require_role('secretary', 'admin');

$id = (int)($_GET['id'] ?? 0);

$st = $pdo->prepare('SELECT * FROM residents WHERE id = ?');
$st->execute([$id]);
$r = $st->fetch();

if (!$r) {
    http_response_code(404);
    exit('Resident not found.');
}

$certs = $pdo->prepare(
    'SELECT * FROM certificates WHERE resident_id = ? ORDER BY id DESC'
);
$certs->execute([$id]);
$certs = $certs->fetchAll();

$cases = $pdo->prepare(
    'SELECT b.*, p.party_role FROM blotter_parties p JOIN blotters b ON b.id = p.blotter_id WHERE p.resident_id = ? ORDER BY b.id DESC'
);
$cases->execute([$id]);
$cases = $cases->fetchAll();

$pending = count(array_filter(
    $cases,
    fn($c) => in_array($c['stage'], BLOTTER_OPEN_STAGES, true)
));

$page_title = 'Resident profile';
$page_sub = 'Records · Residents';
$active = 'residents';

include __DIR__ . '/includes/layout_top.php';
?>

<!-- UNIFIED RESIDENT PROFILE CARD -->
<div class="card-box resident-profile-card">

    <!-- RESIDENT INFORMATION -->
    <section class="resident-profile-info">

        <div class="resident-profile-heading">
            <h2><?= e(full_name($r)) ?></h2>

            <?php if ($pending): ?>
                <span class="pill pill-red">Pending case</span>
            <?php endif; ?>
        </div>

       <div class="resident-profile-details">

    <div class="resident-detail-item">
        <span>Birthdate</span>
        <strong><?= e(date('F j, Y', strtotime($r['birthdate']))) ?></strong>
    </div>

    <div class="resident-detail-item">
        <span>Sex</span>
        <strong><?= e($r['sex']) ?></strong>
    </div>

    <div class="resident-detail-item">
        <span>Civil Status</span>
        <strong><?= e($r['civil_status']) ?></strong>
    </div>

    <div class="resident-detail-item">
        <span>Purok</span>
        <strong><?= e($r['purok']) ?></strong>
    </div>

    <div class="resident-detail-item">
        <span>Address</span>
        <strong><?= e($r['address'] ?: '—') ?></strong>
    </div>

    <div class="resident-detail-item">
        <span>Contact</span>
        <strong><?= e($r['contact'] ?: '—') ?></strong>
    </div>

</div>

        <div class="resident-profile-actions">

            <?php if (current_user()['role'] === 'secretary'): ?>

                <a class="btn btn-teal"
                   href="issue.php?resident_id=<?= $id ?>">
                    Issue certificate
                </a>

            <?php endif; ?>

            <a class="btn btn-outline-teal"
               href="residents.php">
                Back
            </a>

        </div>

    </section>

    <!-- DIVIDER -->
    <div class="resident-profile-divider"></div>

    <!-- TWO COLUMN HISTORY -->
    <div class="resident-profile-history">

        <!-- BLOTTTER HISTORY -->
        <section class="resident-history-section">

            <h2>Blotter history</h2>

            <div class="table-responsive">

                <table class="table-b">

                    <thead>
                        <tr>
                            <th>Case</th>
                            <th>Date</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($cases as $c): ?>

                            <tr>

                                <td>
                                    <?php if (current_user()['role'] === 'secretary'): ?>

                                        <a href="blotter_case.php?id=<?= (int)$c['id'] ?>">
                                            BL-<?= str_pad($c['id'], 4, '0', STR_PAD_LEFT) ?>
                                        </a>

                                    <?php else: ?>

                                        BL-<?= str_pad($c['id'], 4, '0', STR_PAD_LEFT) ?>

                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?= e(date('M j, Y', strtotime($c['incident_date']))) ?>
                                </td>

                                <td>
                                    <span class="pill <?= in_array($c['stage'], BLOTTER_OPEN_STAGES, true) ? 'pill-red' : 'pill-grey' ?>">
                                        <?= e($c['party_role'] . ' · ' . blotter_stage_label($c['stage'])) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$cases): ?>

                            <tr>
                                <td colspan="3" class="text-secondary text-center py-3">
                                    No cases on record.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

        <!-- CERTIFICATES ISSUED -->
        <section class="resident-history-section">

            <h2>Certificates issued</h2>

            <div class="table-responsive">

                <table class="table-b">

                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                        <?php foreach ($certs as $c): ?>

                            <tr>

                                <td>
                                    <?= e(date('M j, Y', strtotime($c['created_at']))) ?>
                                </td>

                                <td>
                                    <?= e($c['cert_type']) ?>
                                </td>

                                <td>
                                    <?= status_pill($c) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                        <?php if (!$certs): ?>

                            <tr>
                                <td colspan="3" class="text-secondary text-center py-3">
                                    No certificates yet.
                                </td>
                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </section>

    </div>

</div>

<?php include __DIR__ . '/includes/layout_bottom.php'; ?>