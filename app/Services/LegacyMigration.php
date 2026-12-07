<?php

declare(strict_types=1);

namespace Reservation\Services;

use mysqli;
use Reservation\Database;
use Reservation\Repositories\LegacyRepository;
use RuntimeException;
use Throwable;

final class LegacyMigration
{
    private const BASELINE = ['001_standardize_names', '002_backfill_reservations', '003_enforce_integrity'];
    private const AUTHENTICATION = '004_administrator_authentication';
    private const SUBMISSIONS = '005_reservation_submissions';
    private const MANAGEMENT = '006_reservation_management';
    private const VERSIONS = [...self::BASELINE, self::AUTHENTICATION, self::SUBMISSIONS, self::MANAGEMENT];
    private const INSPECTION_VIEWS = ['v_all_reservations', 'v_pending_reservations', 'v_approved_reservations',
        'v_rejected_reservations', 'v_cancelled_reservations', 'v_deleted_reservations'];

    private mysqli $db;
    private LegacyRepository $legacy;
    private LegacyAttachments $attachments;
    private string $migrations;

    public function __construct(mysqli $db, LegacyAttachments $attachments, string $migrations)
    {
        $this->db = $db;
        $this->legacy = new LegacyRepository($db);
        $this->attachments = $attachments;
        $this->migrations = $migrations;
    }

    public function preflight(): array
    {
        $plan = $this->buildPlan();
        return $plan['report'];
    }

    public function apply(): array
    {
        $lockName = "CONCAT('reservation-v2:', LEFT(SHA2(DATABASE(), 256), 40))";
        $acquired = $this->db->query('SELECT GET_LOCK(' . $lockName . ', 0)')->fetch_row()[0];
        if ((int) $acquired !== 1) {
            return ['status' => 'blocked', 'issues' => ['Another migration holds the database lock'], 'warnings' => [], 'counts' => []];
        }

        try {
            $plan = $this->buildPlan();
            if ($plan['report']['status'] !== 'ready') {
                return $plan['report'];
            }
            if (isset($plan['files'])) {
                foreach ($plan['files'] as $file) {
                    $this->attachments->copy($file);
                }
                $this->db->query('CREATE TABLE schema_migrations (
                    version VARCHAR(64) NOT NULL PRIMARY KEY,
                    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    applied_at TIMESTAMP NULL DEFAULT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            }

            foreach ($plan['versions'] as $version) {
                $start = $this->db->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
                $start->bind_param('s', $version);
                $start->execute();
                Database::executeFile($this->db, $this->migrations . '/' . $version . '.sql');
                if ($version === '002_backfill_reservations') {
                    $this->backfill($plan['files']);
                }
                if ($version === '003_enforce_integrity') {
                    $this->verify($plan['fingerprint'], $plan['sequences']);
                }
                if ($version === self::MANAGEMENT && ($issues = $this->installedManagementIssues()) !== []) {
                    throw new RuntimeException(implode(' ', $issues));
                }
                $complete = $this->db->prepare('UPDATE schema_migrations SET applied_at = CURRENT_TIMESTAMP WHERE version = ?');
                $complete->bind_param('s', $version);
                $complete->execute();
            }

            $plan['report']['status'] = 'migrated';
            return $plan['report'];
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(' . $lockName . ')');
        }
    }

    private function buildPlan(): array
    {
        $report = ['status' => 'blocked', 'issues' => [], 'warnings' => [], 'counts' => []];
        $this->db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY);
        try {
            $serverVersion = $this->db->query('SELECT VERSION()')->fetch_row()[0];
            $mariaDb = stripos($serverVersion, 'MariaDB') !== false;
            $pattern = $mariaDb ? '/(\d+\.\d+\.\d+)-MariaDB/i' : '/^(\d+\.\d+\.\d+)/';
            $minimum = $mariaDb ? '10.2.7' : '8.0.16';
            if (!preg_match($pattern, $serverVersion, $parts) || version_compare($parts[1], $minimum, '<')) {
                $report['issues'][] = 'The database version must support JSON columns and enforced CHECK constraints';
                return ['report' => $report];
            }

            $journal = $this->db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'");
            if ($journal->num_rows > 0) {
                $steps = $this->db->query('SELECT version, applied_at FROM schema_migrations ORDER BY version')->fetch_all(MYSQLI_NUM);
                $completed = array_column(array_filter($steps, static fn (array $step): bool => $step[1] !== null), 0);
                if ($completed === self::VERSIONS && count($steps) === count(self::VERSIONS)) {
                    $report['issues'] = $this->installedManagementIssues();
                    if ($report['issues'] === []) {
                        $report['status'] = 'already_v2';
                    }
                } elseif (count($steps) === count($completed) && count($completed) >= count(self::BASELINE)
                    && $completed === array_slice(self::VERSIONS, 0, count($completed))) {
                    $pending = array_slice(self::VERSIONS, count($completed));
                    $report['issues'] = array_merge($this->managementSchemaIssues(), $this->migrationFileIssues($pending));
                    if (in_array(self::SUBMISSIONS, $pending, true)) {
                        $report['issues'] = array_merge($this->submissionSchemaIssues(), $report['issues']);
                    }
                    if (in_array(self::AUTHENTICATION, $pending, true)) {
                        $report['issues'] = array_merge($this->authenticationSchemaIssues(), $report['issues']);
                    }
                    if ($report['issues'] === []) {
                        $report['status'] = 'ready';
                        $report['pending_versions'] = $pending;
                    }
                    return ['report' => $report, 'versions' => $pending];
                } else {
                    $report['issues'][] = 'Incomplete or unrecognized migration journal. Review the recorded stages and recover from the matching backup before retrying.';
                    $report['completed_versions'] = $completed;
                }
                return ['report' => $report];
            }

            $report['issues'] = array_merge($this->legacy->schemaIssues(), $this->migrationFileIssues(self::VERSIONS));
            if ($report['issues'] !== []) {
                return ['report' => $report];
            }

            $report['issues'] = $this->legacy->dataIssues();
            $active = 0;
            foreach ($this->legacy->accounts() as [$id, $role, $hash]) {
                if ($role === null || strtolower($role) !== 'admin') {
                    $report['warnings'][] = 'Legacy role will be preserved on an inactive account (ID ' . $id . ')';
                } elseif (password_get_info($hash)['algoName'] === 'unknown') {
                    $report['issues'][] = 'Legacy administrator account has an unsupported password hash (ID ' . $id . ')';
                } else {
                    $active++;
                }
            }
            if ($active === 0) {
                $report['warnings'][] = 'No usable administrator account was found. Review account provisioning before reopening the application.';
            }

            [$files, $fileIssues, $fileWarnings] = $this->attachments->inspect($this->legacy->attachmentReferences());
            $report['issues'] = array_merge($report['issues'], $fileIssues);
            $report['warnings'] = array_merge($report['warnings'], $fileWarnings);
            if ($report['issues'] !== []) {
                return ['report' => $report];
            }

            $fingerprint = $this->legacy->fingerprint(true);
            $report['status'] = 'ready';
            $report['counts'] = array_map(static fn (array $table): int => $table['count'], $fingerprint);
            $report['counts']['attachments'] = count($files);
            return ['report' => $report, 'versions' => self::VERSIONS, 'files' => $files, 'fingerprint' => $fingerprint, 'sequences' => $this->legacy->sequences(true)];
        } finally {
            $this->db->rollback();
        }
    }

    private function migrationFileIssues(array $versions): array
    {
        $issues = [];
        foreach ($versions as $version) {
            $filename = $this->migrations . '/' . $version . '.sql';
            if (!is_file($filename) || !is_readable($filename) || filesize($filename) === 0) {
                $issues[] = 'Cannot read migration stage ' . $version;
            }
        }

        return $issues;
    }

    private function authenticationSchemaIssues(): array
    {
        $issues = [];
        $tables = $this->db->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('admin_accounts', 'audit_logs', 'admin_login_limits')")->fetch_all(MYSQLI_NUM);
        $engines = array_column($tables, 1, 0);
        if (($engines['admin_accounts'] ?? null) !== 'InnoDB' || ($engines['audit_logs'] ?? null) !== 'InnoDB') {
            $issues[] = 'Phase 1 administrator and audit tables must be InnoDB tables';
        }

        $rows = $this->db->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('admin_accounts', 'audit_logs')")->fetch_all(MYSQLI_NUM);
        $columns = [];
        foreach ($rows as [$table, $column]) {
            $columns[$table][] = $column;
        }
        $accountColumns = $columns['admin_accounts'] ?? [];
        $required = ['id', 'email', 'display_name', 'password_hash', 'is_active', 'created_at', 'updated_at'];
        if (array_diff($required, $accountColumns) || !in_array('admin_account_id', $columns['audit_logs'] ?? [], true)) {
            $issues[] = 'Phase 1 administrator or audit columns are missing';
        }
        if (array_key_exists('admin_login_limits', $engines)
            || array_intersect(['session_version', 'password_reset_digest', 'password_reset_expires_at'], $accountColumns)) {
            $issues[] = 'Unexpected authentication schema in the Phase 1 baseline';
        }
        return $issues;
    }

    private function submissionSchemaIssues(): array
    {
        $engine = $this->db->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservations'")->fetch_row();
        if (($engine[0] ?? null) !== 'InnoDB') {
            return ['V2 reservations must be an InnoDB table before applying submission keys'];
        }
        $partial = $this->db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'reservations' AND COLUMN_NAME IN ('submission_key_hash', 'submission_payload_hash')");
        return $partial->num_rows > 0 ? ['Unexpected submission key columns before version 005'] : [];
    }

    private function managementSchemaIssues(): array
    {
        $partial = $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME IN ('reservation_attachment_history', 'v_all_reservations', 'v_pending_reservations',
                'v_approved_reservations', 'v_rejected_reservations', 'v_cancelled_reservations', 'v_deleted_reservations')");
        return array_map(static fn (array $row): string => 'Unexpected management object before version 006: ' . $row[0],
            $partial->fetch_all(MYSQLI_NUM));
    }

    private function installedManagementIssues(): array
    {
        $issues = [];
        $archive = $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'reservation_attachment_history'")->fetch_row();
        if (($archive[0] ?? null) !== 'InnoDB') {
            $issues[] = 'The InnoDB reservation attachment archive is missing.';
        }
        $definitions = $this->db->query('SELECT TABLE_NAME, IS_UPDATABLE, SECURITY_TYPE FROM information_schema.VIEWS
            WHERE TABLE_SCHEMA = DATABASE()')->fetch_all(MYSQLI_ASSOC);
        $views = array_column($definitions, null, 'TABLE_NAME');
        $columns = $this->db->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() ORDER BY ORDINAL_POSITION')->fetch_all(MYSQLI_NUM);
        $namesByObject = [];
        foreach ($columns as [$object, $field]) {
            $namesByObject[$object][] = $field;
        }
        $expected = ['reservation_id', 'applicant_name', 'applicant_department', 'room_name', 'reservation_date', 'session_count',
            'session_intervals', 'meeting_purpose', 'reservation_status', 'created_at', 'updated_at', 'deleted_at'];
        foreach (self::INSPECTION_VIEWS as $name) {
            if (($views[$name]['IS_UPDATABLE'] ?? null) !== 'NO' || ($views[$name]['SECURITY_TYPE'] ?? null) !== 'DEFINER'
                || ($namesByObject[$name] ?? []) !== $expected) {
                $issues[] = 'Missing or unexpected read-only inspection view: ' . $name;
                continue;
            }
            try {
                $this->db->query('SELECT reservation_id FROM ' . $name . ' LIMIT 0')->free();
            } catch (\mysqli_sql_exception $error) {
                $issues[] = 'Inspection view cannot be read with its current definition or definer: ' . $name;
            }
        }
        return $issues;
    }

    private function backfill(array $files): void
    {
        $this->db->begin_transaction();
        try {
            $this->db->query("UPDATE reservations r JOIN applicants a ON a.id = r.applicant_id
                SET r.status_v2 = CASE r.status WHEN 'Menunggu Pengesahan' THEN 'pending' WHEN 'Lulus' THEN 'approved' WHEN 'Gagal' THEN 'rejected' END,
                    r.applicant_name = a.name, r.applicant_email = a.email, r.applicant_phone_number = a.phone_number,
                    r.applicant_department = a.department, r.applicant_position = a.position");
            $this->db->query("UPDATE admin_accounts SET is_active = IF(BINARY LOWER(legacy_role) = BINARY 'admin', 1, 0)");

            $attachment = $this->db->prepare('UPDATE reservations SET attachment_storage_key = ?, attachment_original_name = ?,
                attachment_media_type = ?, attachment_size_bytes = ? WHERE id = ?');
            foreach ($files as $file) {
                $attachment->bind_param('sssii', $file['key'], $file['name'], $file['type'], $file['size'], $file['id']);
                $attachment->execute();
                if ($attachment->affected_rows !== 1) {
                    throw new RuntimeException('Attachment metadata backfill did not update the expected reservation');
                }
            }

            $invalid = $this->db->query('SELECT id FROM reservations WHERE status_v2 IS NULL OR applicant_name IS NULL OR applicant_email IS NULL LIMIT 1');
            if ($invalid->num_rows !== 0) {
                throw new RuntimeException('Reservation backfill left required values unset');
            }

            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }
    }

    private function verify(array $expected, array $sequences): void
    {
        if ($this->legacy->fingerprint(false) !== $expected) {
            throw new RuntimeException('Migrated record counts or field values differ from the preflight fingerprint');
        }
        $actual = $this->legacy->sequences(false);
        foreach ($sequences as $table => $next) {
            if ($actual[$table] < $next) {
                $this->db->query('ALTER TABLE `' . $table . '` AUTO_INCREMENT = ' . $next);
            }
        }
        $actual = $this->legacy->sequences(false);
        foreach ($sequences as $table => $next) {
            if ($actual[$table] < $next) {
                throw new RuntimeException('Could not preserve the next primary key for ' . $table);
            }
        }
    }
}
