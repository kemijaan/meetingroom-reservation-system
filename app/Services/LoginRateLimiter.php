<?php

declare(strict_types=1);

namespace Reservation\Services;

use mysqli;
use Reservation\Config;

final class LoginRateLimiter
{
    private RequestRateLimiter $limits;
    private int $window;
    private int $accountLimit;
    private int $ipLimit;

    public function __construct(mysqli $db, Config $config)
    {
        $this->limits = new RequestRateLimiter($db);
        $this->window = $config->integer('LOGIN_WINDOW_SECONDS', 1, 86400);
        $this->accountLimit = $config->integer('LOGIN_ACCOUNT_ATTEMPTS', 1, 1000);
        $this->ipLimit = $config->integer('LOGIN_IP_ATTEMPTS', 1, 10000);
    }

    public function consume(string $identity, string $remoteAddress): void
    {
        if (!$this->limits->consume($this->window, [
            'admin-login:identity:' . $identity => $this->accountLimit,
            RequestRateLimiter::ipBucket('admin-login', $remoteAddress) => $this->ipLimit,
        ])) {
            throw new AdminException('rate_limited');
        }
    }
}
