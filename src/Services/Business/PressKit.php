<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\DemoSeeder;
use AfricaGates\Services\PublicResults;
use AfricaGates\Services\Recognitions;
use AfricaGates\Support\Accent;
use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\EditionName;
use AfricaGates\Support\NationsLive;
use AfricaGates\Support\NomineeUrl;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A NOMINEE'S BADGE AND PRESS KIT — what they put on their own website and send to a journalist.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * EVERY WORD ON THE BADGE IS A FACT THIS PLATFORM CAN STAND BEHIND
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * The badge goes on websites we do not control and stays there for years, so it must not
 * say anything that stops being true. "Nominated" is true from approval onwards, for ever.
 * "Winner", "Runner-up" and "Finalist" come ONLY from {@see Recognitions} — which are issued
 * from the SEALED release ({@see \AfricaGates\Services\ReleasedStanding}), never from today's
 * recomputation, never from `gates_nominees.status`, and never from a results date that has
 * passed with nothing announced. A recognition later withdrawn takes the word off the badge
 * on the next fetch, because the badge is drawn from the record every time.
 *
 * ── AND EVERY FIGURE IN THE PRESS RELEASE IS ONE OF THE FACTS ────────────────
 *
 * The release is a template filled from {@see facts()}; nothing is typed that could have been
 * computed. No vote count: a tally is live, and a press release is copied into an article
 * that is still online when the tally has moved. {@see numbersNotInFacts()} is the check that
 * holds it — PressKitTest runs it over every release it builds — and it is the gate any
 * model-written variant would have to pass before being shown, should one ever be added.
 *
 * ── CONTAINED ────────────────────────────────────────────────────────────────
 *
 * {@see nominee()} is a lookup BY ID, which has no containment of its own (CLAUDE.md): it
 * walks the category chain to an ACTIVE programme and runs {@see DemoSeeder::liveAwardOnly()}
 * as well, so the sandbox's nominees have no badge and no press page.
 */
final class PressKit
{
    public const BADGE_W = 340;
    public const BADGE_H = 104;

    /** The public, contained nominee a badge or a press page is for, or null. */
    public static function nominee(int $id): ?object
    {
        if ($id < 1) return null;
        try {
            $q = DB::table('gates_nominees as n')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
                ->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
                ->where('p.is_active', 1)->where('n.id', $id)
                ->whereIn('n.status', ['approved', 'winner', 'runner_up'])
                ->whereNull('n.merged_into');
            DemoSeeder::liveAwardOnly($q, 'n.id');
            return $q->first(['n.id', 'n.name', 'n.tagline', 'n.country_code', 'n.photo_path', 'n.profile_id',
                              'c.id as category_id', 'c.title as category',
                              'y.id as cycle_id', 'y.year', 'y.edition_label', 'y.status as cycle_status', 'y.voting_close',
                              'p.id as programme_id', 'p.title as programme', 'p.slug as programme_slug']) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * What the badge may say, from the sealed record only.
     *
     * @return array{kind:string, word:string}
     */
    public static function standing(int $nomineeId): array
    {
        $rank = [Recognitions::WINNER => 3, Recognitions::RUNNER_UP => 2, Recognitions::FINALIST => 1];
        $best = null;
        foreach (Recognitions::forNominee($nomineeId)['active'] as $r) {
            $s = (string) ($r['standing'] ?? '');
            if (isset($rank[$s]) && ($best === null || $rank[$s] > $rank[$best])) $best = $s;
        }
        return match ($best) {
            Recognitions::WINNER    => ['kind' => 'winner', 'word' => 'Winner'],
            Recognitions::RUNNER_UP => ['kind' => 'runner_up', 'word' => 'Runner-up'],
            Recognitions::FINALIST  => ['kind' => 'finalist', 'word' => 'Finalist'],
            default                 => ['kind' => 'nominee', 'word' => 'Nominated'],
        };
    }

    /** "Incredible Principal Awards 3rd Edition · 2026", the edition the badge names. */
    public static function edition(object $n): string
    {
        $label = EditionName::full(['id' => $n->cycle_id, 'programme_id' => $n->programme_id,
                                    'year' => $n->year, 'edition_label' => $n->edition_label]);
        return trim((string) $n->programme . ($label !== '' ? ' ' . $label : ''));
    }

    /** The badge, as an SVG image: no script, no external reference, every value escaped. */
    public static function badgeSvg(object $n): string
    {
        $s = self::standing((int) $n->id);
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $clip = static fn (string $v, int $max): string => mb_strlen($v) > $max ? rtrim(mb_substr($v, 0, $max - 1)) . '…' : $v;
        $rule = $s['kind'] === 'nominee' ? Accent::hex('green') : Accent::hex('gold');
        $w = self::BADGE_W; $h = self::BADGE_H;
        $title = $s['word'] . ' · ' . $clip((string) $n->category, 44) . ' · ' . self::edition($n);
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . $x($title) . '">'
            . '<title>' . $x($title) . '</title>'
            . '<rect x="0.5" y="0.5" width="' . ($w - 1) . '" height="' . ($h - 1) . '" rx="12" fill="' . Accent::hex('surface') . '" stroke="' . Accent::hex('line-2') . '"/>'
            . '<rect x="0" y="0" width="8" height="' . $h . '" rx="4" fill="' . $rule . '"/>'
            . '<g font-family="DM Sans, Helvetica, Arial, sans-serif" fill="' . Accent::hex('ink') . '">'
            . '<text x="24" y="26" font-size="12" fill="' . Accent::hex('ink-2') . '">Africa GATES Awards</text>'
            . '<text x="24" y="52" font-size="22" font-weight="700">' . $x($s['word']) . '</text>'
            . '<text x="24" y="73" font-size="13">' . $x($clip((string) $n->category, 44)) . '</text>'
            . '<text x="24" y="92" font-size="12" fill="' . Accent::hex('ink-2') . '">' . $x($clip(self::edition($n), 48)) . '</text>'
            . '</g></svg>';
    }

    /** The copy-paste snippet: the badge, linking to the vote page and tagged as the badge. */
    public static function embedHtml(object $n, string $site): string
    {
        $site = rtrim($site, '/');
        $page = $site . NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name) . '?utm_source=badge&utm_medium=embed';
        $img = $site . self::badgePath($n);
        $alt = self::standing((int) $n->id)['word'] . ' · ' . $n->category . ' · ' . self::edition($n);
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        return '<a href="' . $e($page) . '"><img src="' . $e($img) . '" alt="' . $e($alt) . '" width="' . self::BADGE_W . '" height="' . self::BADGE_H . '"></a>';
    }

    public static function badgePath(object $n): string
    {
        return NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name) . '/badge.svg';
    }

    public static function pressPath(object $n): string
    {
        return NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name) . '/press';
    }

    /**
     * The facts, every one read from a record. A label with no value is left out rather than
     * printed empty.
     *
     * @return list<array{label:string, value:string}>
     */
    public static function facts(object $n, ?array $business, string $site): array
    {
        $s = self::standing((int) $n->id);
        $open = in_array((string) $n->cycle_status, ['voting'], true) && !empty($n->voting_close) && strtotime((string) $n->voting_close) > time();
        $rows = [
            ['label' => 'Name', 'value' => (string) $n->name],
            ['label' => 'Award', 'value' => self::edition($n)],
            ['label' => 'Category', 'value' => (string) $n->category],
            ['label' => 'Standing', 'value' => $s['word']],
            // A PUBLISHED shortlist is a fact the public can already see, so it may be said.
            ['label' => 'Shortlist', 'value' => $s['kind'] === 'nominee' && isset(\AfricaGates\Services\ShortlistService::shortlistedIn((int) $n->cycle_id)[(int) $n->id])
                                                ? 'On the published shortlist' : ''],
            ['label' => 'Country', 'value' => !empty($n->country_code) ? NationsLive::name((string) $n->country_code) : ''],
            ['label' => 'Business', 'value' => $business['name'] ?? ''],
            ['label' => 'What they do', 'value' => $business['tagline'] ?? ''],
            ['label' => 'Sector', 'value' => $business['sector_label'] ?? ''],
            ['label' => 'Based in', 'value' => $business['place'] ?? ''],
            ['label' => 'Voting closes', 'value' => $open ? DisplayTime::show((string) $n->voting_close, 'j F Y') : ''],
            ['label' => 'Vote page', 'value' => rtrim($site, '/') . NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name)],
            ['label' => 'Date', 'value' => DisplayTime::show(date('Y-m-d H:i:s'), 'j F Y')],
        ];
        return array_values(array_filter($rows, static fn ($r) => trim($r['value']) !== ''));
    }

    /**
     * A ready-to-use press release, built from the facts and nothing else.
     *
     * @param list<array{label:string, value:string}> $facts
     * @return array{headline:string, paragraphs:list<string>, text:string}
     */
    public static function release(object $n, ?array $business, array $facts): array
    {
        $f = [];
        foreach ($facts as $r) $f[$r['label']] = $r['value'];
        $name = $f['Name'] ?? (string) $n->name;
        $award = $f['Award'] ?? '';
        $cat = $f['Category'] ?? '';
        $kind = self::standing((int) $n->id)['kind'];

        $headline = match ($kind) {
            'winner'    => $name . ' wins ' . $cat . ' at the ' . $award,
            'runner_up' => $name . ' named runner-up in ' . $cat . ' at the ' . $award,
            'finalist'  => $name . ' named a finalist in ' . $cat . ' at the ' . $award,
            default     => $name . ' nominated for ' . $cat . ' in the ' . $award,
        };

        $who = $name . (($f['Business'] ?? '') !== '' ? ', the founder of ' . $f['Business'] . ',' : '');
        $dateline = implode(', ', array_filter([$f['Based in'] ?? ($f['Country'] ?? ''), $f['Date'] ?? '']));
        $lead = match ($kind) {
            'winner'    => $who . ' has won ' . $cat . ' at the ' . $award . '. The result was decided by verified public votes and an independent judging panel, and announced by Africa GATES.',
            'runner_up' => $who . ' has been named runner-up in ' . $cat . ' at the ' . $award . ', a result decided by verified public votes and an independent judging panel.',
            'finalist'  => $who . ' has been named a finalist in ' . $cat . ' at the ' . $award . ', chosen for the shortlist that the judging panel published.',
            default     => $who . ' has been nominated for ' . $cat . ' in the ' . $award . '. Nominees are put forward by the public and reviewed by the Africa GATES team before they appear on the ballot.',
        };
        $paras = [($dateline !== '' ? $dateline . ' — ' : '') . $lead];

        if (($f['Business'] ?? '') !== '') {
            $biz = $f['Business'] . (($f['What they do'] ?? '') !== '' ? ': ' . rtrim($f['What they do'], '.') . '.' : '.');
            if (($f['Sector'] ?? '') !== '') $biz .= ' Sector: ' . $f['Sector'] . '.';
            $paras[] = $biz;
        }
        if (($f['Voting closes'] ?? '') !== '') {
            $paras[] = 'Public voting is open until ' . $f['Voting closes'] . '. Supporters can vote for ' . $name . ' at ' . ($f['Vote page'] ?? '') . '.';
        } elseif (($f['Vote page'] ?? '') !== '') {
            $paras[] = 'More about ' . $name . ' is at ' . $f['Vote page'] . '.';
        }
        $paras[] = 'About the Africa GATES Awards: the awards recognise people and organisations across Africa through verified public votes and an independent judging panel. Every result is sealed when it is announced and can be checked on the Africa GATES website.';

        return ['headline' => $headline, 'paragraphs' => $paras, 'text' => $headline . "\n\n" . implode("\n\n", $paras)];
    }

    /**
     * Every number in a text that does not appear in the facts. Empty means the text invents
     * no figure. Digits are compared as RUNS, so "2026" in the facts does not vouch for "26".
     *
     * @param list<array{label:string, value:string}> $facts
     * @return list<string>
     */
    public static function numbersNotInFacts(string $text, array $facts): array
    {
        $known = [];
        foreach ($facts as $r) {
            preg_match_all('/\d+(?:[.,]\d+)*/u', (string) $r['value'], $m);
            foreach ($m[0] as $num) $known[$num] = true;
        }
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $m);
        $out = [];
        foreach ($m[0] as $num) if (!isset($known[$num])) $out[] = $num;
        return array_values(array_unique($out));
    }

    /**
     * What a claim word needs in the facts before a text may say it. A model asked "do not
     * claim a win" frequently does anyway (FlierService::rally_copy's own note), and the word
     * that does the damage on a nominee's own press release is exactly that one.
     */
    private const CLAIMS = [
        // claim pattern                                                   => standings that support it
        '/\b(won|wins|winner|winners|winning|victor|victorious|champion|champions)\b/iu' => ['Winner'],
        '/\brunners?[- ]?up\b/iu'                                            => ['Runner-up'],
        '/\b(finalist|finalists|shortlist|shortlisted|shortlisting)\b/iu'    => ['Winner', 'Runner-up', 'Finalist', '@shortlist'],
        '/\b(first|second|third)\s+place\b|\btop\s+(three|3|ten|10|five|5)\b/iu' => [],
    ];

    /**
     * Everything a text says that the facts do not hold: invented numbers, and award claims
     * (won, runner-up, finalist, shortlisted, "top three") the recorded standing does not
     * support. Empty means the text may be shown. The gate for anything a model writes, and
     * PressWriterTest holds the template to it too.
     *
     * @param list<array{label:string, value:string}> $facts
     * @return list<string>
     */
    public static function unsupported(string $text, array $facts): array
    {
        $standing = ''; $shortlist = false;
        foreach ($facts as $r) {
            if ($r['label'] === 'Standing') $standing = (string) $r['value'];
            if ($r['label'] === 'Shortlist' && trim((string) $r['value']) !== '') $shortlist = true;
        }
        $out = self::numbersNotInFacts($text, $facts);
        // A claim word INSIDE a recorded name is the name, not a claim: a category called
        // "Community Champion" must not make its own nominee's release unsayable. Every fact
        // but the standing itself is lifted out before the words are read.
        $scan = $text;
        foreach ($facts as $r) {
            if (in_array($r['label'], ['Standing', 'Shortlist'], true) || mb_strlen((string) $r['value']) < 3) continue;
            $scan = str_ireplace((string) $r['value'], ' ', $scan);
        }
        foreach (self::CLAIMS as $re => $allowed) {
            if (!preg_match_all($re, $scan, $m)) continue;
            if (in_array($standing, $allowed, true) || ($shortlist && in_array('@shortlist', $allowed, true))) continue;
            foreach ($m[0] as $w) $out[] = mb_strtolower($w);
        }
        return array_values(array_unique($out));
    }

    /** The cycle is announced: the badge may be cached longer, nothing will move but a withdrawal. */
    public static function released(object $n): bool
    {
        return in_array((string) $n->cycle_status, PublicResults::RELEASED, true);
    }
}
