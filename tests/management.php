<?php

declare(strict_types=1);

use Reservation\Config;
use Reservation\Database;
use Reservation\Repositories\ReservationRepository;
use Reservation\Services\AdminAccounts;
use Reservation\Services\ReservationService;

function manageReservation(AdminTestClient $client, int $id, int $version, string $action, array $fields = [], array $files = []): array
{
    $token = $client->token('admin-reservations');
    return $client->request('reservation', ['csrf_token' => $token, 'action' => $action, 'version' => $version] + $fields, ['id' => $id], $files);
}

test('version 006 upgrades an installed Phase 3 schema without altering reservations', static function (): void {
    $database = createDatabase('phase4_upgrade', false);
    removeManagementSchema($database);
    $database->query("INSERT INTO rooms (id, name) VALUES (11, 'Bilik Migrasi')");
    $database->query("INSERT INTO applicants (id, name, email) VALUES (23, 'Pemohon Migrasi', 'legacy-phase-three@example.test')");
    $database->query("INSERT INTO reservations (id, applicant_id, room_id, reservation_date, applicant_name, applicant_email, purpose, created_at, version)
        VALUES (89, 23, 11, '2025-02-23', 'Nama Sejarah', 'legacy-phase-three@example.test', 'Tujuan Sejarah', '2024-12-07 08:09:10', 4)");
    $database->query("INSERT INTO reservation_sessions (id, reservation_id, start_time, end_time, created_at)
        VALUES (59, 89, '08:00:00', '09:00:00', '2024-12-07 08:09:11')");
    $before = reservationRow($database, 89);
    same(['006_reservation_management'], runMigration('--preflight', 0)['pending_versions'], 'Management upgrade plan');
    check(!tableExists($database, 'v_all_reservations'), 'Preflight created a view');
    same('migrated', runMigration('--apply', 0)['status'], 'Phase 3 upgrade');
    same($before, reservationRow($database, 89), 'Existing reservation changed during management migration');
    same(['89', 'Nama Sejarah', 'Bilik Migrasi', '08:00:00-09:00:00'],
        $database->query('SELECT CAST(reservation_id AS CHAR), applicant_name, room_name, session_intervals FROM v_pending_reservations')->fetch_row(), 'Migrated inspection view');
    same('already_v2', runMigration('--apply', 0)['status'], 'Management migration replay');
});

$managementDb = createDatabase('phase4_management', false);
$managementDb->query("INSERT INTO rooms (id, name, capacity) VALUES (11, 'Bilik Rumbia', 2), (12, 'Bilik Nibong', 8), (13, 'Bilik Rotan', 5)");
$administratorService = new AdminAccounts($managementDb);
$managementPassword = 'Fictional phase four password';
$managementActor = ['id' => $administratorService->bootstrap('Pentadbir Pengurusan', 'manage@example.test', $managementPassword), 'session_version' => 1];
$secondManagementActor = ['id' => $administratorService->create($managementActor, 'Pentadbir Kedua', 'manage-second@example.test', $managementPassword), 'session_version' => 1];
$managementService = new ReservationService($managementDb, $config);
$managementHttp = new AdminTestServer($root, $workspace);
$managementClient = $managementHttp->client();
expectPage($managementClient->login('manage@example.test', $managementPassword), 303, 'accounts');

test('administrative edits preserve applicant links and unchanged session identities', static function () use ($managementClient, $managementService, $managementDb, &$editedId): void {
    $input = reservationInput(['reservation_date' => reservationDate(31)]);
    $editedId = $managementService->submit($input, reservationKey())['id'];
    $otherId = $managementService->submit($input, reservationKey())['id'];
    $otherBefore = reservationRow($managementDb, $otherId);
    $before = reservationRow($managementDb, $editedId);
    $repository = new ReservationRepository($managementDb);
    $sessions = $repository->sessions($editedId);
    $changes = ['room_id' => '12', 'reservation_date' => reservationDate(32), 'applicant_name' => 'Pemohon Dikemas Kini',
        'applicant_email' => 'edit-new@example.test', 'applicant_phone_number' => '123', 'applicant_department' => 'Unit Baharu',
        'applicant_position' => 'Jawatan Baharu', 'purpose' => 'Perbincangan baharu', 'attendee_count' => '30', 'chairperson' => 'Pengerusi Baharu',
        'sessions' => "08:00-09:00\n11:00-12:00", 'status' => 'approved', 'id' => $otherId, 'applicant_id' => 999];
    expectPage(manageReservation($managementClient, $editedId, 1, 'edit', $changes), 303);
    $after = reservationRow($managementDb, $editedId);
    foreach (['room_id', 'reservation_date', 'applicant_name', 'applicant_email', 'applicant_phone_number', 'applicant_department',
        'applicant_position', 'purpose', 'attendee_count', 'chairperson'] as $field) {
        same($changes[$field], (string) $after[$field], 'Edited field ' . $field);
    }
    same([$before['id'], $before['applicant_id'], $before['created_at'], 'pending', 2],
        [$after['id'], $after['applicant_id'], $after['created_at'], $after['status'], (int) $after['version']], 'System-managed fields');
    same($otherBefore, reservationRow($managementDb, $otherId), 'Unrelated reservation changed');
    same('applicant@example.test', $managementDb->query('SELECT email FROM applicants WHERE id = ' . (int) $after['applicant_id'])->fetch_row()[0], 'Original applicant association changed');
    $newSessions = $repository->sessions($editedId);
    same($sessions[0], $newSessions[0], 'Unchanged session ID or timestamp changed');
    check($sessions[1]['id'] !== $newSessions[1]['id'] && $newSessions[1]['start_time'] === '11:00:00', 'Modified session row was not replaced');
    $audit = $managementDb->query("SELECT previous_values, new_values FROM audit_logs WHERE entity_id = $editedId AND action = 'reservation_updated'")->fetch_row();
    check(str_contains($audit[0], 'Mesyuarat Peribadi Rekaan') && str_contains($audit[1], 'Perbincangan baharu'), 'Content audit did not record changed values');
    check(!str_contains($audit[1], 'edit-new@example.test'), 'Private contact value copied unnecessarily into audit');
    $details = $managementClient->request('reservation', null, ['id' => $editedId]);
    expectPage($details, 200);
    check(str_contains($details['body'], 'Sejarah tindakan pentadbiran') && str_contains($details['body'], 'Butiran dikemas kini'), 'Audit history missing from detail page');
});

test('edits reject occupied destinations and stale browser versions', static function () use ($managementClient, $managementService, $managementActor, $managementDb, &$editedId): void {
    $date = reservationDate(32);
    $managementService->createByAdministrator($managementActor, reservationInput(['room_id' => '11', 'reservation_date' => $date]), reservationKey());
    $record = reservationRow($managementDb, $editedId);
    $draft = reservationInput(['room_id' => '11', 'reservation_date' => $date]);
    expectPage(manageReservation($managementClient, $editedId, 2, 'edit', $draft), 409);
    same($record, reservationRow($managementDb, $editedId), 'Conflict changed reservation');
    $stale = manageReservation($managementClient, $editedId, 1, 'edit', ['sessions' => '13:00-14:00'] + $draft);
    expectPage($stale, 409);
    check(str_contains($stale['body'], 'Tempahan telah berubah'), 'Localized stale edit feedback missing');
    same($record, reservationRow($managementDb, $editedId), 'Stale request changed reservation');
    $own = $managementService->createByAdministrator($managementActor, reservationInput(['room_id' => '13', 'reservation_date' => $date]), reservationKey())['id'];
    $managementService->edit($managementActor, $own, 1, reservationInput(['room_id' => '13', 'reservation_date' => $date, 'sessions' => '08:15-09:10']));
    same('approved', reservationRow($managementDb, $own)['status'], 'Reservation blocked its own schedule change');
});

test('status operations enforce transitions and retain optional reasons in history', static function () use ($managementClient, $managementService, $managementActor, $managementDb): void {
    $input = reservationInput(['reservation_date' => reservationDate(33)]);
    $id = $managementService->submit($input, reservationKey())['id'];
    expectPage(manageReservation($managementClient, $id, 1, 'reject', ['reason' => 'Maklumat belum disahkan']), 303);
    same('rejected', reservationRow($managementDb, $id)['status'], 'Reject status');
    expectPage(manageReservation($managementClient, $id, 2, 'approve'), 409);
    expectPage(manageReservation($managementClient, $id, 2, 'reopen'), 303);
    $occupant = $managementService->createByAdministrator($managementActor, $input, reservationKey())['id'];
    expectPage(manageReservation($managementClient, $id, 3, 'approve'), 409);
    expectPage(manageReservation($managementClient, $occupant, 1, 'cancel', ['reason' => '']), 303);
    same(null, reservationRow($managementDb, $occupant)['cancellation_reason'], 'Blank optional cancellation reason');
    expectPage(manageReservation($managementClient, $occupant, 2, 'reopen'), 303);
    expectPage(manageReservation($managementClient, $id, 3, 'approve'), 303);
    expectPage(manageReservation($managementClient, $id, 4, 'cancel', ['reason' => 'Mesyuarat ditunda']), 303);
    $row = reservationRow($managementDb, $id);
    same(['cancelled', 'Maklumat belum disahkan', 'Mesyuarat ditunda'], [$row['status'], $row['rejection_reason'], $row['cancellation_reason']], 'Status and retained reasons');
    same(['reservation_rejected', 'reservation_reopened', 'reservation_approved', 'reservation_cancelled'],
        array_column($managementDb->query("SELECT action FROM audit_logs WHERE entity_type = 'reservation' AND entity_id = $id ORDER BY id")->fetch_all(), 0), 'Enforced status history');
});

test('soft deletion preserves an approved record and restoration rechecks occupancy', static function () use ($managementClient, $managementService, $managementActor, $managementDb): void {
    $date = reservationDate(34);
    $input = reservationInput(['reservation_date' => $date]);
    $id = $managementService->createByAdministrator($managementActor, $input, reservationKey())['id'];
    $before = reservationRow($managementDb, $id);
    $repository = new ReservationRepository($managementDb);
    $sessions = $repository->sessions($id);
    expectPage(manageReservation($managementClient, $id, 1, 'delete'), 303);
    $deleted = reservationRow($managementDb, $id);
    check($deleted['deleted_at'] !== null, 'Deletion flag missing');
    same([$before['created_at'], $before['status'], $before['applicant_id'], $before['applicant_name']],
        [$deleted['created_at'], $deleted['status'], $deleted['applicant_id'], $deleted['applicant_name']], 'Deleted record changed');
    same($sessions, $repository->sessions($id), 'Soft deletion changed sessions');
    $calendar = $managementClient->request('calendar', null, ['from' => $date, 'to' => $date]);
    same([], json_decode($calendar['body'], true, 512, JSON_THROW_ON_ERROR), 'Deleted record occupied the public calendar');
    $active = $managementClient->request('admin-reservations', null, ['from' => $date, 'to' => $date]);
    check(!str_contains($active['body'], 'page=reservation&amp;id=' . $id . '"'), 'Deleted record appeared in active listing');
    $deletedList = $managementClient->request('admin-reservations', null, ['from' => $date, 'to' => $date, 'state' => 'deleted']);
    check(str_contains($deletedList['body'], 'page=reservation&amp;id=' . $id . '"'), 'Deleted listing omitted archived record');

    $blocker = $managementService->createByAdministrator($managementActor, $input, reservationKey())['id'];
    expectPage(manageReservation($managementClient, $id, 2, 'restore'), 409);
    same($deleted, reservationRow($managementDb, $id), 'Failed restore changed record');
    $managementService->changeState($managementActor, $blocker, 1, 'cancel');
    expectPage(manageReservation($managementClient, $id, 2, 'restore'), 303);
    $restored = reservationRow($managementDb, $id);
    same(['approved', null, 3], [$restored['status'], $restored['deleted_at'], (int) $restored['version']], 'Restore did not preserve approved status');
    same($sessions, $repository->sessions($id), 'Restoration changed sessions');
});

test('incomplete legacy records are reported and can be corrected before approval or restoration', static function () use ($managementClient, $managementService, $managementActor, $managementDb): void {
    $date = reservationDate(-55);
    $managementDb->query("INSERT INTO reservations (applicant_id, room_id, reservation_date, applicant_name, applicant_email)
        VALUES (1, 13, '$date', 'Rekod tidak lengkap', 'missing-email')");
    $pending = (int) $managementDb->insert_id;
    $details = $managementClient->request('reservation', null, ['id' => $pending]);
    expectPage($details, 200);
    check(str_contains($details['body'], 'Maklumat tempahan perlu disemak') && str_contains($details['body'], 'Tiada sesi direkodkan'), 'Incomplete legacy record not reported');
    expectReservationError('applicant_email', static fn () => $managementService->approve($managementActor, $pending, 1));
    $managementService->edit($managementActor, $pending, 1, reservationInput(['room_id' => '13', 'reservation_date' => $date]));
    $managementService->approve($managementActor, $pending, 2);
    same('approved', reservationRow($managementDb, $pending)['status'], 'Corrected record was not approved');

    $managementDb->query("INSERT INTO reservations (applicant_id, room_id, reservation_date, applicant_name, applicant_email, status, deleted_at)
        VALUES (1, 12, '$date', 'Rekod lama dipadam', 'missing-email', 'approved', UTC_TIMESTAMP())");
    $legacy = (int) $managementDb->insert_id;
    expectReservationError('sessions', static fn () => $managementService->changeState($managementActor, $legacy, 1, 'restore'));
    $managementService->edit($managementActor, $legacy, 1, reservationInput(['room_id' => '12', 'reservation_date' => $date]));
    check(reservationRow($managementDb, $legacy)['deleted_at'] !== null, 'Correcting a deleted record restored it implicitly');
    $managementService->changeState($managementActor, $legacy, 2, 'restore');
    same(null, reservationRow($managementDb, $legacy)['deleted_at'], 'Corrected approved record did not restore');
});

test('downloads are authorized and attachment replacement and removal keep historical files', static function () use ($managementHttp, $managementClient, $managementDb, &$attachmentReservation): void {
    $date = reservationDate(35);
    $pdf = __DIR__ . '/fixtures/1700000000_fictional-agenda.pdf';
    $initialFile = ['attachment' => new CURLFile($pdf, 'application/pdf', 'asal.pdf')];
    expectPage($managementClient->request('admin-reservations', reservationForm($managementClient, 'admin-reservations')
        + reservationInput(['reservation_date' => $date]), [], $initialFile), 303, 'admin-reservations');
    $attachmentReservation = (int) $managementDb->query("SELECT id FROM reservations WHERE reservation_date = '$date'")->fetch_row()[0];
    $id = $attachmentReservation;
    expectPage($managementHttp->client()->request('reservation', null, ['id' => $id]), 303, 'login');
    expectPage($managementHttp->client()->request('reservation-attachment', null, ['id' => $id]), 303, 'login');
    $download = $managementClient->request('reservation-attachment', null, ['id' => $id]);
    expectPage($download, 200);
    same('application/octet-stream', $download['headers']['content-type'], 'Download must be served as attachment');
    check(str_contains($download['headers']['content-disposition'], 'filename="asal.pdf"'), 'Missing safe download filename');
    same(file_get_contents($pdf), $download['body'], 'Current attachment bytes');
    $oldKey = reservationRow($managementDb, $id)['attachment_storage_key'];
    $replacement = ['attachment' => new CURLFile($pdf, 'application/pdf', 'baharu.pdf')];
    expectPage(manageReservation($managementClient, $id, 1, 'edit', reservationInput(['reservation_date' => $date]), $replacement), 303);
    $oldRevision = (int) $managementDb->query("SELECT id FROM reservation_attachment_history WHERE reservation_id = $id")->fetch_row()[0];
    $history = $managementClient->request('reservation-attachment', null, ['id' => $id, 'revision' => $oldRevision]);
    expectPage($history, 200);
    check(str_contains($history['headers']['content-disposition'], 'asal.pdf'), 'Archived filename');
    same(file_get_contents($pdf), $history['body'], 'Archived attachment bytes');
    expectPage($managementClient->request('reservation-attachment', null, ['id' => $id + 10000, 'revision' => $oldRevision]), 404);
    $newKey = reservationRow($managementDb, $id)['attachment_storage_key'];
    expectPage(manageReservation($managementClient, $id, 2, 'edit', ['remove_attachment' => '1'] + reservationInput(['reservation_date' => $date])), 303);
    same(null, reservationRow($managementDb, $id)['attachment_storage_key'], 'Active attachment was not removed');
    expectPage($managementClient->request('reservation-attachment', null, ['id' => $id]), 404);
    same(2, (int) $managementDb->query("SELECT COUNT(*) FROM reservation_attachment_history WHERE reservation_id = $id")->fetch_row()[0], 'Historical references lost');
    check(is_file($managementHttp->storage . '/attachments/' . $oldKey) && is_file($managementHttp->storage . '/attachments/' . $newKey), 'Historical copies lost');
    $body = $managementClient->request('reservation', null, ['id' => $id])['body'];
    check(str_contains($body, 'Lampiran terdahulu') && !str_contains($body, $oldKey) && !str_contains($body, $newKey), 'Private key leaked into attachment history');
    expectPage(manageReservation($managementClient, $id, 3, 'delete'), 303);
    expectPage($managementClient->request('reservation-attachment', null, ['id' => $id, 'revision' => $oldRevision]), 200);
});

test('an audit failure rolls back attachment replacement and cleans the staged copy', static function () use ($managementDb, $managementClient, $managementHttp): void {
    $date = reservationDate(36);
    $fields = reservationInput(['reservation_date' => $date]);
    $pdf = __DIR__ . '/fixtures/1700000000_fictional-agenda.pdf';
    expectPage($managementClient->request('admin-reservations', reservationForm($managementClient, 'admin-reservations') + $fields,
        [], ['attachment' => new CURLFile($pdf, 'application/pdf', 'sebelum.pdf')]), 303);
    $id = (int) $managementDb->query("SELECT id FROM reservations WHERE reservation_date = '$date'")->fetch_row()[0];
    $before = reservationRow($managementDb, $id);
    $copies = glob($managementHttp->storage . '/attachments/*');
    $managementDb->query("CREATE TRIGGER test_fail_edited_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fictional replacement audit failure'");
    try {
        expectPage(manageReservation($managementClient, $id, 1, 'edit', ['purpose' => 'Tidak patut disimpan'] + $fields,
            ['attachment' => new CURLFile($pdf, 'application/pdf', 'selepas.pdf')]), 500);
    } finally {
        $managementDb->query('DROP TRIGGER test_fail_edited_audit');
    }
    same($before, reservationRow($managementDb, $id), 'Replacement escaped rollback');
    same(0, (int) $managementDb->query("SELECT COUNT(*) FROM reservation_attachment_history WHERE reservation_id = $id")->fetch_row()[0], 'Archive row escaped rollback');
    same($copies, glob($managementHttp->storage . '/attachments/*'), 'Staged replacement left a file');
});

test('history search paginates with literal filters and allowlisted deterministic ordering', static function () use ($managementClient, $managementService): void {
    $date = reservationDate(37);
    $ids = [];
    for ($i = 1; $i <= 27; $i++) {
        $ids[] = $managementService->submit(reservationInput(['reservation_date' => $date, 'room_id' => '12',
            'applicant_name' => 'Nama %Padan ' . $i, 'applicant_department' => 'Jabatan Arkib', 'purpose' => 'Semakan Paginasi']), reservationKey())['id'];
    }
    $managementService->submit(reservationInput(['reservation_date' => $date, 'room_id' => '12',
        'applicant_name' => 'Nama XPadan', 'applicant_department' => 'Jabatan Arkib', 'purpose' => 'Semakan Paginasi']), reservationKey());
    $filters = ['applicant_name' => '%Padan', 'applicant_department' => 'Arkib', 'purpose' => 'Paginasi', 'room_id' => '12',
        'from' => $date, 'to' => $date, 'status' => 'pending', 'state' => 'active', 'sort' => 'earliest'];
    $first = $managementClient->request('admin-reservations', null, $filters);
    $second = $managementClient->request('admin-reservations', null, ['number' => '2'] + $filters);
    expectPage($first, 200);
    expectPage($second, 200);
    check(str_contains($first['body'], '27 tempahan') && str_contains($first['body'], 'Halaman seterusnya'), 'Wrong history count or navigation');
    preg_match_all('/page=reservation&amp;id=(\d+)/', $first['body'], $firstIds);
    preg_match_all('/page=reservation&amp;id=(\d+)/', $second['body'], $secondIds);
    same(array_map('strval', $ids), array_merge($firstIds[1], $secondIds[1]), 'History ordering or literal search mismatch');
    expectPage($managementClient->request('admin-reservations', null, ['sort' => 'unrecognized']), 422);
});

test('concurrent cross-room movement and stale edits leave one consistent winner', static function () use ($managementDb, $admin, $managementService, $managementActor, $secondManagementActor): void {
    $date = reservationDate(38);
    $first = $managementService->createByAdministrator($managementActor, reservationInput(['reservation_date' => $date, 'room_id' => '11']), reservationKey())['id'];
    $second = $managementService->createByAdministrator($secondManagementActor, reservationInput(['reservation_date' => $date, 'room_id' => '12']), reservationKey())['id'];
    $destination = reservationInput(['reservation_date' => $date, 'room_id' => '13']);
    same(['committed', 'room_conflict'], raceReservations($managementDb, $admin, 13, [
        ['action' => 'edit', 'actor' => $managementActor, 'id' => $first, 'input' => $destination],
        ['action' => 'edit', 'actor' => $secondManagementActor, 'id' => $second, 'input' => $destination],
    ]), 'Concurrent room moves');
    same(1, (int) $managementDb->query("SELECT COUNT(*) FROM reservations WHERE reservation_date = '$date' AND room_id = 13 AND status = 'approved'")->fetch_row()[0], 'Conflicting room move committed');

    $date = reservationDate(39);
    $input = reservationInput(['reservation_date' => $date, 'room_id' => '12']);
    $id = $managementService->submit($input, reservationKey())['id'];
    same(['committed', 'reservation_stale'], raceReservations($managementDb, $admin, 12, [
        ['action' => 'edit', 'actor' => $managementActor, 'id' => $id, 'input' => ['purpose' => 'Pertama'] + $input],
        ['action' => 'edit', 'actor' => $secondManagementActor, 'id' => $id, 'input' => ['purpose' => 'Kedua'] + $input],
    ]), 'Concurrent same-record edit');
    same(2, (int) reservationRow($managementDb, $id)['version'], 'More than one stale edit committed');
});

test('SQL inspection views group sessions and isolate readers from private tables and writes', static function () use ($managementDb, $root, &$attachmentReservation): void {
    $all = (int) $managementDb->query('SELECT COUNT(*) FROM reservations')->fetch_row()[0];
    same($all, (int) $managementDb->query('SELECT COUNT(*) FROM v_all_reservations')->fetch_row()[0], 'All view cardinality');
    foreach (['pending', 'approved', 'rejected', 'cancelled'] as $status) {
        $expected = $managementDb->query("SELECT id FROM reservations WHERE status = '$status' AND deleted_at IS NULL ORDER BY id")->fetch_all();
        $actual = $managementDb->query('SELECT reservation_id FROM v_' . $status . '_reservations ORDER BY reservation_id')->fetch_all();
        same($expected, $actual, 'Status inspection view ' . $status);
    }
    $row = $managementDb->query('SELECT session_count, session_intervals, reservation_status FROM v_deleted_reservations WHERE reservation_id = ' . $attachmentReservation)->fetch_row();
    same([2, '08:00:00-09:00:00 | 09:00:00-09:30:00', 'approved'], [(int) $row[0], $row[1], $row[2]], 'Deleted inspection view contents');
    same(0, (int) $managementDb->query("SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND IS_UPDATABLE <> 'NO'")->fetch_row()[0], 'Updatable inspection view');

    $password = 'Fictional view reader secret';
    $managementDb->query("CREATE USER 'reservation_inspector'@'localhost' IDENTIFIED BY '$password'");
    $grants = str_replace('reservation_dev', 'phase4_management', file_get_contents($root . '/database/grants/reservation-inspector.sql.example'));
    $managementDb->multi_query($grants);
    while ($managementDb->more_results()) {
        $managementDb->next_result();
    }
    $oldUser = getenv('DB_USER');
    $oldPassword = getenv('DB_PASSWORD');
    try {
        putenv('DB_USER=reservation_inspector');
        putenv('DB_PASSWORD=' . $password);
        $inspector = Database::connect(Config::load($root));
        same($all, (int) $inspector->query('SELECT COUNT(*) FROM v_all_reservations')->fetch_row()[0], 'Reporting account cannot read the view');
        foreach (['SELECT applicant_email FROM reservations', "UPDATE v_all_reservations SET meeting_purpose = 'Ujian'"] as $query) {
            try {
                $inspector->query($query);
                throw new RuntimeException('Inspection account unexpectedly acquired broader privileges');
            } catch (mysqli_sql_exception $error) {
                same(1142, $error->getCode(), 'Expected permission denial');
            }
        }
        $inspector->close();
    } finally {
        putenv('DB_USER=' . $oldUser);
        putenv('DB_PASSWORD=' . $oldPassword);
    }
});

test('a migrated legacy attachment can be downloaded through the authenticated endpoint', static function () use ($root, $workspace, $config): void {
    createDatabase('phase4_legacy', true);
    same('migrated', runMigration('--apply', 0)['status'], 'Legacy attachment migration');
    $server = new AdminTestServer($root, $workspace, ['APP_STORAGE_PATH' => $config->get('APP_STORAGE_PATH')]);
    try {
        $client = $server->client();
        expectPage($client->login('admin@example.test', 'FixtureOnly-Reservation-V2!'), 303, 'accounts');
        $file = $client->request('reservation-attachment', null, ['id' => 41]);
        expectPage($file, 200);
        same(file_get_contents(__DIR__ . '/fixtures/1700000000_fictional-agenda.pdf'), $file['body'], 'Legacy attachment content');
    } finally {
        $server->close();
    }
});

$managementHttp->close();
