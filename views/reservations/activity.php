<section class="panel info-panel">
    <h2>Sejarah tindakan pentadbiran</h2>
    <?php if ($activities === []): ?><p class="muted">Tiada tindakan direkodkan.</p><?php endif; ?>
    <?php
    $fieldLabels = $detailsLabels + ['status' => 'Status', 'version' => 'Versi', 'room_id' => 'ID bilik', 'sessions' => 'Sesi', 'attachment' => 'Lampiran'];
    $format = static function (string $field, $data) use ($statusLabels): string {
        if ($data === null) {
            return '—';
        }
        if ($field === 'status') {
            return $statusLabels[$data] ?? '—';
        }
        if ($field === 'sessions') {
            return implode(', ', array_map(static fn (array $item): string => $item['start_time'] . '–' . $item['end_time'], $data));
        }
        if ($field === 'attachment') {
            return $data['name'] ?? 'Lampiran';
        }
        if (is_bool($data)) {
            return $data ? 'Direkodkan' : 'Kosong';
        }
        return (string) $data;
    };
    ?>
    <?php foreach ($activities as $activity): ?>
        <details class="history-event">
            <summary><span><?= $escape($eventLabels[$activity['action']] ?? 'Tindakan pentadbiran') ?></span><small><?= $escape($activity['administrator']) ?> · <?= $escape($activity['created_at']) ?> UTC</small></summary>
            <?php foreach (['previous_values' => 'Sebelum', 'new_values' => 'Selepas'] as $column => $heading): ?>
                <?php $data = $activity[$column] === null ? [] : json_decode($activity[$column], true, 512, JSON_THROW_ON_ERROR); ?>
                <?php if ($data !== []): ?>
                    <h3><?= $escape($heading) ?></h3>
                    <dl class="detail-list"><?php foreach (array_intersect_key($data, $fieldLabels) as $field => $item): ?>
                        <div><dt><?= $escape($fieldLabels[$field]) ?></dt><dd><?= $escape($format($field, $item)) ?></dd></div>
                    <?php endforeach; ?></dl>
                <?php endif; ?>
            <?php endforeach; ?>
        </details>
    <?php endforeach; ?>
</section>
