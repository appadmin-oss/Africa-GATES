<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Port;

/** The module's settings. Every key it owns starts `lx_`, so the set can be exported whole. */
interface Settings
{
    public function get(string $key, ?string $default = null): ?string;

    public function set(string $key, string $value): void;

    /** @return array<string,string> every `lx_` setting, for the export bundle */
    public function all(): array;
}
