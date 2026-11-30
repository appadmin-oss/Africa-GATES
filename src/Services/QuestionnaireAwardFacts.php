<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * What the interviewer knows about the award when nobody has written it a knowledge base.
 *
 * ── WHY THIS EXISTS ──────────────────────────────────────────────────────────
 *
 * The knowledge base is optional and most programmes never fill it in. Until now that meant
 * the interviewer knew the award's NAME and nothing else, so a nominee asking "when are the
 * results?" or "what is this category for?" was told to write to the programme team — while
 * the answer sat in this database: the programme's own description and terms, the edition's
 * dates, the category's description, the judging criteria, and the ceremony it leads to.
 *
 * So the platform's own published facts are gathered here, and they are only ever facts that
 * are already public on the site. Nothing about other nominees, votes or scores is read.
 *
 * ── THE FREE-TIER SUB-AGENT ─────────────────────────────────────────────────
 *
 * A programme description plus an event page can run to several thousand words, and putting
 * that raw into every interview turn spends the interview's budget on boilerplate. When the
 * gathered text is long, a free-tier model (Groq, then Gemini — {@see SUBAGENT_ROUTE}) is asked
 * once to condense it to the facts, and the result is cached against a hash of the source, so
 * it is recomputed only when the award details change. If no free model answers, the raw text
 * is trimmed instead: a sub-agent is an economy, never a dependency.
 */
final class QuestionnaireAwardFacts
{
    public const CAPABILITY = 'questionnaire.award_digest';

    /** Cheap, fast providers first; the strong ones are kept for the interview itself. */
    public const SUBAGENT_ROUTE = ['groq', 'gemini'];

    /** Above this many characters the raw facts are condensed. */
    private const CONDENSE_OVER = 3200;

    /** Hard cap on what reaches a prompt either way. */
    private const MAX_CHARS = 6000;

    /**
     * The award's published facts, ready for a prompt. Empty string when nothing is known.
     */
    public static function block(?int $programmeId, ?int $categoryId = null, ?AiService $ai = null): string
    {
        $raw = self::raw($programmeId, $categoryId);
        if ($raw === '') return '';
        if (mb_strlen($raw) <= self::CONDENSE_OVER) return $raw;

        $key   = 'qz_award_facts:' . sha1($raw);
        $cache = new CacheService();
        try {
            $hit = $cache->get($key);
            if (is_string($hit) && $hit !== '') return $hit;
        } catch (\Throwable) {}

        $short = self::condense($raw, $ai);
        if ($short !== null) {
            try { $cache->put($key, $short, 6 * 3600, ['questionnaire']); } catch (\Throwable) {}
            return $short;
        }
        return mb_substr($raw, 0, self::MAX_CHARS);
    }

    /** The gathered facts, uncondensed. Public so the builder and the tests can show them. */
    public static function raw(?int $programmeId, ?int $categoryId = null): string
    {
        if (!$programmeId) return '';
        $L = [];
        $clean = static fn(?string $t, int $max = 1500): string =>
            mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $t))), 0, $max);

        try {
            $p = DB::table('gates_award_programmes')->where('id', $programmeId)->first();
        } catch (\Throwable) { $p = null; }
        if (!$p) return '';

        $L[] = 'Award: ' . $clean($p->title ?? '', 200)
             . (trim((string) ($p->subtitle ?? '')) !== '' ? ' — ' . $clean($p->subtitle, 200) : '');
        if (trim((string) ($p->description ?? '')) !== '') $L[] = 'About the award: ' . $clean($p->description, 2500);
        if (trim((string) ($p->scope ?? '')) !== '')       $L[] = 'Scope: ' . $clean($p->scope, 60);
        if (trim((string) ($p->terms ?? '')) !== '')       $L[] = 'Terms (summary source): ' . $clean($p->terms, 1500);

        $cycle = null;
        try {
            $q = DB::table('gates_award_cycles')->where('programme_id', $programmeId);
            if ($categoryId) {
                $cid = DB::table('gates_award_categories')->where('id', $categoryId)->value('cycle_id');
                if ($cid) $q = DB::table('gates_award_cycles')->where('id', (int) $cid);
            }
            $cycle = $q->orderByDesc('year')->orderByDesc('id')->first();
        } catch (\Throwable) {}
        if ($cycle) {
            $bits = [];
            $label = trim((string) ($cycle->edition_label ?? '')) ?: ((string) ($cycle->year ?? ''));
            if ($label !== '') $bits[] = 'edition ' . $label;
            foreach (['nominations_close' => 'nominations close', 'voting_open' => 'public voting opens',
                      'voting_close' => 'voting closes', 'results_date' => 'results are due'] as $col => $words) {
                $v = trim((string) ($cycle->{$col} ?? ''));
                if ($v !== '') $bits[] = $words . ' ' . substr($v, 0, 10);
            }
            if ($bits !== []) $L[] = 'This edition: ' . implode('; ', $bits) . '.';
        }

        if ($categoryId) {
            try {
                $c = DB::table('gates_award_categories')->where('id', $categoryId)->first(['title', 'description']);
                if ($c) {
                    $L[] = 'The nominee\'s category: ' . $clean($c->title ?? '', 160)
                         . (trim((string) ($c->description ?? '')) !== '' ? ' — ' . $clean($c->description, 800) : '');
                }
            } catch (\Throwable) {}
        }

        try {
            $crit = (new \AfricaGates\Judge\Services\JudgeService())->criteria($programmeId);
        } catch (\Throwable) { $crit = []; }
        if ($crit !== []) {
            $L[] = 'How the panel judges: ' . implode('; ', array_map(static fn(array $c): string =>
                $clean($c['label'] ?? '', 80) . (trim((string) ($c['description'] ?? '')) !== '' ? ' (' . $clean($c['description'], 200) . ')' : ''),
                $crit)) . '.';
        }

        // The ceremony or event this award leads to, and its theme — through the join table,
        // because one ceremony can honour several programmes. Only published events.
        try {
            $events = DB::table('gates_event_programmes as ep')
                ->join('gates_site_events as e', 'e.id', '=', 'ep.event_id')
                ->where('ep.programme_id', $programmeId)
                ->where('e.status', 'published')
                ->orderByDesc('e.event_date')->limit(2)
                ->get(['e.title', 'e.tagline', 'e.description', 'e.event_date', 'e.venue', 'e.location']);
            foreach ($events as $e) {
                $L[] = 'Linked event: ' . $clean($e->title ?? '', 160)
                     . (trim((string) ($e->tagline ?? '')) !== '' ? ' — theme: ' . $clean($e->tagline, 200) : '')
                     . (trim((string) ($e->event_date ?? '')) !== '' ? '; on ' . substr((string) $e->event_date, 0, 10) : '')
                     . (trim((string) ($e->venue ?? $e->location ?? '')) !== '' ? ' at ' . $clean($e->venue ?: $e->location, 120) : '')
                     . (trim((string) ($e->description ?? '')) !== '' ? '. ' . $clean($e->description, 1200) : '');
            }
        } catch (\Throwable) {}

        return implode("\n", $L);
    }

    /** Ask a free-tier model to condense. Null when none answers. */
    private static function condense(string $raw, ?AiService $ai = null): ?string
    {
        if (!AiGateway::available(self::CAPABILITY)) return null;
        try {
            $ai ??= AiService::boot();
        } catch (\Throwable) { return null; }

        $t0 = microtime(true);
        $reply = $ai->chat([
            ['role' => 'system', 'content' =>
                "Condense the award details below into a factual briefing of at most 300 words for an "
              . "interviewer who will answer nominees' questions. Keep every date, deadline, eligibility "
              . "rule, category description, judging criterion and event detail. Drop marketing language. "
              . "Never add anything that is not in the text. Plain sentences, no headings, no markdown."],
            ['role' => 'user', 'content' => AiGateway::fence($raw)],
        ], ['route' => self::SUBAGENT_ROUTE, 'max_tokens' => 600, 'temperature' => 0.1, 'max_attempts' => 3, 'effort' => 'low']);

        AiGateway::record(self::CAPABILITY, $reply ? 'OK' : 'PROVIDER_ERROR', [
            'subject_type' => 'programme', 'subject_id' => 0,
            'provider' => $reply?->provider, 'model' => $reply?->model,
            'tokens_in' => (int) ($reply?->usage['in'] ?? 0), 'tokens_out' => (int) ($reply?->usage['out'] ?? 0),
            'latency_ms' => (int) round((microtime(true) - $t0) * 1000),
            'output_summary' => $reply?->text,
            'error' => $reply ? null : AiService::describeHops($ai->hopErrors()),
        ]);
        $text = trim((string) $reply?->text);
        return $text !== '' ? mb_substr($text, 0, self::MAX_CHARS) : null;
    }
}
