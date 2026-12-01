<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Who may do what, where. A role is GIVEN TO AN EMAIL ADDRESS — the house pattern
 * (Services\Account\Roles) — and the account that has verified that address holds it; this
 * class never reads the admin console's Permissions, because station staff are volunteers and
 * coordinators, not Africa GATES administrators (plan §1B, "its staff console is its own").
 *
 * SCOPE grows with the programme (plan §1A): a role covers one station, a whole region, or the
 * whole programme. "All stations" is the programme scope, never a missing value — so a second
 * region, or a partner running a second programme, changes no code here.
 *
 * A revoked role is kept, with who revoked it and when: the event log names people by their
 * role at the time, and a deleted row would make that history unreadable.
 */
final class Roles
{
    public const DIRECTOR     = 'programme_director';
    public const MANAGER      = 'station_manager';
    public const ASSISTANT    = 'assistant_station_manager';
    public const VERIFIER     = 'verifier';
    public const FINANCE      = 'finance_officer';
    public const INVENTORY    = 'inventory_officer';
    public const SAFEGUARDING = 'safeguarding_officer';
    public const AUDITOR      = 'independent_auditor';

    public const LABELS = [
        self::DIRECTOR     => 'Programme Director',
        self::MANAGER      => 'Station Manager',
        self::ASSISTANT    => 'Assistant Station Manager',
        self::VERIFIER     => 'Verifier',
        self::FINANCE      => 'Finance Officer',
        self::INVENTORY    => 'Inventory and logistics',
        self::SAFEGUARDING => 'Safeguarding Officer',
        self::AUDITOR      => 'Independent Auditor',
    ];

    /** The narrowest scope each role may be given at, and the widest. */
    public const SCOPES = [
        self::DIRECTOR     => ['programme'],
        self::MANAGER      => ['station'],
        self::ASSISTANT    => ['station'],
        self::VERIFIER     => ['station'],
        self::FINANCE      => ['region', 'programme'],
        self::INVENTORY    => ['station', 'region', 'programme'],
        self::SAFEGUARDING => ['region', 'programme'],
        self::AUDITOR      => ['programme'],
    ];

    /** Roles that may read and never write, whatever else they hold on the same record. */
    public const READ_ONLY = [self::AUDITOR];

    /**
     * Privileged roles sign in with a second factor (plan §2.2). The station console refuses
     * them a session proved by a single factor; listed here so that rule has one source.
     */
    public const PRIVILEGED = [self::DIRECTOR, self::MANAGER, self::FINANCE, self::SAFEGUARDING, self::AUDITOR];

    public static function key(string $email): string
    {
        return hash('sha256', 'lx-role|' . strtolower(trim($email)));
    }

    /** @return array{0:bool,1:string} */
    public static function grant(string $email, string $role, string $scopeType, int $scopeId, string $by): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return [false, 'Enter the email address the role is given to.'];
        if (!isset(self::LABELS[$role])) return [false, 'Choose a role from the list.'];
        if (!in_array($scopeType, self::SCOPES[$role], true)) {
            return [false, self::LABELS[$role] . ' is given for ' . implode(' or ', array_map(static fn ($s) => "a $s", self::SCOPES[$role])) . '.'];
        }
        if (!self::scopeExists($scopeType, $scopeId)) return [false, "That $scopeType does not exist."];
        $key = self::key($email);
        $live = DB::table(Tables::ROLES)->where('email_hash', $key)->where('role', $role)
            ->where('scope_type', $scopeType)->where('scope_id', $scopeId)->whereNull('revoked_at')->exists();
        if ($live) return [true, 'That person already holds this role.'];
        $id = (int) DB::table(Tables::ROLES)->insertGetId(['email' => $email, 'email_hash' => $key, 'role' => $role,
            'scope_type' => $scopeType, 'scope_id' => $scopeId, 'granted_by' => $by,
            'granted_at' => Carbon::now()->toDateTimeString()]);
        Events::record('role', (string) $id, 'role.granted', null, $role, $by, '', ['scope' => "$scopeType:$scopeId"]);
        return [true, self::LABELS[$role] . ' given.'];
    }

    /** @return array{0:bool,1:string} */
    public static function revoke(int $id, string $by, string $reason): array
    {
        if (mb_strlen(trim($reason)) < 3) return [false, 'Say why the role is being taken away.'];
        $n = DB::table(Tables::ROLES)->where('id', $id)->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()->toDateTimeString(), 'revoked_by' => $by]);
        if ($n !== 1) return [false, 'That role is not held any more.'];
        Events::record('role', (string) $id, 'role.revoked', 'held', 'revoked', $by, $reason);
        return [true, 'Role taken away.'];
    }

    /** @return list<object> the live roles of an address */
    public static function held(string $email): array
    {
        if ($email === '') return [];
        return DB::table(Tables::ROLES)->where('email_hash', self::key($email))->whereNull('revoked_at')->get()->all();
    }

    /** Does this address hold this role over this station — directly, through its region, or programme-wide? */
    public static function can(string $email, string $role, int $stationId): bool
    {
        foreach (self::held($email) as $r) {
            if ($r->role === $role && self::covers($r, $stationId)) return true;
        }
        return false;
    }

    /** @return list<int> the stations an address can see in any role */
    public static function stationsFor(string $email): array
    {
        $ids = [];
        $held = self::held($email);
        if ($held === []) return [];
        // In id order: a screen listing someone's stations must not reshuffle between loads.
        foreach (DB::table(Tables::STATIONS)->orderBy('id')->get(['id']) as $s) {
            foreach ($held as $r) {
                if (self::covers($r, (int) $s->id)) { $ids[] = (int) $s->id; break; }
            }
        }
        return $ids;
    }

    /**
     * Every role held now, with where it applies in words — for the screen that gives and takes
     * them. Revoked rows are kept (see the class doc) and not listed here.
     *
     * @return list<object> id, email, role, label, scope_type, scope_id, where, granted_by, granted_at
     */
    public static function live(): array
    {
        $names = [
            'station'   => DB::table(Tables::STATIONS)->pluck('name', 'id')->all(),
            'region'    => DB::table(Tables::REGIONS)->pluck('name', 'id')->all(),
            'programme' => DB::table(Tables::PROGRAMMES)->pluck('name', 'id')->all(),
        ];
        $out = [];
        foreach (DB::table(Tables::ROLES)->whereNull('revoked_at')->orderBy('email')->orderBy('role')->get() as $r) {
            $r->label = self::LABELS[$r->role] ?? $r->role;
            $where = (string) ($names[$r->scope_type][(int) $r->scope_id] ?? '?');
            $r->where = match ((string) $r->scope_type) { 'station' => $where . ' station', 'region' => $where, default => 'All of ' . $where };
            $out[] = $r;
        }
        return $out;
    }

    /** @return array<string,string> "type:id" => words, every place a role can be given at */
    public static function places(): array
    {
        $out = [];
        foreach (DB::table(Tables::PROGRAMMES)->orderBy('id')->get(['id', 'name']) as $p) $out['programme:' . (int) $p->id] = 'All of ' . $p->name;
        foreach (DB::table(Tables::REGIONS)->orderBy('id')->get(['id', 'name']) as $g) $out['region:' . (int) $g->id] = $g->name . ' (region)';
        foreach (DB::table(Tables::STATIONS)->where('active', 1)->orderBy('sort_order')->get(['id', 'name']) as $st) $out['station:' . (int) $st->id] = $st->name . ' station';
        return $out;
    }

    public static function covers(object $role, int $stationId): bool
    {
        $id = (int) $role->scope_id;
        return match ((string) $role->scope_type) {
            'station'   => $id === $stationId,
            'region'    => (int) DB::table(Tables::STATIONS)->where('id', $stationId)->value('region_id') === $id,
            'programme' => (int) DB::table(Tables::STATIONS . ' as s')->join(Tables::REGIONS . ' as r', 'r.id', '=', 's.region_id')
                               ->where('s.id', $stationId)->value('r.programme_id') === $id,
            default     => false,
        };
    }

    private static function scopeExists(string $type, int $id): bool
    {
        $t = ['station' => Tables::STATIONS, 'region' => Tables::REGIONS, 'programme' => Tables::PROGRAMMES][$type] ?? null;
        return $t !== null && DB::table($t)->where('id', $id)->exists();
    }
}
