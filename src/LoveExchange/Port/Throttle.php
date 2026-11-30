<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Port;

/** Rate limits for the public forms (per connection, per address). */
interface Throttle
{
    /** True when this attempt is within the limit, and counts it. */
    public function allow(string $key, string $action, int $max, int $windowSeconds): bool;
}
