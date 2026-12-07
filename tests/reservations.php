<?php

declare(strict_types=1);

use Reservation\Repositories\ReservationRepository;
use Reservation\Services\AdminAccounts;
use Reservation\Services\ReservationException;
use Reservation\Services\ReservationService;

function reservationDate(int $days): string
{
    return (new DateTimeImmutable('today'))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
}

function reservationInput(array $values = []): array
{
    return $values + ['room_id' => '11', 'reservation_date' => reservationDate(2), 'applicant_name' => 'Pemohon Rekaan',
        'applicant_email' => 'applicant@example.test', 'applicant_phone_number' => '000-0000000', 'applicant_department' => 'Unit Rekaan',
        'applicant_position' => 'Jawatan Rekaan', 'purpose' => 'Mesyuarat Peribadi Rekaan', 'attendee_count' => '25', 'chairperson' => 'Pengerusi Rekaan',
        'sessions' => "08:00-09:00\n09:00-09:30"];
}

function reservationKey(): string
{
    return bin2hex(random_bytes(32));
}

function expectReservationError(string $reason, callable $operation): void
{
    try {
        $operation();
    } catch (ReservationException $error) {
        same($reason, $error->getMessage(), 'Reservation failure');
        return;
    }
    throw new RuntimeException('Expected reservation failure ' . $reason);
}

function reservationForm(AdminTestClient $client, string $page): array
{
    $form = $client->request($page);
    expectPage($form, 200);
    check(preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $form['body'], $csrf) === 1, 'Reservation CSRF token missing');
    check(preg_match('/name="submission_key" value="([a-f0-9]{64})"/', $form['body'], $key) === 1, 'Reservation submission key missing');
    return ['csrf_token' => $csrf[1], 'submission_key' => $key[1], 'action' => 'create'];
}

function reservationRow(mysqli $db, int $id): array
{
    return $db->query('SELECT * FROM reservations WHERE id = ' . $id)->fetch_assoc();
}

function raceReservations(mysqli $database, mysqli $observer, int $room, array $jobs): array
{
    $database->begin_transaction();
    $workers = [];
    $connectionIds = [];
    try {
        check((new ReservationRepository($database))->lockRoom($room), 'Race test lock target missing');
        foreach ($jobs as $job) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/support/reservation-worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR))],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            check(is_resource($process), 'Could not launch reservation worker');
            $workers[] = [$process, $pipes];
            $connectionIds[] = workerConnectionId($pipes[1]);
        }
        $waiting = waitForLockedQueries($observer, $connectionIds, 'SELECT id FROM rooms WHERE id = % FOR UPDATE');
    } finally {
        $database->rollback();
        $outcomes = [];
        foreach ($workers as [$process, $pipes]) {
            $outcomes[] = trim(stream_get_contents($pipes[1]));
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            same(0, proc_close($process), 'Worker exit status ' . $error);
        }
    }
    same(count($jobs), $waiting, 'Independent transactions did not wait together on the room');
    sort($outcomes);
    return $outcomes;
}

test('version 005 upgrades installed Phase 2 without changing legacy reservation fields', static function (): void {
    $database = createDatabase('phase3_upgrade', false);
    removeManagementSchema($database);
    $database->query('ALTER TABLE reservations DROP INDEX ux_reservations_submission_key,
        DROP COLUMN submission_key_hash, DROP COLUMN submission_payload_hash');
    $database->query("DELETE FROM schema_migrations WHERE version = '005_reservation_submissions'");
    $database->query("INSERT INTO rooms (id, name) VALUES (15, 'Bilik Migrasi Rekaan')");
    $database->query("INSERT INTO applicants (id, name, email) VALUES (18, 'Pemohon Migrasi', 'migration@example.test')");
    $database->query("INSERT INTO reservations (id, applicant_id, room_id, reservation_date, applicant_name, applicant_email, purpose, created_at, version)
        VALUES (23, 18, 15, '2025-01-01', 'Nama Sejarah', 'migration@example.test', 'Tujuan Sejarah', '2024-12-07 08:09:10', 3)");
    $query = 'SELECT id, applicant_id, room_id, status, purpose, created_at, version FROM reservations WHERE id = 23';
    $before = $database->query($query)->fetch_row();
    same(['005_reservation_submissions', '006_reservation_management'], runMigration('--preflight', 0)['pending_versions'], 'Upgrade plan');
    same('migrated', runMigration('--apply', 0)['status'], 'Phase 2 installation upgrade');
    same($before, $database->query($query)->fetch_row(), 'Existing reservation changed');
    same([null, null], $database->query('SELECT submission_key_hash, submission_payload_hash FROM reservations WHERE id = 23')->fetch_row(), 'Legacy submission keys');
});

$reservationDb = createDatabase('phase3_reservations', false);
$reservationDb->query("INSERT INTO rooms (id, name, capacity) VALUES (11, 'Bilik Bakau', 2), (12, 'Bilik Kenyalang', 4)");
$registration = new AdminAccounts($reservationDb);
$reservationAdminPassword = 'Fictional reservation admin password';
$reservationAdmin = ['id' => $registration->bootstrap('Pentadbir Tempahan', 'booking-admin@example.test', $reservationAdminPassword), 'session_version' => 1];
$secondReservationAdmin = ['id' => $registration->create($reservationAdmin, 'Pentadbir Kedua', 'booking-second@example.test', $reservationAdminPassword), 'session_version' => 1];
$reservationService = new ReservationService($reservationDb, $config);
$reservationHttp = new AdminTestServer($root, $workspace);
$guestReservationClient = $reservationHttp->client();
$adminReservationClient = $reservationHttp->client();

test('public form submits multiple pending sessions without authentication', static function () use ($guestReservationClient, $reservationDb): void {
    $form = reservationForm($guestReservationClient, 'reserve');
    $draft = reservationInput();
    expectPage($guestReservationClient->request('reserve', $form + $draft), 303, 'reserve');
    $success = $guestReservationClient->request('reserve');
    check(str_contains($success['body'], 'menunggu pengesahan'), 'Submission confirmation absent');
    $record = reservationRow($reservationDb, 1);
    same('pending', $record['status'], 'Public submission status');
    same(25, (int) $record['attendee_count'], 'Attendee count must be independent of room capacity');
    same([['08:00:00', '09:00:00'], ['09:00:00', '09:30:00']],
        $reservationDb->query('SELECT start_time, end_time FROM reservation_sessions ORDER BY id')->fetch_all(), 'Multiple adjacent sessions');
    same(0, (int) $reservationDb->query('SELECT COUNT(*) FROM audit_logs WHERE entity_type = "reservation"')->fetch_row()[0], 'Public created administrative audit');
});

test('reservation routes enforce authorization and CSRF with localized feedback', static function () use ($guestReservationClient, $adminReservationClient, $reservationAdminPassword): void {
    $form = reservationForm($guestReservationClient, 'reserve');
    expectPage($guestReservationClient->request('admin-reservations', $form + reservationInput()), 303, 'login');
    expectPage($guestReservationClient->request('reserve', reservationInput()), 403);
    $invalid = $guestReservationClient->request('reserve', $form + reservationInput(['room_id' => '999']));
    expectPage($invalid, 422);
    check(str_contains($invalid['body'], 'Pilih bilik mesyuarat yang wujud'), 'Missing Malay room error');
    expectPage($adminReservationClient->login('booking-admin@example.test', $reservationAdminPassword), 303, 'accounts');
    expectPage($adminReservationClient->request('admin-reservations', ['action' => 'approve', 'reservation_id' => 1, 'version' => 1]), 403);
});

test('central validation rejects unknown rooms, malformed fields, dates, times, and internal overlaps', static function () use ($reservationService, $reservationDb): void {
    $cases = [
        ['room_id', ['room_id' => '99']], ['room_id', ['room_id' => ['11']]],
        ['applicant_name', ['applicant_name' => '  ']], ['applicant_name', ['applicant_name' => str_repeat('a', 256)]],
        ['applicant_email', ['applicant_email' => 'not-an-email']], ['applicant_phone_number', ['applicant_phone_number' => false]],
        ['attendee_count', ['attendee_count' => '-1']], ['purpose', ['purpose' => str_repeat('a', 501)]],
        ['reservation_date', ['reservation_date' => '2026-02-30']], ['reservation_date', ['reservation_date' => '26-01-01']],
        ['sessions', ['sessions' => []]], ['session_time', ['sessions' => '09:00-24:00']],
        ['session_time', ['sessions' => '09:00-09:60']], ['session_interval', ['sessions' => '09:00-09:00']],
        ['session_interval', ['sessions' => '23:00-01:00']], ['session_overlap', ['sessions' => "09:00-10:00\n08:00-09:10"]],
        ['past_date', ['reservation_date' => reservationDate(-1)]],
    ];
    foreach ($cases as [$reason, $fields]) {
        expectReservationError($reason, static fn () => $reservationService->submit(reservationInput($fields), reservationKey()));
    }
    same(1, (int) $reservationDb->query('SELECT COUNT(*) FROM reservations')->fetch_row()[0], 'Validation created records');
});

test('administrator route creates an approved historical reservation outside office hours', static function () use ($adminReservationClient, $reservationDb, $reservationAdmin): void {
    $form = reservationForm($adminReservationClient, 'admin-reservations');
    $date = reservationDate(-4);
    expectPage($adminReservationClient->request('admin-reservations', $form + reservationInput(['reservation_date' => $date, 'sessions' => '01:00-02:15'])), 303, 'admin-reservations');
    $row = $reservationDb->query("SELECT id, status FROM reservations WHERE reservation_date = '$date'")->fetch_row();
    same('approved', $row[1], 'Administrator creation status');
    $audit = $reservationDb->query("SELECT admin_account_id, action, entity_id, new_values FROM audit_logs WHERE entity_type = 'reservation'")->fetch_row();
    same([$reservationAdmin['id'], 'reservation_created', (int) $row[0]], [(int) $audit[0], $audit[1], (int) $audit[2]], 'Administrator reservation audit');
    same(['status', 'version', 'room_id', 'reservation_date', 'sessions'], array_keys(json_decode($audit[3], true, 512, JSON_THROW_ON_ERROR)), 'Reservation audit field allowlist');
});

test('retries use normalized payloads and preserve separate applicant snapshots', static function () use ($reservationDb, $reservationService): void {
    $date = reservationDate(3);
    $input = reservationInput(['reservation_date' => $date]);
    $key = reservationKey();
    $first = $reservationService->submit($input, $key);
    $retry = $reservationService->submit(['sessions' => "09:00:00-09:30:00\n08:00:00-09:00:00"] + $input, $key);
    same(['id' => $first['id'], 'replayed' => true], $retry, 'Normalized idempotent result');
    expectReservationError('submission_changed', static fn () => $reservationService->submit(['purpose' => 'Tujuan lain'] + $input, $key));
    $second = $reservationService->submit(['applicant_name' => 'Butiran baharu', 'applicant_phone_number' => '111', 'applicant_department' => 'Jabatan lain'] + $input, reservationKey());
    check($first['id'] !== $second['id'], 'Separate pending applications were deduplicated');
    $firstRow = reservationRow($reservationDb, $first['id']);
    $secondRow = reservationRow($reservationDb, $second['id']);
    same($firstRow['applicant_id'], $secondRow['applicant_id'], 'Applicant association');
    same(['Pemohon Rekaan', '000-0000000', 'Unit Rekaan'], [$firstRow['applicant_name'], $firstRow['applicant_phone_number'], $firstRow['applicant_department']], 'Earlier snapshot');
    same(['Butiran baharu', '111', 'Jabatan lain'], [$secondRow['applicant_name'], $secondRow['applicant_phone_number'], $secondRow['applicant_department']], 'New snapshot');
    $people = $reservationDb->query('SELECT name, phone_number, department FROM applicants')->fetch_all();
    same([['Pemohon Rekaan', '000-0000000', 'Unit Rekaan']], $people, 'Shared applicant was overwritten or duplicated');
});

test('approval rechecks availability, rejects stale versions, and records its audit atomically', static function () use ($reservationDb, $reservationService, $adminReservationClient, $secondReservationAdmin): void {
    $input = reservationInput(['reservation_date' => reservationDate(4), 'sessions' => '08:00-09:00']);
    $first = $reservationService->submit($input, reservationKey())['id'];
    $second = $reservationService->submit($input, reservationKey())['id'];
    $fields = ['action' => 'approve', 'reservation_id' => $first];
    $pending = $adminReservationClient->request('admin-reservations');
    check(str_contains($pending['body'], 'Mesyuarat Peribadi Rekaan') && str_contains($pending['body'], '08:00:00–09:00:00'), 'Pending reservation or sessions missing from admin review');
    expectPage($adminReservationClient->submit('admin-reservations', $fields + ['version' => 2]), 409);
    expectPage($adminReservationClient->submit('admin-reservations', $fields + ['version' => 1]), 303, 'admin-reservations');
    expectPage($adminReservationClient->submit('admin-reservations', $fields + ['version' => 1]), 409);
    expectReservationError('room_conflict', static fn () => $reservationService->approve($secondReservationAdmin, $second, 1));
    same('pending', reservationRow($reservationDb, $second)['status'], 'Conflicting pending request was altered');
    same(2, (int) reservationRow($reservationDb, $first)['version'], 'Approval did not advance version');
    same(1, (int) $reservationDb->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'reservation_approved' AND entity_id = $first")->fetch_row()[0], 'Single successful approval audit');
});

test('approved occupancy checks every session, allows different rooms and adjacent times, and ignores soft-deleted records', static function () use ($reservationDb, $reservationService, $reservationAdmin, &$publicCalendarDate): void {
    $publicCalendarDate = reservationDate(5);
    $input = reservationInput(['reservation_date' => $publicCalendarDate, 'sessions' => '09:00-10:00']);
    $approved = $reservationService->createByAdministrator($reservationAdmin, $input, reservationKey())['id'];
    same([], (new ReservationRepository($reservationDb))->approvedSessions(11, $publicCalendarDate, $approved), 'Self-exclusion from occupied sessions');
    $conflicting = ['sessions' => "06:00-07:00\n09:30-09:45"] + $input;
    expectReservationError('room_conflict', static fn () => $reservationService->submit($conflicting, reservationKey()));
    expectReservationError('room_conflict', static fn () => $reservationService->createByAdministrator($reservationAdmin, $conflicting, reservationKey()));
    $reservationService->createByAdministrator($reservationAdmin, ['room_id' => '12'] + $input, reservationKey());
    $reservationService->createByAdministrator($reservationAdmin, ['sessions' => '10:00-10:30'] + $input, reservationKey());
    $reservationDb->query('UPDATE reservations SET deleted_at = UTC_TIMESTAMP() WHERE id = ' . $approved);
    $later = $reservationService->submit($input, reservationKey());
    same('pending', reservationRow($reservationDb, $later['id'])['status'], 'Formerly occupied deleted slot unavailable');
});

test('public calendar emits only occupied time and room names without session cookies', static function () use ($reservationHttp, &$publicCalendarDate): void {
    $cal = $reservationHttp->client()->request('calendar', null, ['from' => $publicCalendarDate, 'to' => $publicCalendarDate]);
    expectPage($cal, 200);
    check(!isset($cal['headers']['set-cookie']), 'Calendar reads started a session');
    $rows = json_decode($cal['body'], true, 512, JSON_THROW_ON_ERROR);
    same([
        ['room' => 'Bilik Bakau', 'reservation_date' => $publicCalendarDate, 'start_time' => '10:00:00', 'end_time' => '10:30:00'],
        ['room' => 'Bilik Kenyalang', 'reservation_date' => $publicCalendarDate, 'start_time' => '09:00:00', 'end_time' => '10:00:00'],
    ], $rows, 'Calendar restricted projection');
    expectPage($reservationHttp->client()->request('calendar', null, ['from' => '2026-02-30']), 422);
    expectPage($reservationHttp->client()->request('calendar', ['action' => 'approve']), 405);
});

test('session insert and administrator audit failures roll back reservation writes', static function () use ($reservationDb, $reservationService, $reservationAdmin): void {
    $input = reservationInput(['reservation_date' => reservationDate(6), 'applicant_email' => 'rollback-booking@example.test']);
    $reservationDb->query("CREATE TRIGGER test_fail_session BEFORE INSERT ON reservation_sessions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fictional session failure'");
    try {
        $reservationService->submit($input, reservationKey());
        throw new RuntimeException('Session insert was expected to fail');
    } catch (mysqli_sql_exception $error) {
        check(str_contains($error->getMessage(), 'Fictional session failure'), 'Unexpected session database failure');
    } finally {
        $reservationDb->query('DROP TRIGGER test_fail_session');
    }
    same(0, (int) $reservationDb->query("SELECT COUNT(*) FROM applicants WHERE email = 'rollback-booking@example.test'")->fetch_row()[0], 'Applicant escaped rollback');
    same(0, (int) $reservationDb->query("SELECT COUNT(*) FROM reservations WHERE applicant_email = 'rollback-booking@example.test'")->fetch_row()[0], 'Reservation escaped rollback');

    $id = $reservationService->submit($input, reservationKey())['id'];
    $reservationDb->query("CREATE TRIGGER test_fail_reservation_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fictional reservation audit failure'");
    try {
        $reservationService->approve($reservationAdmin, $id, 1);
        throw new RuntimeException('Approval should roll back after audit failure');
    } catch (mysqli_sql_exception $error) {
        check(str_contains($error->getMessage(), 'Fictional reservation audit failure'), 'Unexpected audit database failure');
    } finally {
        $reservationDb->query('DROP TRIGGER test_fail_reservation_audit');
    }
    $row = reservationRow($reservationDb, $id);
    same(['pending', 1, null], [$row['status'], (int) $row['version'], $row['updated_at']], 'Approval escaped audit rollback');
});

test('private uploads are verified, hidden from the calendar, and cleaned after failed writes and retries', static function () use ($reservationDb, $reservationHttp, $adminReservationClient, $guestReservationClient, $workspace): void {
    $date = reservationDate(7);
    $input = reservationInput(['reservation_date' => $date, 'applicant_email' => 'attachment@example.test']);
    $pdf = __DIR__ . '/fixtures/1700000000_fictional-agenda.pdf';
    $fake = $workspace . '/fictional.txt';
    file_put_contents($fake, 'Fictional text, no document structure.');
    $form = reservationForm($adminReservationClient, 'admin-reservations');
    $files = ['attachment' => new CURLFile($pdf, 'text/plain', 'agenda.pdf')];
    expectPage($adminReservationClient->request('admin-reservations', $form + $input, [], ['attachment' => new CURLFile($fake, 'application/pdf', 'wrong.pdf')]), 422);
    expectPage($adminReservationClient->request('admin-reservations', $form + $input, [], $files), 303, 'admin-reservations');
    expectPage($adminReservationClient->request('admin-reservations', $form + $input, [], $files), 303, 'admin-reservations');
    $copies = glob($reservationHttp->storage . '/attachments/*');
    same(1, count($copies), 'Duplicate request left an extra attachment');
    $row = $reservationDb->query("SELECT attachment_storage_key, attachment_original_name, attachment_media_type, attachment_size_bytes
        FROM reservations WHERE applicant_email = 'attachment@example.test'")->fetch_row();
    same([basename($copies[0]), 'agenda.pdf', 'application/pdf', filesize($pdf)], [$row[0], $row[1], $row[2], (int) $row[3]], 'Verified stored metadata');
    same(hash_file('sha256', $pdf), hash_file('sha256', $copies[0]), 'Stored attachment bytes');
    $response = $reservationHttp->client()->request('calendar', null, ['from' => $date, 'to' => $date]);
    expectPage($response, 200);
    check(!str_contains($response['body'], $row[0]) && !str_contains($response['body'], 'agenda.pdf'), 'Attachment disclosed in calendar');
    $public = reservationForm($guestReservationClient, 'reserve');
    expectPage($guestReservationClient->request('reserve', $public + $input, [], $files), 409);
    same($copies, glob($reservationHttp->storage . '/attachments/*'), 'Conflict left an attachment');

    $later = ['reservation_date' => reservationDate(8), 'applicant_email' => 'attachment-rollback@example.test'] + $input;
    $reservationDb->query("CREATE TRIGGER test_fail_upload_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fictional upload audit failure'");
    try {
        expectPage($adminReservationClient->request('admin-reservations', reservationForm($adminReservationClient, 'admin-reservations') + $later, [], $files), 500);
    } finally {
        $reservationDb->query('DROP TRIGGER test_fail_upload_audit');
    }
    same($copies, glob($reservationHttp->storage . '/attachments/*'), 'Audit failure left an attachment');
    same(0, (int) $reservationDb->query("SELECT COUNT(*) FROM reservations WHERE applicant_email = 'attachment-rollback@example.test'")->fetch_row()[0], 'Audit failure left an attachment reference');

    $package = $workspace . '/fictional.docx';
    $archive = new ZipArchive();
    same(true, $archive->open($package, ZipArchive::CREATE), 'Build fictional Word package');
    $archive->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $archive->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body/></w:document>');
    check($archive->close(), 'Save fictional Word package');
    $word = ['attachment' => new CURLFile($package, 'application/octet-stream', 'ringkasan.docx')];
    $docxInput = ['reservation_date' => reservationDate(8), 'applicant_email' => 'word@example.test'] + $input;
    expectPage($guestReservationClient->request('reserve', reservationForm($guestReservationClient, 'reserve') + $docxInput, [], $word), 303, 'reserve');
    $type = $reservationDb->query("SELECT attachment_media_type FROM reservations WHERE applicant_email = 'word@example.test'")->fetch_row()[0];
    same('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $type, 'Validated DOCX media type');
});

test('concurrent approval requests serialize against approved availability', static function () use ($reservationDb, $admin, $reservationService, $reservationAdmin, $secondReservationAdmin): void {
    $date = reservationDate(9);
    $input = reservationInput(['reservation_date' => $date]);
    $first = $reservationService->submit($input, reservationKey())['id'];
    $second = $reservationService->submit($input, reservationKey())['id'];
    same(['committed', 'room_conflict'], raceReservations($reservationDb, $admin, 11, [
        ['action' => 'approve', 'actor' => $reservationAdmin, 'id' => $first],
        ['action' => 'approve', 'actor' => $secondReservationAdmin, 'id' => $second],
    ]), 'Concurrent approvals');
    same(1, (int) $reservationDb->query("SELECT COUNT(*) FROM reservations WHERE reservation_date = '$date' AND status = 'approved'")->fetch_row()[0], 'More than one overlapping approval');
});

test('concurrent administrator creation and public replay serialize independently', static function () use ($reservationDb, $admin, $reservationAdmin, $secondReservationAdmin): void {
    $date = reservationDate(10);
    $input = reservationInput(['reservation_date' => $date]);
    same(['committed', 'room_conflict'], raceReservations($reservationDb, $admin, 11, [
        ['action' => 'admin', 'actor' => $reservationAdmin, 'input' => $input, 'key' => reservationKey()],
        ['action' => 'admin', 'actor' => $secondReservationAdmin, 'input' => $input, 'key' => reservationKey()],
    ]), 'Concurrent approved creations');
    same(1, (int) $reservationDb->query("SELECT COUNT(*) FROM reservations WHERE reservation_date = '$date'")->fetch_row()[0], 'Concurrent approved creation wrote both rows');

    $date = reservationDate(11);
    $request = ['action' => 'public', 'input' => ['reservation_date' => $date] + $input, 'key' => reservationKey()];
    same(['committed', 'replayed'], raceReservations($reservationDb, $admin, 11, [$request, $request]), 'Concurrent duplicate requests');
    same(1, (int) $reservationDb->query("SELECT COUNT(*) FROM reservations WHERE reservation_date = '$date'")->fetch_row()[0], 'Duplicate requests wrote multiple rows');
});

test('a transient pre-commit deadlock is retried through the complete transaction', static function () use ($reservationDb, $reservationService, $reservationAdmin): void {
    $reservationDb->query('SET @fixture_attempts = 0');
    $reservationDb->query("CREATE TRIGGER test_retry_creation BEFORE INSERT ON reservations FOR EACH ROW BEGIN
        SET @fixture_attempts = @fixture_attempts + 1;
        IF @fixture_attempts = 1 THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'Fictional deadlock'; END IF; END");
    try {
        $result = $reservationService->createByAdministrator($reservationAdmin,
            reservationInput(['reservation_date' => reservationDate(12), 'applicant_email' => 'retry@example.test']), reservationKey());
    } finally {
        $reservationDb->query('DROP TRIGGER test_retry_creation');
    }
    same(2, (int) $reservationDb->query('SELECT @fixture_attempts')->fetch_row()[0], 'Retry count');
    same('approved', reservationRow($reservationDb, $result['id'])['status'], 'Retried write failed');
    same(1, (int) $reservationDb->query("SELECT COUNT(*) FROM applicants WHERE email = 'retry@example.test'")->fetch_row()[0], 'Retry duplicated the applicant');
});

$reservationHttp->close();
