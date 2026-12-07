<div class="flow-container">
    <a class="back-link" href="./"><?= $icon('left', 16) ?> Kembali ke jadual</a>
    <header class="page-heading">
        <div><h1>Semak Status</h1><p>Gunakan alamat emel yang anda masukkan semasa memohon tempahan.</p></div>
    </header>
    <section class="panel info-panel" aria-label="Borang semakan status">
        <form class="lookup-form" method="post" action="?page=status">
            <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
            <label>Emel pemohon <input type="email" name="email" maxlength="255" autocomplete="email" required></label>
            <button class="button primary" type="submit">Semak tempahan</button>
        </form>
    </section>
    <?php if (isset($context['lookup'])): ?>
        <section class="panel lookup-results" aria-labelledby="lookup-heading">
            <div class="panel-header"><h2 id="lookup-heading">Keputusan semakan</h2></div>
            <?php if ($context['lookup'] === []): ?>
                <p class="table-empty" role="status">Tiada tempahan untuk dipaparkan. Semak alamat emel dan cuba lagi.</p>
            <?php else: ?>
                <table class="data-table lookup-table" aria-labelledby="lookup-heading" role="table">
                    <thead><tr><th scope="col">Tarikh &amp; masa sesi</th><th scope="col">Bilik</th><th scope="col">Status</th></tr></thead>
                    <tbody role="rowgroup">
                    <?php foreach ($context['lookup'] as $reservation): ?>
                        <tr role="row">
                            <td role="cell">
                                <time class="table-main" datetime="<?= $escape($reservation['reservation_date']) ?>"><?= $escape($dateLabel($reservation['reservation_date'])) ?></time>
                                <?php if ($reservation['sessions'] !== []): ?>
                                    <small class="schedule-time"><?= $escape(preg_replace('/(\d{2}:\d{2}):00\b/', '$1', implode(', ', $reservation['sessions']))) ?></small>
                                <?php endif; ?>
                            </td>
                            <td role="cell"><?= $escape($reservation['room']) ?></td>
                            <td role="cell"><?= $badge($reservation['status'], $statusLabels[$reservation['status']]) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <?php if (!empty($context['lookupKey']) && ($context['lookupNumber'] > 1 || $context['lookupMore'])): ?>
                <nav class="pagination" aria-label="Halaman keputusan semakan">
                    <span>Halaman <?= $escape($context['lookupNumber']) ?></span>
                    <form class="button-row" method="post" action="?page=status">
                        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                        <input type="hidden" name="lookup_key" value="<?= $escape($context['lookupKey']) ?>">
                        <?php if ($context['lookupNumber'] > 1): ?>
                            <button class="button secondary" name="number" value="<?= $escape($context['lookupNumber'] - 1) ?>"><?= $icon('left', 16) ?> Sebelumnya</button>
                        <?php endif; ?>
                        <?php if ($context['lookupMore']): ?>
                            <button class="button secondary" name="number" value="<?= $escape($context['lookupNumber'] + 1) ?>">Seterusnya <?= $icon('right', 16) ?></button>
                        <?php endif; ?>
                    </form>
                </nav>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>
