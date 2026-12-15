<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Services\MemberActivityService;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A MEMBER's public page at `/@handle` — the supporter's side of the platform, drawn only
 * because they switched it on (Handles::forMember, migration 2027_06_27_member_profiles).
 *
 * WHAT IT MAY SAY, AND THE TWO SWITCHES THAT DECIDE IT
 *  · public_profile: name, picture, what they do, where they are based, when they joined.
 *    Never the email, the phone, the wallet, the points or anything bought.
 *  · public_backed: ALSO the nominees they voted for, and how many. A vote is private on
 *    this platform by default; listing it is a second, separate yes.
 *
 * A backed nominee is listed only while it has a public page itself (Handles::forNominee),
 * which is the containment that keeps the sandbox and withdrawn entries off a member's
 * page without this class knowing either exists.
 */
final class MemberProfile
{
    /** @return array<string,mixed>|null */
    public static function build(int $userId, int $viewerId = 0): ?array
    {
        $handle = Handles::forMember($userId);
        if ($handle === null) return null;
        $u = DB::table('gates_users')->where('id', $userId)->first();
        if (!$u) return null;

        $showBacked = SchemaHas::column('gates_users', 'public_backed') && (int) ($u->public_backed ?? 0) === 1;
        $stats = $showBacked ? MemberActivityService::profileStats((string) $u->email) : null;
        $backed = $showBacked ? self::backed((string) $u->email) : [];
        // The public figure is what the public list holds: counting a nominee the page then
        // refuses to name (a sandbox entry, a withdrawn one) is a number nobody can check.
        if ($stats !== null) $stats['backed'] = count($backed);

        return [
            'id'          => (int) $u->id,
            'handle'      => $handle,
            'name'        => (string) $u->name,
            'avatar'      => (string) (($u->photo_path ?? '') ?: ($u->avatar_path ?? '')),
            'headline'    => trim((string) ($u->headline ?? '')),
            'based_in'    => trim((string) ($u->based_in ?? '')),
            'since'       => (string) ($u->created_at ?? ''),
            'owner'       => $viewerId > 0 && $viewerId === (int) $u->id,
            'show_backed' => $showBacked,
            'stats'       => $stats,
            'backed'      => $backed,
            // What they posted to the Pulse — already public there, so the page that exists
            // only because they switched it on shows it without a second switch. Approved and
            // locked only: a post a moderator is holding is not shown to anybody but its author.
            'posts'       => MemberActivityService::posts((int) $u->id, true, 5),
        ];
    }

    /**
     * The nominees this member voted for, each once, winners first then newest. Only ones
     * with a public page of their own — a nominee that would not be shown on a ballot is not
     * shown here either.
     *
     * @return list<array{name:string, handle:string, category:string, year:string, status:string}>
     */
    public static function backed(string $email, int $limit = 200): array
    {
        try {
            $rows = DB::table('gates_votes as v')
                ->join('gates_nominees as n', 'n.id', '=', 'v.nominee_id')
                ->leftJoin('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->leftJoin('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
                ->where('v.voter_email_hash', MemberActivityService::emailHash($email))
                ->where('v.vote_type', 'standard')
                ->groupBy('n.id', 'n.name', 'n.status', 'c.title', 'cy.year')
                ->orderByRaw("CASE n.status WHEN 'winner' THEN 0 WHEN 'runner_up' THEN 1 ELSE 2 END")
                ->orderByDesc('cy.year')->orderByDesc('n.id')
                ->limit($limit * 2)
                ->get(['n.id', 'n.name', 'n.status', 'c.title as category', 'cy.year']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $h = Handles::forNominee((int) $r->id);
            if ($h === null) continue;
            $out[] = ['name' => (string) $r->name, 'handle' => $h, 'category' => (string) ($r->category ?? ''),
                      'year' => (string) ($r->year ?? ''), 'status' => (string) $r->status];
            if (count($out) === $limit) break;
        }
        return $out;
    }
}
