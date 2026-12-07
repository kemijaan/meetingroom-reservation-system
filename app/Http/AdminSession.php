<?php

declare(strict_types=1);

namespace Reservation\Http;

use Reservation\Config;
use Reservation\PrivateStorage;
use Reservation\Repositories\AdminRepository;
use RuntimeException;

final class AdminSession
{
    private AdminRepository $accounts;
    private int $idleLimit;
    private int $absoluteLimit;

    public function __construct(Config $config, AdminRepository $accounts)
    {
        $this->accounts = $accounts;
        $this->idleLimit = $config->integer('SESSION_IDLE_SECONDS', 1);
        $this->absoluteLimit = $config->integer('SESSION_ABSOLUTE_SECONDS', 1);
        $directory = PrivateStorage::directory($config->get('APP_STORAGE_PATH'), 'sessions', true);
        if ($directory === null) {
            throw new RuntimeException('Cannot create private session directory');
        }

        ini_set('session.gc_maxlifetime', (string) $this->absoluteLimit);
        session_save_path($directory);
        session_name('reservation_admin');
        session_cache_limiter('');
        session_start();
    }

    public function current(): ?array
    {
        $session = $_SESSION['administrator'] ?? null;
        if ($session === null) {
            return null;
        }

        $now = time();
        if ($now - $session['seen_at'] >= $this->idleLimit || $now - $session['started_at'] >= $this->absoluteLimit) {
            $this->clear();
            return null;
        }

        $account = $this->accounts->findSession($session['id'], $session['version']);
        if ($account === null) {
            $this->clear();
            return null;
        }

        $_SESSION['administrator']['seen_at'] = $now;
        return $account;
    }

    public function signIn(int $id, int $version): void
    {
        $this->clear();
        $now = time();
        $_SESSION['administrator'] = ['id' => $id, 'version' => $version, 'started_at' => $now, 'seen_at' => $now];
    }

    public function clear(): void
    {
        $_SESSION = [];
        if (!session_regenerate_id(true)) {
            throw new RuntimeException('Cannot rotate administrator session');
        }
    }

    public function csrfToken(): string
    {
        return $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    }

    public function allows(string $token): bool
    {
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }

    public function rememberStatusLookup(string $email): string
    {
        $key = bin2hex(random_bytes(16));
        $_SESSION['status_lookup'] = ['key' => $key, 'email' => $email];
        return $key;
    }

    public function statusLookupEmail(string $key): string
    {
        $lookup = $_SESSION['status_lookup'] ?? null;
        return $lookup !== null && hash_equals($lookup['key'], $key) ? $lookup['email'] : '';
    }

    public function forgetStatusLookup(): void
    {
        unset($_SESSION['status_lookup']);
    }

    public function flash(string $message): void
    {
        $_SESSION['flash'] = $message;
    }

    public function takeFlash(): string
    {
        $message = $_SESSION['flash'] ?? '';
        unset($_SESSION['flash']);
        return $message;
    }
}
