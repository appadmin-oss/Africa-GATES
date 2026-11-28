<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * THE PEOPLE WHO BROUGHT OTHERS TO VOTE — recognised by name (with consent), by certificate and
 * by a badge. Recognition, never money (owner, phase 2).
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * WHAT IS COUNTED: PEOPLE BROUGHT, AND ONLY PEOPLE WHO STILL COUNT
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * A supporter's own link (VoteRecruit, `?via=`) credits each person who voted through it once.
 * Here a credit counts only while the person it names is still one of the nominee's backers by
 * the board's own person rule ({@see SupporterSpotlight::backers()} → VoterReach): a vote later
 * flagged as fraud, an order refunded or never settled, and a grant are nobody, so a link that
 * "brought" them brought nobody. A paid order is its buyer — one person however many votes it
 * bought — so money buys no place on this list. Nothing here is bought, paid, or exchanged for
 * votes, and the page says so in as many words.
 *
 * ── NAMED ONLY AS THE BOARD NAMES THEM ──────────────────────────────────────
 *
 * The name is SupporterSpotlight's: an account's name unless taken down, anybody else only if
 * they ticked "show my name". Everybody else is "A supporter" — still counted, still ranked.
 *
 * ── AN HONOUR IS FINAL ONLY ONCE VOTING HAS CLOSED ──────────────────────────
 *
 * While voting is open the lists are "so far" and nobody is honoured: a framed "top mobiliser"
 * who finished fourth is a certificate for something that did not happen (SupporterRecord's own
 * rule). Once closed, the top {@see PER_NOMINEE} for each nominee and the top {@see PER_AWARD}
 * across the award, each with at least {@see MIN_PEOPLE} people, are honoured; ties share a
 * place. The honour goes on the supporter's certificate (/certificates/{code}) and as the
 * "Top mobiliser" badge on their record.
 */
final class MobiliserHonours
{
    public const MIN_PEOPLE  = 3;
    public const PER_NOMINEE = 3;
    public const PER_AWARD   = 10;

    /**
     * Every mobiliser in an edition, ranked per nominee and across the award, from ONE query
     * over the links and the board's own people.
     *
     * @return array{award:list<array{key:string,name:string,people:int,rank:int}>,
     *               nominees:array<int,list<array{key:string,name:string,people:int,rank:int}>>, closed:bool}
     */
    public static function forCycle(int $cycleId): array
    {
        $out = ['award' => [], 'nominees' => [], 'closed' => SupporterRecord::closed($cycleId)];
        if ($cycleId < 1 || !VoteRecruit::ready()) return $out;
        try {
            // Contained: an inactive programme (the sandbox) has no honours to give.
            if (!DB::table('gates_award_cycles as y')->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
                    ->where('y.id', $cycleId)->where('p.is_active', 1)->exists()) return $out;
            $rows = DB::table('gates_vote_recruit_credits as k')
                ->join('gates_vote_recruits as r', 'r.id', '=', 'k.recruit_id')
                ->join('gates_nominees as n', 'n.id', '=', 'r.nominee_id')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->where('c.cycle_id', $cycleId)->whereNull('n.merged_into')
                ->get(['r.email_hash', 'r.nominee_id', 'k.voter_hash'])->all();
        } catch (\Throwable) {
            return $out;
        }
        if ($rows === []) return $out;
        $board = SupporterSpotlight::backers($cycleId);

        $perNom = []; $perAward = [];
        foreach ($rows as $r) {
            $voter = (string) $r->voter_hash; $nid = (int) $r->nominee_id; $who = (string) $r->email_hash;
            // A person brought counts only while the board still counts them for this nominee.
            if (($board[$voter]['by'][$nid] ?? 0) < 1) continue;
            $perNom[$nid][$who][$voter] = true;
            $perAward[$who][$voter] = true;
        }
        $name = static fn (string $key): string => trim((string) ($board[$key]['name'] ?? '')) !== '' ? (string) $board[$key]['name'] : 'A supporter';
        foreach ($perNom as $nid => $byWho) {
            $out['nominees'][$nid] = self::rank(array_map('count', $byWho), $name);
        }
        $out['award'] = self::rank(array_map('count', $perAward), $name);
        return $out;
    }

    /** The top of a nominee's list (for their vote page). @return list<array{key:string,name:string,people:int,rank:int}> */
    public static function forNominee(int $nomineeId): array
    {
        try {
            $cycle = (int) (DB::table('gates_nominees as n')->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->where('n.id', $nomineeId)->value('c.cycle_id') ?? 0);
        } catch (\Throwable) {
            return [];
        }
        return array_slice(self::forCycle($cycle)['nominees'][$nomineeId] ?? [], 0, self::PER_NOMINEE);
    }

    /**
     * Why this person is honoured in this edition — empty while voting is open, and for anybody
     * outside the places or under the minimum. The certificate's and the badge's one answer.
     *
     * @return list<string>
     */
    public static function honoursOf(string $email, int $cycleId): array
    {
        $email = trim($email);
        if ($email === '') return [];
        $all = self::forCycle($cycleId);
        if (!$all['closed']) return [];
        $key = VoteService::voterHash($email);
        $why = [];
        foreach ($all['award'] as $m) {
            if ($m['key'] === $key && self::honoured($m, self::PER_AWARD)) {
                $why[] = 'Number ' . $m['rank'] . ' mobiliser in the award: brought ' . number_format($m['people']) . ' people to vote';
            }
        }
        $names = [];
        foreach ($all['nominees'] as $nid => $list) {
            foreach ($list as $m) if ($m['key'] === $key && self::honoured($m, self::PER_NOMINEE)) $names[$nid] = $m;
        }
        if ($names !== []) {
            try {
                $n = DB::table('gates_nominees')->whereIn('id', array_keys($names))->pluck('name', 'id')->all();
            } catch (\Throwable) {
                $n = [];
            }
            foreach ($names as $nid => $m) {
                $why[] = 'Top mobiliser for ' . ($n[$nid] ?? 'a nominee') . ': brought ' . number_format($m['people']) . ' people to vote';
            }
        }
        return $why;
    }

    /** @param array{rank:int, people:int} $m */
    public static function honoured(array $m, int $places): bool
    {
        return $m['rank'] <= $places && $m['people'] >= self::MIN_PEOPLE;
    }

    /** The award's public page for this list. */
    public static function path(string $programmeSlug): string
    {
        return '/vote/' . rawurlencode($programmeSlug) . '/mobilisers';
    }

    /**
     * Most first; ties SHARE a place (competition ranking), and are listed in a stable order
     * that says nothing about who is "more" first.
     *
     * @param array<string,int> $counts person key => people brought
     * @return list<array{key:string,name:string,people:int,rank:int}>
     */
    private static function rank(array $counts, callable $name): array
    {
        uksort($counts, static fn ($a, $b) => [$counts[$b], $a] <=> [$counts[$a], $b]);
        $out = []; $pos = 0; $last = null; $rank = 0;
        foreach ($counts as $key => $n) {
            $pos++;
            if ($n !== $last) { $rank = $pos; $last = $n; }
            $out[] = ['key' => (string) $key, 'name' => $name((string) $key), 'people' => (int) $n, 'rank' => $rank];
        }
        return $out;
    }
}
