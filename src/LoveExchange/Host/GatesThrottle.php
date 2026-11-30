<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\LoveExchange\Port\Throttle;
use AfricaGates\Services\RateLimitService;

final class GatesThrottle implements Throttle
{
    public function __construct(private readonly RateLimitService $limits) {}

    public function allow(string $key, string $action, int $max, int $windowSeconds): bool
    {
        return $this->limits->check($key, $action, $max, $windowSeconds);
    }
}
