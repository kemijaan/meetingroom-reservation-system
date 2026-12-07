<?php

declare(strict_types=1);

namespace Reservation\Repositories;

use mysqli;

final class LegacyRepository
{
    public const STATUS_MAP = [
        'Menunggu Pengesahan' => 'pending',
        'Lulus' => 'approved',
        'Gagal' => 'rejected',
    ];

    // Legacy field => [V2 field, legacy SQL type]. Historical timestamps stay in place.
    private const TABLES = [
        'pemohon' => ['applicants', [
            'id' => ['id', 'int'], 'nama_pemohon' => ['name', 'varchar(255)'],
            'jawatan' => ['position', 'varchar(255)'], 'no_tel' => ['phone_number', 'varchar(50)'],
            'jabatan' => ['department', 'varchar(255)'], 'email' => ['email', 'varchar(255)'],
            'created_at' => ['created_at', 'timestamp'],
        ], ['id', 'nama_pemohon', 'email']],
        'bilik' => ['rooms', [
            'id' => ['id', 'int'], 'nama_bilik' => ['name', 'varchar(255)'],
            'kapasiti' => ['capacity', 'int'], 'description' => ['description', 'text'],
            'created_at' => ['created_at', 'timestamp'],
        ], ['id', 'nama_bilik']],
        'tempahan' => ['reservations', [
            'id' => ['id', 'int'], 'pemohon_id' => ['applicant_id', 'int'], 'bilik_id' => ['room_id', 'int'],
            'tarikh_tempahan' => ['reservation_date', 'date'], 'tujuan' => ['purpose', 'varchar(500)'],
            'bilangan_ahli' => ['attendee_count', 'int'], 'pengerusi' => ['chairperson', 'varchar(255)'],
            'status' => ['status', "enum('Menunggu Pengesahan','Lulus','Gagal')"],
            'lampiran' => ['legacy_attachment_path', 'varchar(1000)'], 'created_at' => ['created_at', 'timestamp'],
        ], ['id', 'pemohon_id', 'bilik_id', 'tarikh_tempahan', 'status']],
        'sesi_tempahan' => ['reservation_sessions', [
            'id' => ['id', 'int'], 'tempahan_id' => ['reservation_id', 'int'],
            'masa_mula' => ['start_time', 'time'], 'masa_tamat' => ['end_time', 'time'],
            'created_at' => ['created_at', 'timestamp'],
        ], ['id', 'tempahan_id', 'masa_mula', 'masa_tamat']],
        'account' => ['admin_accounts', [
            'accountID' => ['id', 'int'], 'accountEmail' => ['email', 'varchar(255)'],
            'accountPassword' => ['password_hash', 'varchar(255)'], 'userName' => ['display_name', 'varchar(255)'],
            'userRole' => ['legacy_role', 'varchar(50)'], 'created_at' => ['created_at', 'timestamp'],
        ], ['accountID', 'accountEmail', 'accountPassword']],
    ];

    private const INDEXES = [
        'account.PRIMARY' => '0:accountID', 'account.ux_account_email' => '0:accountEmail',
        'bilik.PRIMARY' => '0:id', 'bilik.ux_bilik_nama' => '0:nama_bilik',
        'pemohon.PRIMARY' => '0:id', 'pemohon.ux_pemohon_email' => '0:email',
        'sesi_tempahan.PRIMARY' => '0:id', 'sesi_tempahan.idx_sesi_tempahan_tempahan' => '1:tempahan_id',
        'sesi_tempahan.idx_sesi_time' => '1:masa_mula,masa_tamat', 'tempahan.PRIMARY' => '0:id',
        'tempahan.bilik_id' => '1:bilik_id', 'tempahan.idx_tempahan_status' => '1:status',
        'tempahan.idx_tempahan_tarikh' => '1:tarikh_tempahan', 'tempahan.pemohon_id' => '1:pemohon_id',
    ];

    private const FOREIGN_KEYS = [
        'sesi_tempahan_ibfk_1' => ['sesi_tempahan', 'tempahan_id', 'tempahan', 'id', 'CASCADE', 'CASCADE'],
        'tempahan_ibfk_1' => ['tempahan', 'pemohon_id', 'pemohon', 'id', 'RESTRICT', 'CASCADE'],
        'tempahan_ibfk_2' => ['tempahan', 'bilik_id', 'bilik', 'id', 'RESTRICT', 'CASCADE'],
    ];

    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function schemaIssues(): array
    {
        $issues = [];
        $tables = [];
        $rows = $this->db->query('SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        foreach ($rows->fetch_all(MYSQLI_NUM) as [$name, $engine, $collation]) {
            $tables[$name] = $collation;
            if (!isset(self::TABLES[$name])) {
                $issues[] = 'Unexpected table or view: ' . $name;
            } elseif ($engine !== 'InnoDB' || !str_starts_with($collation ?? '', 'utf8mb4_')) {
                $issues[] = 'Expected an InnoDB utf8mb4 table: ' . $name;
            }
        }
        foreach (array_diff_key(self::TABLES, $tables) as $name => $unused) {
            $issues[] = 'Missing legacy table: ' . $name;
        }

        $columns = [];
        $rows = $this->db->query('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLLATION_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
        foreach ($rows->fetch_all(MYSQLI_NUM) as [$table, $column, $type, $nullable, $collation, $extra]) {
            $columns[$table][$column] = [preg_replace('/^int\(\d+\)$/', 'int', $type), $nullable, $collation, $extra];
        }
        foreach (self::TABLES as $table => [$target, $fields, $required]) {
            if (array_diff_key($columns[$table] ?? [], $fields)) {
                $issues[] = 'Unexpected legacy columns on ' . $table;
            }
            $primary = array_key_first($fields);
            foreach ($fields as $source => [$destination, $expectedType]) {
                [$type, $nullable, $collation, $extra] = $columns[$table][$source] ?? [null, null, null, null];
                $expectedNullable = in_array($source, $required, true) ? 'NO' : 'YES';
                if ($type !== $expectedType
                    || ($source !== 'created_at' && $nullable !== $expectedNullable)
                    || ($collation !== null && $collation !== ($tables[$table] ?? null))
                    || ($source === $primary && $extra !== 'auto_increment')
                    || ($source !== $primary && str_contains($extra ?? '', 'GENERATED') && $extra !== 'DEFAULT_GENERATED')) {
                    $issues[] = 'Unexpected definition for ' . $table . '.' . $source;
                }
            }
        }

        $indexes = [];
        $rows = $this->db->query("SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COALESCE(COLUMN_NAME, '?') ORDER BY SEQ_IN_INDEX) AS columns_in_order, COUNT(SUB_PART)
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE");
        foreach ($rows->fetch_all(MYSQLI_NUM) as [$table, $name, $nonUnique, $fields, $prefixCount]) {
            $indexes[$table . '.' . $name] = $nonUnique . ':' . $fields . ((int) $prefixCount ? ':prefix' : '');
        }
        if ($indexes != self::INDEXES) {
            $issues[] = 'Legacy index definitions differ from the expected V1 schema';
        }

        $foreignKeys = [];
        $rows = $this->db->query('SELECT k.CONSTRAINT_NAME, k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
            k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE, k.TABLE_SCHEMA, k.REFERENCED_TABLE_SCHEMA, DATABASE()
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
                AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() OR k.REFERENCED_TABLE_SCHEMA = DATABASE()');
        foreach ($rows->fetch_all(MYSQLI_NUM) as [$name, $table, $column, $parent, $parentColumn, $delete, $update, $schema, $parentSchema, $current]) {
            if ($schema !== $current || $parentSchema !== $current || isset($foreignKeys[$name])) {
                $issues[] = 'Unexpected cross-schema or composite foreign key: ' . $name;
            }
            $foreignKeys[$name] = [$table, $column, $parent, $parentColumn, $delete, $update];
        }
        if ($foreignKeys != self::FOREIGN_KEYS) {
            $issues[] = 'Legacy foreign key definitions differ from the expected V1 schema';
        }

        if ($this->db->query('SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->num_rows > 0) {
            $issues[] = 'Legacy triggers require review before migration';
        }

        return $issues;
    }

    public function dataIssues(): array
    {
        $issues = [];
        $checks = [
            'Reservation has an invalid applicant or room relationship' => 'SELECT t.id FROM tempahan t LEFT JOIN pemohon p ON p.id=t.pemohon_id LEFT JOIN bilik b ON b.id=t.bilik_id WHERE p.id IS NULL OR b.id IS NULL',
            'Session has no reservation' => 'SELECT s.id FROM sesi_tempahan s LEFT JOIN tempahan t ON t.id=s.tempahan_id WHERE t.id IS NULL',
            'Reservation has no sessions' => 'SELECT t.id FROM tempahan t LEFT JOIN sesi_tempahan s ON t.id=s.tempahan_id WHERE s.id IS NULL',
            'Unrecognized reservation status' => "SELECT id FROM tempahan WHERE status IS NULL OR status NOT IN ('Menunggu Pengesahan','Lulus','Gagal')",
            'Invalid session interval' => "SELECT id FROM sesi_tempahan WHERE masa_mula < '00:00:00' OR masa_mula >= masa_tamat OR masa_tamat >= '24:00:00'",
            'Overlapping sessions within a reservation' => 'SELECT DISTINCT a.tempahan_id FROM sesi_tempahan a JOIN sesi_tempahan b ON a.tempahan_id=b.tempahan_id AND a.id < b.id AND a.masa_mula < b.masa_tamat AND b.masa_mula < a.masa_tamat',
            'Conflicting approved reservations' => "SELECT DISTINCT a.id, b.id FROM tempahan a JOIN tempahan b ON a.id < b.id AND a.bilik_id=b.bilik_id AND a.tarikh_tempahan=b.tarikh_tempahan AND a.status='Lulus' AND b.status='Lulus'
                JOIN sesi_tempahan x ON x.tempahan_id=a.id JOIN sesi_tempahan y ON y.tempahan_id=b.id AND x.masa_mula < y.masa_tamat AND y.masa_mula < x.masa_tamat",
        ];
        foreach ($checks as $label => $query) {
            foreach ($this->db->query($query)->fetch_all(MYSQLI_NUM) as $ids) {
                $issues[] = $label . ' (ID ' . implode(', ', $ids) . ')';
            }
        }
        foreach ($this->db->query('SELECT id, tarikh_tempahan FROM tempahan')->fetch_all(MYSQLI_NUM) as [$id, $date]) {
            [$year, $month, $day] = array_map('intval', explode('-', $date));
            if (!checkdate($month, $day, $year)) {
                $issues[] = 'Invalid reservation date (ID ' . $id . ')';
            }
        }

        return $issues;
    }

    public function accounts(): array
    {
        return $this->db->query('SELECT accountID, userRole, accountPassword FROM account ORDER BY accountID')->fetch_all(MYSQLI_NUM);
    }

    public function attachmentReferences(): array
    {
        return $this->db->query("SELECT id, lampiran FROM tempahan WHERE lampiran IS NOT NULL AND OCTET_LENGTH(lampiran) > 0 ORDER BY id")->fetch_all(MYSQLI_NUM);
    }

    public function fingerprint(bool $legacy): array
    {
        $fingerprint = [];
        foreach (self::TABLES as $source => [$target, $fields]) {
            $table = $legacy ? $source : $target;
            $selected = $legacy ? array_keys($fields) : array_column($fields, 0);
            $quoted = array_map(static fn (string $name): string => '`' . $name . '`', $selected);
            $rows = $this->db->query('SELECT ' . implode(', ', $quoted) . ' FROM `' . $table . '` ORDER BY ' . $quoted[0]);
            $hash = hash_init('sha256');
            while ($row = $rows->fetch_assoc()) {
                if ($source === 'tempahan' && $legacy) {
                    $row['status'] = self::STATUS_MAP[$row['status']];
                }
                hash_update($hash, serialize(array_values($row)));
            }
            $fingerprint[$target] = ['count' => $rows->num_rows, 'hash' => hash_final($hash)];
        }

        return $fingerprint;
    }

    public function sequences(bool $legacy): array
    {
        $sequences = [];
        $rows = $this->db->query('SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetch_all(MYSQLI_NUM);
        $lookup = array_column($rows, 1, 0);
        foreach (self::TABLES as $source => [$target]) {
            $sequences[$target] = (int) $lookup[$legacy ? $source : $target];
        }

        return $sequences;
    }
}
