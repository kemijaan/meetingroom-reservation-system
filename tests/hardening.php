<?php

declare(strict_types=1);

use Reservation\PrivateStorage;
use Reservation\Services\AdminAccounts;
use Reservation\Services\AdminPasswords;

$releaseRoot = realpath(getenv('RESERVATION_TEST_RELEASE_ROOT') ?: '');
check($releaseRoot !== false && dirname($releaseRoot) === realpath($root . '/.local'), 'A locally built production release is required');

test('production release excludes legacy, developer, credential, and private files', static function () use ($releaseRoot): void {
    foreach (['.git', '.env', '.env.example', '.local', 'config.php', 'config.v1.example.php', 'schema.sql', 'tests', 'storage', 'uploads',
        'admindashboard.php', 'create_admin.php', 'delete_booking.php', 'index.php', 'login.php', 'logout.php',
        'process_admin_booking.php', 'process_booking.php', 'update_status.php', 'start-dev.ps1', 'tools'] as $file) {
        check(!file_exists($releaseRoot . '/' . $file), 'Unexpected release member ' . $file);
    }
    same(['.', '..', 'assets', 'index.php'], scandir($releaseRoot . '/public'), 'Unexpected web root files');
    same(['.', '..', 'app.css', 'app.js', 'calendar.js', 'reservation-form.js'], scandir($releaseRoot . '/public/assets'), 'Unexpected public assets');
    foreach (['app/PrivateStorage.php', 'bin/migrate.php', 'database/migrations/006_reservation_management.sql', 'views/layout.php'] as $file) {
        check(is_file($releaseRoot . '/' . $file), 'Missing required release member ' . $file);
    }
});

test('private files reject redirected storage and new passwords require 12 characters', static function () use ($workspace): void {
    $storage = $workspace . '/private-paths';
    same(null, PrivateStorage::directory($storage, 'logs'), 'Redirected log directory was accepted');
    check(PrivateStorage::directory($storage, 'sessions', true) !== null, 'Unable to create a safe private directory');
    expectAdminError('invalid_password', static fn () => AdminPasswords::hash(str_repeat('é', 6)));
    $unicode = str_repeat('é', 12);
    check(AdminPasswords::verify($unicode, AdminPasswords::hash($unicode)), 'Valid Unicode password did not verify');
});

test('migration preflight reports a missing inspection view even with a complete journal', static function (): void {
    $database = createDatabase('phase5_view_drift', false);
    $database->query('DROP VIEW v_pending_reservations');
    $report = runMigration('--preflight', 2);
    check(in_array('Missing or unexpected read-only inspection view: v_pending_reservations', $report['issues'], true), 'View drift was not reported');
    check(!tableExists($database, 'v_pending_reservations'), 'Preflight tried to repair a drifted view');
});

$integrationDb = createDatabase('phase5_integration', false);
$integrationDb->query("INSERT INTO rooms (id, name, capacity) VALUES (11, 'Bilik Integrasi', 12)");
$integrationPassword = 'Fictional release integration password';
(new AdminAccounts($integrationDb))->bootstrap('Pentadbir Integrasi', 'integration@example.test', $integrationPassword);
$releaseHttp = new AdminTestServer($releaseRoot, $workspace);

test('new administration screens require a session and public assets retain a restricted CSP', static function () use ($releaseHttp): void {
    $guest = $releaseHttp->client();
    foreach (['overview', 'admin-calendar', 'applications', 'activity-log'] as $page) {
        expectPage($guest->request($page), 303, 'login');
    }
    $home = $guest->request('');
    expectPage($home, 200);
    $policy = $home['headers']['content-security-policy'] ?? '';
    foreach (["default-src 'none'", "script-src 'self'", "style-src 'self'", "img-src 'self'", "connect-src 'self'", "frame-ancestors 'none'"] as $rule) {
        check(str_contains($policy, $rule), 'Missing CSP rule: ' . $rule);
    }
    check(!str_contains($policy, 'unsafe-'), 'An unsafe execution mode was enabled');
    check(str_contains($home['body'], 'data-calendar') && !str_contains($home['body'], 'activity-log'), 'Public homepage displays unexpected navigation');
});

test('production fails closed on a wrong document root and treats HTTPS as server metadata', static function () use ($releaseRoot, $workspace): void {
    $settings = ['APP_ENV' => 'production', 'SESSION_SECURE_COOKIE' => 'true'];
    $wrongRoot = new AdminTestServer($releaseRoot, $workspace, $settings, true);
    $correctRoot = new AdminTestServer($releaseRoot, $workspace, $settings);
    try {
        $rootResponse = $wrongRoot->client()->request('calendar');
        expectPage($rootResponse, 500);
        check(!str_contains($rootResponse['body'], $releaseRoot), 'Physical release path leaked');
        $plain = $correctRoot->client()->request('reserve', null, [], [], ['X-Forwarded-Proto: https']);
        expectPage($plain, 403);
        check(str_contains($plain['body'], 'HTTPS'), 'Missing HTTPS configuration error');
    } finally {
        $wrongRoot->close();
        $correctRoot->close();
    }
});

test('packaged end-to-end workflow covers submission, accounts, edits, status, files, and history', static function () use ($releaseHttp, $integrationDb, $integrationPassword): void {
    $guest = $releaseHttp->client();
    $main = $releaseHttp->client();
    $colleague = $releaseHttp->client();
    $date = reservationDate(48);
    $data = reservationInput(['reservation_date' => $date, 'purpose' => 'Aliran Integrasi', 'applicant_name' => 'Pemohon Integrasi']);
    $pdf = __DIR__ . '/fixtures/1700000000_fictional-agenda.pdf';
    $submission = reservationForm($guest, 'reserve') + $data;
    expectPage($guest->request('reserve', $submission, [], ['attachment' => new CURLFile($pdf, 'application/pdf', 'permohonan.pdf')]), 303, 'reserve');
    $id = (int) $integrationDb->query('SELECT id FROM reservations')->fetch_row()[0];
    expectPage($guest->request('reservation-attachment', null, ['id' => $id]), 303, 'login');
    expectPage($main->login('integration@example.test', $integrationPassword), 303, 'accounts');

    $otherPassword = 'Fictional second release password';
    expectPage($main->submit('accounts', accountFields('create', ['name' => 'Pentadbir Kedua Integrasi', 'email' => 'integration-second@example.test'] + passwords($otherPassword))), 303, 'accounts');
    expectPage($colleague->login('integration-second@example.test', $otherPassword), 303, 'accounts');
    expectPage(manageReservation($colleague, $id, 1, 'approve'), 303);
    expectPage(manageReservation($colleague, $id, 2, 'edit', ['purpose' => 'Aliran Integrasi Dikemas Kini', 'sessions' => '15:00-16:00'] + $data,
        ['attachment' => new CURLFile($pdf, 'application/pdf', 'dikemas-kini.pdf')]), 303);
    expectPage(manageReservation($main, $id, 3, 'cancel', ['reason' => 'Semakan integrasi']), 303);
    expectPage(manageReservation($main, $id, 4, 'reopen'), 303);
    expectPage(manageReservation($colleague, $id, 5, 'approve'), 303);
    expectPage(manageReservation($main, $id, 6, 'delete'), 303);
    $emptyCalendar = $guest->request('calendar', null, ['from' => $date, 'to' => $date]);
    same([], json_decode($emptyCalendar['body'], true, 512, JSON_THROW_ON_ERROR), 'Deleted release reservation exposed as occupied');
    $history = $main->request('admin-reservations', null, ['state' => 'deleted', 'purpose' => 'Integrasi']);
    expectPage($history, 200);
    check(str_contains($history['body'], 'Aliran Integrasi Dikemas Kini'), 'Release deleted search did not find the reservation');
    expectPage(manageReservation($main, $id, 7, 'restore'), 303);
    $current = $colleague->request('reservation-attachment', null, ['id' => $id]);
    expectPage($current, 200);
    same(file_get_contents($pdf), $current['body'], 'Release download bytes');
    $details = $main->request('reservation', null, ['id' => $id]);
    check(str_contains($details['body'], 'Tempahan dipulihkan') && str_contains($details['body'], 'permohonan.pdf'), 'Release activity or original attachment missing');
    $events = $integrationDb->query("SELECT action FROM audit_logs WHERE entity_id = $id AND entity_type='reservation' ORDER BY id")->fetch_all();
    same(['reservation_approved', 'reservation_updated', 'reservation_attachment_replaced', 'reservation_cancelled',
        'reservation_reopened', 'reservation_approved', 'reservation_deleted', 'reservation_restored'], array_column($events, 0), 'Release workflow audit');

    $operator = (int) $integrationDb->query("SELECT id FROM admin_accounts WHERE email = 'integration-second@example.test'")->fetch_row()[0];
    expectPage($main->submit('accounts', accountFields('deactivate', ['account_id' => $operator])), 303, 'accounts');
    expectPage($colleague->request('reservation-attachment', null, ['id' => $id]), 303, 'login');
});

test('public calendar and request body limits reject excessive work', static function () use ($releaseHttp, $integrationDb): void {
    $guest = $releaseHttp->client();
    expectPage($guest->request('calendar', null, ['from' => '2026-01-01', 'to' => '2026-04-03']), 200);
    $wide = $guest->request('calendar', null, ['from' => '2026-01-01', 'to' => '2026-04-04']);
    expectPage($wide, 422);
    check(str_contains($wide['body'], '93 hari'), 'Calendar range message missing');
    $id = (int) $integrationDb->query('SELECT id FROM reservations')->fetch_row()[0];
    $date = reservationRow($integrationDb, $id)['reservation_date'];
    $rows = [];
    for ($number = 0; $number < 5001; $number++) {
        $rows[] = sprintf("(%d, '%s', '%s')", $id, gmdate('H:i:s', $number), gmdate('H:i:s', $number + 1));
    }
    $integrationDb->query('INSERT INTO reservation_sessions (reservation_id, start_time, end_time) VALUES ' . implode(',', $rows));
    $dense = $guest->request('calendar', null, ['from' => $date, 'to' => $date]);
    expectPage($dense, 422);
    check(str_contains($dense['body'], 'Terlalu banyak sesi'), 'Calendar interval budget not reported');
    expectPage($guest->request('reserve', ['purpose' => str_repeat('x', 6 * 1024 * 1024)]), 413);
});

test('DOCX package inventory limit rejects a file before staging', static function () use ($releaseHttp, $workspace): void {
    $zip = new ZipArchive();
    $file = $workspace . '/oversized-inventory.docx';
    same(true, $zip->open($file, ZipArchive::CREATE), 'Create fictional package inventory');
    $zip->addFromString('[Content_Types].xml', '<Types/>');
    $zip->addFromString('word/document.xml', '<document/>');
    for ($number = 0; $number < 2047; $number++) {
        $zip->addFromString('word/placeholder-' . $number . '.xml', '');
    }
    check($zip->close(), 'Save fictional package inventory');
    $guest = $releaseHttp->client();
    $response = $guest->request('reserve', reservationForm($guest, 'reserve') + reservationInput(['reservation_date' => reservationDate(50)]),
        [], ['attachment' => new CURLFile($file, 'application/octet-stream', 'inventory.docx')]);
    expectPage($response, 422);
    check(str_contains($response['body'], 'Lampiran mesti fail PDF, DOC atau DOCX yang sah'), 'Upload rejection was not explicit');
    same(2, count(glob($releaseHttp->storage . '/attachments/*')), 'Invalid Word package was staged');
});

$releaseHttp->close();
