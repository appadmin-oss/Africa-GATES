<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Who may do what at which station, in the /stations console (plan §2.2, §7 Phase 1). The rules
 * read {@see Roles} and nothing else — never the admin console's Permissions, because station
 * staff are volunteers and coordinators holding a role given to their address, not Africa GATES
 * administrators.
 *
 * Every rule is asked by the SERVER on every request; the screen only hides what it would
 * refuse. A station a person holds no role over is not shown, not even as "forbidden".
 *
 * Approval CEILINGS are Phase 1's share of the thresholds (plan §3.3): an Assistant Station
 * Manager approves up to ₦10,000, a Station Manager up to ₦100,000, the Programme Director
 * anything; a Verifier verifies and never approves. The full resolver (and its approvals
 * table) is Phase 2; until then a need above someone's ceiling waits for somebody above it.
 */
final class Stations
{
    /** Kobo. */
    public const ASSISTANT_LIMIT = 10_000_00;
    public const MANAGER_LIMIT   = 100_000_00;

    /** What each action needs. Read-only roles never write, whatever else they hold (Roles::READ_ONLY). */
    public const ACTIONS = [
        'view'       => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER, Roles::FINANCE,
                         Roles::INVENTORY, Roles::SAFEGUARDING, Roles::AUDITOR],
        'register'   => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'consent'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        'categorise' => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        'check'      => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        'decline'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'handover'   => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
    ];

    public const WRITES = ['register', 'consent', 'categorise', 'check', 'decline', 'handover'];

    /** @return list<object> the active stations this address holds any role over, in the page's order */
    public static function of(string $email): array
    {
        $ids = Roles::stationsFor($email);
        if ($ids === []) return [];
        return DB::table(Tables::STATIONS)->whereIn('id', $ids)->where('active', 1)->whereNotNull('code')
            ->orderBy('sort_order')->orderBy('name')->get()->all();
    }

    /** The station behind a console address, or null. */
    public static function byCode(string $code): ?object
    {
        $c = strtoupper(trim($code));
        if (!preg_match('/^[A-Z]{3,5}$/', $c)) return null;
        return DB::table(Tables::STATIONS)->where('code', $c)->where('active', 1)->first() ?: null;
    }

    /** May this address take this action at this station? */
    public static function may(string $email, string $action, int $stationId): bool
    {
        $need = self::ACTIONS[$action] ?? null;
        if ($need === null || $email === '') return false;
        $held = array_values(array_filter(Roles::held($email), static fn ($r) => Roles::covers($r, $stationId)));
        if ($held === []) return false;
        if (in_array($action, self::WRITES, true)) {
            foreach ($held as $r) if (in_array($r->role, Roles::READ_ONLY, true)) return false;
        }
        foreach ($held as $r) if (in_array($r->role, $need, true)) return true;
        return false;
    }

    /**
     * The most this address may APPROVE at this station, in kobo: null for no limit, 0 for none
     * at all (a Verifier, or no checking role). The highest of the roles held there.
     */
    public static function ceiling(string $email, int $stationId): ?int
    {
        $best = 0;
        foreach (Roles::held($email) as $r) {
            if (!Roles::covers($r, $stationId)) continue;
            if ($r->role === Roles::DIRECTOR) return null;
            if ($r->role === Roles::MANAGER) $best = max($best, self::MANAGER_LIMIT);
            if ($r->role === Roles::ASSISTANT) $best = max($best, self::ASSISTANT_LIMIT);
        }
        return $best;
    }

    /** Does this address hold a role that must sign in with a second factor (Roles::PRIVILEGED)? */
    public static function privileged(string $email): bool
    {
        foreach (Roles::held($email) as $r) if (in_array($r->role, Roles::PRIVILEGED, true)) return true;
        return false;
    }

    /** Whole naira, for a sentence. */
    public static function naira(int $kobo): string
    {
        return '₦' . number_format(intdiv($kobo, 100));
    }
}
