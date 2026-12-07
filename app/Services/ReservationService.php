<?php

declare(strict_types=1);

namespace Reservation\Services;

use mysqli;
use mysqli_sql_exception;
use Reservation\Config;
use Reservation\Repositories\AdminRepository;
use Reservation\Repositories\AuditRepository;
use Reservation\Repositories\ReservationRepository;
use Throwable;

final class ReservationService
{
    private mysqli $db;
    private ReservationRepository $reservations;
    private AdminRepository $administrators;
    private AuditRepository $audit;
    private ReservationUploads $uploads;

    public function __construct(mysqli $db, Config $config)
    {
        $this->db = $db;
        $this->reservations = new ReservationRepository($db);
        $this->administrators = new AdminRepository($db);
        $this->audit = new AuditRepository($db);
        $this->uploads = new ReservationUploads($config);
    }

    public function submit(array $input, string $requestKey, ?array $file = null): array
    {
        return $this->create(null, $input, $requestKey, $file);
    }

    public function createByAdministrator(array $actor, array $input, string $requestKey, ?array $file = null): array
    {
        return $this->create($actor, $input, $requestKey, $file);
    }

    public function approve(array $actor, int $id, int $expectedVersion): void
    {
        $this->changeState($actor, $id, $expectedVersion, 'approve');
    }

    public function changeState(array $actor, int $id, int $version, string $action, $reason = null): void
    {
        $reason = in_array($action, ['reject', 'cancel'], true) ? ReservationValidator::reason($reason) : null;
        $this->transaction(function () use ($actor, $id, $version, $action, $reason): void {
            $record = $this->lockManagedReservation($actor, $id, $version);
            $status = $record['status'];
            if (($action === 'restore') !== ($record['deleted_at'] !== null)) {
                throw new ReservationException('reservation_state');
            }
            [$next, $event] = match ($action) {
                'approve' => $status === 'pending' ? ['approved', 'reservation_approved'] : [null, null],
                'reject' => $status === 'pending' ? ['rejected', 'reservation_rejected'] : [null, null],
                'cancel' => in_array($status, ['pending', 'approved'], true) ? ['cancelled', 'reservation_cancelled'] : [null, null],
                'reopen' => in_array($status, ['rejected', 'cancelled'], true) ? ['pending', 'reservation_reopened'] : [null, null],
                'delete' => [$status, 'reservation_deleted'],
                'restore' => [$status, 'reservation_restored'],
                default => [null, null],
            };
            if ($next === null) {
                throw new ReservationException('reservation_state');
            }

            $draft = null;
            if ($action === 'approve' || ($action === 'restore' && $status === 'approved')) {
                $record['sessions'] = $this->reservations->sessions($id);
                $draft = $action === 'approve' ? ReservationValidator::normalize($record) : ReservationValidator::schedule($record);
                $this->requireAvailable($draft, $id);
            }
            $rejection = $action === 'reject' ? $reason : $record['rejection_reason'];
            $cancellation = $action === 'cancel' ? $reason : $record['cancellation_reason'];
            $deletedAt = $action === 'delete' ? $this->db->query('SELECT UTC_TIMESTAMP()')->fetch_row()[0] : null;
            if (!$this->reservations->updateState($id, $version, $next, $rejection, $cancellation, $deletedAt)) {
                throw new ReservationException('reservation_stale');
            }
            if ($action === 'approve') {
                $this->audit->recordReservationApproval((int) $actor['id'], $id, $draft['room_id'], $draft['reservation_date'], $draft['sessions'], $version);
                return;
            }

            $before = ['status' => $status, 'version' => $version, 'deleted_at' => $record['deleted_at']];
            $after = ['status' => $next, 'version' => $version + 1, 'deleted_at' => $deletedAt];
            if ($action === 'reject' || $action === 'cancel') {
                $field = $action === 'reject' ? 'rejection_reason' : 'cancellation_reason';
                $before[$field] = $record[$field];
                $after[$field] = $reason;
            }
            $this->audit->recordReservationChange((int) $actor['id'], $id, $event, $before, $after);
        });
    }

    public function edit(array $actor, int $id, int $version, array $input, ?array $file = null, bool $removeAttachment = false): void
    {
        if ($removeAttachment && $file !== null && ($file['error'] ?? null) !== UPLOAD_ERR_NO_FILE) {
            throw new ReservationException('attachment_action');
        }
        $draft = ReservationValidator::normalize($input);
        $upload = $this->uploads->stage($file);
        $commitAttempted = false;
        $keepUpload = false;
        try {
            $this->transaction(function () use ($actor, $id, $version, $draft, $upload, $removeAttachment): void {
                $record = $this->lockManagedReservation($actor, $id, $version, $draft['room_id']);
                $existingSessions = $this->reservations->sessions($id);
                $oldIntervals = array_map(static fn (array $row): array =>
                    ['start_time' => $row['start_time'], 'end_time' => $row['end_time']], $existingSessions);
                [$draft, $before, $after] = $this->contentChanges($record, $draft);
                $sessionsChanged = $oldIntervals !== $draft['sessions'];
                if ($sessionsChanged || isset($after['room_id']) || isset($after['reservation_date'])) {
                    $this->requireAvailable($draft, $id);
                }

                $oldFile = $record['attachment_storage_key'] === null ? null : [
                    'key' => $record['attachment_storage_key'], 'name' => $record['attachment_original_name'],
                    'type' => $record['attachment_media_type'], 'size' => $record['attachment_size_bytes'],
                ];
                $attachmentChanged = $upload !== null || ($removeAttachment && $oldFile !== null);
                if ($after === [] && !$sessionsChanged && !$attachmentChanged) {
                    return;
                }
                $currentFile = $attachmentChanged ? $upload : $oldFile;
                if ($attachmentChanged && $oldFile !== null) {
                    $this->reservations->archiveAttachment($id, $oldFile);
                }
                if (!$this->reservations->edit($id, $version, $draft, $currentFile)) {
                    throw new ReservationException('reservation_stale');
                }
                if ($sessionsChanged) {
                    $this->reservations->replaceSessions($id, $existingSessions, $draft['sessions']);
                    $before['sessions'] = $oldIntervals;
                    $after['sessions'] = $draft['sessions'];
                }
                if ($after !== []) {
                    $this->audit->recordReservationChange((int) $actor['id'], $id, 'reservation_updated',
                        $before + ['version' => $version], $after + ['version' => $version + 1]);
                }
                if ($attachmentChanged) {
                    $this->audit->recordReservationChange((int) $actor['id'], $id,
                        $upload === null ? 'reservation_attachment_removed' : 'reservation_attachment_replaced',
                        ['attachment' => $this->attachmentAudit($oldFile), 'version' => $version],
                        ['attachment' => $this->attachmentAudit($currentFile), 'version' => $version + 1]);
                }
            }, $commitAttempted);
            $keepUpload = true;
        } finally {
            if ($upload !== null && !$keepUpload && !$commitAttempted) {
                $this->uploads->discard($upload);
            }
        }
    }

    private function contentChanges(array $record, array $draft): array
    {
        $before = [];
        $after = [];
        foreach (array_diff_key($draft, ['sessions' => true]) as $field => $value) {
            $old = $record[$field];
            if (in_array($field, ['room_id', 'attendee_count'], true)) {
                $comparable = $old === null ? null : (int) $old;
            } else {
                $comparable = $old === null ? '' : str_replace("\r\n", "\n", trim($old));
                $value = $value === null ? '' : str_replace("\r\n", "\n", $value);
            }
            if ($comparable === $value) {
                if (!in_array($field, ['room_id', 'attendee_count'], true)) {
                    $draft[$field] = $old;
                }
            } else {
                $contact = in_array($field, ['applicant_email', 'applicant_phone_number'], true);
                $before[$field] = $contact ? ($old !== null && trim($old) !== '') : $old;
                $after[$field] = $contact ? $draft[$field] !== null : $draft[$field];
            }
        }
        return [$draft, $before, $after];
    }

    private function attachmentAudit(?array $file): ?array
    {
        return $file === null ? null : ['name' => $file['name'], 'type' => $file['type'], 'size' => $file['size']];
    }

    private function lockManagedReservation(array $actor, int $id, int $version, ?int $destination = null): array
    {
        $this->requireAdministrator($actor);
        $room = $this->reservations->roomForReservation($id);
        if ($room === null) {
            throw new ReservationException('reservation_missing');
        }
        $rooms = array_unique([$room, $destination ?? $room]);
        sort($rooms, SORT_NUMERIC);
        foreach ($rooms as $roomId) {
            $this->requireRoom($roomId);
        }
        $record = $this->reservations->lockReservation($id);
        if ($record === null) {
            throw new ReservationException('reservation_missing');
        }
        if ((int) $record['room_id'] !== $room || (int) $record['version'] !== $version) {
            throw new ReservationException('reservation_stale');
        }
        return $record;
    }

    private function create(?array $actor, array $input, string $requestKey, ?array $file): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $requestKey)) {
            throw new ReservationException('submission_key');
        }
        $draft = ReservationValidator::normalize($input);
        $scope = $actor === null ? 'public' : 'administrator:' . $actor['id'];
        $key = hash('sha256', $scope . ':' . $requestKey, true);
        $upload = $this->uploads->stage($file);
        $commitAttempted = false;
        $keepUpload = false;

        try {
            $attachment = $upload === null ? null : array_diff_key($upload, ['key' => true]);
            $payload = hash('sha256', json_encode([$draft, $attachment], JSON_THROW_ON_ERROR), true);
            $result = $this->transaction(function () use ($actor, $draft, $upload, $key, $payload): array {
                if ($actor !== null) {
                    $this->requireAdministrator($actor);
                }
                $this->requireRoom($draft['room_id']);
                $existing = $this->reservations->findSubmission($key);
                if ($existing !== null) {
                    if ($existing['submission_payload_hash'] === null || !hash_equals($existing['submission_payload_hash'], $payload)) {
                        throw new ReservationException('submission_changed');
                    }
                    return ['id' => (int) $existing['id'], 'replayed' => true];
                }
                if ($actor === null && $draft['reservation_date'] < date('Y-m-d')) {
                    throw new ReservationException('past_date');
                }
                $this->requireAvailable($draft);

                $applicant = $this->reservations->associateApplicant($draft);
                $id = $this->reservations->create($applicant, $draft, $actor === null ? 'pending' : 'approved', $upload, $key, $payload);
                if ($actor !== null) {
                    $this->audit->recordReservationApproval((int) $actor['id'], $id, $draft['room_id'], $draft['reservation_date'], $draft['sessions'], null);
                }
                return ['id' => $id, 'replayed' => false];
            }, $commitAttempted, true);
            $keepUpload = !$result['replayed'];
            $commitAttempted = false;
            return $result;
        } finally {
            if ($upload !== null && !$keepUpload && !$commitAttempted) {
                $this->uploads->discard($upload);
            }
        }
    }

    private function requireAdministrator(array $actor): void
    {
        if ($this->administrators->findSession((int) $actor['id'], (int) $actor['session_version'], true) === null) {
            throw new ReservationException('unauthorized');
        }
    }

    private function requireRoom(int $room): void
    {
        if (!$this->reservations->lockRoom($room)) {
            throw new ReservationException('room_id');
        }
    }

    private function requireAvailable(array $draft, int $exclude = 0): void
    {
        $occupied = $this->reservations->approvedSessions($draft['room_id'], $draft['reservation_date'], $exclude);
        foreach ($draft['sessions'] as $requested) {
            foreach ($occupied as $existing) {
                if ($requested['start_time'] < $existing['end_time'] && $existing['start_time'] < $requested['end_time']) {
                    throw new ReservationException('room_conflict');
                }
            }
        }
    }

    private function transaction(callable $operation, bool &$commitAttempted = false, bool $retryDuplicate = false): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $this->db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->begin_transaction();
            try {
                $result = $operation();
                $commitAttempted = true;
                $this->db->commit();
                return $result;
            } catch (Throwable $error) {
                if ($commitAttempted) {
                    throw $error;
                }
                $this->db->rollback();
                $code = $error instanceof mysqli_sql_exception ? $error->getCode() : null;
                if ($attempt >= 3 || (!in_array($code, [1205, 1213], true) && !($retryDuplicate && $code === 1062))) {
                    throw $error;
                }
                usleep(random_int(10000, 50000) * $attempt);
            }
        }
    }
}
