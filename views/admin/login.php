<section class="auth-panel panel">
    <span class="feature-icon"><?= $icon('lock', 22) ?></span>
    <header class="section-heading"><h1>Log Masuk Pentadbir</h1><p>Gunakan akaun pejabat untuk mengurus tempahan bilik mesyuarat.</p></header>
    <form class="stack-form" method="post" action="?page=login">
        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
        <input type="hidden" name="destination" value="overview">
        <label>Emel <input type="email" name="email" value="<?= $value('email') ?>" maxlength="255" autocomplete="username" required></label>
        <label>Kata laluan <input type="password" name="password" autocomplete="current-password" required></label>
        <button class="button primary" type="submit">Log masuk <?= $icon('right', 16) ?></button>
    </form>
    <div class="auth-links"><a href="?page=reset">Gunakan kod penetapan semula</a><a href="./">Kembali ke jadual</a></div>
</section>
