<header class="page-heading <?= $isAdminCalendar ? '' : 'calendar-intro' ?>">
    <div>
        <?php if (!$isAdminCalendar): ?><p class="eyebrow"><span></span> <?= $escape($dateLabel($today, true)) ?></p><?php endif; ?>
        <h1><?= $isAdminCalendar ? 'Jadual Tempahan' : 'Jadual Bilik Mesyuarat' ?></h1>
        <p><?= $isAdminCalendar ? 'Semak penggunaan bilik mengikut tarikh dan masa.' : 'Semak kekosongan bilik sebelum menghantar permohonan tempahan.' ?></p>
    </div>
    <a class="button primary" data-book href="<?= $isAdminCalendar ? '?page=admin-reservations&amp;create=1' : '?page=reserve' ?>"><?= $icon('plus') ?> <?= $isAdminCalendar ? 'Cipta tempahan' : 'Mohon tempahan bilik' ?></a>
</header>
<section class="calendar panel" data-calendar data-today="<?= $escape($today) ?>" aria-label="Kalendar tempahan bilik">
    <div class="calendar-toolbar">
        <div class="calendar-period">
            <div class="date-controls">
                <button type="button" class="button secondary square" data-prev aria-label="Tempoh sebelumnya" title="Tempoh sebelumnya"><?= $icon('left') ?></button>
                <button type="button" class="button secondary square" data-next aria-label="Tempoh seterusnya" title="Tempoh seterusnya"><?= $icon('right') ?></button>
            </div>
            <h2 data-period aria-live="polite"><?= $escape($monthNames[(int) substr($today, 5, 2) - 1] . ' ' . substr($today, 0, 4)) ?></h2>
        </div>
        <div class="calendar-tools">
            <button type="button" class="button secondary" data-today-button>Hari ini</button>
            <div class="segmented" role="group" aria-label="Paparan kalendar">
                <button type="button" data-view="month" aria-pressed="true">Bulan</button>
                <button type="button" data-view="week" aria-pressed="false">Minggu</button>
                <button type="button" data-view="day" aria-pressed="false">Hari</button>
            </div>
        </div>
    </div>
    <div class="calendar-filters">
        <label class="room-filter"><?= $icon('filter') ?><span class="sr-only">Tapis bilik</span>
            <select data-room-filter aria-label="Tapis bilik">
                <option value="">Semua bilik</option>
                <?php foreach ($rooms as $room): ?>
                    <option value="<?= $escape($room['id']) ?>" data-color="<?= $roomColor((int) $room['id']) ?>"><?= $escape($room['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <ul class="room-legend" data-room-legend aria-label="Warna bilik">
            <?php foreach ($rooms as $room): ?>
                <li class="room-<?= $roomColor((int) $room['id']) ?>" data-room-id="<?= $escape($room['id']) ?>"><span class="room-dot"></span><?= $escape($room['name']) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <div data-calendar-status class="calendar-status" role="status" hidden></div>
    <div data-calendar-content class="calendar-content" aria-busy="true"></div>
    <noscript><p class="empty">Aktifkan JavaScript untuk melihat kalendar interaktif. Borang permohonan masih boleh digunakan.</p></noscript>
    <div class="calendar-footer"><?= $icon('clock', 16) ?><span>Masa Malaysia (MYT) · Hanya tempahan yang diluluskan dipaparkan.</span></div>
</section>
