<?php if ($tableRows === []): ?>
    <p class="table-empty"><?= $icon('inbox', 22) ?> Tiada tempahan ditemui.</p>
<?php else: ?>
    <div class="table-container" role="region" aria-label="Jadual senarai tempahan" tabindex="0">
        <table class="data-table reservation-table" role="table">
            <caption class="sr-only">Senarai tempahan</caption>
            <thead><tr><th scope="col">Mesyuarat</th><th scope="col">Bilik &amp; waktu</th><th scope="col">Status</th><th scope="col">Tindakan</th></tr></thead>
            <tbody role="rowgroup">
            <?php foreach ($tableRows as $reservation): ?>
                <tr role="row">
                    <td role="cell"><strong class="table-main"><?= $escape($reservation['purpose'] ?: 'Tempahan #' . $reservation['id']) ?></strong><small>#<?= $escape($reservation['id']) ?> · <?= $escape($reservation['applicant_name']) ?></small></td>
                    <td role="cell"><strong class="table-main"><?= $escape($reservation['room']) ?></strong><small><?= $escape($dateLabel($reservation['reservation_date'])) ?></small>
                        <?php if ($reservation['sessions'] !== []): ?>
                            <?php $times = implode(', ', $reservation['sessions']); ?>
                            <small class="schedule-time" title="<?= $escape($times) ?>"><?= $escape(preg_replace('/(\d{2}:\d{2}):00\b/', '$1', $times)) ?></small>
                        <?php endif; ?>
                    </td>
                    <td role="cell">
                        <?= $badge($reservation['status'], $statusLabels[$reservation['status']]) ?>
                        <?php if ($reservation['deleted_at'] !== null): ?><?= $badge('deleted', 'Dipadam') ?><?php endif; ?>
                    </td>
                    <td role="cell">
                        <div class="table-actions">
                            <a class="button secondary" href="?page=reservation&amp;id=<?= $escape($reservation['id']) ?>" aria-label="Lihat butiran tempahan #<?= $escape($reservation['id']) ?>">Butiran <?= $icon('right', 14) ?></a>
                            <?php if ($reservation['status'] === 'pending' && $reservation['deleted_at'] === null && $page !== 'overview'): ?>
                                <form method="post" action="?page=<?= $escape($page) ?>" data-confirm="Luluskan permohonan ini? Sistem akan menyemak kekosongan bilik sebelum menyimpan keputusan.">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                                    <input type="hidden" name="action" value="approve">
                                    <input type="hidden" name="reservation_id" value="<?= $escape($reservation['id']) ?>">
                                    <input type="hidden" name="version" value="<?= $escape($reservation['version']) ?>">
                                    <?php require __DIR__ . '/../confirm-fallback.php'; ?>
                                    <button class="button positive" type="submit">Luluskan</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
