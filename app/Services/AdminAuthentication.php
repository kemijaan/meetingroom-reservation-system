<?php

declare(strict_types=1);

namespace Reservation\Services;

use Reservation\Repositories\AdminRepository;

final class AdminAuthentication
{
    private const DUMMY_HASH = '$2y$10$4Umg0rCJwMswRw/l.SwHvuQV01coP0eWmGzd61QH2RvAOMANUBGC.';

    private AdminRepository $accounts;
    private LoginRateLimiter $limiter;

    public function __construct(AdminRepository $accounts, LoginRateLimiter $limiter)
    {
        $this->accounts = $accounts;
        $this->limiter = $limiter;
    }

    public function login(string $email, string $password, string $remoteAddress): array
    {
        $email = strtolower(trim($email));
        $validEmail = $email !== '' && strlen($email) <= 255 && preg_match('//u', $email);
        $account = $validEmail ? $this->accounts->findByEmail($email) : null;
        $identity = $account === null ? 'email:' . ($validEmail ? $email : '') : 'id:' . $account['id'];
        $this->limiter->consume($identity, $remoteAddress);

        $valid = AdminPasswords::verify($password, $account['password_hash'] ?? self::DUMMY_HASH);
        if (!$valid || $account === null || !(bool) $account['is_active'] || (bool) $account['reset_pending']) {
            throw new AdminException('invalid_credentials');
        }

        $session = $this->accounts->findSession((int) $account['id'], (int) $account['session_version']);
        if ($session === null) {
            throw new AdminException('invalid_credentials');
        }
        return $session;
    }
}
