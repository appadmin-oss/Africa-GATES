<?php
declare(strict_types=1);

namespace AfricaGates\Services\Announcements;

use AfricaGates\Services\Business\Moments;
use AfricaGates\Services\CommunityReturnPool;
use AfricaGates\Services\HolidayTheme;
use AfricaGates\Services\NomineeDetails;
use AfricaGates\Services\NomineeMilestones;
use AfricaGates\Services\PublicResults;
use AfricaGates\Services\SiteNotice;
use AfricaGates\Services\SupporterRecord;
use AfricaGates\Services\VoterReach;
use AfricaGates\Services\VoteService;
use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * THE CARD THAT IS ABOUT YOU — generated from what the platform records, for a signed-in member,
 * never typed (owner, 27 Nov 2026: "make people visiting feel happy and good about themselves").
 *
 * ── EVERY SENTENCE IS A FACT THE PERSON IS ENTITLED TO SEE ───────────────────
 *
 *   · your own moment (you are a nominee) — Business\Moments, the record's own moments;
 *   · somebody you backed is a finalist, runner-up or winner — the SEALED, released record
 *     (`gates_recognitions` in a released cycle of a live programme, not withdrawn) only;
 *   · you brought N people to vote — SupporterRecord::brought(), the VoteRecruit count;
 *   · your vote helped X reach N supporters — N is a supporter threshold the public count
 *     (VoterReach, printed on the ballot) has passed, never a figure in between;
 *
 * and, below a card staff aimed at the visitor, {@see season()} (HolidayTheme's typed dates — by
 * name for a member, without one for anybody else) and {@see welcome()} (by name and Lagos time,
 * at most once every few days, the lowest of all).
 *
 * Never a number nobody recorded, never guilt, never a nudge to pay: no moment here is about
 * money, and none asks for any. Birthdays are not here because no account holds a birthday.
 *
 * Each moment has a KEY of its own (`pm:result:41`, `pm:brought:10`), so it is shown once per
 * person and never again — Picker remembers keys on the member's account. Stats are counted
 * by KIND (`p:result`), so nothing about one person ever reaches the results page.
 */
final class PersonalMoments
{
    /** People brought, the steps worth a thank-you. The count itself is said exactly. */
    public const BROUGHT = [1, 3, 5, 10, 25, 50, 100, 250, 500, 1000];

    /** @return list<array<string,mixed>> most worth saying first */
    public static function forUser(int $userId, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        try {
            $u = DB::table('gates_users')->where('id', $userId)->where('status', 'active')->first(['id', 'name', 'email']);
        } catch (\Throwable) {
            return [];
        }
        if (!$u) return [];
        $first = HolidayTheme::firstName((string) $u->name);
        $email = trim((string) $u->email);
        $out = [];

        // ── you are a nominee, and you reached the vote target ──
        // Asked of CommunityReturnPool::standingIn(), the one answer every screen asks, so this
        // card cannot say "reached" while the vote page says "to go". Its own key per nominee and
        // edition: shown once, never again (the pop-up design's "target reached", 27 Nov 2026).
        $target = self::target($userId, $first);
        if ($target !== null) $out[] = $target;

        // ── you are a nominee, and something happened ──
        if (NomineeDetails::ready()) {
            foreach (NomineeDetails::forUser($userId) as $d) {
                if (empty($d->nominee_id)) continue;
                foreach (Moments::forNominee((int) $d->nominee_id) as $m) {
                    if ($m['quiet'] || $m['at'] < $now->copy()->subHours(Moments::FRESH_HOURS)->toDateTimeString()) continue;
                    $out[] = self::card('moment', 'pm:moment:' . (int) $d->nominee_id . ':' . $m['kind'] . '-' . $m['value'],
                        $m['title'] . ($first !== '' ? ', ' . $first : '') . '!', 'Your card and caption are ready to post, sized for your status and your feed.',
                        '/account/nomination/' . (int) $d->nominee_id . '#nm-moments', 'Get my card', in_array($m['kind'], ['winner', 'runner_up', 'finalist'], true) ? 'trophy-bold' : 'rocket-bold');
                    break;
                }
            }
        }

        $backed = $email !== '' ? self::backed($email) : [];

        // ── somebody you backed was announced ──
        if ($backed !== [] && SchemaHas::table('gates_recognitions')) {
            try {
                $recs = DB::table('gates_recognitions as r')
                    ->join('gates_nominees as n', 'n.id', '=', 'r.recipient_nominee_id')
                    ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                    ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
                    ->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
                    ->whereIn('r.recipient_nominee_id', array_keys($backed))
                    ->whereNull('r.withdrawn_at')->where('r.visibility', 'public')->where('p.is_active', 1)
                    ->whereIn('y.status', PublicResults::RELEASED)->whereIn('r.standing', ['winner', 'runner_up', 'finalist'])
                    ->orderByDesc('r.issued_at')->limit(5)
                    ->get(['r.id', 'r.standing', 'n.id as nid', 'n.name', 'c.title as category', 'p.slug'])->all();
            } catch (\Throwable) {
                $recs = [];
            }
            foreach ($recs as $r) {
                $what = match ((string) $r->standing) { 'winner' => ' won ', 'runner_up' => ' was named runner-up in ', default => ' is a finalist in ' };
                $out[] = self::card('result', 'pm:result:' . (int) $r->id, $r->name . $what . $r->category,
                    'You backed them. Thank you for being part of it.', NomineeUrl::of((string) $r->slug, (int) $r->nid, (string) $r->name),
                    'See their page', (string) $r->standing === 'winner' ? 'trophy-bold' : 'thumbs-up');
            }
        }

        // ── the people you brought ──
        $brought = $email !== '' ? SupporterRecord::brought($email) : 0;
        $step = 0;
        foreach (self::BROUGHT as $t) if ($brought >= $t) $step = $t;
        if ($step > 0) {
            $out[] = self::card('brought', 'pm:brought:' . $step,
                $brought === 1 ? 'You brought somebody to vote' : 'You brought ' . number_format($brought) . ' people to vote',
                'They each chose to back somebody because you asked. Thank you.', '/account/supporting', 'See your record', 'megaphone-bold');
        }

        // ── your vote, part of a milestone, in a race still running ──
        $open = array_filter($backed, static fn ($b) => $b['status'] === 'voting');
        if ($open !== []) {
            $reach = VoterReach::forNominees(array_keys($open));
            foreach ($open as $nid => $b) {
                $t = 0;
                foreach (NomineeMilestones::PEOPLE as $p) if (($reach[$nid] ?? 0) >= $p) $t = $p;
                if ($t < 1) continue;
                $out[] = self::card('helped', 'pm:helped:' . $nid . ':' . $t, 'Your vote helped ' . $b['name'] . ' reach ' . number_format($t) . ' supporters',
                    'Thank you for backing them.', NomineeUrl::of($b['slug'], $nid, $b['name']), 'See their page', 'rocket-bold');
            }
        }

        return array_values(array_filter($out, static fn ($c) => trim($c['title']) !== ''));
    }

    /**
     * "Target reached, Adaeze!" with the count running up to the target: for a member whose
     * nominee, in an edition with a vote target, has reached it. Null otherwise.
     *
     * @return array<string,mixed>|null
     */
    public static function target(int $userId, string $first = ''): ?array
    {
        if (!NomineeDetails::ready()) return null;
        try {
            foreach (NomineeDetails::forUser($userId) as $d) {
                $nid = (int) ($d->nominee_id ?? 0);
                if ($nid < 1) continue;
                $cycle = (int) DB::table('gates_nominees as n')->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                    ->where('n.id', $nid)->whereIn('n.status', ['approved', 'winner', 'runner_up'])->value('c.cycle_id');
                if ($cycle < 1 || !CommunityReturnPool::applies($cycle)) continue;
                $st = CommunityReturnPool::standingIn(CommunityReturnPool::progress($cycle), $nid);
                if ($st === null || !$st['reached']) continue;
                return self::card('target', 'pm:target:' . $nid . ':' . $cycle, 'Target reached' . ($first !== '' ? ', ' . $first : '') . '!',
                    'You reached the vote target, so you share in the target pool. Tell the people who got you here.',
                    '/account/nomination/' . $nid . '#nm-moments', 'Share the news', 'target-bold')
                    + ['meter' => ['label' => 'Votes counted', 'value' => min($st['votes'], $st['target']), 'of' => $st['target']]];
            }
        } catch (\Throwable) {
            return null;
        }
        return null;
    }

    /** How many days apart "welcome back" may be, at most — the one reader of the setting. */
    public const SETTING_WELCOME_DAYS = 'annc_welcome_days';
    public const DEFAULT_WELCOME_DAYS = 7;

    public static function welcomeDays(): int
    {
        try {
            $v = trim((string) (DB::table('gates_settings')->where('key_name', self::SETTING_WELCOME_DAYS)->value('value') ?? ''));
        } catch (\Throwable) {
            return self::DEFAULT_WELCOME_DAYS;
        }
        return $v !== '' && ctype_digit($v) ? max(1, min(90, (int) $v)) : self::DEFAULT_WELCOME_DAYS;
    }

    /**
     * The season's greeting, on the days staff typed (HolidayTheme): by name for a member who
     * has not turned greetings off, and — for anybody not signed in — the same greeting with no
     * name, to everyone, once per greeting. Below a card staff aimed at the visitor (Picker).
     *
     * @return array<string,mixed>|null
     */
    public static function season(int $userId, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        $year = (int) $now->copy()->setTimezone(DisplayTime::zone())->format('Y');
        $h = $userId > 0 ? HolidayTheme::forMember($userId) : HolidayTheme::forEveryone($now);
        if ($h === null || trim((string) ($h['greeting'] ?? '')) === '') return null;
        $slug = (string) ($h['slug'] ?? '');
        return self::card('season', 'pm:season:' . $year . ':' . $slug, (string) $h['greeting'], (string) ($h['line'] ?? ''),
            ($h['href'] ?? '') !== '' ? (string) $h['href'] : null, (string) ($h['cta'] ?? ''), $slug === 'christmas' ? 'xmas-tree' : 'gift-bold');
    }

    /**
     * "Good morning, Bisi" — the lowest of the personal moments (owner, 27 Nov 2026): at most once
     * every {@see welcomeDays()} days per member, and below every real moment and every card
     * staff aimed at them, so it never takes the one card a visit from something that matters.
     *
     * @return array<string,mixed>|null
     */
    public static function welcome(int $userId, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        try {
            $name = (string) (DB::table('gates_users')->where('id', $userId)->where('status', 'active')->value('name') ?? '');
        } catch (\Throwable) {
            return null;
        }
        if ($userId < 1 || $name === '') return null;
        $first = HolidayTheme::firstName($name);
        $local = $now->copy()->setTimezone(DisplayTime::zone());
        // "Good morning, Bisi" some days, "How far, Bisi?" others (Support\Greeting).
        $hello = \AfricaGates\Support\Greeting::line($first, (int) $local->format('G'), 'u' . $userId, $local->format('Y-m-d'));
        return ['frequency' => 'days', 'days' => self::welcomeDays()]
            + self::card('welcome', 'pm:welcome', $hello,
                'Welcome back to Africa GATES. It is good to see you.', '/awards', 'See what is open', 'thumbs-up');
    }

    /**
     * The nominees this member's own votes went to, on live programmes. A free vote is hashed
     * from the account's address (VoteService::voterHash); flagged votes are not theirs.
     *
     * @return array<int, array{name:string, slug:string, status:string}>
     */
    private static function backed(string $email): array
    {
        try {
            $rows = DB::table('gates_votes as v')
                ->join('gates_nominees as n', 'n.id', '=', 'v.nominee_id')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
                ->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
                ->where('v.voter_email_hash', VoteService::voterHash($email))->where('v.fraud_flag', 0)
                ->where('p.is_active', 1)->whereNull('n.merged_into')
                ->distinct()->limit(30)->get(['n.id', 'n.name', 'p.slug', 'y.status'])->all();
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) $out[(int) $r->id] = ['name' => (string) $r->name, 'slug' => (string) $r->slug, 'status' => (string) $r->status];
        return $out;
    }

    /** @return array<string,mixed> the card SiteNotice draws */
    private static function card(string $kind, string $key, string $title, string $line, ?string $url, string $cta, string $art): array
    {
        $url = $url !== null ? SiteNotice::safeUrl($url) : null;
        return ['kind' => 'popup', 'dismiss' => true, 'key' => $key, 'stat' => 'p:' . $kind, 'personal' => true,
                'id' => 'm' . substr(sha1($key), 0, 12), 'title' => mb_substr($title, 0, Announcements::MAX_TITLE),
                'paras' => $line !== '' ? [$line] : [], 'image' => null, 'alt' => '', 'art' => SiteNotice::art($art),
                'url' => $url, 'cta' => $url !== null ? $cta : '', 'later' => 'Not now', 'frequency' => 'once'];
    }
}
