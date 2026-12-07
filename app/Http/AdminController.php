<?php

declare(strict_types=1);

namespace Reservation\Http;

use mysqli;
use Reservation\Config;
use Reservation\Repositories\AdminRepository;
use Reservation\Services\AdminAccounts;
use Reservation\Services\AdminAuthentication;
use Reservation\Services\AdminException;
use Reservation\Services\LoginRateLimiter;

final class AdminController
{
    private AdminRepository $accounts;
    private AdminAccounts $management;
    private AdminAuthentication $authentication;
    private AdminSession $session;
    private LoginRateLimiter $limiter;
    private int $resetLifetime;

    public function __construct(mysqli $db, Config $config, AdminSession $session)
    {
        $this->accounts = new AdminRepository($db);
        $this->management = new AdminAccounts($db);
        $this->limiter = new LoginRateLimiter($db, $config);
        $this->authentication = new AdminAuthentication($this->accounts, $this->limiter);
        $this->session = $session;
        $this->resetLifetime = $config->integer('PASSWORD_RESET_SECONDS', 1, 3600);
    }

    public function handle(string $method, string $page, array $post, string $remoteAddress): void
    {
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            $this->render('error', null, 'Kaedah permintaan tidak dibenarkan.', 405);
            return;
        }

        $actor = $this->session->current();
        if (!in_array($page, ['login', 'accounts', 'reset', 'logout'], true)) {
            $this->render('error', $actor, 'Halaman tidak ditemui.', 404);
            return;
        }
        if ($page === 'logout' && $method !== 'POST') {
            header('Allow: POST');
            $this->render('error', $actor, 'Kaedah permintaan tidak dibenarkan.', 405);
            return;
        }
        if (in_array($page, ['accounts', 'logout'], true) && $actor === null) {
            $this->redirect('login');
            return;
        }
        if ($method === 'GET') {
            if ($page === 'login' && $actor !== null) {
                $this->redirect('overview');
                return;
            }
            $this->render($page, $actor);
            return;
        }
        if (!$this->session->allows($this->field($post, 'csrf_token'))) {
            $this->render('error', $actor, 'Permintaan tidak sah. Muat semula halaman dan cuba lagi.', 403);
            return;
        }

        try {
            switch ($page) {
                case 'login':
                    $account = $this->authentication->login($this->field($post, 'email'), $this->field($post, 'password'), $remoteAddress);
                    $this->session->signIn((int) $account['id'], (int) $account['session_version']);
                    $this->redirect($this->field($post, 'destination') === 'overview' ? 'overview' : 'accounts');
                    return;
                case 'logout':
                    $this->session->clear();
                    $this->redirect('login');
                    return;
                case 'reset':
                    $this->management->completeReset($this->field($post, 'reset_code'), $this->newPassword($post));
                    $this->session->clear();
                    $this->session->flash('Kata laluan berjaya ditetapkan semula. Sila log masuk.');
                    $this->redirect('login');
                    return;
                case 'accounts':
                    $this->accountAction($actor, $post, $remoteAddress);
                    return;
            }
        } catch (AdminException $error) {
            if ($error->getMessage() === 'unauthorized') {
                $this->session->clear();
                $this->redirect('login');
                return;
            }
            $status = match ($error->getMessage()) {
                'invalid_credentials' => 401,
                'duplicate_email', 'last_active_admin' => 409,
                'rate_limited' => 429,
                default => 400,
            };
            $this->render($page, $actor, $this->message($error), $status, '', array_intersect_key($post, array_flip(['name', 'email', 'action', 'account_id'])));
        }
    }

    private function accountAction(array $actor, array $post, string $remoteAddress): void
    {
        $action = $this->field($post, 'action');
        $target = filter_var($this->field($post, 'account_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $name = $this->field($post, 'name');
        $email = $this->field($post, 'email');
        $current = $this->field($post, 'current_password');

        switch ($action) {
            case 'create':
                $this->management->create($actor, $name, $email, $this->newPassword($post));
                break;
            case 'edit':
                $this->management->edit($actor, $target, $name, $email);
                break;
            case 'activate':
            case 'deactivate':
                $this->management->setActive($actor, $target, $action === 'activate');
                if ($action === 'deactivate' && $target === (int) $actor['id']) {
                    $this->session->clear();
                    $this->session->flash('Akaun anda telah dinyahaktifkan.');
                    $this->redirect('login');
                    return;
                }
                break;
            case 'change_password':
                $password = $this->newPassword($post);
                $this->limiter->consume('id:' . $actor['id'], $remoteAddress);
                $version = $this->management->changePassword($actor, $current, $password);
                $this->session->signIn((int) $actor['id'], $version);
                break;
            case 'issue_reset':
                $this->limiter->consume('id:' . $actor['id'], $remoteAddress);
                $code = $this->management->issueReset($actor, $target, $current, $this->resetLifetime);
                $this->render('reset-issued', $actor, '', 200, $code);
                return;
            default:
                throw new AdminException('invalid_action');
        }

        $this->session->flash('Perubahan berjaya disimpan.');
        $this->redirect('accounts');
    }

    private function newPassword(array $post): string
    {
        $password = $this->field($post, 'new_password');
        if ($password !== $this->field($post, 'confirm_password')) {
            throw new AdminException('password_mismatch');
        }
        return $password;
    }

    private function field(array $post, string $name): string
    {
        $value = $post[$name] ?? '';
        return is_string($value) ? $value : '';
    }

    private function message(AdminException $error): string
    {
        return match ($error->getMessage()) {
            'invalid_credentials' => 'Emel atau kata laluan tidak sah.',
            'invalid_name' => 'Masukkan nama yang sah (1 hingga 255 aksara).',
            'invalid_email' => 'Masukkan alamat emel yang sah.',
            'invalid_password' => 'Kata laluan mesti mempunyai sekurang-kurangnya 12 aksara dan tidak melebihi 72 bait.',
            'password_mismatch' => 'Pengesahan kata laluan tidak sepadan.',
            'invalid_current_password' => 'Kata laluan semasa tidak sah.',
            'duplicate_email' => 'Alamat emel ini telah digunakan.',
            'account_missing' => 'Akaun pentadbir tidak ditemui.',
            'last_active_admin' => 'Sekurang-kurangnya seorang pentadbir mesti kekal aktif dan boleh log masuk.',
            'invalid_reset' => 'Kod penetapan semula tidak sah atau telah tamat tempoh.',
            'reset_unavailable' => 'Penetapan semula hanya tersedia untuk pentadbir aktif yang lain.',
            'rate_limited' => 'Terlalu banyak percubaan. Sila cuba lagi kemudian.',
            default => 'Tindakan tidak sah.',
        };
    }

    private function render(string $page, ?array $actor, string $error = '', int $status = 200, string $code = '', array $input = []): void
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        $token = $this->session->csrfToken();
        $message = $this->session->takeFlash();
        $accounts = $page === 'accounts' ? $this->accounts->listAccounts() : [];
        $resetDuration = $this->resetLifetime % 60 === 0 ? intdiv($this->resetLifetime, 60) . ' minit' : $this->resetLifetime . ' saat';
        $escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $value = fn (string $field): string => $escape($this->field($input, $field));
        $views = dirname(__DIR__, 2) . '/views';
        $template = $views . '/admin/' . $page . '.php';
        require $views . '/layout.php';
    }

    private function redirect(string $page): void
    {
        header('Location: ?page=' . $page, true, 303);
    }
}
