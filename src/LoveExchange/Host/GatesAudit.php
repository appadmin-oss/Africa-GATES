<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\Admin\Services\AuditService;
use AfricaGates\LoveExchange\Port\Audit;

final class GatesAudit implements Audit
{
    public function __construct(private readonly AuditService $audit) {}

    public function record(int $actorId, string $action, string $target, int $targetId, array $data = []): void
    {
        $this->audit->record($actorId, $action, $target, $targetId, $data);
    }
}
