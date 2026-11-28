<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\Speculative;
use AfricaGates\Support\Translator;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * ══════════════════════════════════════════════════════════════════════════════
 * THE ANNOUNCEMENT POP-UP — ONE CARD PER VISIT (owner, 27 Nov 2026)
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * The one resolver for "which pop-up card does this page carry". It replaced the floating
 * operator card that SiteNotice drew on its own (17 Nov 2026), which is now the first of the
 * kinds below rather than a second system beside them.
 *
 * ── WHICH CARD (first match wins, then nothing else this visit) ──────────────
 *
 *   1  staff    the operator's pop-up (SiteNotice::popup — settings, unchanged). With an
 *               image it is the wide LAUNCH card with that image as its header; without, the
 *               staff card with the megaphone.
 *   2  target   a member whose nominee reached the vote target (CommunityReturnPool). The
 *               bottom sheet: the count runs to the target and the bar fills.
 *   3  moment   a member whose nominee reached a milestone in the last 14 days
 *               (NomineeMilestones, never a `quiet` one): shortlist, top three, the lead, a
 *               supporter count. The trophy.
 *   4  season   today's greeting from the operator's holiday rows (gates_holidays): for a
 *               member through HolidayTheme::forMember (their switch, their country, their
 *               "not this year"); for a visitor only the greetings meant for everyone.
 *   5  welcome  a member who has not had "welcome back" in seven days, on an account older
 *               than seven days. The thumbs-up.
 *
 * ── WHEN IT IS NOT SHOWN AT ALL ──────────────────────────────────────────────
 *
 *   · a flow page (a ballot, a checkout), /status, and the sign-in and register screens —
 *     somebody mid-task is not an audience (NN/g: never during a critical task);
 *   · a page fetched ahead of a click (Speculative) — a link hovered over is not a visit;
 *   · while the cookie notice is asking — never two overlays at once (NN/g: never stack);
 *   · on the page somebody lands on from a search engine — a card over the content they
 *     came for is what Google's guidance on intrusive dialogs describes;
 *   · once a card has been shown this visit (a visit ends after VISIT_IDLE with no page), or
 *     when this card was shown before (members:
 *     gates_popup_seen, on every device; visitors: their session).
 *
 * ── SEEN MEANS SHOWN ─────────────────────────────────────────────────────────
 *
 * A card is drawn into the page closed and opened by popup-card.js after its delay; the
 * script then posts /popup/seen. So a card somebody navigated away from before it opened is
 * still owed to them, and a browser with no script is never charged a card it never saw.
 */
final class PopupCard
{
    /** The kinds, in the order they win. */
    public const ORDER = ['staff', 'target', 'moment', 'season', 'welcome'];

    /** Every key this service mints, and nothing else reaches the table or the session. */
    public const KEY = '/^(m[a-f0-9]{12}|t\d{1,10}-\d{1,10}|n\d{1,12}|s[a-z-]{2,24}\d{4}|welcome)$/';

    /** Milliseconds after load: the first page of a visit waits longer (owner's spec). */
    public const DELAY = 2500;
    public const DELAY_FIRST = 7000;

    /** A milestone older than this is not news any more. */
    public const MOMENT_DAYS = 14;

    /** "Welcome back" returns at most this often. */
    public const WELCOME_DAYS = 7;

    /**
     * A VISIT ENDS after this long with no page. The session cannot be the visit here: it
     * lives as long as its cookie (Support\SessionStore, seven days), so "one card per visit"
     * keyed on the session alone meant one card a WEEK — a member shown "welcome back" on
     * Monday got no greeting or staff announcement until the next one, and the longer
     * first-page delay applied once a week. Thirty minutes idle is the usual analytics line
     * for where one visit stops and the next begins. Cards already SEEN stay seen.
     */
    public const VISIT_IDLE = 1800;

    private const SESSION = 'ag_popup';

    /** Never on these paths or under them. */
    private const NEVER = ['/status', '/account/login', '/account/register', '/account/forgot', '/account/reset',
                           '/account/verify', '/checkout', '/n/confirm', '/vote/verify', '/admin', '/judge', '/org/login'];

    /** Hosts whose referral means "landed from a search result". */
    private const SEARCH = ['google.', 'bing.com', 'duckduckgo.com', 'search.yahoo.', 'yandex.', 'baidu.com', 'ecosia.org'];

    /** Picture for each kind: path, width, height (the intrinsic size, so nothing jumps). */
    public const ART = [
        'staff'   => ['/assets/img/popup/megaphone.webp', 900, 750],
        'launch'  => ['/assets/img/popup/gates.webp', 800, 600],
        'target'  => ['/assets/img/popup/target.webp', 765, 699],
        'moment'  => ['/assets/img/popup/trophy.webp', 593, 600],
        'season'  => ['/assets/img/popup/santa.webp', 759, 512],
        'welcome' => ['/assets/img/popup/thumbs-up.webp', 637, 640],
    ];

    /**
     * The card this page carries, or null. Counts the page as one of the visit's pages.
     *
     * @return array<string,mixed>|null
     */
    public static function forPage(string $path = '/', bool $flow = false, ?string $referer = null): ?array
    {
        $path = '/' . ltrim((string) (parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        if (Speculative::is()) return null;

        $state = self::state();
        $now = time();
        if ($state['at'] > 0 && $now - $state['at'] > self::VISIT_IDLE) {
            $state['pages'] = 0;
            $state['shown'] = '';
        }
        $first = $state['pages'] === 0;
        $state['pages']++;
        $state['at'] = $now;
        self::save($state);

        if ($flow || $state['shown'] !== '' || self::never($path)) return null;
        $c = CookiePrefs::current();
        if (is_array($c) && !empty($c['ask'])) return null;
        if ($first && self::fromSearch($referer ?? (string) ($_SERVER['HTTP_REFERER'] ?? ''))) return null;

        $userId = (int) ($_SESSION['user_id'] ?? 0);
        foreach (self::ORDER as $kind) {
            $card = match ($kind) {
                'staff'   => self::staff(),
                'target'  => $userId > 0 ? self::target($userId) : null,
                'moment'  => $userId > 0 ? self::moment($userId) : null,
                'season'  => self::season($userId),
                'welcome' => $userId > 0 ? self::welcome($userId) : null,
            };
            if ($card === null || self::seen($card['key'], $userId)) continue;
            $card['delay'] = $first ? self::DELAY_FIRST : self::DELAY;
            return $card;
        }
        return null;
    }

    /** popup-card.js reports the card opened. Members: the table; visitors: the session. */
    public static function markSeen(string $key, ?int $userId = null, ?Carbon $now = null): bool
    {
        if (!preg_match(self::KEY, $key)) return false;
        $userId ??= (int) ($_SESSION['user_id'] ?? 0);
        $state = self::state();
        $state['shown'] = $key;
        if (!in_array($key, $state['seen'], true)) $state['seen'][] = $key;
        $state['seen'] = array_slice($state['seen'], -20);
        self::save($state);

        if ($userId > 0 && SchemaHas::table('gates_popup_seen')) {
            try {
                DB::table('gates_popup_seen')->updateOrInsert(['user_id' => $userId, 'card_key' => $key],
                    ['seen_at' => ($now ?? Carbon::now())->toDateTimeString()]);
            } catch (\Throwable) {
                // The session still holds it for this visit; a card shown twice is decoration.
            }
        }
        return true;
    }

    // ── the five kinds ───────────────────────────────────────────────────────

    /** @return array<string,mixed>|null */
    public static function staff(): ?array
    {
        $p = SiteNotice::popup();
        if ($p === null) return null;
        $launch = $p['image'] !== null;
        return self::card($launch ? 'launch' : 'staff', $p['id'], [
            'tone'    => $launch ? 'gold' : 'green',
            'eyebrow' => $launch ? Translator::t('New on Africa GATES') : Translator::t('Announcement'),
            'title'   => $p['title'],
            'paras'   => $p['paras'],
            'cta'     => $p['url'] !== null ? ['label' => Translator::t($p['cta']), 'href' => $p['url']] : null,
            'art'     => $launch ? [$p['image'], 0, 0] : self::ART['staff'],
            'alt'     => $launch ? $p['alt'] : '',
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function target(int $userId): ?array
    {
        foreach (self::nominees($userId) as $n) {
            try {
                if (!CommunityReturnPool::applies($n['cycle'])) continue;
                $p = CommunityReturnPool::progress($n['cycle']);
            } catch (\Throwable) {
                continue;
            }
            foreach ($p['rows'] as $r) {
                if ($r['id'] !== $n['id'] || !$r['reached'] || $p['target'] < 1) continue;
                return self::card('target', 't' . $n['id'] . '-' . $n['cycle'], [
                    'tone'    => 'gold',
                    'eyebrow' => Translator::t('Vote target'),
                    'title'   => Translator::t('Target reached, %first%!', ['%first%' => $n['first']]),
                    'paras'   => [Translator::t('You hit the vote target in %category%, so you now share in the target pool.',
                                    ['%category%' => $n['category']])],
                    'cta'     => ['label' => Translator::t('Share the news'), 'href' => $n['href']],
                    'art'     => self::ART['target'],
                    'meter'   => ['label' => Translator::t('Votes counted'), 'value' => min($r['votes'], $p['target']), 'of' => $p['target']],
                ]);
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public static function moment(int $userId, ?Carbon $now = null): ?array
    {
        $since = ($now ?? Carbon::now())->copy()->subDays(self::MOMENT_DAYS)->toDateTimeString();
        foreach (self::nominees($userId) as $n) {
            foreach (NomineeMilestones::forNominee($n['id']) as $m) {
                if ((int) $m->quiet === 1 || (string) $m->reached_at < $since) continue;
                $title = match ((string) $m->kind) {
                    'shortlist' => 'Shortlisted, %first%!',
                    'top3'      => 'Top three, %first%!',
                    'lead'      => 'You are leading, %first%!',
                    'people'    => '%n% supporters, %first%!',
                    default     => null,
                };
                if ($title === null) continue;
                return self::card('moment', 'n' . (int) $m->id, [
                    'tone'    => 'gold',
                    'eyebrow' => Translator::t('Your nomination'),
                    'title'   => Translator::t($title, ['%first%' => $n['first'], '%n%' => number_format((int) $m->value)]),
                    'paras'   => [Translator::t('Your card and caption are ready to post, sized for your status and your feed.')],
                    'cta'     => ['label' => Translator::t('Get my card'), 'href' => $n['href']],
                    'art'     => self::ART['moment'],
                ]);
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    public static function season(int $userId, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        $year = (int) $now->copy()->setTimezone(DisplayTime::zone())->format('Y');
        $v = $userId > 0
            ? HolidayTheme::forMember($userId, $_SERVER['HTTP_CF_IPCOUNTRY'] ?? null, $now)
            : self::everyoneGreeting($now);
        if ($v === null) return null;
        return self::card('season', 's' . $v['slug'] . $year, [
            'tone'    => 'green',
            'eyebrow' => Translator::t('Season’s greetings'),
            'title'   => $v['greeting'],
            'paras'   => [$v['line']],
            // A greeting is not a sales moment: its own link where the theme has one, and
            // otherwise one tonal "Thank you" that closes it (spec: "no link, no fake button").
            'cta'     => $v['cta'] !== '' ? ['label' => $v['cta'], 'href' => $v['href']] : null,
            'dismiss' => Translator::t('Thank you'),
            'art'     => $v['slug'] === 'christmas' ? self::ART['season'] : null,
            'theme'   => $v['slug'],
        ]);
    }

    /** @return array<string,mixed>|null */
    public static function welcome(int $userId, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();
        try {
            $u = DB::table('gates_users')->where('id', $userId)->first(['id', 'name', 'created_at']);
            if (!$u || Carbon::parse((string) $u->created_at)->gt($now->copy()->subDays(self::WELCOME_DAYS))) return null;
            if (SchemaHas::table('gates_popup_seen')) {
                $last = DB::table('gates_popup_seen')->where(['user_id' => $userId, 'card_key' => 'welcome'])->value('seen_at');
                if ($last && Carbon::parse((string) $last)->gt($now->copy()->subDays(self::WELCOME_DAYS))) return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $hour  = (int) $now->copy()->setTimezone(DisplayTime::zone())->format('G');
        $first = HolidayTheme::firstName((string) $u->name);
        $title = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        return self::card('welcome', 'welcome', [
            'tone'    => 'green',
            'eyebrow' => Translator::t('Welcome back'),
            'title'   => $first !== '' ? Translator::t($title . ', %first%', ['%first%' => $first]) : Translator::t($title),
            'paras'   => [Translator::t('Welcome back to Africa GATES. It is good to see you.')],
            'cta'     => ['label' => Translator::t('See what is open'), 'href' => '/discover'],
            'art'     => self::ART['welcome'],
        ]);
    }

    // ── the pieces ───────────────────────────────────────────────────────────

    /** One view model, the shape the partial draws. @return array<string,mixed> */
    private static function card(string $kind, string $key, array $v): array
    {
        return [
            'kind'    => $kind,
            'key'     => $key,
            'style'   => match ($kind) { 'launch' => 'launch', 'target' => 'sheet', default => 'card' },
            'tone'    => $v['tone'] ?? 'green',
            'eyebrow' => (string) ($v['eyebrow'] ?? ''),
            'title'   => (string) $v['title'],
            'paras'   => array_values(array_filter(array_map('strval', $v['paras'] ?? []), 'strlen')),
            'cta'     => $v['cta'] ?? null,
            'dismiss' => (string) ($v['dismiss'] ?? Translator::t('Not now')),
            'art'     => $v['art'] ?? null,
            'alt'     => (string) ($v['alt'] ?? ''),
            'meter'   => $v['meter'] ?? null,
            'theme'   => (string) ($v['theme'] ?? ''),
        ];
    }

    /**
     * The approved nominees this member holds, with what the cards need.
     *
     * @return list<array{id:int, cycle:int, first:string, category:string, href:string}>
     */
    private static function nominees(int $userId): array
    {
        $out = [];
        try {
            foreach (NomineeDetails::forUser($userId) as $d) {
                if (!(int) ($d->nominee_id ?? 0)) continue;
                $cycle = (int) DB::table('gates_nominees as n')->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                    ->where('n.id', (int) $d->nominee_id)->whereIn('n.status', ['approved', 'winner', 'runner_up'])->value('c.cycle_id');
                if ($cycle < 1) continue;
                $out[] = ['id' => (int) $d->nominee_id, 'cycle' => $cycle,
                          'first' => HolidayTheme::firstName((string) ($d->name ?? '')) ?: Translator::t('friend'),
                          'category' => (string) ($d->category ?? ''), 'href' => NomineeDetails::href($d)];
            }
        } catch (\Throwable) {
            return [];
        }
        return $out;
    }

    /** Today's greeting meant for everyone (no country), for a visitor who is not signed in. */
    private static function everyoneGreeting(Carbon $now): ?array
    {
        if (!SchemaHas::table('gates_holidays')) return null;
        $today = $now->copy()->setTimezone(DisplayTime::zone())->toDateString();
        try {
            $r = DB::table('gates_holidays')->where('active', 1)->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)
                ->whereIn('slug', array_keys(HolidayTheme::THEMES))
                ->where(static fn ($w) => $w->whereNull('country_code')->orWhere('country_code', ''))
                ->orderByDesc('starts_on')->orderByDesc('id')->first();
        } catch (\Throwable) {
            return null;
        }
        if (!$r) return null;
        $v = HolidayTheme::view((string) $r->slug, '', (int) substr($today, 0, 4));
        // A visitor has no first name: "Merry Christmas" rather than "Merry Christmas, friend".
        $v['greeting'] = trim((string) preg_replace('/,\s*' . preg_quote(Translator::t('friend'), '/') . '\s*$/u', '', $v['greeting']));
        return $v;
    }

    private static function seen(string $key, int $userId): bool
    {
        if (in_array($key, self::state()['seen'], true) || SiteNotice::wasHidden($key)) return true;
        if ($userId < 1 || $key === 'welcome' || !SchemaHas::table('gates_popup_seen')) return false;
        try {
            return DB::table('gates_popup_seen')->where(['user_id' => $userId, 'card_key' => $key])->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private static function never(string $path): bool
    {
        foreach (self::NEVER as $p) if ($path === $p || str_starts_with($path, $p . '/')) return true;
        return false;
    }

    public static function fromSearch(string $referer): bool
    {
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        if ($host === '') return false;
        foreach (self::SEARCH as $s) if (str_contains($host, $s)) return true;
        return false;
    }

    /** @return array{pages:int, at:int, shown:string, seen:list<string>} */
    private static function state(): array
    {
        $s = $_SESSION[self::SESSION] ?? [];
        return ['pages' => (int) ($s['pages'] ?? 0), 'at' => (int) ($s['at'] ?? 0), 'shown' => (string) ($s['shown'] ?? ''),
                'seen' => array_values(array_filter((array) ($s['seen'] ?? []), 'is_string'))];
    }

    private static function save(array $state): void
    {
        if (session_status() === PHP_SESSION_DISABLED) return;
        $_SESSION[self::SESSION] = $state;
    }
}
