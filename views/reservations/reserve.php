<div class="flow-container">
    <?php if ($submitted): ?>
        <section class="panel info-panel">
            <h1>Permohonan Dihantar</h1>
            <p class="submission-note">Permohonan akan disemak oleh pentadbir.</p>
            <div class="button-row">
                <a class="button primary" href="./">Kembali ke jadual</a>
                <a class="button secondary" href="?page=status">Semak Status</a>
                <a class="button secondary" href="?page=reserve"><?= $icon('plus', 16) ?> Buat permohonan lain</a>
            </div>
        </section>
    <?php else: ?>
        <a class="back-link" href="./"><?= $icon('left', 16) ?> Kembali ke jadual</a>
        <header class="page-heading">
            <div><h1>Permohonan Baharu</h1><p>Pilih waktu mesyuarat dan hantar permohonan untuk semakan pentadbir.</p></div>
        </header>
        <?php require __DIR__ . '/form.php'; ?>
    <?php endif; ?>
</div>
