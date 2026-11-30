<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\LoveExchange\Port\Settings;
use Illuminate\Database\Capsule\Manager as DB;

/** `gates_settings`, the host's one settings table. Only `lx_` keys are ever asked for. */
final class GatesSettings implements Settings
{
    public function get(string $key, ?string $default = null): ?string
    {
        self::own($key);
        try {
            $v = DB::table('gates_settings')->where('key_name', $key)->value('value');
        } catch (\Throwable) {
            return $default;
        }
        return $v === null ? $default : (string) $v;
    }

    public function set(string $key, string $value): void
    {
        self::own($key);
        DB::table('gates_settings')->updateOrInsert(['key_name' => $key], ['value' => $value]);
    }

    public function all(): array
    {
        // `lx%` and a PHP prefix check, not `lx\_%`: an escaped LIKE is the trap CLAUDE.md
        // records (MySQL escapes with a backslash, SQLite has no default escape at all).
        $out = [];
        try {
            foreach (DB::table('gates_settings')->where('key_name', 'like', 'lx%')->get(['key_name', 'value']) as $r) {
                if (str_starts_with((string) $r->key_name, 'lx_')) $out[(string) $r->key_name] = (string) $r->value;
            }
        } catch (\Throwable) {}
        ksort($out);
        return $out;
    }

    /** A key outside the module's namespace is a reach into the host; refuse it loudly. */
    private static function own(string $key): void
    {
        if (!str_starts_with($key, 'lx_')) throw new \InvalidArgumentException("Love Exchange owns lx_ settings only, not $key");
    }
}
