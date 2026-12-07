<?php
$detailsLabels = ['applicant_name' => 'Nama pemohon', 'applicant_email' => 'Emel', 'applicant_phone_number' => 'Telefon',
    'applicant_department' => 'Jabatan', 'applicant_position' => 'Jawatan', 'room' => 'Bilik', 'reservation_date' => 'Tarikh tempahan',
    'purpose' => 'Tujuan', 'attendee_count' => 'Bilangan peserta', 'chairperson' => 'Pengerusi',
    'rejection_reason' => 'Sebab penolakan terakhir', 'cancellation_reason' => 'Sebab pembatalan terakhir',
    'created_at' => 'Dicipta (UTC)', 'updated_at' => 'Dikemas kini (UTC)', 'deleted_at' => 'Dipadam (UTC)'];
$actions = $record['deleted_at'] !== null ? ['restore' => 'Pulihkan tempahan'] : (match ($record['status']) {
    'pending' => ['approve' => 'Luluskan tempahan', 'reject' => 'Tolak tempahan', 'cancel' => 'Batalkan tempahan'],
    'approved' => ['cancel' => 'Batalkan tempahan'],
    'rejected', 'cancelled' => ['reopen' => 'Buka semula permohonan'],
}) + ['delete' => 'Padam tempahan'];
$actionHelp = [
    'approve' => 'Luluskan tempahan ini? Kekosongan bilik akan disemak sebelum tempahan disimpan.',
    'reject' => 'Tolak permohonan ini? Permohonan boleh dibuka semula kemudian.',
    'cancel' => 'Batalkan tempahan ini? Sesi yang diluluskan akan dibuka kepada permohonan lain.',
    'reopen' => 'Buka semula permohonan ini? Statusnya akan kembali kepada menunggu pengesahan.',
    'delete' => 'Padam tempahan ini daripada senarai aktif? Rekodnya masih boleh dipulihkan.',
    'restore' => 'Pulihkan tempahan ini? Kekosongan bilik akan disemak semula jika tempahan berstatus diluluskan.',
];
$showValue = static fn (string $field) => $record[$field] === null || $record[$field] === '' ? '—' : $record[$field];
?>
<a class="back-link" href="?page=admin-reservations"><?= $icon('left', 16) ?> Rekod tempahan</a>
<header class="page-heading detail-heading">
    <div>
        <p class="eyebrow">Tempahan #<?= $escape($record['id']) ?></p>
        <h1><?= $escape($record['purpose'] ?: 'Butiran tempahan') ?></h1>
        <p><?= $escape($record['room']) ?> · <?= $escape($dateLabel($record['reservation_date'], true)) ?></p>
    </div>
    <div class="button-row"><?= $badge($record['status'], $statusLabels[$record['status']]) ?><?php if ($record['deleted_at'] !== null): ?><?= $badge('deleted', 'Dipadam') ?><?php endif; ?></div>
</header>
<?php if ($issues !== []): ?>
    <section class="notice warning">
        <?= $icon('alert') ?><div><h2>Maklumat tempahan perlu disemak</h2><ul><?php foreach ($issues as $issue): ?><li><?= $escape($issue) ?></li><?php endforeach; ?></ul></div>
    </section>
<?php endif; ?>
<div class="detail-grid">
    <div class="detail-primary">
        <section class="panel info-panel">
            <h2>Maklumat tempahan</h2>
            <div class="time-summary"><?= $icon('clock') ?>
                <span><?php if ($sessions === []): ?>Tiada sesi direkodkan.<?php endif; ?>
                    <?php foreach ($sessions as $item): ?><span class="time-chip"><?= $escape($item['start_time']) ?>–<?= $escape($item['end_time']) ?></span><?php endforeach; ?>
                </span>
            </div>
            <dl class="detail-list">
                <?php foreach (['applicant_name', 'applicant_email', 'applicant_phone_number', 'applicant_department', 'applicant_position', 'attendee_count', 'chairperson', 'rejection_reason', 'cancellation_reason'] as $field): ?>
                    <div><dt><?= $escape($detailsLabels[$field]) ?></dt><dd><?= $escape($showValue($field)) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>
        <details class="panel expandable"<?= isset($input['action']) ? ' open' : '' ?>>
            <summary>Edit butiran tempahan</summary>
            <?php if ($record['deleted_at'] !== null): ?><p class="inline-note">Pulihkan rekod secara berasingan untuk memasukkannya semula ke senarai aktif.</p><?php endif; ?>
            <?php require __DIR__ . '/form.php'; ?>
        </details>
        <?php require __DIR__ . '/activity.php'; ?>
    </div>
    <div class="detail-side">
        <section class="panel info-panel">
            <h2>Tindakan tempahan</h2>
            <div class="action-stack">
                <?php foreach ($actions as $action => $label): ?>
                    <?php $reasonField = in_array($action, ['reject', 'cancel'], true); ?>
                    <?php if ($reasonField): ?><details class="action-disclosure"><summary><?= $escape($label) ?></summary><?php endif; ?>
                    <form method="post" action="?page=reservation&amp;id=<?= $escape($record['id']) ?>" data-confirm="<?= $escape($actionHelp[$action]) ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                        <input type="hidden" name="action" value="<?= $escape($action) ?>">
                        <input type="hidden" name="version" value="<?= $escape($record['version']) ?>">
                        <?php if ($reasonField): ?>
                            <label><?= $action === 'reject' ? 'Sebab penolakan' : 'Sebab pembatalan' ?> (pilihan)<textarea name="reason" rows="2" maxlength="1000"></textarea></label>
                        <?php endif; ?>
                        <?php require __DIR__ . '/../confirm-fallback.php'; ?>
                        <button class="button <?= $action === 'approve' || $action === 'restore' ? 'primary' : (in_array($action, ['reject', 'cancel', 'delete'], true) ? 'danger-button' : 'secondary') ?>" type="submit"><?= $escape($label) ?></button>
                    </form>
                    <?php if ($reasonField): ?></details><?php endif; ?>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="panel info-panel">
            <h2>Lampiran</h2>
            <?php if ($record['has_attachment']): ?>
                <a class="file-link" href="?page=reservation-attachment&amp;id=<?= $escape($record['id']) ?>"><?= $icon('file', 16) ?><?= $escape($record['attachment_original_name'] ?? 'Muat turun lampiran semasa') ?></a>
            <?php else: ?><p class="muted">Tiada lampiran semasa.</p><?php endif; ?>
            <?php if ($archived !== []): ?>
                <h3>Lampiran terdahulu</h3>
                <ul class="file-list"><?php foreach ($archived as $file): ?>
                    <li><a href="?page=reservation-attachment&amp;id=<?= $escape($record['id']) ?>&amp;revision=<?= $escape($file['id']) ?>"><?= $escape($file['original_name'] ?? 'Muat turun lampiran terdahulu') ?></a><small><?= $escape($file['archived_at']) ?> UTC</small></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
        </section>
        <section class="panel info-panel">
            <h2>Maklumat rekod</h2>
            <dl class="detail-list single">
                <?php foreach (['created_at', 'updated_at', 'deleted_at'] as $field): ?><div><dt><?= $escape($detailsLabels[$field]) ?></dt><dd><?= $escape($showValue($field)) ?></dd></div><?php endforeach; ?>
            </dl>
        </section>
    </div>
</div>
