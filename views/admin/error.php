<section class="panel info-panel error-page">
    <h1><?= $actor === null ? 'Halaman tidak tersedia' : 'Permintaan tidak dapat diselesaikan' ?></h1>
    <a class="button secondary" href="<?= $actor === null ? './' : '?page=overview' ?>"><?= $icon('left', 16) ?> <?= $actor === null ? 'Kembali ke jadual' : 'Kembali ke ringkasan' ?></a>
</section>
