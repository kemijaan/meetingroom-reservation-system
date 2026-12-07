<?php

declare(strict_types=1);

use Reservation\Repositories\ReservationRepository;
use Reservation\Services\AdminAccounts;
use Reservation\Services\ReservationService;

test('public status lookup pages all eligible snapshot matches by scheduled date and time', static function () use ($releaseRoot, $workspace, $config): void {
    $database = createDatabase('phase6_public_status', false);
    $database->query("INSERT INTO rooms (id, name) VALUES (11, 'Bilik <Semakan>')");
    $password = 'Fictional public status test password';
    $adminId = (new AdminAccounts($database))->bootstrap('Nama Pentadbir Sulit', 'status-admin@example.test', $password);
    $actor = ['id' => $adminId, 'session_version' => 1];
    $service = new ReservationService($database, $config);
    $server = new AdminTestServer($releaseRoot, $workspace);
    try {
        $client = $server->client();
        $snapshot = 'Status-Snapshot@example.test';
        $firstDay = new DateTimeImmutable('first day of next month');
        $start = $firstDay->format('Y-m-d');
        $end = $firstDay->modify('last day of this month')->format('Y-m-d');
        $nextMonth = $firstDay->modify('first day of next month')->format('Y-m-d');
        $past = reservationDate(-10);
        $date = static fn (int $offset): string => $firstDay->modify('+' . $offset . ' days')->format('Y-m-d');
        $draft = reservationInput(['applicant_email' => $snapshot, 'reservation_date' => $start]);
        $file = new CURLFile(__DIR__ . '/fixtures/1700000000_fictional-agenda.pdf', 'application/pdf', 'lampiran-sulit.pdf');
        expectPage($client->request('reserve', reservationForm($client, 'reserve') + $draft, [], ['attachment' => $file]), 303, 'reserve');
        $database->query("UPDATE applicants SET email = 'profile-only@example.test' WHERE email = 'Status-Snapshot@example.test'");

        $later = $service->submit(['reservation_date' => $date(4), 'sessions' => '15:15-15:45'] + $draft, reservationKey())['id'];
        $service->changeState($actor, $later, 1, 'cancel', 'Sebab pentadbiran sulit');
        foreach ([3 => 'approve', 4 => 'reject', 6 => 'delete'] as $days => $action) {
            $data = ['reservation_date' => $date($days)] + $draft;
            $id = $service->submit($data, reservationKey())['id'];
            $service->changeState($actor, $id, 1, $action, 'Sebab pentadbiran sulit');
        }
        $service->createByAdministrator($actor, ['reservation_date' => $date(7)] + $draft, reservationKey());
        $legacyId = $service->submit(['reservation_date' => $end] + $draft, reservationKey())['id'];
        $service->approve($actor, $legacyId, 1);
        $legacy = $database->prepare('UPDATE reservations SET reservation_date = ?, submission_key_hash = NULL, submission_payload_hash = NULL WHERE id = ?');
        $legacy->bind_param('si', $past, $legacyId);
        $legacy->execute();
        $service->submit(['reservation_date' => $nextMonth] + $draft, reservationKey());

        $page = $client->request();
        check(str_contains($page['body'], 'href="?page=status"') && str_contains($page['body'], 'Semak Status'), 'Public navigation has no status link');
        $get = $client->request('status', null, ['email' => $snapshot]);
        expectPage($get, 200);
        check(!str_contains($get['body'], 'Keputusan semakan') && !str_contains($get['body'], $snapshot), 'GET performed or echoed a lookup');
        expectPage($client->request('status', ['email' => $snapshot]), 403);
        $response = $client->submit('status', ['email' => '  STATUS-SNAPSHOT@EXAMPLE.TEST  ']);
        expectPage($response, 200);
        same('no-store', $response['headers']['cache-control'] ?? '', 'Lookup response can be cached');
        $body = $response['body'];
        preg_match_all('/class="badge badge-([a-z]+)"/', $body, $badges);
        same(['pending', 'cancelled', 'rejected', 'approved', 'pending', 'approved'], $badges[1],
            'Lookup omitted an eligible booking or did not sort by date and time');
        preg_match_all('/<time class="table-main" datetime="([0-9-]+)">/', $body, $dates);
        same([$nextMonth, $date(4), $date(4), $date(3), $start, $past], $dates[1], 'Lookup must show past and future bookings');
        check(!str_contains($body, 'name="month"') && !str_contains($body, 'name="lookup_key"'), 'Unexpected filter or pagination control');
        foreach (['Bilik &lt;Semakan&gt;', '08:00–09:00', '09:00–09:30', '15:15–15:45',
            'Menunggu pengesahan', 'Diluluskan', 'Ditolak', 'Dibatalkan'] as $allowed) {
            check(str_contains($body, $allowed), 'Missing lookup value: ' . $allowed);
        }
        foreach ([$snapshot, 'STATUS-SNAPSHOT@EXAMPLE.TEST', $draft['applicant_name'], $draft['applicant_phone_number'],
            $draft['applicant_department'], $draft['applicant_position'], $draft['purpose'], $draft['chairperson'],
            '<Semakan>',
            'lampiran-sulit.pdf', 'Nama Pentadbir Sulit', 'Sebab pentadbiran sulit', '?page=reservation&amp;id=', '?page=reservation-attachment'] as $private) {
            check(!str_contains($body, $private), 'Lookup response included a private field');
        }

        foreach (['profile-only@example.test', '%@example.test', 'unknown@example.test', 'bad email'] as $address) {
            $response = $client->submit('status', ['email' => $address]);
            expectPage($response, 200);
            check(str_contains($response['body'], 'Tiada tempahan untuk dipaparkan.'), 'Unexpected empty lookup response');
            check(!str_contains($response['body'], $address) && !str_contains($response['body'], 'class="badge badge-'), 'Empty lookup echoed input or showed unrelated data');
        }
        for ($index = 0; $index < ReservationRepository::STATUS_LOOKUP_PAGE_SIZE; $index++) {
            $service->submit(['reservation_date' => $date(9)] + $draft, reservationKey());
        }
        $repository = new ReservationRepository($database);
        $first = $repository->publicStatuses(strtolower($snapshot), 1);
        same(ReservationRepository::STATUS_LOOKUP_PAGE_SIZE, count($first['records']), 'Lookup page size');
        same(true, $first['more'], 'Lookup hid the next page');
        same(['reservation_date', 'room', 'status', 'sessions'], array_keys($first['records'][0]), 'Repository returned private fields');
        $second = $repository->publicStatuses(strtolower($snapshot), 2);
        same([$date(9), $date(4), $date(4), $date(3), $start, $past], array_column($second['records'], 'reservation_date'), 'Second page omitted older bookings');
        same(false, $second['more'], 'Last page advertised more results');

        $firstResponse = $client->submit('status', ['email' => $snapshot]);
        expectPage($firstResponse, 200);
        check(preg_match('/name="lookup_key" value="([a-f0-9]{32})"/', $firstResponse['body'], $key) === 1, 'Missing session pagination key');
        $pageTwoRequest = ['lookup_key' => $key[1], 'number' => '2'];
        $pageTwo = $client->submit('status', $pageTwoRequest);
        expectPage($pageTwo, 200);
        check(str_contains($pageTwo['body'], 'Halaman 2') && str_contains($pageTwo['body'], $past), 'Pagination did not load the imported booking');
        check(!str_contains($pageTwo['body'], $snapshot), 'Pagination exposed the email');
        $foreign = $server->client()->submit('status', $pageTwoRequest);
        expectPage($foreign, 200);
        check(str_contains($foreign['body'], 'Tiada tempahan untuk dipaparkan.'), 'Pagination key from another session was accepted');
        $client->submit('status', ['email' => 'unknown@example.test']);
        $stale = $client->submit('status', $pageTwoRequest);
        check(str_contains($stale['body'], 'Tiada tempahan untuk dipaparkan.'), 'Previous lookup can still be paged after a new search');
    } finally {
        $server->close();
    }
});

test('status lookup rate limit applies across browser sessions and leaves administrator login available', static function () use ($root, $workspace): void {
    $database = createDatabase('phase6_public_status_rate', false);
    $password = 'Fictional lookup rate test password';
    (new AdminAccounts($database))->bootstrap('Pentadbir Ujian', 'lookup-rate-admin@example.test', $password);
    $server = new AdminTestServer($root, $workspace, ['LOGIN_IP_ATTEMPTS' => '1']);
    try {
        for ($attempt = 1; $attempt <= 15; $attempt++) {
            expectPage($server->client()->submit('status', ['email' => "lookup-$attempt@example.test"]), 200);
        }
        $client = $server->client();
        $token = $client->token('status');
        $blocked = $client->request('status', ['csrf_token' => $token, 'email' => 'other@example.test'],
            [], [], ['X-Forwarded-For: 192.0.2.50']);
        expectPage($blocked, 429);
        same('300', $blocked['headers']['retry-after'] ?? '', 'Missing lookup retry interval');
        check(!str_contains($blocked['body'], 'other@example.test'), 'Rate limit echoed the supplied address');
        expectPage($client->login('lookup-rate-admin@example.test', $password), 303, 'accounts');

        $database->query('UPDATE admin_login_limits SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND');
        expectPage($client->submit('status', ['email' => 'other@example.test']), 200);
    } finally {
        $server->close();
    }
});
