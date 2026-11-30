<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Port;

/** The host's own audit log, which Love Exchange's event log sits beside, never replaces. */
interface Audit
{
    /** @param array<string,mixed> $data */
    public function record(int $actorId, string $action, string $target, int $targetId, array $data = []): void;
}
