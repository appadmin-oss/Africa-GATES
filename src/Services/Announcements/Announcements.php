<?php
declare(strict_types=1);

namespace AfricaGates\Services\Announcements;

use AfricaGates\Services\SiteNotice;
use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * WHAT STAFF WRITE FOR THE POP-UP (`/admin/announcements`), and the counts that come back.
 *
 * One card system: these rows are candidates for the SAME card SiteNotice has always drawn
 * (partials/site-notice.twig) — {@see Picker} chooses which, never two at once. The card's
 * shape is the one the settings pop-up had: art or a picture, a headline, a line, one action.
 *
 * ── WHAT A ROW MAY SAY ───────────────────────────────────────────────────────
 *
 * Plain text, capped (a card read in one breath on a phone). ONE action, to a path on this
 * site or an https address ({@see SiteNotice::safeUrl()}, the rule every notice link already
 * meets). A picture is a path or https address with its alt text, or one of the built-in
 * illustrations ({@see SiteNotice::artChoices()}). Times are typed in the platform's own zone
 * (Lagos) and stored in UTC, by DisplayTime — the half of a deadline that is easy to get wrong.
 */
final class Announcements
{
    public const AUDIENCES = [
        'everyone'   => 'Everyone',
        'first'      => 'First-time visitors',
        'returning'  => 'Returning visitors',
        'members'    => 'Signed-in members',
        'voters'     => 'People who have voted this edition',
        'nominees'   => 'Nominees',
        'mobilisers' => 'Supporters who brought people to vote',
        'programme'  => 'People on one award’s pages',
    ];

    public const FREQUENCIES = [
        'once'  => 'Once per person',
        'daily' => 'At most once a day',
        'visit' => 'Once a visit, up to a limit per person',
    ];

    public const STATUSES = ['draft' => 'Draft', 'live' => 'Live', 'paused' => 'Paused'];

    public const MAX_TITLE = 90;
    public const MAX_LINE  = 200;

    public static function ready(): bool
    {
        return SchemaHas::table('gates_announcements') && SchemaHas::table('gates_announcement_stats');
    }

    /** The retired settings pop-up's fields, read once by {@see adoptLegacyPopup()} and nowhere else. */
    public const LEGACY_KEYS = ['on' => 'announce_popup', 'title' => 'announce_title', 'body' => 'announce_body',
                                'image' => 'announce_image', 'alt' => 'announce_image_alt', 'art' => 'announce_art'];

    /** Marks the adoption done, so a re-run of the migration adopts nothing twice. */
    public const LEGACY_ADOPTED = 'announce_popup_adopted';

    /**
     * THE RETIRED SETTINGS POP-UP, ADOPTED ONCE AS A PAUSED CARD (owner, 27 Nov 2026).
     *
     * Where the old card was switched on with a title — a message somebody meant to run — it
     * becomes a card here, PAUSED, so staff choose to run it rather than it changing how it
     * behaves under them. Its link and button words are the banner's (as they were). The
     * switch is turned off and a marker set, so this happens once. Returns the new id, or 0.
     */
    public static function adoptLegacyPopup(): int
    {
        if (!self::ready()) return 0;
        try {
            $s = DB::table('gates_settings')->whereIn('key_name', array_merge(array_values(self::LEGACY_KEYS), [self::LEGACY_ADOPTED],
                    array_values(SiteNotice::KEYS)))->pluck('value', 'key_name')->map(fn ($v) => (string) $v)->all();
        } catch (\Throwable) {
            return 0;
        }
        if (($s[self::LEGACY_ADOPTED] ?? '') === '1') return 0;
        $id = 0;
        $title = trim((string) ($s[self::LEGACY_KEYS['title']] ?? ''));
        if (trim((string) ($s[self::LEGACY_KEYS['on']] ?? '')) === '1' && $title !== '') {
            $a = SiteNotice::announcement($s);
            $body = trim(preg_replace('/\s+/u', ' ', (string) ($s[self::LEGACY_KEYS['body']] ?? '')) ?? '');
            $image = SiteNotice::safeUrl((string) ($s[self::LEGACY_KEYS['image']] ?? ''));
            $alt = trim((string) ($s[self::LEGACY_KEYS['alt']] ?? ''));
            $now = Carbon::now()->toDateTimeString();
            $id = (int) DB::table('gates_announcements')->insertGetId([
                'title' => mb_substr($title, 0, self::MAX_TITLE), 'line' => mb_substr($body, 0, self::MAX_LINE),
                'art' => isset(SiteNotice::artChoices()[(string) ($s[self::LEGACY_KEYS['art']] ?? '')]) ? (string) $s[self::LEGACY_KEYS['art']] : null,
                // A picture with no description cannot be kept as one: the art takes its place.
                'image' => $image !== null && $alt !== '' ? $image : null, 'image_alt' => $image !== null && $alt !== '' ? mb_substr($alt, 0, 200) : null,
                'action_label' => $a !== null && $a['url'] !== null ? mb_substr($a['cta'], 0, 40) : '', 'action_url' => $a['url'] ?? null,
                'audience' => 'everyone', 'frequency' => 'once', 'priority' => 0, 'person_cap' => 3,
                'status' => 'paused', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        foreach ([self::LEGACY_KEYS['on'] => '0', self::LEGACY_ADOPTED => '1'] as $k => $v) {
            DB::table('gates_settings')->updateOrInsert(['key_name' => $k], ['value' => $v]);
        }
        return $id;
    }

    /** The key a row is counted and remembered under. */
    public static function key(int $id): string
    {
        return 'a:' . $id;
    }

    /**
     * Validate the form. Times typed in the platform's zone, stored in UTC.
     *
     * @return array{ok:bool, row?:array<string,mixed>, error?:string}
     */
    public static function validate(array $in): array
    {
        $clip = static fn (string $k, int $max): string => mb_substr(trim(preg_replace('~\s+~u', ' ', strip_tags((string) ($in[$k] ?? ''))) ?? ''), 0, $max);
        $title = $clip('title', self::MAX_TITLE);
        if ($title === '') return ['ok' => false, 'error' => 'Give it a headline.'];
        $label = $clip('action_label', 40);
        $urlRaw = trim((string) ($in['action_url'] ?? ''));
        $url = $urlRaw === '' ? null : SiteNotice::safeUrl($urlRaw);
        if ($urlRaw !== '' && $url === null) return ['ok' => false, 'error' => 'The action’s link must be a path on this site (starting /) or an https:// address.'];
        if (($url === null) !== ($label === '')) return ['ok' => false, 'error' => 'An action needs both its words and its link — or neither.'];
        $imgRaw = trim((string) ($in['image'] ?? ''));
        $image = $imgRaw === '' ? null : SiteNotice::safeUrl($imgRaw);
        if ($imgRaw !== '' && $image === null) return ['ok' => false, 'error' => 'The picture must be a path on this site or an https:// address.'];
        $alt = $clip('image_alt', 200);
        if ($image !== null && $alt === '') return ['ok' => false, 'error' => 'Say what the picture shows, for people who cannot see it.'];
        $art = (string) ($in['art'] ?? '');
        $art = isset(SiteNotice::artChoices()[$art]) ? $art : null;
        $aud = (string) ($in['audience'] ?? 'everyone');
        if (!isset(self::AUDIENCES[$aud])) return ['ok' => false, 'error' => 'Choose who it is for.'];
        $pid = (int) ($in['programme_id'] ?? 0);
        if ($aud === 'programme' && ($pid < 1 || !DB::table('gates_award_programmes')->where('id', $pid)->where('is_active', 1)->exists())) {
            return ['ok' => false, 'error' => 'Choose the award whose pages it shows on.'];
        }
        $freq = (string) ($in['frequency'] ?? 'once');
        if (!isset(self::FREQUENCIES[$freq])) return ['ok' => false, 'error' => 'Choose how often a person may see it.'];
        $from = DisplayTime::toStored((string) ($in['starts_at'] ?? ''));
        $to = DisplayTime::toStored((string) ($in['ends_at'] ?? ''));
        if ($from !== null && $to !== null && $to <= $from) return ['ok' => false, 'error' => 'It has to end after it starts.'];
        $max = trim((string) ($in['max_shows'] ?? ''));
        return ['ok' => true, 'row' => [
            'title' => $title, 'line' => $clip('line', self::MAX_LINE), 'art' => $art, 'image' => $image, 'image_alt' => $image !== null ? $alt : null,
            'action_label' => $label, 'action_url' => $url, 'later_label' => $clip('later_label', 30) ?: null,
            'audience' => $aud, 'programme_id' => $aud === 'programme' ? $pid : null,
            'starts_at' => $from, 'ends_at' => $to,
            'priority' => max(-100, min(100, (int) ($in['priority'] ?? 0))), 'frequency' => $freq,
            'person_cap' => max(1, min(20, (int) ($in['person_cap'] ?? 3))),
            'max_shows' => $max !== '' && ctype_digit($max) && (int) $max > 0 ? min(10_000_000, (int) $max) : null,
        ]];
    }

    /** @return array{ok:bool, id?:int, error?:string} */
    public static function save(array $in, ?int $id, int $adminId): array
    {
        if (!self::ready()) return ['ok' => false, 'error' => 'Run the latest setup step to add the announcements table.'];
        $v = self::validate($in);
        if (!$v['ok']) return $v;
        $now = Carbon::now()->toDateTimeString();
        if ($id) {
            DB::table('gates_announcements')->where('id', $id)->update($v['row'] + ['updated_at' => $now]);
            return ['ok' => true, 'id' => $id];
        }
        $new = (int) DB::table('gates_announcements')->insertGetId($v['row'] + ['status' => 'draft', 'created_by' => $adminId ?: null,
            'created_at' => $now, 'updated_at' => $now]);
        return ['ok' => true, 'id' => $new];
    }

    public static function setStatus(int $id, string $status): bool
    {
        if (!isset(self::STATUSES[$status]) || !self::ready()) return false;
        return DB::table('gates_announcements')->where('id', $id)->update(['status' => $status, 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
    }

    /** The row as the card draws it (partials/announce-card.twig). */
    public static function card(object $r): array
    {
        $art = $r->image ? null : SiteNotice::art((string) ($r->art ?? ''));
        return [
            'kind' => 'popup', 'dismiss' => true, 'key' => self::key((int) $r->id), 'stat' => self::key((int) $r->id),
            'id' => 'm' . substr(sha1(self::key((int) $r->id) . '|' . $r->updated_at), 0, 12),
            'title' => (string) $r->title, 'paras' => (string) $r->line !== '' ? [(string) $r->line] : [],
            'image' => $r->image ?: null, 'alt' => (string) ($r->image_alt ?? ''), 'art' => $art, 'art_key' => (string) ($r->art ?? ''),
            'url' => $r->action_url ?: null, 'cta' => (string) $r->action_label, 'later' => (string) ($r->later_label ?? ''),
        ];
    }

    /**
     * Count one event against a card for today. Counts only: no person is recorded.
     */
    public static function count(string $key, string $event, ?Carbon $now = null): void
    {
        if (!in_array($event, ['shown', 'pressed', 'closed'], true) || !self::ready() || !preg_match('/^[a-z]+:[a-z0-9_:-]{1,70}$/', $key)) return;
        $day = ($now ?? Carbon::now())->copy()->setTimezone(DisplayTime::zone())->toDateString();
        try {
            DB::table('gates_announcement_stats')->insertOrIgnore(['ann_key' => $key, 'day' => $day, 'shown' => 0, 'pressed' => 0, 'closed' => 0]);
            DB::table('gates_announcement_stats')->where('ann_key', $key)->where('day', $day)->increment($event);
        } catch (\Throwable) {
        }
    }

    /**
     * Results for staff, per card, by day — and the totals. Counted from visitors who allow
     * measurement, so the page says the real numbers are higher.
     *
     * @return array{days:list<object>, totals:array{shown:int, pressed:int, closed:int}}
     */
    public static function results(string $key, int $days = 30): array
    {
        $out = ['days' => [], 'totals' => ['shown' => 0, 'pressed' => 0, 'closed' => 0]];
        if (!self::ready()) return $out;
        try {
            $out['days'] = DB::table('gates_announcement_stats')->where('ann_key', $key)
                ->where('day', '>=', Carbon::now()->subDays($days)->toDateString())->orderByDesc('day')->get()->all();
            $t = DB::table('gates_announcement_stats')->where('ann_key', $key)
                ->selectRaw('COALESCE(SUM(shown),0) AS s, COALESCE(SUM(pressed),0) AS p, COALESCE(SUM(closed),0) AS c')->first();
            $out['totals'] = ['shown' => (int) ($t->s ?? 0), 'pressed' => (int) ($t->p ?? 0), 'closed' => (int) ($t->c ?? 0)];
        } catch (\Throwable) {
        }
        return $out;
    }

    /** Totals for every key, for the list. @return array<string,array{shown:int,pressed:int,closed:int}> */
    public static function totals(): array
    {
        if (!self::ready()) return [];
        try {
            $out = [];
            foreach (DB::table('gates_announcement_stats')->groupBy('ann_key')
                         ->get(['ann_key', DB::raw('SUM(shown) AS s'), DB::raw('SUM(pressed) AS p'), DB::raw('SUM(closed) AS c')]) as $r) {
                $out[(string) $r->ann_key] = ['shown' => (int) $r->s, 'pressed' => (int) $r->p, 'closed' => (int) $r->c];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }
}
