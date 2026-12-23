<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Services;

use AfricaGates\Services\DailyChampion;
use AfricaGates\Services\SupporterSpotlight;
use AfricaGates\Support\AwardCampaign;
use AfricaGates\Support\EditionName;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * THE TOP SUPPORTERS AND CHAMPIONS OF AN AWARD, FOR STAFF (owner, 7 Dec 2026: "we need to be
 * able to know all the top donors/champions for the awards", and "see them even after the
 * awards to still celebrate them").
 *
 * The public Supporter Spotlight shows the CURRENT edition, without addresses, and only the
 * names people agreed to show. Staff need the opposite on all three counts: every edition,
 * past ones included; a way to reach each person to thank them or hand over a prize; and who
 * they are even if they chose not to be named in public. So this reads the same ledger the
 * board reads ({@see SupporterSpotlight::people()}), counted by the same rule, and adds what
 * only staff may see. Nothing here is cached or shown outside /admin.
 *
 * Champions come from `gates_daily_champions`, which is sealed when a champion is announced
 * and never rewritten, so a past edition's champions stay exactly as they were announced.
 */
final class AwardChampions
{
    /** Rows shown on the page; the CSV has everybody. */
    public const SHOWN = 100;

    /**
     * Every edition that has had voting, newest first, each with its programme's title.
     *
     * @return list<array{id:int, programme_id:int, programme:string, label:string, year:int, status:string, voting_close:string}>
     */
    public static function editions(): array
    {
        try {
            $rows = DB::table('gates_award_cycles as c')
                ->leftJoin('gates_award_programmes as p', 'p.id', '=', 'c.programme_id')
                ->orderByDesc('c.year')->orderByDesc('c.id')
                ->get(['c.*', 'p.title as programme_title']);
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $label = EditionName::label($r);
            $out[] = [
                'id'           => (int) $r->id,
                'programme_id' => (int) ($r->programme_id ?? 0),
                'programme'    => (string) ($r->programme_title ?? ''),
                'label'        => trim(($label !== '' ? $label . ' · ' : '') . (string) $r->year),
                'year'         => (int) $r->year,
                'status'       => (string) ($r->status ?? ''),
                'voting_close' => (string) ($r->voting_close ?? ''),
            ];
        }
        return $out;
    }

    /**
     * One edition: its champions and its supporters ranked.
     *
     * @return array{champions:list<array<string,mixed>>, supporters:list<array<string,mixed>>,
     *               people:int, votes:int, paid_votes:int, naira:int}
     */
    public static function forCycle(int $cycleId): array
    {
        $people = SupporterSpotlight::people($cycleId);

        // ── WHAT EACH PERSON PAID ────────────────────────────────────────────
        // From their own orders, which the ledger has already filtered to confirmed and
        // unrefunded. The order is also where a name and phone number were given at checkout.
        $orderIds = [];
        foreach ($people as $p) foreach (array_keys($p['orders']) as $d) $orderIds[$d] = true;
        $orders = [];
        foreach (array_chunk(array_keys($orderIds), 500) as $chunk) {
            try {
                foreach (DB::table('gates_donations')->whereIn('id', $chunk)
                             ->get(['id', 'amount_naira', 'donor_name', 'donor_email', 'donor_phone']) as $o) {
                    $orders[(int) $o->id] = $o;
                }
            } catch (\Throwable) {}
        }

        // Members who voted with points or their wallet are keyed by account: their own
        // name, address and phone are on the account.
        $uids = [];
        foreach (array_keys($people) as $k) {
            if (preg_match('/^points:(\d+)$/', (string) $k, $m)) $uids[(int) $m[1]] = true;
        }
        $users = [];
        if ($uids) {
            try {
                foreach (DB::table('gates_users')->whereIn('id', array_keys($uids))
                             ->get(['id', 'name', 'email', 'phone']) as $u) {
                    $users[(int) $u->id] = $u;
                }
            } catch (\Throwable) {}
        }

        $nominees = self::nomineeNames($people);

        $rows = [];
        $votes = $paidVotes = $naira = 0;
        foreach ($people as $key => $p) {
            $key = (string) $key;
            // The name they gave with their vote first: it is the one they chose for this. The
            // checkout's name field, then the account, only when they gave none.
            $paid = 0; $name = trim($p['name']); $email = $p['email']; $phone = '';
            foreach (array_keys($p['orders']) as $d) {
                $o = $orders[$d] ?? null;
                if (!$o) continue;
                $paid += (int) ($o->amount_naira ?? 0);
                if ($name === '')  $name  = trim((string) ($o->donor_name ?? ''));
                if ($email === '') $email = trim((string) ($o->donor_email ?? ''));
                if ($phone === '') $phone = trim((string) ($o->donor_phone ?? ''));
            }
            if (preg_match('/^points:(\d+)$/', $key, $m) && ($u = $users[(int) $m[1]] ?? null)) {
                if ($name === '')  $name  = trim((string) ($u->name ?? ''));
                if ($email === '') $email = trim((string) ($u->email ?? ''));
                if ($phone === '') $phone = trim((string) ($u->phone ?? ''));
            }

            arsort($p['by']);
            $backed = [];
            foreach ($p['by'] as $nid => $n) $backed[] = ['name' => $nominees[$nid] ?? ('Nominee #' . $nid), 'votes' => $n];

            $rows[] = [
                'key'      => $key,
                'name'     => $name,
                // Whether they agreed to be named in public. Staff see the name regardless;
                // a public thank-you must not use it unless this is true.
                'public'   => $p['shown'],
                'email'    => $email,
                'phone'    => $phone,
                'votes'    => $p['votes'],
                'paid_votes' => $p['paid'],
                'naira'    => $paid,
                'orders'   => count($p['orders']),
                'first'    => $p['first'],
                'last'     => $p['last'],
                'backed'   => $backed,
                'titles'   => [],
            ];
            $votes += $p['votes']; $paidVotes += $p['paid']; $naira += $paid;
        }

        // The board's order: most votes, then whoever got there first. Money never breaks a tie.
        usort($rows, static fn (array $a, array $b): int => $b['votes'] <=> $a['votes'] ?: strcmp($a['last'], $b['last']));
        $rank = [];
        foreach ($rows as $i => $r) { $rows[$i]['rank'] = $i + 1; $rank[$r['key']] = $i; }

        $champions = self::champions($cycleId);
        foreach ($champions as $i => $c) {
            $at = $rank[$c['key']] ?? null;
            if ($at !== null) {
                $rows[$at]['titles'][] = $c['title'];
                $champions[$i] += ['name_staff' => $rows[$at]['name'], 'email' => $rows[$at]['email'],
                                   'phone' => $rows[$at]['phone'], 'rank' => $rows[$at]['rank']];
            }
            $champions[$i] += ['name_staff' => $c['name'], 'email' => '', 'phone' => '', 'rank' => null];
        }

        return ['champions' => $champions, 'supporters' => $rows, 'people' => count($rows),
                'votes' => $votes, 'paid_votes' => $paidVotes, 'naira' => $naira];
    }

    /**
     * Announced champions of the edition, the Award first, then weeks and days newest first.
     *
     * @return list<array<string,mixed>>
     */
    private static function champions(int $cycleId): array
    {
        if (!DailyChampion::ready()) return [];
        try {
            $rows = DB::table('gates_daily_champions')->where('cycle_id', $cycleId)->get();
        } catch (\Throwable) {
            return [];
        }
        $order = ['award' => 0, 'week' => 1, 'day' => 2];
        $c = AwardCampaign::forProgramme((int) ($rows->first()->programme_id ?? 0));
        $out = [];
        foreach ($rows as $r) {
            $kind = DailyChampion::kindOf((string) $r->day) ?? 'day';
            $out[] = [
                'kind'   => $kind,
                'period' => (string) $r->day,
                'title'  => AwardCampaign::championName($c, $kind) . ($kind === 'award' ? '' : ' · ' . DailyChampion::words((string) $r->day)),
                'key'    => (string) $r->person_key,
                'name'   => trim((string) ($r->name ?? '')),
                'votes'  => (int) $r->votes,
                'gift'   => (int) ($r->gift ?? 0) === 1,
                'code'   => DailyChampion::code($r),
            ];
        }
        usort($out, static fn (array $a, array $b): int =>
            ($order[$a['kind']] <=> $order[$b['kind']]) ?: strcmp($b['period'], $a['period']));
        return $out;
    }

    /** @param array<string,array{by:array<int,int>}> $people @return array<int,string> */
    private static function nomineeNames(array $people): array
    {
        $ids = [];
        foreach ($people as $p) foreach (array_keys($p['by']) as $n) $ids[$n] = true;
        $out = [];
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            try {
                foreach (DB::table('gates_nominees')->whereIn('id', $chunk)->get(['id', 'name']) as $n) {
                    $out[(int) $n->id] = (string) $n->name;
                }
            } catch (\Throwable) {}
        }
        return $out;
    }

    /** The whole ranking as CSV, for thank-you lists and prize hand-overs. */
    public static function csv(int $cycleId): string
    {
        $d = self::forCycle($cycleId);
        $h = fopen('php://temp', 'w+');
        \AfricaGates\Support\Csv::put($h, ['Rank', 'Name', 'Named in public', 'Email', 'Phone', 'Votes', 'Paid votes',
                     'Paid (NGN)', 'Orders', 'Titles', 'Backed', 'First vote', 'Last vote'], ',', '"', '');
        foreach ($d['supporters'] as $r) {
            \AfricaGates\Support\Csv::put($h, [
                $r['rank'], $r['name'], $r['public'] ? 'yes' : 'no', $r['email'],
                $r['phone'], $r['votes'], $r['paid_votes'], $r['naira'], $r['orders'],
                implode('; ', $r['titles']),
                implode('; ', array_map(static fn ($b) => $b['name'] . ' (' . $b['votes'] . ')', $r['backed'])),
                $r['first'], $r['last'],
            ], ',', '"', '');
        }
        rewind($h);
        $out = (string) stream_get_contents($h);
        fclose($h);
        return $out;
    }

}
