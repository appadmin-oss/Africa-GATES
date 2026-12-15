<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A person's address on Africa GATES: `/@handle`, the way an account has one on X.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * ONE HOLDER, ONE HANDLE, NEVER RE-ISSUED
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * A handle is held by a registry PROFILE when the nominee has one — the person, across every
 * category and edition they have stood in — and otherwise by the NOMINEE ROW, because most
 * nominees never registered and "all our nominees" was the ask. When a nominee is later
 * linked to a profile, their old handle keeps answering and forwards to the profile's
 * ({@see resolve()}), so a link already shared does not die.
 *
 * Minted on first ask, from the name: `Amina Bello` → `aminabello`, then `aminabello2` …
 * A handle is never given to anybody else, because it has been printed and shared.
 *
 * Public only: a nominee row is given an address only while it would be shown on a ballot
 * (an active programme — which is what keeps the sandbox out — a public status, not merged).
 */
final class Handles
{
    /** The statuses a nominee page is drawn for. VoteController::PUBLIC_STATUSES says the same. */
    public const PUBLIC_STATUSES = ['approved', 'winner', 'runner_up'];

    /** What a handle may be: X's own shape, lower case. */
    public const PATTERN = '[a-z0-9_]{2,30}';

    private const MAX = 24;

    /** Words that read as the platform speaking, not a person. */
    private const RESERVED = ['admin', 'africagates', 'gates', 'support', 'help', 'official', 'staff', 'team', 'judge', 'judges', 'api', 'null', 'root'];

    public static function ready(): bool
    {
        return SchemaHas::table('gates_handles');
    }

    /** The handle a name would start from, before any number is added. */
    public static function base(string $name): string
    {
        $s = trim($name);
        if (class_exists(\Transliterator::class)) {
            $t = \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            if ($t) $s = (string) $t->transliterate($s);
        } elseif (function_exists('iconv')) {
            $s = (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        }
        $s = strtolower($s);
        // Honorifics are not part of anybody's name.
        $s = (string) preg_replace('/\b(dr|mr|mrs|ms|miss|prof|chief|hon|engr|rev|pastor|sir|dame|alhaji|alhaja)\b\.?/', ' ', $s);
        $s = (string) preg_replace('/[^a-z0-9]+/', '', $s);
        $s = substr($s, 0, self::MAX);
        // ReservedNames as well as the short list: a handle is a name too, and "@afrovanguard"
        // on somebody's page says the same thing their display name would.
        if (strlen($s) < 2 || in_array($s, self::RESERVED, true) || \AfricaGates\Support\ReservedNames::isReserved($s)) $s = 'nominee';
        return $s;
    }

    /** A handle as typed in a URL: lower-cased, or null if it could not be one. */
    public static function clean(string $h): ?string
    {
        $h = strtolower(ltrim(trim($h), '@'));
        return preg_match('/^' . self::PATTERN . '$/', $h) ? $h : null;
    }

    public static function forProfile(int $profileId): ?string
    {
        if ($profileId < 1 || !self::ready()) return null;
        $have = self::held('profile', $profileId);
        if ($have !== null) return $have;
        $p = DB::table('gates_profiles')->where('id', $profileId)->where('status', 'approved')->first(['display_name', 'merged_into']);
        if (!$p || !empty($p->merged_into)) return null;
        return self::mint('profile', $profileId, (string) $p->display_name);
    }

    /**
     * A MEMBER's handle — only while they have switched their public profile on.
     *
     * Opt-in, never assumed: a member account is private, so nothing is minted for one that
     * has not asked. Once minted the handle is theirs for good (it may have been shared), and
     * switching the profile off makes it answer 404 rather than freeing it for somebody else.
     */
    public static function forMember(int $userId): ?string
    {
        if ($userId < 1 || !self::ready() || !self::memberIsPublic($userId)) return null;
        $have = self::held('user', $userId);
        if ($have !== null) return $have;
        $name = (string) DB::table('gates_users')->where('id', $userId)->value('name');
        return self::mint('user', $userId, $name);
    }

    /** Whether a member's page may be drawn: an active account that switched it on. */
    public static function memberIsPublic(int $userId): bool
    {
        if (!SchemaHas::column('gates_users', 'public_profile')) return false;
        try {
            return DB::table('gates_users')->where('id', $userId)->where('status', 'active')->where('public_profile', 1)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** A nominee's handle: their profile's when they have one, else their own. */
    public static function forNominee(int $nomineeId): ?string
    {
        if ($nomineeId < 1 || !self::ready()) return null;
        $n = self::liveNominee($nomineeId);
        if ($n === null) return null;
        if (!empty($n->profile_id)) {
            $h = self::forProfile((int) $n->profile_id);
            if ($h !== null) return $h;
        }
        return self::held('nominee', $nomineeId) ?? self::mint('nominee', $nomineeId, (string) $n->name);
    }

    /**
     * Who a handle names today.
     *
     * @return array{type:'profile'|'nominee'|'user', id:int, handle:string}|null  `handle` differs
     *         from the one asked for when the holder has moved (linked to a profile, merged),
     *         and the page then forwards there.
     */
    public static function resolve(string $handle): ?array
    {
        $h = self::clean($handle);
        if ($h === null || !self::ready()) return null;
        $row = DB::table('gates_handles')->where('handle', $h)->first(['owner_type', 'owner_id']);
        if (!$row) return null;
        $id = (int) $row->owner_id;

        // A member: there only while they keep it switched on. Never forwards anywhere —
        // a member's page is not the same thing as any nominee row that shares their name.
        if ($row->owner_type === 'user') {
            return self::memberIsPublic($id) ? ['type' => 'user', 'id' => $id, 'handle' => $h] : null;
        }

        if ($row->owner_type === 'profile') {
            $p = DB::table('gates_profiles')->where('id', $id)->first(['status', 'merged_into']);
            if (!$p) return null;
            if (!empty($p->merged_into)) {
                $to = self::forProfile((int) $p->merged_into);
                return $to !== null ? ['type' => 'profile', 'id' => (int) $p->merged_into, 'handle' => $to] : null;
            }
            return (string) $p->status === 'approved' ? ['type' => 'profile', 'id' => $id, 'handle' => $h] : null;
        }

        // A nominee row: merged into a survivor, or since linked to a profile, forwards.
        $merged = DB::table('gates_nominees')->where('id', $id)->value('merged_into');
        if (!empty($merged)) {
            $to = self::forNominee((int) $merged);
            return $to !== null ? (self::resolve($to) ?? null) : null;
        }
        $n = self::liveNominee($id);
        if ($n === null) return null;
        if (!empty($n->profile_id) && ($to = self::forProfile((int) $n->profile_id)) !== null) {
            return ['type' => 'profile', 'id' => (int) $n->profile_id, 'handle' => $to];
        }
        return ['type' => 'nominee', 'id' => $id, 'handle' => $h];
    }

    /**
     * Staff's correction of what kind of profile a holder is (ProfileKind), or null to go back
     * to reading it from the nomination. Refused outside the holder's family: a family is
     * what the nomination said, and a correction of THAT is a correction of the nomination.
     *
     * @return string|null the reason it was refused, or null when it was saved
     */
    public static function setArchetype(string $type, int $id, ?string $archetype, string $family): ?string
    {
        if (!SchemaHas::column('gates_handles', 'archetype')) return 'Run the latest database update first.';
        if ($archetype !== null && (!isset(ProfileKind::ALL[$archetype]) || ProfileKind::ALL[$archetype]['family'] !== $family)) {
            return 'That kind of profile is not one this ' . $family . ' can have.';
        }
        $h = $type === 'profile' ? self::forProfile($id) : self::forNominee($id);
        if ($h === null) return 'This nominee has no public profile yet.';
        DB::table('gates_handles')->where('owner_type', $type)->where('owner_id', $id)->update(['archetype' => $archetype]);
        return null;
    }

    private static function held(string $type, int $id): ?string
    {
        $h = DB::table('gates_handles')->where('owner_type', $type)->where('owner_id', $id)->value('handle');
        return $h !== null ? (string) $h : null;
    }

    /** The nominee row, if a ballot would show it today. */
    private static function liveNominee(int $id): ?object
    {
        try {
            $n = DB::table('gates_nominees as n')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
                ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
                ->where('n.id', $id)->where('p.is_active', 1)
                ->whereIn('n.status', self::PUBLIC_STATUSES)->whereNull('n.merged_into')
                ->first(['n.id', 'n.name', 'n.profile_id']);
            return $n ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** First free of base, base2, base3 … The UNIQUE key decides a race, not the read. */
    private static function mint(string $type, int $id, string $name): ?string
    {
        $base = self::base($name);
        for ($i = 1; $i <= 200; $i++) {
            $suffix = $i === 1 ? '' : (string) $i;
            $try = substr($base, 0, self::MAX - strlen($suffix)) . $suffix;
            if (DB::table('gates_handles')->where('handle', $try)->exists()) continue;
            try {
                DB::table('gates_handles')->insert(['handle' => $try, 'owner_type' => $type, 'owner_id' => $id, 'created_at' => date('Y-m-d H:i:s')]);
                return $try;
            } catch (\Throwable) {
                // Somebody took this one, or this holder was given one, in the same moment.
                $have = self::held($type, $id);
                if ($have !== null) return $have;
            }
        }
        return null;
    }
}
