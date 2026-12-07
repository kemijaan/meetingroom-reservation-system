<?php $onlyPending = $page === 'applications'; ?>
<header class="page-heading">
    <div>
        <h1><?= $onlyPending ? 'Permohonan' : 'Rekod Tempahan' ?></h1>
        <p><?= $onlyPending ? 'Semak permohonan yang menunggu keputusan.' : 'Cari tempahan, semak butiran dan pulihkan rekod yang dipadam.' ?></p>
    </div>
    <?php if (!$onlyPending): ?><a class="button primary" href="?page=admin-reservations&amp;create=1#cipta"><?= $icon('plus') ?> Cipta tempahan</a><?php endif; ?>
</header>
<?php if (!$onlyPending): ?>
    <details class="panel expandable creation" id="cipta"<?= $input !== [] ? ' open' : '' ?>>
        <summary>Cipta tempahan diluluskan</summary>
        <?php require __DIR__ . '/form.php'; ?>
    </details>
<?php endif; ?>
<section class="panel results">
    <form class="filter-form" method="get">
        <input type="hidden" name="page" value="<?= $escape($page) ?>">
        <div class="filter-primary">
            <label>Nama pemohon <input type="search" name="applicant_name" placeholder="Cari nama pemohon" maxlength="500" value="<?= $escape($filters['applicant_name']) ?>"></label>
            <label>Bilik <select name="room_id">
                <option value="">Semua bilik</option>
                <?php foreach ($rooms as $room): ?>
                    <option value="<?= $escape($room['id']) ?>"<?= (string) $room['id'] === $filters['room_id'] ? ' selected' : '' ?>><?= $escape($room['name']) ?></option>
                <?php endforeach; ?>
            </select></label>
            <?php if (!$onlyPending): ?>
                <label>Status <select name="status">
                    <option value="">Semua status</option>
                    <?php foreach ($statusLabels as $state => $label): ?>
                        <option value="<?= $escape($state) ?>"<?= $state === $filters['status'] ? ' selected' : '' ?>><?= $escape($label) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <button class="button primary" type="submit">Cari tempahan</button>
        </div>
        <details class="advanced"<?= $filters['applicant_department'] !== '' || $filters['purpose'] !== '' || $filters['from'] !== '' || $filters['to'] !== '' || $filters['state'] !== 'active' || $filters['sort'] !== 'latest' ? ' open' : '' ?>>
            <summary><?= $icon('filter', 16) ?> Penapis lanjut</summary>
            <div class="form-grid">
                <label>Jabatan <input name="applicant_department" maxlength="500" value="<?= $escape($filters['applicant_department']) ?>"></label>
                <label>Tujuan <input name="purpose" maxlength="500" value="<?= $escape($filters['purpose']) ?>"></label>
                <label>Dari tarikh <input type="date" name="from" value="<?= $escape($filters['from']) ?>"></label>
                <label>Hingga tarikh <input type="date" name="to" value="<?= $escape($filters['to']) ?>"></label>
                <?php if (!$onlyPending): ?>
                    <label>Rekod <select name="state">
                        <?php foreach (['active' => 'Aktif', 'deleted' => 'Dipadam', 'all' => 'Semua rekod'] as $state => $label): ?>
                            <option value="<?= $escape($state) ?>"<?= $state === $filters['state'] ? ' selected' : '' ?>><?= $escape($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <label>Susunan <select name="sort">
                    <option value="latest"<?= $filters['sort'] === 'latest' ? ' selected' : '' ?>>Tarikh terkini dahulu</option>
                    <option value="earliest"<?= $filters['sort'] === 'earliest' ? ' selected' : '' ?>>Tarikh terawal dahulu</option>
                </select></label>
            </div>
            <div class="button-row"><button class="button secondary" type="submit">Guna penapis</button><a href="?page=<?= $escape($page) ?>">Tetapkan semula penapis</a></div>
        </details>
    </form>
    <?php $tableRows = $listing['records']; require __DIR__ . '/table.php'; ?>
    <nav class="pagination" aria-label="Halaman keputusan">
        <span>Halaman <?= $escape($listing['page']) ?> daripada <?= $escape($listing['pages']) ?> · <?= $escape($listing['total']) ?> tempahan</span>
        <div class="button-row">
            <?php $pageLink = static fn (int $number): string => '?' . http_build_query(['page' => $page, 'number' => $number] + $filters); ?>
            <?php if ($listing['page'] > 1): ?><a class="button secondary" href="<?= $escape($pageLink($listing['page'] - 1)) ?>"><?= $icon('left', 16) ?> Halaman sebelumnya</a><?php endif; ?>
            <?php if ($listing['page'] < $listing['pages']): ?><a class="button secondary" href="<?= $escape($pageLink($listing['page'] + 1)) ?>">Halaman seterusnya <?= $icon('right', 16) ?></a><?php endif; ?>
        </div>
    </nav>
</section>
