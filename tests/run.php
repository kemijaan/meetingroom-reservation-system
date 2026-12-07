<?php

declare(strict_types=1);

use Reservation\Config;
use Reservation\Database;
use Reservation\Repositories\LegacyRepository;
use Reservation\Services\LegacyAttachments;
use Reservation\Services\LegacyMigration;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'test' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_NAME') !== 'mysql' || !getenv('RESERVATION_TEST_DATA_DIR')) {
    fwrite(STDERR, "Run these tests through tests/run.ps1, which provisions an isolated database.\n");
    exit(1);
}

$root = dirname(__DIR__);
$config = require $root . '/app/bootstrap.php';
$admin = Database::connect($config);
$serverDirectory = $admin->query('SELECT @@datadir')->fetch_row()[0];
$testDirectory = realpath(getenv('RESERVATION_TEST_DATA_DIR'));
$localRoot = realpath($root . '/.local');
check($testDirectory !== false && $localRoot !== false && dirname(dirname($testDirectory)) === $localRoot
    && realpath($serverDirectory) === $testDirectory, 'Database server data directory did not match the isolated test directory');
echo 'PHP ' . PHP_VERSION . ', database ' . $admin->server_info . PHP_EOL;

$workspace = dirname($testDirectory);
$migrations = $root . '/database/migrations';
$attachmentService = new LegacyAttachments($config->get('LEGACY_UPLOAD_PATH'), $config->get('APP_STORAGE_PATH'));
$passed = 0;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function same($expected, $actual, string $message): void
{
    check($expected === $actual, $message . ' [expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ']');
}

function test(string $name, callable $run): void
{
    global $passed;
    try {
        $run();
        $passed++;
        echo "PASS $name\n";
    } catch (Throwable $error) {
        fwrite(STDERR, "FAIL $name: " . $error->getMessage() . PHP_EOL);
        exit(1);
    }
}

function createDatabase(string $name, bool $legacy): mysqli
{
    global $admin, $root;
    check(preg_match('/^phase[1-6]_[a-z_]+$/D', $name) === 1, 'Invalid isolated fixture database name');
    $admin->query('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    putenv('DB_NAME=' . $name);
    $connection = Database::connect(Config::load($root));
    if ($legacy) {
        Database::executeFile($connection, __DIR__ . '/fixtures/legacy-schema.sql');
        Database::executeFile($connection, __DIR__ . '/fixtures/legacy.sql');
    } else {
        Database::executeFile($connection, $root . '/database/schema.sql');
    }

    return $connection;
}

function removeManagementSchema(mysqli $connection): void
{
    $connection->query('DROP VIEW v_pending_reservations, v_approved_reservations, v_rejected_reservations,
        v_cancelled_reservations, v_deleted_reservations, v_all_reservations');
    $connection->query('DROP TABLE reservation_attachment_history');
    $connection->query("DELETE FROM schema_migrations WHERE version = '006_reservation_management'");
}

function workerConnectionId($pipe): int
{
    $line = trim(fgets($pipe) ?: '');
    check(preg_match('/^ready ([1-9][0-9]*)$/D', $line, $match) === 1, 'Worker database readiness');
    return (int) $match[1];
}

function waitForLockedQueries(mysqli $observer, array $connectionIds, string $queryPattern): int
{
    // The calling fixture holds the contested rows until both independent queries are visible.
    $ids = implode(', ', $connectionIds);
    $statement = $observer->prepare('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID IN (' . $ids . ') AND INFO LIKE ?');
    $statement->bind_param('s', $queryPattern);
    $deadline = microtime(true) + 8;
    do {
        $statement->execute();
        $waiting = (int) $statement->get_result()->fetch_row()[0];
        if ($waiting === count($connectionIds)) {
            return $waiting;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    return $waiting;
}

function runPhp(string $filename, array $arguments = [], string $input = ''): array
{
    $command = array_merge([PHP_BINARY, $filename], $arguments);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Failed to start test PHP subprocess');
    if ($input !== '') {
        fwrite($pipes[0], $input);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

function runMigration(string $option, int $expectedExit): array
{
    global $root;
    [$exit, $output, $error] = runPhp($root . '/bin/migrate.php', [$option]);
    same($expectedExit, $exit, 'Migration exit code. ' . trim($output . $error));

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

function tableExists(mysqli $db, string $table): bool
{
    $statement = $db->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->bind_param('s', $table);
    $statement->execute();

    return $statement->get_result()->num_rows === 1;
}

function rejectSql(mysqli $db, string $sql): void
{
    try {
        $db->query($sql);
    } catch (mysqli_sql_exception $error) {
        check(in_array($error->getCode(), [1451, 1452, 3819, 4025], true), 'Expected an integrity constraint error');
        return;
    }
    throw new RuntimeException('Expected a database constraint to reject an invalid row');
}

test('configuration, cookie policy, UTF-8 connection, and UTC database timestamps', static function () use ($config, $admin): void {
    same('test', $config->get('APP_ENV'), 'Environment override');
    same('Asia/Kuching', date_default_timezone_get(), 'Configured application time zone');
    same(5242880, $config->integer('UPLOAD_MAX_BYTES', 1), 'Upload limit');
    same(['utf8mb4', '+00:00'], $admin->query('SELECT @@character_set_connection, @@time_zone')->fetch_row(), 'Database session defaults');
    $cookies = session_get_cookie_params();
    check($cookies['secure'] && $cookies['httponly'] && $cookies['samesite'] === 'Lax', 'Session cookie defaults');
});

test('fresh V2 schema and version journal', static function () use (&$fresh): void {
    $fresh = createDatabase('phase1_fresh', false);
    same('already_v2', runMigration('--preflight', 0)['status'], 'Fresh schema version');
    same(15, (int) $fresh->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetch_row()[0], 'Fresh table and view count');
    same(0, (int) $fresh->query('SELECT COUNT(*) FROM rooms')->fetch_row()[0], 'Fresh installation has no example inventory');
});

test('V1 preflight is read-only', static function () use (&$db, &$before, &$nextKeys, $config): void {
    $db = createDatabase('phase1_legacy', true);
    $legacy = new LegacyRepository($db);
    $before = $legacy->fingerprint(true);
    $nextKeys = $legacy->sequences(true);
    $report = runMigration('--preflight', 0);
    same('ready', $report['status'], 'Preflight status');
    same(['applicants' => 2, 'rooms' => 4, 'reservations' => 5, 'reservation_sessions' => 6, 'admin_accounts' => 2, 'attachments' => 1], $report['counts'], 'Inventoried fixture records');
    check(str_contains(implode(' ', $report['warnings']), 'inactive account (ID 9)'), 'Legacy role warning');
    check(!tableExists($db, 'schema_migrations') && !is_dir($config->get('APP_STORAGE_PATH') . '/attachments'), 'Dry run created migration artifacts');
    same($before, $legacy->fingerprint(true), 'Preflight changed original record contents');
    same($nextKeys, $legacy->sequences(true), 'Preflight changed sequence values');
});

test('migrating V1 preserves every historical field, ID, relationship, timestamp, and sequence', static function () use (&$db, &$before, &$nextKeys): void {
    same('migrated', runMigration('--apply', 0)['status'], 'Apply status');
    $legacy = new LegacyRepository($db);
    same($before, $legacy->fingerprint(false), 'Standardized rows differ from legacy field fingerprints');
    same($nextKeys, $legacy->sequences(false), 'Primary key sequences');
    check(!tableExists($db, 'tempahan') && tableExists($db, 'reservations'), 'Rename did not complete');
    same(['approved', 'pending', 'pending', 'rejected', 'approved'], array_column($db->query('SELECT status FROM reservations ORDER BY id')->fetch_all(), 0), 'Status translation');
    same(['Nur Aisyah Rekaan', 'aisyah@example.test', '000-0000000', 'Unit Contoh', 'Kerani'],
        $db->query('SELECT applicant_name, applicant_email, applicant_phone_number, applicant_department, applicant_position FROM reservations WHERE id=41')->fetch_row(), 'Applicant snapshot');
    same([null, null, null, null, '1'], array_map(static fn ($value) => $value === null ? null : (string) $value,
        $db->query('SELECT rejection_reason, cancellation_reason, updated_at, deleted_at, version FROM reservations WHERE id=41')->fetch_row()), 'New fields preserve unknown history');
    $accounts = $db->query('SELECT is_active, legacy_role, password_hash FROM admin_accounts ORDER BY id')->fetch_all();
    same(['1', 'ADMIN'], [(string) $accounts[0][0], $accounts[0][1]], 'Administrator activation');
    same(['0', 'observer'], [(string) $accounts[1][0], $accounts[1][1]], 'Inactive legacy account');
    check(password_verify('FixtureOnly-Reservation-V2!', $accounts[0][2]), 'Legacy password hash no longer verifies');
});

test('historical attachment is privately copied with identical bytes and the original reference', static function () use (&$db, $config): void {
    [$legacy, $key, $filename, $type, $bytes] = $db->query('SELECT legacy_attachment_path, attachment_storage_key, attachment_original_name, attachment_media_type, attachment_size_bytes FROM reservations WHERE id=41')->fetch_row();
    same('uploads/1700000000_fictional-agenda.pdf', $legacy, 'Original attachment reference');
    same('1700000000_fictional-agenda.pdf', $filename, 'Legacy filename');
    same('application/pdf', $type, 'Detected attachment media type');
    $source = $config->get('LEGACY_UPLOAD_PATH') . '/' . $filename;
    $target = $config->get('APP_STORAGE_PATH') . '/attachments/' . $key;
    same(filesize($source), (int) $bytes, 'Migrated size');
    same(hash_file('sha256', $source), hash_file('sha256', $target), 'Source and private copy differ');
});

test('fresh and migrated schemas agree on columns and indexes', static function () use (&$db, &$fresh): void {
    foreach ([
        'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, COLUMN_NAME',
        'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
    ] as $query) {
        same($fresh->query($query)->fetch_all(), $db->query($query)->fetch_all(), 'Schema definitions differ');
    }
});

test('migrated foreign keys and checks enforce integrity', static function () use (&$db): void {
    rejectSql($db, "INSERT INTO reservation_sessions (reservation_id, start_time, end_time) VALUES (41, '12:00:00', '11:00:00')");
    rejectSql($db, "INSERT INTO reservation_sessions (reservation_id, start_time, end_time) VALUES (41, '23:00:00', '24:00:00')");
    rejectSql($db, 'DELETE FROM reservations WHERE id = 41');
    rejectSql($db, "INSERT INTO audit_logs (admin_account_id, action, entity_type, entity_id) VALUES (999, 'updated', 'reservation', 41)");
    rejectSql($db, 'UPDATE admin_accounts SET is_active = 2 WHERE id = 7');
});

test('completed migration is safe to invoke again', static function () use (&$db, &$before): void {
    same('already_v2', runMigration('--apply', 0)['status'], 'Repeat apply');
    same($before, (new LegacyRepository($db))->fingerprint(false), 'Repeat apply changed reservation data');
});

test('legacy inconsistencies block writes and report record IDs', static function () use ($config): void {
    $invalid = createDatabase('phase1_invalid', true);
    $invalid->query('UPDATE sesi_tempahan SET masa_tamat = masa_mula WHERE id = 73');
    $invalid->query('DELETE FROM sesi_tempahan WHERE tempahan_id = 50');
    $invalid->query("UPDATE tempahan SET status = 'Lulus' WHERE id IN (42,43)");
    $invalid->query("UPDATE tempahan SET lampiran = 'uploads/fictional-missing.pdf' WHERE id = 41");
    $report = runMigration('--apply', 2);
    $issues = implode(' ', $report['issues']);
    foreach (['Invalid session interval (ID 73)', 'Reservation has no sessions (ID 50)', 'Conflicting approved reservations (ID 42, 43)', 'Missing or unreadable attachment (reservation ID 41)'] as $issue) {
        check(str_contains($issues, $issue), 'Expected migration issue absent: ' . $issue);
    }
    check(tableExists($invalid, 'tempahan') && !tableExists($invalid, 'schema_migrations'), 'Blocked migration made DDL changes');
    check(!is_file($config->get('APP_STORAGE_PATH') . '/attachments/fictional-missing.pdf'), 'Blocked migration wrote an attachment');
});

test('unexpected deployed schema is reported before migration', static function (): void {
    $drift = createDatabase('phase1_drift', true);
    $drift->query('ALTER TABLE tempahan ADD COLUMN local_notes TEXT');
    $report = runMigration('--preflight', 2);
    check(in_array('Unexpected legacy columns on tempahan', $report['issues'], true), 'Unknown deployment column was not reported');
    check(!tableExists($drift, 'schema_migrations'), 'Schema check wrote a journal');
});

test('an interrupted migration is journaled and refuses automatic reapply', static function () use ($workspace, $migrations, $attachmentService): void {
    $partial = createDatabase('phase1_partial', true);
    $incomplete = $workspace . '/incomplete-migrations';
    mkdir($incomplete);
    foreach (glob($migrations . '/*.sql') as $file) {
        copy($file, $incomplete . '/' . basename($file));
    }
    file_put_contents($incomplete . '/002_backfill_reservations.sql', 'SELECT * FROM fictional_missing_stage_table;');
    $failed = false;
    try {
        (new LegacyMigration($partial, $attachmentService, $incomplete))->apply();
    } catch (mysqli_sql_exception $error) {
        $failed = str_contains($error->getMessage(), 'fictional_missing_stage_table');
    }
    check($failed, 'Migration SQL failure did not halt apply');
    $report = runMigration('--apply', 2);
    same(['001_standardize_names'], $report['completed_versions'], 'Completed stages recorded');
    same(null, $partial->query("SELECT applied_at FROM schema_migrations WHERE version = '002_backfill_reservations'")->fetch_row()[0], 'Interrupted stage was marked complete');
});

test('bootstrap reports localized errors and logs diagnostics privately', static function () use ($workspace, $root, $config): void {
    $script = $workspace . '/bootstrap-error.php';
    file_put_contents($script, '<?php require ' . var_export($root . '/app/bootstrap.php', true) . '; throw new RuntimeException("Fictional Phase 1 diagnostic");');
    [$exit, $output, $error] = runPhp($script);
    same(1, $exit, 'Bootstrap error exit code');
    same('', $output, 'Unexpected technical details on STDOUT');
    same('Operasi gagal. Sila semak log aplikasi.', trim($error), 'Localized error');
    check(str_contains(file_get_contents($config->get('APP_STORAGE_PATH') . '/logs/app.log'), 'Fictional Phase 1 diagnostic'), 'Missing private error log');
});

require __DIR__ . '/admin.php';
require __DIR__ . '/reservations.php';
require __DIR__ . '/management.php';
require __DIR__ . '/hardening.php';
require __DIR__ . '/status-lookup.php';
echo "$passed tests passed.\n";
