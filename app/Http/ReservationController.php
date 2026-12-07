<?php

declare(strict_types=1);

namespace Reservation\Http;

use DateTimeImmutable;
use mysqli;
use Reservation\Config;
use Reservation\Repositories\AuditRepository;
use Reservation\Repositories\ReservationHistoryRepository;
use Reservation\Repositories\ReservationRepository;
use Reservation\Services\RequestRateLimiter;
use Reservation\Services\ReservationException;
use Reservation\Services\ReservationService;
use Reservation\Services\ReservationUploads;
use Reservation\Services\ReservationValidator;

final class ReservationController
{
    private ReservationRepository $reservations;
    private ReservationHistoryRepository $history;
    private AuditRepository $audit;
    private ReservationService $service;
    private ReservationUploads $uploads;
    private RequestRateLimiter $rateLimiter;
    private int $uploadLimit;
    private const PUBLIC_SUBMITTED = 'Permohonan diterima dan menunggu pengesahan.';
    private const LOOKUP_WINDOW = 300;
    private const LOOKUP_IP_LIMIT = 15;
    private const FILTERS = ['applicant_name' => '', 'applicant_department' => '', 'purpose' => '', 'room_id' => '',
        'status' => '', 'from' => '', 'to' => '', 'state' => 'active', 'sort' => 'latest'];

    public function __construct(mysqli $db, Config $config)
    {
        $this->reservations = new ReservationRepository($db);
        $this->history = new ReservationHistoryRepository($db);
        $this->audit = new AuditRepository($db);
        $this->service = new ReservationService($db, $config);
        $this->uploads = new ReservationUploads($config);
        $this->rateLimiter = new RequestRateLimiter($db);
        $this->uploadLimit = $config->integer('UPLOAD_MAX_BYTES', 1);
    }

    public function lookupStatus(AdminSession $session, string $method, array $post, string $remoteAddress): void
    {
        $actor = $session->current();
        if ($method === 'GET') {
            $this->render($session, 'status', $actor, []);
            return;
        }
        if ($method !== 'POST') {
            header('Allow: GET, POST');
            $this->render($session, 'status', $actor, [], [], 'Kaedah permintaan tidak dibenarkan.', 405);
            return;
        }
        if (!$session->allows($this->field($post, 'csrf_token'))) {
            $this->render($session, 'status', $actor, [], [], 'Permintaan tidak sah. Muat semula halaman dan cuba lagi.', 403);
            return;
        }
        $bucket = RequestRateLimiter::ipBucket('reservation-status', $remoteAddress);
        if (!$this->rateLimiter->consume(self::LOOKUP_WINDOW, [$bucket => self::LOOKUP_IP_LIMIT])) {
            header('Retry-After: ' . self::LOOKUP_WINDOW);
            $this->render($session, 'status', $actor, [], [], 'Semakan tidak dapat dilakukan sekarang. Sila cuba lagi sebentar.', 429);
            return;
        }

        $key = $this->field($post, 'lookup_key');
        $number = 1;
        if ($key === '') {
            $session->forgetStatusLookup();
            $email = strtolower(trim($this->field($post, 'email')));
        } else {
            $email = $session->statusLookupEmail($key);
            $number = filter_var($this->field($post, 'number'), FILTER_VALIDATE_INT, ['options' => [
                'min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, ReservationRepository::STATUS_LOOKUP_PAGE_SIZE),
            ]]) ?: 1;
        }
        if (strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->render($session, 'status', $actor, ['lookup' => []]);
            return;
        }

        $result = $this->reservations->publicStatuses($email, $number);
        if ($key === '' && $result['more']) {
            $key = $session->rememberStatusLookup($email);
        }
        $this->render($session, 'status', $actor, [
            'lookup' => $result['records'], 'lookupNumber' => $number,
            'lookupMore' => $result['more'], 'lookupKey' => $key,
        ]);
    }

    public function handle(AdminSession $session, string $method, string $page, array $query, array $post, array $files, int $contentLength): void
    {
        $actor = $session->current();
        if (!in_array($page, ['home', 'reserve'], true) && $actor === null) {
            $this->redirect('login');
            return;
        }
        if ($page === 'reservation-attachment') {
            $this->download($session, $method, $actor, $query);
            return;
        }

        $context = [];
        $action = $this->field($post, 'action');
        try {
            if ($page === 'reservation') {
                $context['id'] = $this->id($query['id'] ?? null);
            } elseif ($page === 'reserve' && $method === 'GET') {
                if (isset($query['date'])) {
                    $context['selected_date'] = ReservationValidator::date($query['date']);
                }
                $context['selected_room'] = $this->field($query, 'room');
            } elseif (in_array($page, ['admin-reservations', 'applications'], true)) {
                $context = $this->historyContext($query, $page === 'applications');
                if ($page === 'admin-reservations' && $method === 'GET' && ($query['create'] ?? null) === '1') {
                    $context['create'] = true;
                    $context['selected_date'] = isset($query['date']) ? ReservationValidator::date($query['date']) : '';
                    $context['selected_room'] = $this->field($query, 'room');
                }
            } elseif ($page === 'activity-log' && isset($query['before'])) {
                $context['before'] = ReservationValidator::integer($query['before'], 1, PHP_INT_MAX, 'history_filter');
            }
            if ($method === 'GET') {
                $this->render($session, $page, $actor, $context);
                return;
            }
            $canPost = in_array($page, ['reserve', 'applications', 'admin-reservations', 'reservation'], true);
            if ($method !== 'POST' || !$canPost) {
                header($canPost ? 'Allow: GET, POST' : 'Allow: GET');
                $this->render($session, $page, $actor, $context, [], 'Kaedah permintaan tidak dibenarkan.', 405);
                return;
            }
            if ($post === [] && $files === [] && $contentLength > 0) {
                $this->render($session, $page, $actor, $context, [], 'Borang tidak dapat diterima. Semak saiz lampiran dan cuba lagi.', 413);
                return;
            }
            if (!$session->allows($this->field($post, 'csrf_token'))) {
                $this->render($session, $page, $actor, $context, [], 'Permintaan tidak sah. Muat semula halaman dan cuba lagi.', 403);
                return;
            }

            $sessionControl = $this->field($post, 'session_control');
            if ($sessionControl !== '' && (($action === 'create' && in_array($page, ['reserve', 'admin-reservations'], true))
                || ($action === 'edit' && $page === 'reservation'))) {
                $rows = is_array($post['sessions'] ?? null) ? array_values($post['sessions']) : [];
                if ($sessionControl === 'add') {
                    $rows[] = [];
                } elseif (count($rows) > 1 && preg_match('/^remove:([0-9]+)$/D', $sessionControl, $match)) {
                    unset($rows[(int) $match[1]]);
                }
                $post['sessions'] = $rows;
                $this->render($session, $page, $actor, $context, $post);
                return;
            }

            $file = $files['attachment'] ?? null;
            if ($page === 'reservation' || (in_array($page, ['admin-reservations', 'applications'], true) && $action === 'approve')) {
                $id = $context['id'] ?? $this->id($post['reservation_id'] ?? null);
                $version = ReservationValidator::integer($post['version'] ?? null, 1, 4294967295, 'reservation_stale');
                if ($action === 'edit') {
                    $this->service->edit($actor, $id, $version, $post, $file, $this->field($post, 'remove_attachment') === '1');
                } else {
                    $this->service->changeState($actor, $id, $version, $action, $post['reason'] ?? null);
                }
                $session->flash($action === 'approve' ? 'Tempahan telah diluluskan.' : 'Perubahan tempahan disimpan.');
            } else {
                if ($action !== 'create' || $page === 'applications') {
                    throw new ReservationException('invalid_action');
                }
                $key = $this->field($post, 'submission_key');
                if ($page === 'admin-reservations') {
                    $this->service->createByAdministrator($actor, $post, $key, $file);
                    $session->flash('Tempahan diluluskan dan disimpan.');
                } else {
                    $this->service->submit($post, $key, $file);
                    $session->flash(self::PUBLIC_SUBMITTED);
                }
            }
            $this->redirect($page, $context['id'] ?? null);
        } catch (ReservationException $error) {
            $reason = $error->getMessage();
            if ($reason === 'unauthorized') {
                $session->clear();
                $this->redirect('login');
                return;
            }
            $status = match ($reason) {
                'room_conflict', 'reservation_stale', 'reservation_state', 'submission_changed' => 409,
                'reservation_missing' => 404,
                'attachment_size' => 413,
                'attachment_storage' => 503,
                default => 422,
            };
            if ($reason === 'submission_changed') {
                unset($post['submission_key']);
            }
            $input = in_array($action, ['create', 'edit'], true) && $reason !== 'reservation_stale' ? $post : [];
            $this->render($session, $page, $actor, $context, $input, $this->message($reason), $status, $reason);
        }
    }

    private function download(AdminSession $session, string $method, array $actor, array $query): void
    {
        if ($method !== 'GET') {
            header('Allow: GET');
            $this->render($session, 'error', $actor, [], [], 'Kaedah permintaan tidak dibenarkan.', 405);
            return;
        }
        try {
            $id = $this->id($query['id'] ?? null);
            $revision = array_key_exists('revision', $query)
                ? ReservationValidator::integer($query['revision'], 1, PHP_INT_MAX, 'attachment_missing') : null;
            $attachment = $this->history->downloadReference($id, $revision);
            [$stream, $size] = $this->uploads->openDownload($attachment['storage_key'] ?? null);
            $name = basename(str_replace('\\', '/', $attachment['original_name'] ?? 'lampiran'));
            $name = preg_match('/^[^\p{Cc}]{1,255}$/uD', $name) && !in_array($name, ['.', '..'], true) ? $name : 'lampiran';
            $ascii = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name);
            session_write_close();
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
            header('Content-Length: ' . $size);
            fpassthru($stream);
            fclose($stream);
        } catch (ReservationException $error) {
            $this->render($session, 'error', $actor, [], [], $this->message($error->getMessage()), 404);
        }
    }

    public function calendar(string $method, array $query): void
    {
        header('Content-Type: application/json; charset=utf-8');
        if ($method !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            echo json_encode(['ralat' => 'Kaedah permintaan tidak dibenarkan.'], JSON_THROW_ON_ERROR);
            return;
        }
        try {
            $from = ReservationValidator::date($query['from'] ?? date('Y-m-01'));
            $to = ReservationValidator::date($query['to'] ?? date('Y-m-t'));
            if ($from > $to) {
                throw new ReservationException('reservation_date');
            }
            if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days >= 93) {
                http_response_code(422);
                echo json_encode(['ralat' => 'Sila pilih julat jadual sehingga 93 hari.'], JSON_THROW_ON_ERROR);
                return;
            }
            $intervals = $this->reservations->publicCalendar($from, $to);
            if (count($intervals) > ReservationRepository::CALENDAR_MAX_INTERVALS) {
                http_response_code(422);
                echo json_encode(['ralat' => 'Terlalu banyak sesi dalam julat ini. Sila pilih julat yang lebih pendek.'], JSON_THROW_ON_ERROR);
                return;
            }
            echo json_encode($intervals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } catch (ReservationException $error) {
            http_response_code(422);
            echo json_encode(['ralat' => 'Julat tarikh jadual tidak sah.'], JSON_THROW_ON_ERROR);
        }
    }

    private function historyContext(array $query, bool $applications): array
    {
        $filters = self::FILTERS;
        foreach ($filters as $key => $default) {
            $value = $query[$key] ?? $default;
            if (!is_string($value) || !preg_match('/^.{0,500}$/usD', $value)) {
                throw new ReservationException('history_filter');
            }
            $filters[$key] = trim($value);
        }
        if (!in_array($filters['state'], ['active', 'deleted', 'all'], true)
            || !in_array($filters['sort'], ['latest', 'earliest'], true)
            || !in_array($filters['status'], ['', 'pending', 'approved', 'rejected', 'cancelled'], true)) {
            throw new ReservationException('history_filter');
        }
        if ($filters['room_id'] !== '') {
            ReservationValidator::integer($filters['room_id'], 1, 2147483647, 'history_filter');
        }
        foreach (['from', 'to'] as $bound) {
            if ($filters[$bound] !== '') {
                ReservationValidator::date($filters[$bound]);
            }
        }
        if ($filters['to'] !== '' && $filters['from'] > $filters['to']) {
            throw new ReservationException('history_filter');
        }
        if ($applications) {
            $filters = ['status' => 'pending', 'state' => 'active'] + $filters;
        }
        return ['filters' => $filters, 'number' => ReservationValidator::integer($query['number'] ?? '1', 1, 2147483647, 'history_filter')];
    }

    private function render(AdminSession $session, string $page, ?array $actor, array $context, array $input = [], string $error = '', int $status = 200, string $errorCode = ''): void
    {
        $views = dirname(__DIR__, 2) . '/views';
        $template = $views . '/reservations/' . $page . '.php';
        $record = $page === 'reservation' && isset($context['id']) ? $this->history->details($context['id']) : null;
        if ($page === 'error' || ($page === 'reservation' && $record === null)) {
            $template = $views . '/admin/error.php';
            if ($page === 'reservation') {
                $status = 404;
                $error = $this->message('reservation_missing');
            }
        }
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $token = $session->csrfToken();
        $message = $session->takeFlash();
        $submitted = $error === '' && $message === self::PUBLIC_SUBMITTED;
        $statusLabels = ['pending' => 'Menunggu pengesahan', 'approved' => 'Diluluskan', 'rejected' => 'Ditolak', 'cancelled' => 'Dibatalkan'];
        $rooms = in_array($page, ['home', 'reserve', 'admin-calendar', 'applications', 'admin-reservations', 'reservation'], true) ? $this->reservations->rooms() : [];
        $today = date('Y-m-d');
        $uploadLimit = $this->uploadLimit;
        if (($page === 'reserve' || isset($context['create'])) && $input === []) {
            $input = ['room_id' => $context['selected_room'] ?? '', 'reservation_date' => $context['selected_date'] ?? ''];
        }
        if (in_array($page, ['admin-reservations', 'applications'], true)) {
            $defaults = $page === 'applications' ? ['status' => 'pending'] + self::FILTERS : self::FILTERS;
            $filters = $context['filters'] ?? $defaults;
            $listing = $this->history->search($filters, $context['number'] ?? 1);
            $template = $views . '/reservations/admin-reservations.php';
        } elseif ($page === 'overview') {
            $pending = $this->history->search(['status' => 'pending', 'sort' => 'earliest'] + self::FILTERS, 1);
            $upcoming = $this->history->search(['status' => 'approved', 'from' => $today, 'sort' => 'earliest'] + self::FILTERS, 1);
        } elseif ($page === 'activity-log') {
            $log = $this->audit->recent($context['before'] ?? null);
        }
        if ($record !== null) {
            $id = (int) $record['id'];
            $sessions = $this->reservations->sessions($id);
            $activities = $this->history->activities($id);
            $archived = $this->history->archivedAttachments($id);
            $issues = [];
            foreach (['schedule', 'normalize'] as $validate) {
                try {
                    ReservationValidator::$validate($record + ['sessions' => $sessions]);
                } catch (ReservationException $issue) {
                    $issues[$issue->getMessage()] = $this->message($issue->getMessage());
                }
            }
            if ($input === []) {
                $input = $record + ['sessions' => $sessions];
            }
        }
        $key = $this->field($input, 'submission_key');
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            $key = bin2hex(random_bytes(32));
        }
        $escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $value = static fn (string $field): string => $escape(is_scalar($input[$field] ?? null) ? $input[$field] : '');
        require $views . '/layout.php';
    }

    private function message(string $reason): string
    {
        return match ($reason) {
            'room_id' => 'Pilih bilik mesyuarat yang wujud.',
            'applicant_name' => 'Masukkan nama pemohon (sehingga 255 aksara).',
            'applicant_email' => 'Masukkan alamat emel pemohon yang sah.',
            'applicant_phone_number' => 'Nombor telefon pemohon mesti mengandungi tidak lebih daripada 50 aksara.',
            'applicant_department', 'applicant_position', 'chairperson' => 'Jabatan, jawatan dan nama pengerusi terhad kepada 255 aksara setiap satu.',
            'attendee_count' => 'Masukkan bilangan peserta yang sah.',
            'purpose' => 'Masukkan tujuan mesyuarat (sehingga 500 aksara).',
            'reservation_date' => 'Masukkan tarikh tempahan yang sah.',
            'past_date' => 'Permohonan awam tidak boleh dibuat untuk tarikh yang telah berlalu.',
            'sessions', 'session_time' => 'Pilih masa mula dan masa tamat untuk setiap sesi.',
            'session_interval' => 'Masa tamat mesti selepas masa mula pada tarikh yang sama.',
            'session_overlap' => 'Sesi dalam tempahan yang sama tidak boleh bertindih.',
            'room_conflict' => 'Bilik telah ditempah untuk sekurang-kurangnya satu sesi yang dipilih.',
            'reservation_missing' => 'Tempahan tidak ditemui.',
            'reservation_stale' => 'Tempahan telah berubah. Semak senarai tempahan sebelum mencuba lagi.',
            'reservation_state' => 'Tindakan tidak dibenarkan untuk status tempahan ini.',
            'reason' => 'Sebab mesti mengandungi tidak lebih daripada 1000 aksara.',
            'history_filter' => 'Semak pilihan carian, julat tarikh dan halaman.',
            'attachment_action' => 'Pilih sama ada untuk menggantikan atau membuang lampiran.',
            'attachment_missing' => 'Lampiran tidak ditemui atau tidak tersedia.',
            'submission_key' => 'Muat semula borang sebelum menghantar permohonan.',
            'submission_changed' => 'Borang ini telah dihantar dengan butiran lain. Semak dan hantar sebagai permohonan berasingan jika perlu.',
            'attachment_invalid' => 'Lampiran tidak dapat dimuat naik. Pilih fail dan cuba lagi.',
            'attachment_type' => 'Lampiran mesti fail PDF, DOC atau DOCX yang sah.',
            'attachment_size' => 'Saiz lampiran melebihi had atau fail kosong.',
            'attachment_storage' => 'Lampiran tidak dapat disimpan. Sila cuba lagi kemudian.',
            default => 'Permintaan tidak sah.',
        };
    }

    private function field(array $input, string $name): string
    {
        $value = $input[$name] ?? '';
        return is_string($value) ? $value : '';
    }

    private function id($value): int
    {
        return ReservationValidator::integer($value, 1, 2147483647, 'reservation_missing');
    }

    private function redirect(string $page, ?int $id = null): void
    {
        header('Location: ?page=' . $page . ($id === null ? '' : '&id=' . $id), true, 303);
    }
}
