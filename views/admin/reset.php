<section class="auth-panel panel">
    <span class="feature-icon"><?= $icon('lock', 22) ?></span>
    <header class="section-heading"><h1>Tetapkan Semula Kata Laluan</h1><p>Masukkan kod sekali guna yang diberikan secara peribadi oleh pentadbir lain.</p></header>
    <form class="stack-form" method="post" action="?page=reset">
        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
        <label>Kod penetapan semula <input type="text" name="reset_code" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="64" required></label>
        <?php require __DIR__ . '/new-password.php'; ?>
        <button class="button primary" type="submit">Simpan kata laluan baharu</button>
    </form>
    <div class="auth-links"><a href="?page=login">Kembali ke log masuk</a></div>
</section>
