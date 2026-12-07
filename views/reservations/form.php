<?php
$editing = $page === 'reservation';
$wizard = $page === 'reserve';
$submittedSessions = $input['sessions'] ?? [];
if (is_string($submittedSessions)) {
    $submittedSessions = array_map(static function (string $line): array {
        $times = explode('-', $line, 2);
        return ['start_time' => trim($times[0]), 'end_time' => trim($times[1] ?? '')];
    }, preg_split('/\R/', trim($submittedSessions), -1, PREG_SPLIT_NO_EMPTY));
}
$sessionFields = is_array($submittedSessions) && $submittedSessions !== [] ? array_values($submittedSessions) : [[]];
$infoErrors = ['applicant_name', 'applicant_email', 'applicant_phone_number', 'applicant_department', 'applicant_position',
    'purpose', 'attendee_count', 'chairperson', 'attachment_size', 'attachment_type', 'attachment_invalid', 'attachment_storage'];
$activeStep = in_array($errorCode, $infoErrors, true) ? 2 : 1;
$labels = ['room_id' => 'Bilik mesyuarat', 'reservation_date' => 'Tarikh', 'applicant_name' => 'Nama pemohon',
    'applicant_email' => 'Emel pemohon', 'applicant_phone_number' => 'Telefon', 'applicant_department' => 'Jabatan',
    'applicant_position' => 'Jawatan', 'purpose' => 'Tujuan mesyuarat', 'attendee_count' => 'Bilangan peserta',
    'chairperson' => 'Pengerusi', 'attachment' => 'Lampiran'];
?>
<form class="reservation-form <?= $wizard ? 'panel' : 'embedded-form' ?>" data-reservation-form
    <?= $wizard ? 'data-wizard data-step="' . $activeStep . '"' : '' ?> <?= !$editing ? 'data-availability' : '' ?>
    <?php if (!$wizard): ?>data-confirm="<?= $editing ? 'Simpan perubahan pada tempahan ini?' : 'Simpan dan luluskan tempahan ini? Sistem akan menyemak kekosongan bilik.' ?>"<?php endif; ?>
    data-upload-limit="<?= $escape($uploadLimit) ?>" method="post"
    action="?page=<?= $escape($page) ?><?= $editing ? '&amp;id=' . $escape($record['id']) : '' ?>" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= $escape($token) ?>">
    <?php if ($editing): ?>
        <input type="hidden" name="version" value="<?= $value('version') !== '' ? $value('version') : $escape($record['version']) ?>">
    <?php else: ?>
        <input type="hidden" name="submission_key" value="<?= $escape($key) ?>">
    <?php endif; ?>
    <input type="hidden" name="action" value="<?= $editing ? 'edit' : 'create' ?>">
    <?php if ($wizard): ?>
        <ol class="form-steps" data-steps hidden aria-label="Peringkat permohonan">
            <?php foreach (['Bilik & masa', 'Maklumat', 'Semakan'] as $index => $label): ?>
                <li><button type="button" data-go-step="<?= $index + 1 ?>"><span><?= $index + 1 ?></span><?= $escape($label) ?></button></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
    <div class="form-body">
        <section data-form-step="1" aria-labelledby="schedule-heading">
            <div class="section-heading"><h2 id="schedule-heading" tabindex="-1">Bilik, tarikh dan masa</h2><p>Pilih bilik dan masukkan setiap sesi pada tarikh yang sama.</p></div>
            <div class="form-grid">
                <label><?= $labels['room_id'] ?>
                    <select name="room_id" required>
                        <option value="">Pilih bilik</option>
                        <?php foreach ($rooms as $room): ?>
                            <option value="<?= $escape($room['id']) ?>" data-room-name="<?= $escape($room['name']) ?>"<?= (string) $room['id'] === $value('room_id') ? ' selected' : '' ?>><?= $escape($room['name']) ?><?= (int) $room['capacity'] > 0 ? ' (' . $escape($room['capacity']) . ' orang)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label><?= $labels['reservation_date'] ?><input type="date" name="reservation_date" value="<?= $value('reservation_date') ?>"<?= $wizard ? ' min="' . $escape($today) . '"' : '' ?> required></label>
            </div>
            <div class="session-block">
                <h3>Sesi mesyuarat</h3>
                <div data-session-list>
                    <?php foreach ($sessionFields as $index => $pair): ?>
                        <div class="session-row" data-session-row>
                            <span class="session-index" data-session-index>Sesi <?= $index + 1 ?></span>
                            <?php foreach (['start_time' => 'Masa mula', 'end_time' => 'Masa tamat'] as $field => $label): ?>
                                <?php $item = is_array($pair) && is_string($pair[$field] ?? null) ? $pair[$field] : ''; ?>
                                <label><?= $escape($label) ?><input type="time" data-time="<?= $escape($field) ?>" name="sessions[<?= $index ?>][<?= $escape($field) ?>]"
                                    value="<?= $escape($item) ?>"<?= strlen($item) === 8 && !str_ends_with($item, ':00') ? ' step="1"' : '' ?> required></label>
                            <?php endforeach; ?>
                            <button class="button text-button" type="button" data-remove-session hidden>Buang<span class="sr-only"> sesi <?= $index + 1 ?></span></button>
                            <?php if (count($sessionFields) > 1): ?>
                                <noscript><button class="button text-button" name="session_control" value="remove:<?= $index ?>" formnovalidate>Buang sesi <?= $index + 1 ?></button></noscript>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button class="button secondary" type="button" data-add-session hidden><?= $icon('plus', 16) ?> Tambah sesi</button>
                <noscript><button class="button secondary" name="session_control" value="add" formnovalidate><?= $icon('plus', 16) ?> Tambah sesi</button></noscript>
                <p class="availability" data-availability-result role="status" hidden></p>
            </div>
        </section>
        <section data-form-step="2" aria-labelledby="info-heading">
            <div class="section-heading"><h2 id="info-heading" tabindex="-1">Maklumat pemohon dan mesyuarat</h2><p>Nama, emel dan tujuan mesyuarat diperlukan.</p></div>
            <div class="form-grid">
                <label><?= $labels['applicant_name'] ?><input name="applicant_name" autocomplete="name" value="<?= $value('applicant_name') ?>" maxlength="255" required></label>
                <label><?= $labels['applicant_email'] ?><input type="email" name="applicant_email" autocomplete="email" value="<?= $value('applicant_email') ?>" maxlength="255" required></label>
                <label><?= $labels['applicant_phone_number'] ?><input type="tel" name="applicant_phone_number" autocomplete="tel" value="<?= $value('applicant_phone_number') ?>" maxlength="50"></label>
                <label><?= $labels['applicant_department'] ?><input name="applicant_department" autocomplete="organization" value="<?= $value('applicant_department') ?>" maxlength="255"></label>
                <label><?= $labels['applicant_position'] ?><input name="applicant_position" autocomplete="organization-title" value="<?= $value('applicant_position') ?>" maxlength="255"></label>
                <label><?= $labels['chairperson'] ?><input name="chairperson" value="<?= $value('chairperson') ?>" maxlength="255"></label>
                <label><?= $labels['attendee_count'] ?><input type="number" name="attendee_count" min="0" max="2147483647" value="<?= $value('attendee_count') ?>"></label>
                <label class="full-field"><?= $labels['purpose'] ?><textarea name="purpose" rows="3" maxlength="500" required><?= $value('purpose') ?></textarea></label>
                <label class="file-field full-field"><span><?= $icon('file', 16) ?> Lampiran <small>(pilihan)</small></span>
                    <input type="file" name="attachment" accept=".pdf,.doc,.docx" aria-describedby="attachment-help">
                    <small id="attachment-help">PDF, DOC atau DOCX. Had <?= $escape(number_format($uploadLimit / 1048576, 2, ',', '.')) ?> MB.<?= isset($input['action']) ? ' Jika anda memilih fail sebelum ini, pilih semula fail tersebut.' : '' ?></small>
                </label>
                <?php if ($editing && $record['has_attachment']): ?>
                    <label class="checkbox full-field"><input type="checkbox" name="remove_attachment" value="1"<?= $value('remove_attachment') === '1' ? ' checked' : '' ?>> Buang lampiran semasa</label>
                <?php endif; ?>
            </div>
        </section>
        <?php if ($wizard): ?>
            <section data-form-step="3" aria-labelledby="review-heading" hidden>
                <div class="section-heading"><h2 id="review-heading" tabindex="-1">Semak permohonan</h2><p>Pastikan butiran tepat sebelum dihantar untuk kelulusan.</p></div>
                <dl class="review-list">
                    <?php foreach (['room_id' => $labels['room_id'], 'reservation_date' => $labels['reservation_date'], 'sessions' => 'Sesi'] + $labels as $field => $label): ?>
                        <div><dt><?= $escape($label) ?></dt><dd data-review="<?= $escape($field) ?>"></dd></div>
                    <?php endforeach; ?>
                </dl>
            </section>
        <?php endif; ?>
    </div>
    <div class="form-actions">
        <?php if (!$wizard): ?><?php require __DIR__ . '/../confirm-fallback.php'; ?><?php endif; ?>
        <button type="button" class="button secondary" data-step-back hidden><?= $icon('left', 16) ?> Kembali</button>
        <button type="button" class="button primary" data-step-next hidden>Teruskan <?= $icon('right', 16) ?></button>
        <button type="submit" class="button primary" data-submit-reservation><?= $icon('check', 16) ?> <?= $editing ? 'Simpan perubahan' : ($wizard ? 'Hantar permohonan' : 'Simpan dan luluskan') ?></button>
    </div>
</form>
