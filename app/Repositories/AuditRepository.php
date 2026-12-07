<?php

declare(strict_types=1);

namespace Reservation\Repositories;

use mysqli;

final class AuditRepository
{
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function recent(?int $before): array
    {
        $statement = $this->db->prepare("SELECT a.id, a.action, a.entity_type, a.entity_id, a.created_at,
            COALESCE(NULLIF(u.display_name, ''), u.email) AS administrator
            FROM audit_logs a JOIN admin_accounts u ON u.id = a.admin_account_id
            WHERE a.id < ? ORDER BY a.id DESC LIMIT 26");
        $cursor = $before ?? PHP_INT_MAX;
        $statement->bind_param('i', $cursor);
        $statement->execute();
        $events = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
        $next = null;
        if (count($events) === 26) {
            array_pop($events);
            $next = $events[24]['id'];
        }
        return ['events' => $events, 'next' => $next];
    }

    public function recordAdminChange(int $actor, string $action, int $target, ?array $before = null, ?array $after = null): void
    {
        $allowed = array_flip(['display_name', 'email', 'is_active', 'source']);
        $this->insert($actor, $action, 'admin_account', $target,
            $before === null ? null : array_intersect_key($before, $allowed),
            $after === null ? null : array_intersect_key($after, $allowed));
    }

    public function recordReservationApproval(int $actor, int $id, int $roomId, string $date, array $sessions, ?int $previousVersion): void
    {
        $creation = $previousVersion === null;
        $this->insert($actor, $creation ? 'reservation_created' : 'reservation_approved', 'reservation', $id,
            $creation ? null : ['status' => 'pending', 'version' => $previousVersion],
            ['status' => 'approved', 'version' => ($previousVersion ?? 0) + 1, 'room_id' => $roomId,
                'reservation_date' => $date, 'sessions' => $sessions]);
    }

    public function recordReservationChange(int $actor, int $id, string $action, array $before, array $after): void
    {
        $fields = array_flip(['status', 'version', 'deleted_at', 'rejection_reason', 'cancellation_reason', 'room_id',
            'reservation_date', 'sessions', 'purpose', 'attendee_count', 'chairperson', 'applicant_name', 'applicant_email',
            'applicant_phone_number', 'applicant_department', 'applicant_position', 'attachment']);
        $filter = static function (array $values) use ($fields): array {
            $values = array_intersect_key($values, $fields);
            foreach (['applicant_email', 'applicant_phone_number'] as $contact) {
                if (array_key_exists($contact, $values)) {
                    $values[$contact] = (bool) $values[$contact];
                }
            }
            if (isset($values['attachment'])) {
                $values['attachment'] = array_intersect_key($values['attachment'], ['name' => true, 'type' => true, 'size' => true]);
            }
            return $values;
        };
        $this->insert($actor, $action, 'reservation', $id, $filter($before), $filter($after));
    }

    private function insert(int $actor, string $action, string $entity, int $target, ?array $before, ?array $after): void
    {
        $previous = $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR);
        $updated = $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR);
        $statement = $this->db->prepare('INSERT INTO audit_logs (admin_account_id, action, entity_type, entity_id, previous_values, new_values)
            VALUES (?, ?, ?, ?, ?, ?)');
        $statement->bind_param('ississ', $actor, $action, $entity, $target, $previous, $updated);
        $statement->execute();
    }
}
