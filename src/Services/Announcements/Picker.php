<?php
declare(strict_types=1);

namespace AfricaGates\Services\Announcements;

use AfricaGates\Services\NomineeDetails;
use AfricaGates\Services\SiteNotice;
use AfricaGates\Services\SupporterRecord;
use AfricaGates\Services\VoteRecruit;
use AfricaGates\Services\VoteService;
use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\Speculative;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * WHICH CARD, IF ANY — the one choice behind the one pop-up (SiteNotice, site-notice.twig).
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * THE RULES, IN THE ORDER THEY ARE APPLIED
 * ══════════════════════════════════════════════════════════════════════════════
 *
 *  1. NEVER WHERE SOMEBODY IS DOING SOMETHING. Not on a flow page (a ballot — SiteNotice's own
 *     flag), and not on sign-in, verification, payment, checkout, donation or nomination pages
 *     ({@see NEVER}), and not while the cookie notice is asking — never two overlays at once.
 *     The browser half adds: never while a form on the page is being filled in.
 *  2. AT MOST ONE A VISIT. A visit is VisitTracker's: it ends after thirty idle minutes. Once a
 *     card has been drawn in a visit, no other is, whatever else qualifies.
 *  3. WHAT MATTERS MOST FIRST. A real moment about YOU (PersonalMoments — signed in), then a
 *     card staff aimed at somebody like you, then the season's greeting (by name, or without one
 *     for a visitor not signed in), then "welcome back" (at most once every few days, the lowest
 *     personal moment), then a card for everybody. Within a tier, staff priority, then the oldest.
 *     The settings pop-up that came before all of this is retired (owner, 27 Nov 2026).
 *  4. REMEMBERED, NOT REPEATED. A key is remembered on the member's account
 *     (`gates_announcement_seen`), or in the visitor's session; a closed card is never drawn
 *     to that person again, "once" means once, "daily" once a day, "visit" up to its cap.
 *     Staff can cap a card overall (`max_shows`), counted with the cap in the WHERE clause.
 *  5. A PAGE FETCHED AHEAD SPENDS NOTHING (Speculative): a hovered link is not a card seen.
 *
 * Drawn is not shown: the card arrives a few seconds after the page settles (longer on a
 * first visit), and only then is it counted as shown — by the browser, where measurement is
 * allowed (CookiePrefs). What is recorded here is what limits repetition, nothing more.
 */
final class Picker
{
    /** Where nobody is an audience for news. Prefix-matched. */
    public const NEVER = ['/account/login', '/account/register', '/account/verify', '/account/reset', '/account/forgot',
        '/account/confirm', '/account/otp', '/vote/verify', '/vote/paid', '/pay', '/checkout', '/shop/checkout', '/shop/cart',
        \AfricaGates\Support\GivingUrl::BASE, '/nominate', '/tickets', '/notice', '/status', '/claim', '/nominee/start'];

    /** A visit ends after this long idle — VisitTracker's figure, so "a visit" means one thing. */
    public const IDLE = 1800;

    /** How long after the page settles the card arrives, in ms; longer on a very first visit. */
    public const DELAY = 2500;
    public const DELAY_FIRST = 7000;

    private const S = 'annc';

    /**
     * Test seam: runs between choosing a capped card and spending its drawing — where another
     * visitor's request can take the last one. Null in production.
     */
    public static ?\Closure $beforeSpend = null;

    /** The card for this page, or null. Records what it draws. @return array<string,mixed>|null */
    public static function pick(string $path, bool $flow, ?array $settings = null, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        $path = '/' . ltrim((string) (parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        if ($flow || self::never($path)) return null;
        // NEVER WHILE THE COOKIE NOTICE IS ASKING. Two overlays at once is the one stacking the
        // pop-up design rules out (NN/g, "never stack"), and it happened: the card opened over
        // the notice on a visitor's first page. Returning before visit() also keeps the visit's
        // one card UNSPENT — drawn behind the notice it was charged and never seen, so the next
        // page, where it could have been read, had nothing.
        $consent = \AfricaGates\Services\CookiePrefs::current();
        if (is_array($consent) && !empty($consent['ask'])) return null;
        $ahead = Speculative::is();
        $v = self::visit($now, !$ahead);
        if ($v['shown'] === $v['start']) {               // one a visit…
            // …but SHOWN, not drawn. A card drawn on a page somebody left before its delay was
            // never seen; it is still OWED (the pop-up design, "seen means shown"), so the next
            // page of the same visit draws the same card again — not re-chosen, not re-spent
            // against any cap, not remembered twice. The browser's "shown" clears it (shown()).
            // It must STILL be a card this person would be given: a greeting they have since
            // dismissed ("not this year"), or a card staff paused, is not owed any more.
            $owed = $_SESSION[self::S]['owed'] ?? null;
            if (is_array($owed) && (int) ($owed['visit'] ?? 0) === $v['start'] && is_array($owed['card'] ?? null)) {
                $uid = self::userId();
                foreach (self::candidates($now, $path, $uid, $v) as $c) {
                    if ((string) $c['key'] === (string) ($owed['card']['key'] ?? '')) return CardLook::dress($owed['card'] + ['delay' => self::DELAY]);
                }
                unset($_SESSION[self::S]['owed']);
            }
            return null;
        }

        $uid = self::userId();
        $today = $now->copy()->setTimezone(DisplayTime::zone())->toDateString();
        $memory = $uid > 0 ? self::memory($uid) : [];

        foreach (self::candidates($now, $path, $uid, $v) as $c) {
            if (!self::allowed($c, $memory, $today)) continue;
            if (!$ahead) {
                if (isset($c['row_id']) && self::$beforeSpend !== null) (self::$beforeSpend)((int) $c['row_id']);
                if (isset($c['row_id']) && !self::spend((int) $c['row_id'])) continue;   // its overall cap is spent
                self::remember($c, $uid, $today, $now, $v);
            }
            $c['delay'] = $v['visits'] <= 1 && $v['pages'] <= 1 ? self::DELAY_FIRST : self::DELAY;
            unset($c['row_id']);
            if (!$ahead) {
                $owe = $c;
                unset($owe['delay']);
                $_SESSION[self::S]['owed'] = ['visit' => $v['start'], 'card' => $owe];
            }
            return CardLook::dress($c);
        }
        return null;
    }

    /**
     * Every card this person could be given now, MOST IMPORTANT FIRST — the order IS the rule:
     * a real moment about you; a card staff aimed at you; the season's greeting (by name if
     * signed in, without one if not); welcome back, at most once every few days; then a card
     * for everybody. Memory and caps are applied by the caller, not here.
     *
     * @return list<array<string,mixed>>
     */
    private static function candidates(Carbon $now, string $path, int $uid, array $v): array
    {
        [$targeted, $general] = self::staff($now, $path, $uid, $v);
        return array_merge($uid > 0 ? PersonalMoments::forUser($uid, $now) : [], $targeted,
            array_values(array_filter([PersonalMoments::season($uid, $now), $uid > 0 ? PersonalMoments::welcome($uid, $now) : null])),
            $general);
    }

    /**
     * The browser OPENED this card (announce.js, on show): it is no longer owed to this visit.
     * Memory, not measurement, so it is kept whatever CookiePrefs says about counting; only a
     * card drawn to this session can be cleared.
     */
    public static function shown(string $id): void
    {
        $owed = $_SESSION[self::S]['owed'] ?? null;
        if (is_array($owed) && (string) ($owed['card']['id'] ?? '') === $id && $id !== '') unset($_SESSION[self::S]['owed']);
    }

    /** A card closed by this person: never again for them. */
    public static function closed(string $id, ?Carbon $now = null): void
    {
        $key = (string) ($_SESSION[self::S]['drawn'][$id] ?? '');
        if ($key === '') return;
        self::shown($id);   // closed with no script still settles what the visit owed
        SiteNotice::hide($id);
        $uid = self::userId();
        if ($uid < 1 || !SchemaHas::table('gates_announcement_seen')) return;
        try {
            DB::table('gates_announcement_seen')->where('user_id', $uid)->where('ann_key', $key)
                ->update(['closed_at' => ($now ?? Carbon::now())->toDateTimeString()]);
        } catch (\Throwable) {
        }
    }

    /**
     * An event from the browser, counted only for a card drawn to THIS session, once per event
     * per card, and only where measurement is allowed (the caller asks CookiePrefs).
     */
    public static function event(string $id, string $event): bool
    {
        $stat = (string) ($_SESSION[self::S]['stat'][$id] ?? '');
        if ($stat === '' || !in_array($event, ['shown', 'pressed', 'closed'], true)) return false;
        if (!empty($_SESSION[self::S]['counted'][$id . ':' . $event])) return false;
        $_SESSION[self::S]['counted'][$id . ':' . $event] = 1;
        Announcements::count($stat, $event);
        return true;
    }

    public static function never(string $path): bool
    {
        foreach (self::NEVER as $p) {
            $base = rtrim($p, '/');
            if ($path === $base || str_starts_with($path, $base . '/')) return true;
        }
        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────

    /** The visit this page belongs to. @return array{start:int, shown:int, visits:int, pages:int} */
    private static function visit(Carbon $now, bool $write): array
    {
        $s = is_array($_SESSION[self::S] ?? null) ? $_SESSION[self::S] : [];
        $t = $now->getTimestamp();
        $start = (int) ($s['start'] ?? 0); $visits = (int) ($s['visits'] ?? 0); $pages = (int) ($s['pages'] ?? 0);
        if ($start === 0 || $t - (int) ($s['last'] ?? 0) > self::IDLE) { $start = $t; $visits++; $pages = 0; }
        $pages++;
        if ($write) $_SESSION[self::S] = array_merge($s, ['start' => $start, 'last' => $t, 'visits' => $visits, 'pages' => $pages]);
        return ['start' => $start, 'shown' => (int) ($s['shown'] ?? -1), 'visits' => $visits, 'pages' => $pages];
    }

    /** Live staff cards this visitor is in the audience for: [targeted, general]. @return array{0:list<array>, 1:list<array>} */
    private static function staff(Carbon $now, string $path, int $uid, array $v): array
    {
        if (!Announcements::ready()) return [[], []];
        $at = $now->toDateTimeString();
        try {
            $rows = DB::table('gates_announcements')->where('status', 'live')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
                ->where(fn ($q) => $q->whereNull('max_shows')->orWhereColumn('drawn', '<', 'max_shows'))
                ->orderByDesc('priority')->orderBy('id')->get()->all();
        } catch (\Throwable) {
            return [[], []];
        }
        $who = null;
        $targeted = []; $general = [];
        foreach ($rows as $r) {
            if ($r->audience !== 'everyone') {
                $who ??= self::who($uid);
                if (!self::inAudience($r, $path, $uid, $v, $who)) continue;
            }
            $c = Announcements::card($r) + ['frequency' => (string) $r->frequency, 'cap' => (int) $r->person_cap, 'row_id' => (int) $r->id];
            if ($r->audience === 'everyone') $general[] = $c; else $targeted[] = $c;
        }
        return [$targeted, $general];
    }

    /** @param array{voter:bool, nominee:bool, mobiliser:bool} $who */
    private static function inAudience(object $r, string $path, int $uid, array $v, array $who): bool
    {
        return match ((string) $r->audience) {
            'first'      => $v['visits'] <= 1,
            'returning'  => $v['visits'] >= 2,
            'members'    => $uid > 0,
            'voters'     => $who['voter'],
            'nominees'   => $who['nominee'],
            'mobilisers' => $who['mobiliser'],
            'programme'  => self::onProgramme($path, (int) ($r->programme_id ?? 0)),
            default      => true,
        };
    }

    /** What this visitor is, from records they are entitled to: asked once, only when a card needs it. */
    private static function who(int $uid): array
    {
        $out = ['voter' => !empty($_SESSION['vote_cast']) || !empty($_SESSION['vote_key']), 'nominee' => false, 'mobiliser' => false];
        $code = VoteRecruit::fromSession();
        if ($code === '' && !empty($_SESSION['vote_recruit']) && is_array($_SESSION['vote_recruit'])) $code = (string) reset($_SESSION['vote_recruit']);
        if ($code !== '' && (VoteRecruit::broughtByCode($code) ?? 0) > 0) $out['mobiliser'] = true;
        if ($uid < 1) return $out;
        try {
            $email = (string) (DB::table('gates_users')->where('id', $uid)->value('email') ?? '');
            if ($email !== '' && !$out['voter']) {
                $out['voter'] = DB::table('gates_votes as v')->join('gates_award_categories as c', 'c.id', '=', 'v.category_id')
                    ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
                    ->where('v.voter_email_hash', VoteService::voterHash($email))->where('y.status', 'voting')->exists();
            }
            if (NomineeDetails::ready()) {
                $out['nominee'] = array_filter(NomineeDetails::forUser($uid), static fn ($d) => !empty($d->nominee_id)) !== [];
            }
            if ($email !== '' && !$out['mobiliser']) $out['mobiliser'] = SupporterRecord::brought($email) > 0;
        } catch (\Throwable) {
        }
        return $out;
    }

    private static function onProgramme(string $path, int $programmeId): bool
    {
        if ($programmeId < 1) return false;
        try {
            $slug = (string) (DB::table('gates_award_programmes')->where('id', $programmeId)->where('is_active', 1)->value('slug') ?? '');
        } catch (\Throwable) {
            return false;
        }
        if ($slug === '') return false;
        foreach (['/vote/', '/awards/', '/results/'] as $p) {
            if ($path === $p . $slug || str_starts_with($path, $p . $slug . '/')) return true;
        }
        return false;
    }

    /** May this card be drawn to this person now? */
    private static function allowed(array $c, array $memory, string $today): bool
    {
        if (in_array((string) $c['id'], self::hiddenIds(), true)) return false;
        $key = (string) $c['key'];
        $m = $memory[$key] ?? ($_SESSION[self::S]['seen'][$key] ?? null);
        if ($m === null) return true;
        if (!empty($m['closed'])) return false;
        return match ((string) ($c['frequency'] ?? 'once')) {
            'daily' => (string) ($m['day'] ?? '') !== $today,
            // "At most once every N days" (welcome back): N days since the last time it showed.
            'days'  => (string) ($m['day'] ?? '') === '' || Carbon::parse((string) $m['day'])->addDays(max(1, (int) ($c['days'] ?? 7)))->toDateString() <= $today,
            'visit' => (int) ($m['n'] ?? 0) < (int) ($c['cap'] ?? 3),
            default => (int) ($m['n'] ?? 0) < 1,
        };
    }

    private static function remember(array $c, int $uid, string $today, Carbon $now, array $v): void
    {
        $key = (string) $c['key'];
        $seen = $_SESSION[self::S]['seen'][$key] ?? ['n' => 0, 'day' => ''];
        $_SESSION[self::S]['seen'][$key] = ['n' => (int) $seen['n'] + 1, 'day' => $today];
        $_SESSION[self::S]['seen'] = array_slice($_SESSION[self::S]['seen'], -40, null, true);
        $_SESSION[self::S]['shown'] = $v['start'];
        $_SESSION[self::S]['drawn'][(string) $c['id']] = $key;
        $_SESSION[self::S]['stat'][(string) $c['id']] = (string) $c['stat'];
        $_SESSION[self::S]['drawn'] = array_slice($_SESSION[self::S]['drawn'], -10, null, true);
        $_SESSION[self::S]['stat'] = array_slice($_SESSION[self::S]['stat'], -10, null, true);
        if ($uid < 1 || !SchemaHas::table('gates_announcement_seen')) return;
        try {
            DB::table('gates_announcement_seen')->insertOrIgnore(['user_id' => $uid, 'ann_key' => $key, 'shows' => 0, 'created_at' => $now->toDateTimeString()]);
            DB::table('gates_announcement_seen')->where('user_id', $uid)->where('ann_key', $key)->increment('shows', 1, ['last_on' => $today]);
        } catch (\Throwable) {
        }
    }

    /** One more draw against a card's overall cap — refused, atomically, once it is spent. */
    private static function spend(int $rowId): bool
    {
        try {
            return DB::table('gates_announcements')->where('id', $rowId)
                ->where(fn ($q) => $q->whereNull('max_shows')->orWhereColumn('drawn', '<', 'max_shows'))
                ->increment('drawn') > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array{n:int, day:string, closed:bool}> */
    private static function memory(int $uid): array
    {
        if (!SchemaHas::table('gates_announcement_seen')) return [];
        try {
            $out = [];
            foreach (DB::table('gates_announcement_seen')->where('user_id', $uid)->get() as $r) {
                $out[(string) $r->ann_key] = ['n' => (int) $r->shows, 'day' => (string) ($r->last_on ?? ''), 'closed' => $r->closed_at !== null];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    private static function hiddenIds(): array
    {
        $v = $_SESSION[SiteNotice::SESSION] ?? [];
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    private static function userId(): int
    {
        return (int) ($_SESSION['user_id'] ?? 0);
    }
}
