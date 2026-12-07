<?php

declare(strict_types=1);

namespace Reservation\Services;

final class ReservationValidator
{
    public static function normalize(array $input): array
    {
        $email = self::text($input, 'applicant_email', 255, true);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ReservationException('applicant_email');
        }
        $count = $input['attendee_count'] ?? null;
        $schedule = self::schedule($input);

        return [
            'room_id' => $schedule['room_id'],
            'reservation_date' => $schedule['reservation_date'],
            'applicant_name' => self::text($input, 'applicant_name', 255, true),
            'applicant_email' => $email,
            'applicant_phone_number' => self::text($input, 'applicant_phone_number', 50),
            'applicant_department' => self::text($input, 'applicant_department', 255),
            'applicant_position' => self::text($input, 'applicant_position', 255),
            'purpose' => self::text($input, 'purpose', 500, true),
            'attendee_count' => $count === null || $count === '' ? null : self::integer($count, 0, 2147483647, 'attendee_count'),
            'chairperson' => self::text($input, 'chairperson', 255),
            'sessions' => $schedule['sessions'],
        ];
    }

    public static function date($value): string
    {
        if (!is_string($value) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new ReservationException('reservation_date');
        }
        return $value;
    }

    public static function schedule(array $input): array
    {
        return [
            'room_id' => self::integer($input['room_id'] ?? null, 1, 2147483647, 'room_id'),
            'reservation_date' => self::date($input['reservation_date'] ?? null),
            'sessions' => self::sessions($input['sessions'] ?? null),
        ];
    }

    public static function reason($value): ?string
    {
        return self::text(['reason' => $value], 'reason', 1000);
    }

    public static function integer($value, int $min, int $max, string $field): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]*)$/D', (string) $value)) {
            throw new ReservationException($field);
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($number === false) {
            throw new ReservationException($field);
        }
        return $number;
    }

    private static function text(array $input, string $field, int $max, bool $required = false): ?string
    {
        $value = $input[$field] ?? '';
        if (!is_string($value) || str_contains($value, "\0")) {
            throw new ReservationException($field);
        }
        $value = trim($value);
        if ((!$required && $value === '') || preg_match('/^.{1,' . $max . '}$/usD', $value)) {
            return $value === '' ? null : $value;
        }
        throw new ReservationException($field);
    }

    private static function sessions($value): array
    {
        if (is_string($value)) {
            $lines = preg_split('/\r\n|\n|\r/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
            $value = [];
            foreach ($lines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $times = explode('-', $line);
                if (count($times) !== 2) {
                    throw new ReservationException('sessions');
                }
                $value[] = ['start_time' => trim($times[0]), 'end_time' => trim($times[1])];
            }
        }
        if (!is_array($value) || $value === []) {
            throw new ReservationException('sessions');
        }

        $sessions = [];
        foreach ($value as $session) {
            if (!is_array($session)) {
                throw new ReservationException('sessions');
            }
            $start = self::time($session['start_time'] ?? null);
            $end = self::time($session['end_time'] ?? null);
            if ($start >= $end) {
                throw new ReservationException('session_interval');
            }
            $sessions[] = ['start_time' => $start, 'end_time' => $end];
        }
        usort($sessions, static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time']);
        $previousEnd = '';
        foreach ($sessions as $session) {
            if ($session['start_time'] < $previousEnd) {
                throw new ReservationException('session_overlap');
            }
            $previousEnd = $session['end_time'];
        }
        return $sessions;
    }

    private static function time($value): string
    {
        if (!is_string($value) || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?$/D', $value)) {
            throw new ReservationException('session_time');
        }
        return strlen($value) === 5 ? $value . ':00' : $value;
    }
}
