<?php

declare(strict_types=1);

namespace Reservation\Repositories;

use mysqli;
use mysqli_result;

final class ReservationHistoryRepository
{
    private const PAGE_SIZE = 25;
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function search(array $filters, int $requestedPage): array
    {
        $conditions = match ($filters['state']) {
            'deleted' => ['r.deleted_at IS NOT NULL'],
            'all' => [],
            default => ['r.deleted_at IS NULL'],
        };
        $types = '';
        $parameters = [];
        foreach (['applicant_name', 'applicant_department', 'purpose'] as $field) {
            if ($filters[$field] !== '') {
                $conditions[] = "r.$field LIKE ? ESCAPE '!'";
                $types .= 's';
                $parameters[] = '%' . strtr($filters[$field], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
        }
        foreach (['room_id' => ['r.room_id = ?', 'i'], 'status' => ['r.status = ?', 's'],
            'from' => ['r.reservation_date >= ?', 's'], 'to' => ['r.reservation_date <= ?', 's']] as $field => [$condition, $type]) {
            if ($filters[$field] !== '') {
                $conditions[] = $condition;
                $types .= $type;
                $parameters[] = $filters[$field];
            }
        }

        $where = $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
        $total = (int) $this->select('SELECT COUNT(*) FROM reservations r' . $where, $types, $parameters)->fetch_row()[0];
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($requestedPage, $pages);
        $order = $filters['sort'] === 'earliest' ? 'r.reservation_date ASC, r.id ASC' : 'r.reservation_date DESC, r.id DESC';
        $rows = $this->select('SELECT r.id, r.applicant_name, r.applicant_department, r.purpose, r.reservation_date,
            r.status, r.deleted_at, r.version, b.name AS room FROM reservations r JOIN rooms b ON b.id = r.room_id'
            . $where . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?', $types . 'ii',
            [...$parameters, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE])->fetch_all(MYSQLI_ASSOC);

        $sessions = [];
        $ids = array_column($rows, 'id');
        if ($ids !== []) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $intervals = $this->select('SELECT reservation_id, start_time, end_time FROM reservation_sessions
                WHERE reservation_id IN (' . $placeholders . ') ORDER BY start_time, end_time, id', str_repeat('i', count($ids)), $ids);
            while ($session = $intervals->fetch_assoc()) {
                $sessions[$session['reservation_id']][] = $session['start_time'] . '–' . $session['end_time'];
            }
        }
        foreach ($rows as &$row) {
            $row['sessions'] = $sessions[$row['id']] ?? [];
        }
        unset($row);

        return ['records' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total];
    }

    public function details(int $id): ?array
    {
        return $this->select('SELECT r.id, r.applicant_id, r.room_id, b.name AS room, r.reservation_date, r.purpose,
            r.applicant_name, r.applicant_email, r.applicant_phone_number, r.applicant_department, r.applicant_position,
            r.attendee_count, r.chairperson, r.status, r.rejection_reason, r.cancellation_reason, r.created_at, r.updated_at, r.deleted_at, r.version,
            r.attachment_original_name, r.attachment_size_bytes, r.attachment_media_type, r.attachment_storage_key IS NOT NULL AS has_attachment,
            r.legacy_attachment_path IS NOT NULL AS has_legacy_attachment
            FROM reservations r JOIN rooms b ON b.id = r.room_id WHERE r.id = ?', 'i', [$id])->fetch_assoc();
    }

    public function activities(int $id): array
    {
        return $this->select("SELECT a.action, a.previous_values, a.new_values, a.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.email) AS administrator
            FROM audit_logs a JOIN admin_accounts u ON u.id = a.admin_account_id
            WHERE a.entity_type = 'reservation' AND a.entity_id = ? ORDER BY a.created_at DESC, a.id DESC", 'i', [$id])->fetch_all(MYSQLI_ASSOC);
    }

    public function archivedAttachments(int $id): array
    {
        return $this->select('SELECT id, original_name, media_type, size_bytes, archived_at FROM reservation_attachment_history
            WHERE reservation_id = ? ORDER BY id DESC', 'i', [$id])->fetch_all(MYSQLI_ASSOC);
    }

    public function downloadReference(int $id, ?int $revision): ?array
    {
        if ($revision === null) {
            return $this->select('SELECT attachment_storage_key AS storage_key, attachment_original_name AS original_name
                FROM reservations WHERE id = ? AND attachment_storage_key IS NOT NULL', 'i', [$id])->fetch_assoc();
        }
        return $this->select('SELECT storage_key, original_name FROM reservation_attachment_history
            WHERE reservation_id = ? AND id = ?', 'ii', [$id, $revision])->fetch_assoc();
    }

    private function select(string $sql, string $types, array $parameters): mysqli_result
    {
        $statement = $this->db->prepare($sql);
        if ($types !== '') {
            $statement->bind_param($types, ...$parameters);
        }
        $statement->execute();
        return $statement->get_result();
    }
}
