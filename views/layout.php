<?php
require __DIR__ . '/presentation.php';
$navigation = [
    'overview' => ['Ringkasan', 'grid'],
    'admin-calendar' => ['Jadual Tempahan', 'calendar'],
    'applications' => ['Permohonan', 'inbox'],
    'admin-reservations' => ['Rekod Tempahan', 'folder'],
    'accounts' => ['Akaun Pentadbir', 'users'],
    'activity-log' => ['Log Aktiviti', 'activity'],
];
$activePage = ['reservation' => 'admin-reservations', 'reset-issued' => 'accounts'][$page] ?? $page;
$adminLayout = $actor !== null && !in_array($page, ['home', 'reserve', 'reset', 'status'], true);
$title = $navigation[$activePage][0] ?? match ($page) {
    'home' => 'Jadual Bilik Mesyuarat', 'reserve' => 'Permohonan Baharu',
    'login' => 'Log Masuk Pentadbir', 'reset' => 'Penetapan Semula Kata Laluan', 'status' => 'Semak Status',
    default => 'Sistem Tempahan Bilik Mesyuarat',
};
$siteName = 'Demo Portfolio';
?>
<!doctype html>
<html lang="ms">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#134337">
    <title><?= $escape($title) ?> | <?= $escape($siteName) ?></title>
    <link rel="stylesheet" href="assets/app.css">
    <script src="assets/app.js" defer></script>
    <?php if (in_array($page, ['home', 'admin-calendar'], true)): ?><script src="assets/calendar.js" defer></script><?php endif; ?>
    <?php if (in_array($page, ['reserve', 'admin-reservations', 'reservation'], true)): ?><script src="assets/reservation-form.js" defer></script><?php endif; ?>
</head>
<body class="<?= $adminLayout ? 'admin-body' : 'public-body' ?>">
<a class="skip-link" href="#kandungan">Langkau ke kandungan</a>
<?php if ($adminLayout): ?>
    <div class="workspace">
        <aside class="sidebar">
            <div class="sidebar-head">
                <a class="brand" href="?page=overview"><span class="brand-mark"><?= $icon('office', 24) ?></span><span><strong>Tempahan Bilik</strong><small><?= $escape($siteName) ?></small></span></a>
                <button type="button" class="menu-toggle" data-menu-toggle aria-expanded="false" aria-controls="admin-menu"><?= $icon('menu') ?><span>Menu</span></button>
            </div>
            <div id="admin-menu" class="sidebar-content">
                <nav class="side-nav" aria-label="Pentadbiran">
                    <?php foreach ($navigation as $route => [$label, $symbol]): ?>
                        <a href="?page=<?= $escape($route) ?>"<?= $route === $activePage ? ' aria-current="page"' : '' ?>><?= $icon($symbol) ?><span><?= $escape($label) ?></span></a>
                    <?php endforeach; ?>
                </nav>
                <div class="sidebar-bottom">
                    <a href="./"><?= $icon('external') ?> Laman awam</a>
                    <form method="post" action="?page=logout">
                        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                        <button type="submit"><?= $icon('logout') ?> Log keluar</button>
                    </form>
                </div>
            </div>
        </aside>
        <div class="admin-column">
            <header class="workspace-top"><a href="?page=overview">Pentadbiran</a><span class="workspace-user"><?= $icon('user') ?><?= $escape($actor['display_name'] ?: $actor['email']) ?></span></header>
<?php else: ?>
    <header class="public-header">
        <div class="container masthead">
            <a class="brand" href="./">
                <span class="brand-mark"><?= $icon('office', 24) ?></span>
                <span><strong>Tempahan Bilik Mesyuarat</strong><small><?= $escape($siteName) ?></small></span>
            </a>
            <nav class="public-nav" aria-label="Navigasi utama">
                <a class="button secondary" href="?page=status"<?= $page === 'status' ? ' aria-current="page"' : '' ?>>Semak Status</a>
                <?php if ($actor === null): ?>
                    <a class="button secondary login-link" href="?page=login" aria-label="Log masuk pentadbir"><?= $icon('user') ?><span class="login-full">Log masuk pentadbir</span><span class="login-short" aria-hidden="true">Pentadbir</span></a>
                <?php else: ?>
                    <a class="button secondary login-link" href="?page=overview"><?= $icon('user') ?> Pentadbiran</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>
<?php endif; ?>
<main id="kandungan" tabindex="-1" class="<?= $adminLayout ? 'admin-main' : 'container public-main' ?>">
    <?php if ($message !== ''): ?><div class="notice success" role="status"><?= $icon('check') ?><span><?= $escape($message) ?></span></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice danger" id="ralat-borang" role="alert" tabindex="-1" data-focus-error><?= $icon('alert') ?><span><?= $escape($error) ?></span></div><?php endif; ?>
    <?php require $template; ?>
</main>
<footer class="site-footer">
    <div class="site-footer-content <?= $adminLayout ? 'admin-footer-content' : 'container' ?>">
        <div>
            <strong><?= $escape($siteName) ?></strong>
            <?php if (!$adminLayout): ?><span>Waktu Malaysia (MYT)</span><?php endif; ?>
        </div>
        <div class="footer-credit">
            <strong>Made by Mirza Affandi bin Majuri</strong>
            <span><a href="https://github.com/kemijaan" target="_blank" rel="noopener noreferrer">GitHub · @kemijaan</a></span>
        </div>
    </div>
</footer>
<?php if ($adminLayout): ?>
        </div>
    </div>
<?php endif; ?>
<dialog id="confirm-dialog" aria-labelledby="confirm-title" aria-describedby="confirm-description">
    <form method="dialog">
        <h2 id="confirm-title">Sahkan tindakan</h2>
        <p id="confirm-description"></p>
        <div class="button-row"><button class="button secondary" value="cancel" autofocus>Kembali</button><button class="button primary" value="confirm">Teruskan</button></div>
    </form>
</dialog>
</body>
</html>
