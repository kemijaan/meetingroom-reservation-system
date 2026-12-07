<?php

declare(strict_types=1);

namespace Reservation\Repositories;

use mysqli;
use mysqli_stmt;

final class ReservationRepository
{
    public const CALENDAR_MAX_INTERVALS = 5000;
    public const STATUS_LOOKUP_PAGE_SIZE = 25;
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function rooms(): array
    {
        return $this->db->query('SELECT id, name, capacity FROM rooms ORDER BY name, id')->fetch_all(MYSQLI_ASSOC);
    }

    public function lockRoom(int $id): bool
    {
        return $this->execute('SELECT id FROM rooms WHERE id = ? FOR UPDATE', 'i', $id)->get_result()->num_rows === 1;
    }

    public function roomForReservation(int $id): ?int
    {
        $row = $this->execute('SELECT room_id FROM reservations WHERE id = ?', 'i', $id)->get_result()->fetch_row();
        return $row === null ? null : (int) $row[0];
    }

    public function lockReservation(int $id): ?array
    {
        return $this->execute('SELECT * FROM reservations WHERE id = ? FOR UPDATE', 'i', $id)->get_result()->fetch_assoc();
    }

    public function sessions(int $id): array
    {
        return $this->execute('SELECT id, start_time, end_time, created_at FROM reservation_sessions WHERE reservation_id = ? ORDER BY start_time, end_time, id',
            'i', $id)->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function approvedSessions(int $room, string $date, int $exclude): array
    {
        return $this->execute("SELECT s.start_time, s.end_time FROM reservations r
            JOIN reservation_sessions s ON s.reservation_id = r.id
            WHERE r.room_id = ? AND r.reservation_date = ? AND r.status = 'approved' AND r.deleted_at IS NULL
                AND (? = 0 OR r.id <> ?)", 'isii', $room, $date, $exclude, $exclude)->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function findSubmission(string $key): ?array
    {
        return $this->execute('SELECT id, submission_payload_hash FROM reservations WHERE submission_key_hash = ?',
            's', $key)->get_result()->fetch_assoc();
    }

    public function associateApplicant(array $draft): int
    {
        $this->execute('INSERT INTO applicants (name, email, phone_number, department, position) VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)', 'sssss',
            $draft['applicant_name'], $draft['applicant_email'], $draft['applicant_phone_number'], $draft['applicant_department'], $draft['applicant_position']);
        return (int) $this->db->insert_id;
    }

    public function create(int $applicantId, array $draft, string $status, ?array $upload, string $key, string $payload): int
    {
        $this->execute('INSERT INTO reservations (applicant_id, room_id, reservation_date, purpose, attendee_count, chairperson,
            status, applicant_name, applicant_email, applicant_phone_number, applicant_department, applicant_position,
            attachment_storage_key, attachment_original_name, attachment_media_type, attachment_size_bytes,
            submission_key_hash, submission_payload_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            'iissi' . str_repeat('s', 10) . 'iss',
            $applicantId, $draft['room_id'], $draft['reservation_date'], $draft['purpose'], $draft['attendee_count'], $draft['chairperson'],
            $status, $draft['applicant_name'], $draft['applicant_email'], $draft['applicant_phone_number'], $draft['applicant_department'],
            $draft['applicant_position'], $upload['key'] ?? null, $upload['name'] ?? null, $upload['type'] ?? null, $upload['size'] ?? null,
            $key, $payload);
        $id = (int) $this->db->insert_id;
        $this->insertSessions($id, $draft['sessions']);
        return $id;
    }

    public function edit(int $id, int $version, array $draft, ?array $attachment): bool
    {
        return $this->execute('UPDATE reservations SET room_id = ?, reservation_date = ?, purpose = ?, attendee_count = ?, chairperson = ?,
            applicant_name = ?, applicant_email = ?, applicant_phone_number = ?, applicant_department = ?, applicant_position = ?,
            attachment_storage_key = ?, attachment_original_name = ?, attachment_media_type = ?, attachment_size_bytes = ?,
            version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND version = ?',
            'issi' . str_repeat('s', 9) . 'iii',
            $draft['room_id'], $draft['reservation_date'], $draft['purpose'], $draft['attendee_count'], $draft['chairperson'],
            $draft['applicant_name'], $draft['applicant_email'], $draft['applicant_phone_number'], $draft['applicant_department'], $draft['applicant_position'],
            $attachment['key'] ?? null, $attachment['name'] ?? null, $attachment['type'] ?? null, $attachment['size'] ?? null, $id, $version)->affected_rows === 1;
    }

    public function updateState(int $id, int $version, string $status, ?string $rejection, ?string $cancellation, ?string $deletedAt): bool
    {
        return $this->execute('UPDATE reservations SET status = ?, rejection_reason = ?, cancellation_reason = ?, deleted_at = ?,
            version = version + 1, updated_at = UTC_TIMESTAMP() WHERE id = ? AND version = ?',
            'ssssii', $status, $rejection, $cancellation, $deletedAt, $id, $version)->affected_rows === 1;
    }

    public function replaceSessions(int $id, array $existing, array $requested): void
    {
        $keep = [];
        $missing = [];
        $indexes = [];
        foreach ($existing as $session) {
            $pair = $session['start_time'] . '/' . $session['end_time'];
            $indexes[$pair] ??= $session['id'];
        }
        foreach ($requested as $session) {
            $pair = $session['start_time'] . '/' . $session['end_time'];
            if (isset($indexes[$pair])) {
                $keep[$indexes[$pair]] = true;
            } else {
                $missing[] = $session;
            }
        }
        $delete = $this->db->prepare('DELETE FROM reservation_sessions WHERE reservation_id = ? AND id = ?');
        foreach ($existing as $session) {
            if (!isset($keep[$session['id']])) {
                $delete->bind_param('ii', $id, $session['id']);
                $delete->execute();
            }
        }
        $this->insertSessions($id, $missing);
    }

    public function archiveAttachment(int $id, array $attachment): void
    {
        $this->execute('INSERT INTO reservation_attachment_history (reservation_id, storage_key, original_name, media_type, size_bytes)
            VALUES (?, ?, ?, ?, ?)', 'isssi', $id, $attachment['key'], $attachment['name'], $attachment['type'], $attachment['size']);
    }

    public function publicCalendar(string $from, string $to): array
    {
        return $this->execute("SELECT b.name AS room, r.reservation_date, s.start_time, s.end_time
            FROM reservations r JOIN rooms b ON b.id = r.room_id JOIN reservation_sessions s ON s.reservation_id = r.id
            WHERE r.status = 'approved' AND r.deleted_at IS NULL AND r.reservation_date BETWEEN ? AND ?
            ORDER BY r.reservation_date, b.name, s.start_time, s.end_time LIMIT ?", 'ssi', $from, $to,
            self::CALENDAR_MAX_INTERVALS + 1)->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    public function publicStatuses(string $email, int $number): array
    {
        $offset = ($number - 1) * self::STATUS_LOOKUP_PAGE_SIZE;
        $rows = $this->execute("SELECT matches.id, matches.reservation_date, b.name AS room, matches.status, s.start_time, s.end_time
            FROM (
                SELECT r.id, r.reservation_date, r.room_id, r.status,
                    (SELECT MIN(rs.start_time) FROM reservation_sessions rs WHERE rs.reservation_id = r.id) AS first_start
                FROM reservations r
                WHERE CAST(LOWER(r.applicant_email) AS BINARY) = CAST(? AS BINARY)
                    AND r.deleted_at IS NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM audit_logs a
                        WHERE a.entity_type = 'reservation' AND a.entity_id = r.id AND a.action = 'reservation_created'
                    )
                ORDER BY r.reservation_date DESC, first_start DESC, r.id DESC LIMIT ? OFFSET ?
            ) matches JOIN rooms b ON b.id = matches.room_id
            LEFT JOIN reservation_sessions s ON s.reservation_id = matches.id
            ORDER BY matches.reservation_date DESC, matches.first_start DESC, matches.id DESC, s.start_time, s.end_time, s.id",
            'sii', $email, self::STATUS_LOOKUP_PAGE_SIZE + 1, $offset)->get_result();

        $records = [];
        while ($row = $rows->fetch_assoc()) {
            $id = $row['id'];
            $records[$id] ??= [
                'reservation_date' => $row['reservation_date'], 'room' => $row['room'],
                'status' => $row['status'], 'sessions' => [],
            ];
            if ($row['start_time'] !== null) {
                $records[$id]['sessions'][] = $row['start_time'] . '–' . $row['end_time'];
            }
        }
        return [
            'records' => array_slice($records, 0, self::STATUS_LOOKUP_PAGE_SIZE),
            'more' => count($records) > self::STATUS_LOOKUP_PAGE_SIZE,
        ];
    }

    private function insertSessions(int $id, array $sessions): void
    {
        $insert = $this->db->prepare('INSERT INTO reservation_sessions (reservation_id, start_time, end_time) VALUES (?, ?, ?)');
        foreach ($sessions as $session) {
            $insert->bind_param('iss', $id, $session['start_time'], $session['end_time']);
            $insert->execute();
        }
    }

    private function execute(string $sql, string $types, ...$values): mysqli_stmt
    {
        $statement = $this->db->prepare($sql);
        $statement->bind_param($types, ...$values);
        $statement->execute();
        return $statement;
    }
}
