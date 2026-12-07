<header class="page-heading"><div><h1>Log Aktiviti</h1><p>Semak tindakan pentadbiran terhadap tempahan dan akaun.</p></div></header>
<section class="panel">
    <?php if ($log['events'] === []): ?>
        <p class="table-empty"><?= $icon('activity') ?> Tiada aktiviti direkodkan.</p>
    <?php else: ?>
        <div class="table-container" role="region" aria-label="Jadual log aktiviti" tabindex="0">
            <table class="data-table activity-table" role="table">
                <caption class="sr-only">Log aktiviti pentadbir</caption>
                <thead><tr><th scope="col">Tindakan</th><th scope="col">Rekod</th><th scope="col">Pentadbir</th><th scope="col">Masa (MYT)</th></tr></thead>
                <tbody role="rowgroup">
                <?php foreach ($log['events'] as $event): ?>
                    <?php $localTime = (new DateTimeImmutable($event['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(date_default_timezone_get())); ?>
                    <tr role="row">
                        <td role="cell"><strong class="table-main"><?= $escape($eventLabels[$event['action']] ?? 'Tindakan pentadbiran') ?></strong></td>
                        <td role="cell"><?php if ($event['entity_type'] === 'reservation'): ?><a href="?page=reservation&amp;id=<?= $escape($event['entity_id']) ?>">Tempahan #<?= $escape($event['entity_id']) ?></a><?php else: ?>Akaun #<?= $escape($event['entity_id']) ?><?php endif; ?></td>
                        <td role="cell"><?= $escape($event['administrator']) ?></td>
                        <td role="cell"><?= $escape($dateLabel($localTime->format('Y-m-d')) . ', ' . $localTime->format('H:i')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php if (isset($context['before']) || $log['next'] !== null): ?>
    <nav class="pagination" aria-label="Halaman log aktiviti">
        <div class="button-row">
            <?php if (isset($context['before'])): ?><a class="button secondary" href="?page=activity-log">Aktiviti terkini</a><?php endif; ?>
            <?php if ($log['next'] !== null): ?><a class="button secondary" href="?page=activity-log&amp;before=<?= $escape($log['next']) ?>">Aktiviti terdahulu <?= $icon('right', 16) ?></a><?php endif; ?>
        </div>
    </nav>
    <?php endif; ?>
</section>
