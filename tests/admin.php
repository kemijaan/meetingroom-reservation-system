<?php

declare(strict_types=1);

use Reservation\Repositories\AdminRepository;
use Reservation\Services\AdminAccounts;
use Reservation\Services\AdminException;

require __DIR__ . '/support/AdminHttp.php';

function expectAdminError(string $reason, callable $operation): void
{
    try {
        $operation();
    } catch (AdminException $error) {
        same($reason, $error->getMessage(), 'Administrator operation failure');
        return;
    }
    throw new RuntimeException('Expected administrator operation to fail with ' . $reason);
}

function accountFields(string $action, array $fields = []): array
{
    return ['action' => $action] + $fields;
}

function passwords(string $value): array
{
    return ['new_password' => $value, 'confirm_password' => $value];
}

function expectPage(array $response, int $status, ?string $target = null): void
{
    same($status, $response['status'], 'HTTP status. ' . ($response['status'] === 500 ? $response['body'] : ''));
    if ($target !== null) {
        same('?page=' . $target, $response['headers']['location'] ?? null, 'Redirect target');
    }
}

function resetCode(array $response): string
{
    expectPage($response, 200);
    same('no-store', $response['headers']['cache-control'], 'Reset response caching');
    check(preg_match('~<code>([a-f0-9]{64})</code>~', $response['body'], $match) === 1, 'Missing reset credential');
    return $match[1];
}

test('version 004 upgrades the Phase 1 baseline without changing account history', static function (): void {
    $database = createDatabase('phase2_upgrade', false);
    removeManagementSchema($database);
    $database->query('DROP TABLE admin_login_limits');
    $database->query('ALTER TABLE admin_accounts DROP INDEX ux_admin_accounts_password_reset_digest,
        DROP COLUMN session_version, DROP COLUMN password_reset_digest, DROP COLUMN password_reset_expires_at');
    $database->query('ALTER TABLE reservations DROP INDEX ux_reservations_submission_key,
        DROP COLUMN submission_key_hash, DROP COLUMN submission_payload_hash');
    $database->query("DELETE FROM schema_migrations WHERE version IN ('004_administrator_authentication', '005_reservation_submissions')");
    $hash = password_hash('Fictional migration password', PASSWORD_BCRYPT);
    $insert = $database->prepare("INSERT INTO admin_accounts (id, email, password_hash, created_at, updated_at)
        VALUES (92, 'phase-one@example.test', ?, '2024-01-02 03:04:05', '2024-02-03 04:05:06')");
    $insert->bind_param('s', $hash);
    $insert->execute();
    $query = 'SELECT id, password_hash, created_at, updated_at FROM admin_accounts';
    $before = $database->query($query)->fetch_row();
    $report = runMigration('--preflight', 0);
    same(['004_administrator_authentication', '005_reservation_submissions', '006_reservation_management'], $report['pending_versions'], 'Migration plan for installed Phase 1');
    check(!tableExists($database, 'admin_login_limits'), 'Upgrade preflight made changes');
    $database->query('ALTER TABLE admin_accounts ADD COLUMN session_version INT');
    $blocked = runMigration('--apply', 2);
    check(in_array('Unexpected authentication schema in the Phase 1 baseline', $blocked['issues'], true), 'Incomplete auth schema was not reported');
    $database->query('ALTER TABLE admin_accounts DROP COLUMN session_version');
    same('migrated', runMigration('--apply', 0)['status'], 'Authentication migration');
    same($before, $database->query($query)->fetch_row(), 'Phase 1 account history changed');
    same('already_v2', runMigration('--apply', 0)['status'], '004 replay');
});

test('CLI seeds and audits the first account only', static function () use ($root): void {
    $database = createDatabase('phase2_bootstrap', false);
    $password = 'Fictional bootstrap password';
    $arguments = ['first@example.test', 'Pentadbir Rekaan'];
    [$exit] = runPhp($root . '/bin/create-first-admin.php', $arguments, $password . PHP_EOL);
    same(0, $exit, 'Initial CLI setup');
    [$exit] = runPhp($root . '/bin/create-first-admin.php', $arguments, $password . PHP_EOL);
    same(2, $exit, 'Repeated CLI setup');
    $row = $database->query('SELECT id, password_hash FROM admin_accounts')->fetch_row();
    check(password_verify($password, $row[1]), 'CLI stored a non-verifying password hash');
    same([$row[0], 'admin_account_created', $row[0]], $database->query('SELECT admin_account_id, action, entity_id FROM audit_logs')->fetch_row(), 'Bootstrap audit');
});

putenv('DB_NAME=phase1_legacy');
$http = new AdminTestServer($root, $workspace);
$legacyPassword = 'FixtureOnly-Reservation-V2!';
$secondPassword = 'Fictional secondary password';
$changedPassword = 'Fictional changed password';
$resetPassword = 'Fictional replacement password';
$legacyActor = $http->client();

test('guests cannot view accounts, submit account changes, or register', static function () use ($http): void {
    $guest = $http->client();
    expectPage($guest->request('accounts'), 303, 'login');
    $token = $guest->token('login');
    expectPage($guest->request('accounts', ['csrf_token' => $token, 'action' => 'create']), 303, 'login');
    expectPage($guest->request('registration'), 404);
    expectPage($guest->request('login', ['email' => 'admin@example.test', 'password' => 'test']), 403);
});

test('legacy password login succeeds, bad login fails, and the session ID rotates', static function () use ($http, $db, $legacyActor, $legacyPassword): void {
    $before = $db->query('SELECT id, password_hash, created_at FROM admin_accounts WHERE id = 7')->fetch_row();
    expectPage($http->client()->login('admin@example.test', 'Fictional incorrect password'), 401);
    expectPage($http->client()->login('nobody@example.test', $legacyPassword), 401);
    $csrf = $legacyActor->token('login');
    $anonymousSession = $legacyActor->session;
    expectPage($legacyActor->request('login', ['csrf_token' => $csrf, 'email' => 'ADMIN@EXAMPLE.TEST', 'password' => $legacyPassword]), 303, 'accounts');
    check($anonymousSession !== '' && $anonymousSession !== $legacyActor->session, 'Login did not rotate the session ID');
    expectPage($http->client($anonymousSession)->request('accounts'), 303, 'login');
    $accounts = $legacyActor->request('accounts');
    expectPage($accounts, 200);
    check(str_contains($accounts['body'], 'Pentadbir Rekaan') && str_contains($accounts['body'], 'Tidak aktif'), 'Active and inactive accounts are missing');
    same($before, $db->query('SELECT id, password_hash, created_at FROM admin_accounts WHERE id = 7')->fetch_row(), 'Legacy login changed account history');
});

test('account actions and logout require CSRF, and logout revokes the session', static function () use ($http, $legacyPassword): void {
    $client = $http->client();
    expectPage($client->login('admin@example.test', $legacyPassword), 303, 'accounts');
    expectPage($client->request('accounts', ['action' => 'deactivate', 'account_id' => 7, 'csrf_token' => 'invalid']), 403);
    expectPage($client->request('logout'), 405);
    expectPage($client->request('logout', []), 403);
    $csrf = $client->token('accounts');
    $old = $client->session;
    expectPage($client->request('logout', ['csrf_token' => $csrf]), 303, 'login');
    expectPage($http->client($old)->request('accounts'), 303, 'login');
});

test('the last active administrator cannot be deactivated', static function () use ($legacyActor, $db): void {
    expectPage($legacyActor->submit('accounts', accountFields('deactivate', ['account_id' => 7])), 409);
    same(1, (int) $db->query('SELECT COUNT(*) FROM admin_accounts WHERE is_active = 1')->fetch_row()[0], 'Last active administrator changed');
    same(0, (int) $db->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin_account_deactivated'")->fetch_row()[0], 'Rejected deactivation was audited as accepted');
});

test('administrator create and edit enforce unique email and equal authority', static function () use ($http, $legacyActor, $secondPassword, $db, &$secondId, &$secondActor): void {
    $create = ['name' => 'Pentadbir Kedua & Rakan', 'email' => 'other@example.test'] + passwords($secondPassword);
    expectPage($legacyActor->submit('accounts', accountFields('create', $create)), 303, 'accounts');
    expectPage($legacyActor->submit('accounts', accountFields('create', ['email' => 'OTHER@example.test'] + $create)), 409);
    $secondId = (int) $db->query("SELECT id FROM admin_accounts WHERE email = 'other@example.test'")->fetch_row()[0];
    $secondActor = $http->client();
    expectPage($secondActor->login('other@example.test', $secondPassword), 303, 'accounts');
    expectPage($secondActor->submit('accounts', accountFields('edit', ['account_id' => 7, 'email' => 'other@example.test', 'name' => 'Ujian'])), 409);
    expectPage($secondActor->submit('accounts', accountFields('edit', ['account_id' => 7, 'email' => 'admin-new@example.test', 'name' => 'Pentadbir & Pertama'])), 303, 'accounts');
    $body = $legacyActor->request('accounts')['body'];
    check(str_contains($body, 'Pentadbir &amp; Pertama') && str_contains($body, 'admin-new@example.test'), 'Edited details or HTML escaping are incorrect');
    $audit = $db->query("SELECT admin_account_id, entity_id, previous_values, new_values FROM audit_logs WHERE action = 'admin_account_modified'")->fetch_all();
    same(1, count($audit), 'Modification audit count');
    same([$secondId, 7], [(int) $audit[0][0], (int) $audit[0][1]], 'Equal administrator performed edit');
    same('admin@example.test', json_decode($audit[0][2], true)['email'], 'Audit before value');
    same('admin-new@example.test', json_decode($audit[0][3], true)['email'], 'Audit after value');
});

test('deactivation revokes all sessions and reactivation requires a fresh login', static function () use ($http, $legacyActor, &$secondActor, &$secondId, $secondPassword): void {
    $old = $secondActor->session;
    expectPage($legacyActor->submit('accounts', accountFields('deactivate', ['account_id' => $secondId])), 303, 'accounts');
    expectPage($http->client($old)->request('accounts'), 303, 'login');
    expectPage($http->client()->login('other@example.test', $secondPassword), 401);
    expectPage($legacyActor->submit('accounts', accountFields('activate', ['account_id' => $secondId])), 303, 'accounts');
    expectPage($http->client($old)->request('accounts'), 303, 'login');
    $secondActor = $http->client();
    expectPage($secondActor->login('other@example.test', $secondPassword), 303, 'accounts');
});

test('own password changes verify the current password and revoke other sessions', static function () use ($http, $legacyActor, $legacyPassword, $changedPassword): void {
    $otherSession = $http->client();
    expectPage($otherSession->login('admin-new@example.test', $legacyPassword), 303, 'accounts');
    $fields = passwords($changedPassword);
    expectPage($legacyActor->submit('accounts', accountFields('change_password', ['current_password' => 'Wrong current password'] + $fields)), 400);
    $old = $legacyActor->session;
    expectPage($legacyActor->submit('accounts', accountFields('change_password', ['current_password' => $legacyPassword] + $fields)), 303, 'accounts');
    check($old !== $legacyActor->session, 'Own password change did not replace the current session');
    expectPage($otherSession->request('accounts'), 303, 'login');
    expectPage($legacyActor->request('accounts'), 200);
    expectPage($http->client()->login('admin-new@example.test', $legacyPassword), 401);
    expectPage($http->client()->login('admin-new@example.test', $changedPassword), 303, 'accounts');
});

test('administrator reset verifies the actor, revokes sessions, expires, and can be used only once', static function () use ($http, $db, $legacyActor, $changedPassword, &$secondActor, &$secondId, $secondPassword, $resetPassword): void {
    $sameAccount = ['account_id' => 7, 'current_password' => $changedPassword];
    expectPage($legacyActor->submit('accounts', accountFields('issue_reset', $sameAccount)), 400);
    expectPage($legacyActor->submit('accounts', accountFields('issue_reset', ['account_id' => $secondId, 'current_password' => 'Invalid password'])), 400);
    $fields = accountFields('issue_reset', ['account_id' => $secondId, 'current_password' => $changedPassword]);
    $otherSession = $http->client();
    expectPage($otherSession->login('other@example.test', $secondPassword), 303, 'accounts');
    $oldSession = $secondActor->session;
    $first = resetCode($legacyActor->submit('accounts', $fields));
    expectPage($otherSession->request('accounts'), 303, 'login');
    expectPage($http->client()->login('other@example.test', $secondPassword), 401);
    same(hash('sha256', $first), strtolower($db->query('SELECT HEX(password_reset_digest) FROM admin_accounts WHERE id = ' . $secondId)->fetch_row()[0]), 'Stored reset digest');
    $db->query('UPDATE admin_accounts SET password_reset_expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE id = ' . $secondId);
    $guest = $http->client();
    $redeem = passwords($resetPassword);
    expectPage($guest->submit('reset', ['reset_code' => $first] + $redeem), 400);
    expectPage($legacyActor->submit('accounts', accountFields('deactivate', ['account_id' => 7])), 409);
    $second = resetCode($legacyActor->submit('accounts', $fields));
    $third = resetCode($legacyActor->submit('accounts', $fields));
    check($second !== $third, 'Reissued reset secret was reused');
    expectPage($guest->submit('reset', ['reset_code' => $second] + $redeem), 400);
    expectPage($guest->request('reset', ['reset_code' => $third] + $redeem), 403);
    expectPage($guest->submit('reset', ['reset_code' => $third] + $redeem), 303, 'login');
    expectPage($guest->request('accounts'), 303, 'login');
    expectPage($guest->submit('reset', ['reset_code' => $third] + $redeem), 400);
    expectPage($http->client($oldSession)->request('accounts'), 303, 'login');
    expectPage($http->client()->login('other@example.test', $secondPassword), 401);
    expectPage($http->client()->login('other@example.test', $resetPassword), 303, 'accounts');

    $resetAudit = $db->query("SELECT admin_account_id, action, entity_id, previous_values, new_values FROM audit_logs
        WHERE action LIKE 'admin_password_reset_%' ORDER BY id")->fetch_all();
    same(4, count($resetAudit), 'Reset audit count');
    same([7, 'admin_password_reset_issued', $secondId, null, null], [(int) $resetAudit[0][0], $resetAudit[0][1], (int) $resetAudit[0][2], $resetAudit[0][3], $resetAudit[0][4]], 'Reset issuer and target audit');
    same([$secondId, 'admin_password_reset_completed', $secondId, null, null], [(int) $resetAudit[3][0], $resetAudit[3][1], (int) $resetAudit[3][2], $resetAudit[3][3], $resetAudit[3][4]], 'Reset completion audit');
});

test('idle and absolute session expiration are independently enforced', static function () use ($http, $changedPassword): void {
    foreach (['seen_at' => 1900, 'started_at' => 29000] as $field => $offset) {
        $client = $http->client();
        expectPage($client->login('admin-new@example.test', $changedPassword), 303, 'accounts');
        check(preg_match('/^[A-Za-z0-9,-]+$/D', $client->session) === 1, 'Unexpected test session ID');
        $path = $http->storage . '/sessions/sess_' . $client->session;
        $expired = preg_replace('/("' . $field . '";i:)\d+;/', '${1}' . (time() - $offset) . ';', file_get_contents($path), -1, $changed);
        same(1, $changed, 'Session timestamp aging');
        file_put_contents($path, $expired);
        expectPage($client->request('accounts'), 303, 'login');
    }
});

test('login rate limiting applies across sessions and email variants, then expires', static function () use ($root, $workspace): void {
    $database = createDatabase('phase2_rate', false);
    $password = 'Fictional rate test password';
    (new AdminAccounts($database))->bootstrap('Pentadbir Ujian', 'limited@example.test', $password);
    $server = new AdminTestServer($root, $workspace, ['LOGIN_ACCOUNT_ATTEMPTS' => '2', 'LOGIN_IP_ATTEMPTS' => '4']);
    try {
        expectPage($server->client()->login('limited@example.test', 'Wrong test password'), 401);
        expectPage($server->client()->login('LIMITED@example.test', 'Wrong test password'), 401);
        expectPage($server->client()->login('limited@example.test', $password), 429);
        expectPage($server->client()->login('unknown-one@example.test', 'Wrong test password'), 401);
        expectPage($server->client()->login('unknown-two@example.test', 'Wrong test password'), 401);
        expectPage($server->client()->login('unknown-three@example.test', 'Wrong test password'), 429);
        $database->query('UPDATE admin_login_limits SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND');
        expectPage($server->client()->login('limited@example.test', $password), 303, 'accounts');
    } finally {
        $server->close();
    }
});

test('audit fields exclude credentials and account mutations roll back if audit fails', static function () use ($db, $legacyPassword, $secondPassword, $changedPassword, $resetPassword): void {
    $audit = $db->query('SELECT action, previous_values, new_values FROM audit_logs')->fetch_all();
    $actions = array_column($audit, 0);
    foreach (['admin_account_created', 'admin_account_modified', 'admin_account_activated', 'admin_account_deactivated', 'admin_password_changed', 'admin_password_reset_issued', 'admin_password_reset_completed'] as $action) {
        check(in_array($action, $actions, true), 'Missing account audit action ' . $action);
    }
    foreach ($audit as [, $before, $after]) {
        foreach ([$before, $after] as $values) {
            if ($values === null) {
                continue;
            }
            $keys = array_keys(json_decode($values, true, 512, JSON_THROW_ON_ERROR));
            check(!array_diff($keys, ['email', 'display_name', 'is_active', 'source']), 'Unexpected keys in audit metadata');
            foreach ([$legacyPassword, $secondPassword, $changedPassword, $resetPassword] as $secret) {
                check(!str_contains($values, $secret), 'Plaintext credential in audit');
            }
        }
    }

    $before = $db->query('SELECT id, display_name, email, updated_at, session_version FROM admin_accounts WHERE id = 7')->fetch_row();
    $db->query("CREATE TRIGGER test_fail_audit BEFORE INSERT ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fictional audit failure'");
    $service = new AdminAccounts($db);
    try {
        $service->edit(['id' => 7, 'session_version' => (int) $before[4]], 7, 'Tidak patut disimpan', 'rollback@example.test');
        throw new RuntimeException('Audit failure did not reach the caller');
    } catch (mysqli_sql_exception $error) {
        check(str_contains($error->getMessage(), 'Fictional audit failure'), 'Unexpected database failure');
    } finally {
        $db->query('DROP TRIGGER test_fail_audit');
    }
    same($before, $db->query('SELECT id, display_name, email, updated_at, session_version FROM admin_accounts WHERE id = 7')->fetch_row(), 'Account edit escaped rollback');
    same(count($audit), (int) $db->query('SELECT COUNT(*) FROM audit_logs')->fetch_row()[0], 'Failed mutation created an audit record');
    expectAdminError('unauthorized', static fn () => $service->setActive(['id' => 7, 'session_version' => 1], 7, false));
});

test('simultaneous account deactivations serialize and leave an active administrator', static function () use ($admin): void {
    $database = createDatabase('phase2_concurrency', false);
    $service = new AdminAccounts($database);
    $first = $service->bootstrap('Pertama', 'concurrent-one@example.test', 'Fictional concurrency password');
    $second = $service->create(['id' => $first, 'session_version' => 1], 'Kedua', 'concurrent-two@example.test', 'Fictional other concurrency password');

    $database->begin_transaction();
    (new AdminRepository($database))->lockAccounts();
    $workers = [];
    $connectionIds = [];
    try {
        foreach ([$first, $second] as $id) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/support/deactivate-worker.php', (string) $id, (string) $id],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            check(is_resource($process), 'Could not start deactivation worker');
            $workers[] = [$process, $pipes];
            $connectionIds[] = workerConnectionId($pipes[1]);
        }
        $waiting = waitForLockedQueries($admin, $connectionIds, 'SELECT % FROM admin_accounts ORDER BY id FOR UPDATE');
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
    check($waiting >= 2, 'Two independent transactions did not wait concurrently');
    sort($outcomes);
    same(['committed', 'last_active_admin'], $outcomes, 'Concurrent deactivation outcomes');
    same(1, (int) $database->query('SELECT COUNT(*) FROM admin_accounts WHERE is_active = 1')->fetch_row()[0], 'Concurrent deactivation disabled all administrators');
    same(1, (int) $database->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin_account_deactivated'")->fetch_row()[0], 'Concurrent deactivation audit');
});

$http->close();
