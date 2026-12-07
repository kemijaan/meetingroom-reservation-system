<?php $accountAction = $input['action'] ?? ''; ?>
<header class="page-heading"><div><h1>Akaun Pentadbir</h1><p>Urus akses pentadbiran dan kata laluan anda.</p></div></header>
<div class="account-tools">
    <details class="panel expandable"<?= $accountAction === 'create' ? ' open' : '' ?>>
        <summary><?= $icon('plus') ?> Cipta akaun</summary>
        <form class="stack-form account-form" method="post" action="?page=accounts">
            <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
            <input type="hidden" name="action" value="create">
            <label>Nama <input name="name" value="<?= $accountAction === 'create' ? $value('name') : '' ?>" maxlength="255" required></label>
            <label>Emel <input type="email" name="email" value="<?= $accountAction === 'create' ? $value('email') : '' ?>" maxlength="255" required></label>
            <?php require __DIR__ . '/new-password.php'; ?>
            <button class="button primary" type="submit">Cipta akaun</button>
        </form>
    </details>
    <details class="panel expandable"<?= $accountAction === 'change_password' ? ' open' : '' ?>>
        <summary><?= $icon('lock') ?> Tukar kata laluan saya</summary>
        <form class="stack-form account-form" method="post" action="?page=accounts">
            <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
            <input type="hidden" name="action" value="change_password">
            <label>Kata laluan semasa <input type="password" name="current_password" autocomplete="current-password" required></label>
            <?php require __DIR__ . '/new-password.php'; ?>
            <button class="button primary" type="submit">Tukar kata laluan</button>
        </form>
    </details>
</div>
<section class="panel accounts-panel">
    <div class="panel-header"><h2>Senarai akaun</h2></div>
    <?php foreach ($accounts as $account): ?>
        <?php $editingAccount = (string) ($input['account_id'] ?? '') === (string) $account['id']; ?>
        <details class="account-row"<?= $editingAccount ? ' open' : '' ?>>
            <summary>
                <span class="feature-icon"><?= $icon('user') ?></span>
                <span class="account-name"><strong><?= $escape($account['display_name'] ?: $account['email']) ?></strong><small><?= $escape($account['email']) ?></small></span>
                <span class="account-state"><?= $badge($account['is_active'] ? 'approved' : 'deleted', $account['is_active'] ? 'Aktif' : 'Tidak aktif') ?>
                    <?php if ($account['reset_pending']): ?><?= $badge('pending', 'Menunggu penetapan semula') ?><?php endif; ?>
                </span>
                <?= $icon('right', 16) ?>
            </summary>
            <div class="account-detail">
                <?php $editingDetails = $editingAccount && $accountAction === 'edit'; ?>
                <form class="stack-form" method="post" action="?page=accounts">
                    <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                    <input type="hidden" name="account_id" value="<?= $escape($account['id']) ?>">
                    <input type="hidden" name="action" value="edit">
                    <div class="form-grid">
                        <label>Nama <input name="name" value="<?= $editingDetails ? $value('name') : $escape($account['display_name']) ?>" maxlength="255" required></label>
                        <label>Emel <input type="email" name="email" value="<?= $editingDetails ? $value('email') : $escape($account['email']) ?>" maxlength="255" required></label>
                    </div>
                    <button class="button secondary" type="submit">Simpan butiran akaun</button>
                </form>
                <div class="account-actions">
                    <form method="post" action="?page=accounts" data-confirm="<?= $account['is_active'] ? 'Nyahaktifkan akaun ini? Semua sesi log masuk bagi akaun tersebut akan ditamatkan.' : 'Aktifkan akaun ini supaya pentadbir tersebut boleh log masuk semula?' ?>">
                        <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                        <input type="hidden" name="account_id" value="<?= $escape($account['id']) ?>">
                        <input type="hidden" name="action" value="<?= $account['is_active'] ? 'deactivate' : 'activate' ?>">
                        <?php require __DIR__ . '/../confirm-fallback.php'; ?>
                        <button class="button <?= $account['is_active'] ? 'danger-button' : 'secondary' ?>" type="submit"><?= $account['is_active'] ? 'Nyahaktifkan akaun' : 'Aktifkan akaun' ?></button>
                    </form>
                    <?php if ($account['is_active'] && (int) $account['id'] !== (int) $actor['id']): ?>
                        <details class="action-disclosure"<?= $editingAccount && $accountAction === 'issue_reset' ? ' open' : '' ?>>
                            <summary>Tetapkan semula kata laluan</summary>
                            <form class="stack-form" method="post" action="?page=accounts" data-confirm="Jana kod sekali guna? Semua sesi akaun ini akan ditamatkan sehingga kata laluan baharu ditetapkan.">
                                <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
                                <input type="hidden" name="account_id" value="<?= $escape($account['id']) ?>">
                                <input type="hidden" name="action" value="issue_reset">
                                <label>Kata laluan semasa anda <input type="password" name="current_password" autocomplete="current-password" required></label>
                                <?php require __DIR__ . '/../confirm-fallback.php'; ?>
                                <button class="button secondary" type="submit">Jana kod penetapan semula</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
            </div>
        </details>
    <?php endforeach; ?>
</section>
