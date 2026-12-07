<header class="page-heading"><div><h1>Kod Penetapan Semula</h1><p>Kod ini hanya dipaparkan sekali dan sah selama <?= $escape($resetDuration) ?>.</p></div></header>
<section class="panel info-panel reset-panel">
    <h2>Serahkan kod kepada pentadbir berkenaan</h2>
    <p>Berikan kod secara peribadi supaya mereka boleh memilih kata laluan baharu di halaman penetapan semula.</p>
    <p class="reset-code"><code><?= $escape($code) ?></code></p>
    <a class="button secondary" href="?page=accounts"><?= $icon('left', 16) ?> Kembali ke akaun pentadbir</a>
</section>
