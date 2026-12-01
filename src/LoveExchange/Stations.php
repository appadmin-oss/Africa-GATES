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
 * WHICH approval step somebody may take is not decided here: Rules::stepsFor() and
 * Rules::mayApprove() are the one resolver (plan §3.3). This class only says who may press.
 */
final class Stations
{
    /** What each action needs. Read-only roles never write, whatever else they hold (Roles::READ_ONLY). */
    public const ACTIONS = [
        'view'       => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER, Roles::FINANCE,
                         Roles::INVENTORY, Roles::SAFEGUARDING, Roles::AUDITOR],
        'register'   => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'consent'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        'categorise' => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        'verify'     => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::VERIFIER],
        // Who may PRESS approve; which step they may take is Rules::mayApprove's.
        'approve'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT, Roles::FINANCE, Roles::SAFEGUARDING],
        'decline'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'accept'     => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'release'    => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'handover'   => [Roles::DIRECTOR, Roles::MANAGER, Roles::ASSISTANT],
        'settings'   => [Roles::DIRECTOR, Roles::MANAGER],
        'merge'      => [Roles::DIRECTOR, Roles::MANAGER],
    ];

    public const WRITES = ['register', 'consent', 'categorise', 'verify', 'approve', 'decline', 'accept', 'release',
                           'handover', 'settings', 'merge'];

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
     * Programme-wide readers — the Independent Auditor and the Programme Director (plan §2.2:
     * "read every record, the audit log and exports"). Only a role held at PROGRAMME scope
     * counts: the record register and the event log are not divided by station (an event names
     * its record by reference), so a station-scoped role must never open them.
     */
    public static function readsEverything(string $email): bool
    {
        foreach (Roles::held($email) as $r) {
            if (in_array($r->role, [Roles::AUDITOR, Roles::DIRECTOR], true) && $r->scope_type === 'programme') return true;
        }
        return false;
    }

    /** The Programme Director, at programme scope: who sets the programme's targets. */
    public static function directs(string $email): bool
    {
        foreach (Roles::held($email) as $r) {
            if ($r->role === Roles::DIRECTOR && $r->scope_type === 'programme') return true;
        }
        return false;
    }

    /** Does this address hold a role that must sign in with a second factor (Roles::PRIVILEGED)? */
    public static function privileged(string $email): bool
    {
        foreach (Roles::held($email) as $r) if (in_array($r->role, Roles::PRIVILEGED, true)) return true;
        return false;
    }

    /**
     * The station's hours, collection point and the message a receiver reads about collecting
     * (plan §2.1). Staff names and addresses are data typed here, never in code.
     *
     * @return array{0:bool,1:string}
     */
    public static function updateDetails(int $stationId, string $hours, string $point, string $message, string $actor): array
    {
        $clean = static fn (string $v, int $max): ?string => ($t = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $v)), 0, $max)) === '' ? null : $t;
        $set = ['opening_hours' => $clean($hours, 200), 'collection_point' => $clean($point, 300), 'collection_message' => $clean($message, 300)];
        $st = DB::table(Tables::STATIONS)->where('id', $stationId)->first();
        if (!$st) return [false, 'That station no longer exists.'];
        DB::table(Tables::STATIONS)->where('id', $stationId)->update($set);
        Events::record('station', (string) ($st->code ?? $stationId), 'station.details', null, null, $actor, '',
            array_map(static fn ($v) => $v ?? '', $set));
        return [true, 'Station details saved.'];
    }

    /** Whole naira, for a sentence. */
    public static function naira(int $kobo): string
    {
        return '₦' . number_format(intdiv($kobo, 100));
    }
}
