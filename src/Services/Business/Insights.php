<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Support\Like;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * WHO CAME TO A NOMINEE'S PAGES, FROM WHERE — for the nominee, on their own page.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * WHAT IS COUNTED, SAID AS PLAINLY AS THE SCREEN SAYS IT
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * `gates_visits` (VisitTracker) is one row per VISIT and records the page it LANDED on. So a
 * visit counts here when it started on the nominee's vote page (or one of its share pages —
 * the flier, the poster, the press kit) or on their registry profile: the people their links
 * brought. A reader who arrived on the home page and clicked through is not counted, and the
 * screen says so rather than presenting a lower bound as the whole.
 *
 * Nothing new is tracked for this. The visit row already exists, already honours
 * {@see \AfricaGates\Services\CookiePrefs} (a visitor who said no is never written), already
 * leaves out bots, previews and our own staff, and already keeps only the path — never the
 * query, which carries passes and tokens. This reads it, filtered to the nominee's paths.
 *
 * ── THE SOURCES ─────────────────────────────────────────────────────────────
 *
 * VisitTracker already folds a referrer to a name (`l.facebook.com` → `facebook`), and a
 * `utm_source` wins over the referrer. {@see BUCKETS} folds that once more into the eight a
 * nominee acts on, in SQL, so the counting happens in one grouped query and not in a loop.
 * "Your own tagged links" are visits whose `utm_medium` is {@see SHARE_MEDIUM}: the links the
 * nominee copies from this screen, so a share they made is told apart from one they did not.
 */
final class Insights
{
    /** The `utm_medium` on the links a nominee copies from their own screen. */
    public const SHARE_MEDIUM = 'nominee-share';

    /** Bucket => the folded `source` values VisitTracker writes that belong to it. */
    public const BUCKETS = [
        'whatsapp'  => ['whatsapp', 'wa'],
        'instagram' => ['instagram', 'ig'],
        'facebook'  => ['facebook', 'fb'],
        'x'         => ['x', 'twitter'],
        'tiktok'    => ['tiktok'],
        'direct'    => ['direct'],
        'search'    => ['google', 'bing', 'yahoo', 'duckduckgo', 'search'],
    ];

    public const LABELS = [
        'whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'x' => 'X',
        'tiktok' => 'TikTok', 'direct' => 'Direct or an app', 'search' => 'Search', 'other' => 'Everywhere else',
    ];

    /**
     * The nominee's last 7 and 30 days.
     *
     * @return array{sources:list<array{key:string,label:string,d7:int,d30:int}>, pages:array{vote:array{d7:int,d30:int},profile:array{d7:int,d30:int}},
     *               visits:array{d7:int,d30:int}, shared:array{d7:int,d30:int}, votes:array{d7:int,d30:int}, enquiries:array{d7:int,d30:int},
     *               tracked:bool, links:list<array{key:string,label:string,href:string}>}
     */
    public static function forNominee(int $nomineeId, ?string $site = null): array
    {
        $zero = ['d7' => 0, 'd30' => 0];
        $out = ['sources' => [], 'pages' => ['vote' => $zero, 'profile' => $zero], 'visits' => $zero, 'shared' => $zero,
                'votes' => $zero, 'enquiries' => $zero, 'links' => [],
                // Off in /admin/settings, the table says nothing — and the screen says why.
                'tracked' => SchemaHas::table('gates_visits') && \AfricaGates\Services\VisitTracker::enabled()];
        foreach (self::LABELS as $k => $l) $out['sources'][$k] = ['key' => $k, 'label' => $l, 'd7' => 0, 'd30' => 0];

        $since30 = Carbon::now()->subDays(30)->toDateTimeString();
        $since7  = Carbon::now()->subDays(7)->toDateTimeString();
        $paths = self::paths($nomineeId);

        if ($out['tracked'] && $paths['vote'] !== '') {
            [$caseSql, $caseBind] = self::bucketCase();
            $q = DB::table('gates_visits')->where('created_at', '>=', $since30);
            self::pathFilter($q, $paths);
            $isProfile = $paths['profile'] !== '' ? 'CASE WHEN landing_path = ? THEN 1 ELSE 0 END' : '0';
            $bind = array_merge($caseBind, $paths['profile'] !== '' ? [$paths['profile']] : [], [$since7, self::SHARE_MEDIUM, $since7, self::SHARE_MEDIUM]);
            try {
                $rows = $q->selectRaw("$caseSql AS bucket, $isProfile AS on_profile,
                        SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS d7, COUNT(*) AS d30,
                        SUM(CASE WHEN medium = ? AND created_at >= ? THEN 1 ELSE 0 END) AS s7,
                        SUM(CASE WHEN medium = ? THEN 1 ELSE 0 END) AS s30", $bind)
                    // By ALIAS, both engines accept it. Repeating the CASE with fresh `?`
                    // markers is two different expressions to a server-side prepare, which
                    // ONLY_FULL_GROUP_BY then refuses.
                    ->groupBy('bucket', 'on_profile')
                    ->get();
            } catch (\Throwable $e) {
                error_log('[insights] visits: ' . $e->getMessage());
                $rows = [];
            }
            foreach ($rows as $r) {
                $b = isset($out['sources'][(string) $r->bucket]) ? (string) $r->bucket : 'other';
                $d7 = (int) $r->d7; $d30 = (int) $r->d30;
                $out['sources'][$b]['d7'] += $d7; $out['sources'][$b]['d30'] += $d30;
                $page = (int) $r->on_profile === 1 ? 'profile' : 'vote';
                $out['pages'][$page]['d7'] += $d7; $out['pages'][$page]['d30'] += $d30;
                $out['visits']['d7'] += $d7; $out['visits']['d30'] += $d30;
                $out['shared']['d7'] += (int) $r->s7; $out['shared']['d30'] += (int) $r->s30;
            }
        }

        // Votes cast for them — ballot rows, the ledger, never the denormalised counter.
        try {
            $v = DB::table('gates_votes')->where('nominee_id', $nomineeId)->where('voted_at', '>=', $since30)
                ->selectRaw('SUM(CASE WHEN voted_at >= ? THEN 1 ELSE 0 END) AS d7, COUNT(*) AS d30', [$since7])->first();
            $out['votes'] = ['d7' => (int) ($v->d7 ?? 0), 'd30' => (int) ($v->d30 ?? 0)];
        } catch (\Throwable) {
        }

        if (Enquiries::ready()) {
            try {
                $e = Enquiries::scope(DB::table('gates_nominee_enquiries'), $nomineeId)->where('created_at', '>=', $since30)
                    ->selectRaw('SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) AS d7, COUNT(*) AS d30', [$since7])->first();
                $out['enquiries'] = ['d7' => (int) ($e->d7 ?? 0), 'd30' => (int) ($e->d30 ?? 0)];
            } catch (\Throwable) {
            }
        }

        // Most first, so the channel that works is the one read first; empty ones go last.
        $out['sources'] = array_values($out['sources']);
        usort($out['sources'], static fn ($a, $b) => [$b['d30'], $b['d7']] <=> [$a['d30'], $a['d7']]);
        $out['links'] = self::taggedLinks($nomineeId, $site);
        return $out;
    }

    /**
     * The nominee's vote page as copyable links, one per channel, each tagged so a visit it
     * brings is told apart. VisitTracker reads `utm_source`/`utm_medium` from the landing
     * request and stores them, and drops the rest of the query.
     *
     * @return list<array{key:string,label:string,href:string}>
     */
    public static function taggedLinks(int $nomineeId, ?string $site = null): array
    {
        $path = NomineeUrl::path($nomineeId);
        if ($path === '/vote') return [];
        $base = rtrim($site ?? \AfricaGates\Support\SiteUrl::base(), '/') . $path;
        $out = [];
        foreach (['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'x' => 'X', 'tiktok' => 'TikTok'] as $k => $l) {
            $out[] = ['key' => $k, 'label' => $l, 'href' => $base . '?utm_source=' . $k . '&utm_medium=' . self::SHARE_MEDIUM];
        }
        return $out;
    }

    /**
     * The landing paths that are this nominee's: their vote page (any name segment, and its
     * share pages under it) and their registry profile when they stand as one.
     *
     * @return array{vote:string, profile:string}
     */
    public static function paths(int $nomineeId): array
    {
        $vote = NomineeUrl::path($nomineeId);
        $out = ['vote' => $vote !== '/vote' ? preg_replace('~/\d+(-[^/]*)?$~', '/' . $nomineeId, $vote) : '', 'profile' => ''];
        try {
            $slug = DB::table('gates_nominees as n')->join('gates_profiles as p', 'p.id', '=', 'n.profile_id')
                ->where('n.id', $nomineeId)->where('p.status', 'approved')->value('p.slug');
            if ($slug) $out['profile'] = '/registry/' . $slug;
        } catch (\Throwable) {
        }
        return $out;
    }

    /**
     * `/vote/{p}/{id}` exactly, `/vote/{p}/{id}-…` and `/vote/{p}/{id}/…`, and the profile.
     * Prefixes through Like (the `!` escape both engines read the same way), so a programme
     * slug can never become a wildcard.
     */
    private static function pathFilter(object $q, array $paths): void
    {
        $q->where(function ($w) use ($paths) {
            $w->where('landing_path', $paths['vote'])
              ->orWhereRaw(Like::clause('landing_path'), [Like::esc($paths['vote']) . '-%'])
              ->orWhereRaw(Like::clause('landing_path'), [Like::esc($paths['vote']) . '/%']);
            if ($paths['profile'] !== '') $w->orWhere('landing_path', $paths['profile']);
        });
    }

    /** @return array{0:string, 1:list<string>} a CASE folding `source` into a bucket, and its bindings */
    private static function bucketCase(): array
    {
        $sql = 'CASE';
        $bind = [];
        foreach (self::BUCKETS as $bucket => $sources) {
            $sql .= ' WHEN LOWER(source) IN (' . implode(',', array_fill(0, count($sources), '?')) . ') THEN ?';
            array_push($bind, ...$sources);
            $bind[] = $bucket;
        }
        return [$sql . " ELSE 'other' END", $bind];
    }
}
