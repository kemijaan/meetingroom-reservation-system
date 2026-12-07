<header class="page-heading">
    <div><h1>Ringkasan</h1><p><?= $escape($dateLabel($today, true)) ?></p></div>
    <a class="button primary" href="?page=admin-reservations&amp;create=1#cipta"><?= $icon('plus') ?> Cipta tempahan</a>
</header>
<div class="overview-summary">
    <a class="overview-item panel" href="?page=applications"><span class="feature-icon"><?= $icon('inbox') ?></span><span><small>Menunggu pengesahan</small><strong><?= $pending['total'] ?></strong></span><?= $icon('right') ?></a>
    <a class="overview-item panel" href="?page=admin-calendar"><span class="feature-icon"><?= $icon('calendar') ?></span><span><small>Tempahan diluluskan mulai hari ini</small><strong><?= $upcoming['total'] ?></strong></span><?= $icon('right') ?></a>
</div>
<section class="panel overview-section">
    <div class="panel-header"><div><h2>Permohonan menunggu</h2><p>Disusun mengikut tarikh penggunaan terawal.</p></div><a href="?page=applications">Lihat permohonan <?= $icon('right', 16) ?></a></div>
    <?php $tableRows = array_slice($pending['records'], 0, 5); require __DIR__ . '/table.php'; ?>
</section>
<section class="panel overview-section">
    <div class="panel-header"><div><h2>Tempahan akan datang</h2><p>Tempahan diluluskan dari hari ini.</p></div><a href="?page=admin-calendar">Buka jadual <?= $icon('right', 16) ?></a></div>
    <?php $tableRows = array_slice($upcoming['records'], 0, 5); require __DIR__ . '/table.php'; ?>
</section>
