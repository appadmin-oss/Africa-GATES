<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\SchemaHas;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A nominee's documented impact, on their public page — the part of their dossier a person
 * has decided may be read by anybody.
 *
 * ── WHY A SEPARATE DECISION, AND NOT `verified` ─────────────────────────────
 *
 * `gates_nominee_evidence` was built for the panel. `verified` says somebody checked a
 * line; it does not say the line may be published, and treating it as if it did would
 * publish, in one migration, every title and link anyone ever put in a dossier — some of
 * them private uploads, some of them a nominee's own words. So publication is its own
 * decision, ticked per row by a member of staff and stored in `gates_evidence_publication`
 * — never on the evidence row, because reviewed evidence is LOCKED (Phase 6,
 * RecordsPagesTest): nothing may change or remove a row a judge scored against, so
 * publishing and un-publishing write only that table. This class refuses the tick wherever
 * publishing would be wrong:
 *
 *   · an UNVERIFIED row — a public page states what Africa GATES stands behind;
 *   · a kind that is somebody's words or a private file rather than a public record —
 *     `interview` (consented to the panel, not to the world), `nomination` (the
 *     nominator's case, already printed in full as the story), `note` (staff working
 *     notes) and `document` (an upload, streamed to judges only);
 *   · a link that is not a plain https URL — what reaches an `href` and the JSON-LD.
 *
 * And it is re-checked on the way OUT, not only when the box is ticked: a row survives
 * the code that wrote it.
 *
 * There is deliberately NO "un-verify". Checking writes `verified` only on a row that is
 * not yet checked (the one update the lock allows); once checked, a row is part of what
 * the panel was shown, and the remedy for a mistake is taking it off the public page.
 *
 * ── WHAT A VISITOR AND A SEARCH ENGINE GET ──────────────────────────────────
 *
 * The title, the source's name, the link and the date it was checked — never the body,
 * which is the panel's reading of it. Press and media items also travel in the page's
 * structured data as `subjectOf` (Support\Schema::person), which is how a search engine
 * learns that independent coverage of this person exists: the signal a rich result and a
 * knowledge panel are built from, and one no amount of markup about our own page can fake.
 */
final class PublicImpact
{
    /** The kinds that are public records rather than somebody's words or a private file. */
    public const PUBLIC_KINDS = ['press', 'award', 'media', 'link'];

    /** The kinds staff may add by hand from a public source. Same set, same reasons. */
    public const ADDABLE_KINDS = self::PUBLIC_KINDS;

    private const LABELS = [
        'press' => 'Press coverage', 'award' => 'Award or honour', 'media' => 'Video or audio',
        'link'  => 'Their work online', 'document' => 'Document', 'interview' => 'Interview',
        'nomination' => 'Nomination', 'note' => 'Staff note',
    ];

    /** Is the publication column there? A deployment that has not migrated publishes nothing. */
    public static function ready(): bool
    {
        return SchemaHas::table('gates_nominee_evidence') && SchemaHas::table('gates_evidence_publication');
    }

    public static function kindLabel(string $kind): string
    {
        return self::LABELS[$kind] ?? 'Item';
    }

    /** A plain https URL with nothing in it that could leave an attribute or a script block. */
    public static function safeUrl(?string $url): string
    {
        $u = trim((string) $url);
        if (!preg_match('~^https://[^\s<>"\'`]+$~', $u)) return '';
        $host = (string) parse_url($u, PHP_URL_HOST);
        return $host !== '' && str_contains($host, '.') ? $u : '';
    }

    /**
     * Why this row may not be shown publicly, or null when it may.
     *
     * @param array<string,mixed>|object $row
     */
    public static function refusal(array|object $row): ?string
    {
        $r = (array) $row;
        if (!in_array((string) ($r['kind'] ?? ''), self::PUBLIC_KINDS, true)) {
            return 'Only press, awards, video and links to their work can be shown publicly — this is somebody’s words or a private file.';
        }
        if (empty($r['verified'])) return 'Check it first: only verified items can be shown publicly.';
        if (self::safeUrl((string) ($r['source_url'] ?? '')) === '') {
            return 'It needs a link starting https:// so a reader can check the source.';
        }
        return null;
    }

    /**
     * What the public page prints, newest-checked first.
     *
     * @return list<array{id:int,kind:string,kind_label:string,title:string,source:string,url:string,checked_on:?string}>
     */
    public static function forNominee(int $nomineeId): array
    {
        if ($nomineeId < 1 || !self::ready()) return [];
        try {
            $rows = DB::table('gates_nominee_evidence as e')
                ->join('gates_evidence_publication as p', 'p.evidence_id', '=', 'e.id')
                // Both sides name the nominee: a publication row cannot carry an item onto
                // somebody else's page, even if it were written wrong.
                ->where('e.nominee_id', $nomineeId)->where('p.nominee_id', $nomineeId)
                ->where('e.verified', 1)->whereIn('e.kind', self::PUBLIC_KINDS)
                ->orderBy('e.sort_order')->orderByDesc('e.verified_at')->orderByDesc('e.id')
                ->limit(30)
                ->get(['e.id', 'e.kind', 'e.title', 'e.source_label', 'e.source_url', 'e.verified', 'e.verified_at']);
        } catch (\Throwable $e) {
            error_log('[public-impact] ' . $e->getMessage());
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (self::refusal($r) !== null) continue;   // re-checked on the way out
            $t = $r->verified_at ? strtotime((string) $r->verified_at) : false;
            $out[] = [
                'id'         => (int) $r->id,
                'kind'       => (string) $r->kind,
                'kind_label' => self::kindLabel((string) $r->kind),
                'title'      => (string) $r->title,
                'source'     => trim((string) ($r->source_label ?? '')) ?: (string) parse_url((string) $r->source_url, PHP_URL_HOST),
                'url'        => (string) $r->source_url,
                'checked_on' => $t ? date('Y-m-d', $t) : null,
            ];
        }
        return $out;
    }

    /**
     * Every row of a nominee's dossier, for the console — with whether it may be shown and,
     * where it may not, the reason in a sentence.
     *
     * @return list<array<string,mixed>>
     */
    public static function forStaff(int $nomineeId): array
    {
        if ($nomineeId < 1 || !SchemaHas::table('gates_nominee_evidence')) return [];
        $ready = self::ready();
        $shown = $ready ? array_flip(array_map('intval', DB::table('gates_evidence_publication')
            ->where('nominee_id', $nomineeId)->pluck('evidence_id')->all())) : [];
        $out = [];
        foreach (DB::table('gates_nominee_evidence')->where('nominee_id', $nomineeId)->orderBy('sort_order')->orderBy('id')
                     ->get(['id', 'kind', 'title', 'source_label', 'source_url', 'provenance', 'verified', 'verified_at']) as $r) {
            $a = (array) $r;
            $out[] = $a + [
                'kind_label' => self::kindLabel((string) $r->kind),
                'provenance_label' => EvidenceService::provenanceLabel((string) $r->provenance),
                'shown' => isset($shown[(int) $r->id]),
                'refusal' => self::refusal($r),
                'link' => self::safeUrl((string) ($r->source_url ?? '')),
            ];
        }
        return $out;
    }

    /**
     * Apply one staff decision. Returns null on success, or a sentence saying why not.
     *
     * Nothing here changes a reviewed evidence row: `verify` is scoped to rows not yet
     * checked, and showing or hiding writes only gates_evidence_publication.
     */
    public static function apply(int $nomineeId, int $evidenceId, string $action, int $adminId): ?string
    {
        $row = DB::table('gates_nominee_evidence')->where('id', $evidenceId)->where('nominee_id', $nomineeId)->first();
        if (!$row) return 'That item is not in this nominee’s record.';
        $now = Carbon::now()->toDateTimeString();

        switch ($action) {
            case 'verify':
                if (!empty($row->verified)) return null;
                DB::table('gates_nominee_evidence')->where('id', $evidenceId)->where('verified', 0)->update(['verified' => 1, 'verified_by' => $adminId > 0 ? $adminId : null, 'verified_at' => $now, 'updated_at' => $now]);
                return null;
            case 'show':
                if (!self::ready()) return 'Run the latest database update first.';
                if (($why = self::refusal($row)) !== null) return $why;
                if (!DB::table('gates_evidence_publication')->where('evidence_id', $evidenceId)->exists()) {
                    try {
                        DB::table('gates_evidence_publication')->insert([
                            'evidence_id' => $evidenceId, 'nominee_id' => $nomineeId,
                            'shown_by' => $adminId > 0 ? $adminId : null, 'shown_at' => $now]);
                    } catch (\Throwable) {
                        // The UNIQUE key: a second press got there first. It is shown either way.
                    }
                }
                return null;
            case 'hide':
                if (self::ready()) {
                    DB::table('gates_evidence_publication')->where('evidence_id', $evidenceId)->where('nominee_id', $nomineeId)->delete();
                }
                return null;
        }
        return 'Unknown action.';
    }

    /**
     * Staff add a public record they found — an article, an award listing, a video. It is
     * `third_party` (the source is outside the nomination) and verified by the person adding
     * it, who has just opened it. Shown publicly only when they tick that too.
     *
     * @param array<string,mixed> $in
     * @return array{0:?int,1:?string} [new id, or null and a reason]
     */
    public static function add(int $nomineeId, array $in, int $adminId): array
    {
        $clean = static fn ($v, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $max);
        $kind  = (string) ($in['kind'] ?? '');
        $title = $clean($in['title'] ?? '', 250);
        $src   = $clean($in['source_label'] ?? '', 250);
        $url   = self::safeUrl((string) ($in['source_url'] ?? ''));
        if (!in_array($kind, self::ADDABLE_KINDS, true)) return [null, 'Choose what kind of record it is.'];
        if (mb_strlen($title) < 3) return [null, 'Give it a title — the headline, or the name of the award.'];
        if ($url === '' || strlen($url) > 600) return [null, 'Paste the link to it, starting https://.'];
        if (!DB::table('gates_nominees')->where('id', $nomineeId)->exists()) return [null, 'No such nominee.'];
        if (DB::table('gates_nominee_evidence')->where('nominee_id', $nomineeId)->where('source_url', $url)->exists()) {
            return [null, 'That link is already in their record.'];
        }
        $now = Carbon::now()->toDateTimeString();
        $row = [
            'nominee_id' => $nomineeId, 'kind' => $kind, 'title' => $title,
            'source_label' => $src !== '' ? $src : null, 'source_url' => $url,
            'provenance' => 'third_party', 'verified' => 1,
            'verified_by' => $adminId > 0 ? $adminId : null, 'verified_at' => $now,
            'visible_to_judges' => 1, 'sort_order' => 0,
            'created_by' => $adminId > 0 ? $adminId : null, 'created_at' => $now, 'updated_at' => $now,
        ];
        $id = (int) DB::table('gates_nominee_evidence')->insertGetId($row);
        if (!empty($in['show'])) self::apply($nomineeId, $id, 'show', $adminId);
        return [$id, null];
    }
}
