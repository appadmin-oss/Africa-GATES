<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * Which questionnaire a programme runs, and everything an interview needs to know.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * TWO STYLES, CHOSEN PER PROGRAMME
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * 'form'      — the guided questionnaire. Questions, branching, a coach beside the box.
 * 'interview' — a conversation that goes wherever the nominee takes it and still converges,
 *               because it is steered by OUTCOMES rather than a question list.
 *
 * Per programme rather than platform-wide, because the two suit different people: a research
 * institute drafting a funding case over three sittings wants a form, and a market trader
 * describing twenty years of work does not.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * SPECIFIC BEATS GLOBAL, ON EVERY ONE OF THESE TABLES
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * A row with `programme_id` set wins over one with NULL — the same rule the questions, the
 * judging criteria and the discount codes already use, so an operator learns it once and it
 * holds everywhere. For outcomes and knowledge that resolution is per SLUG, not per table: a
 * programme that overrides one outcome keeps the other seven.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * AND AN INTERVIEW WITH NOTHING AUTHORED STILL WORKS
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * {@see outcomes()} falls back to DERIVING outcomes from the programme's own questions, which
 * already carry a slug, a label, a criterion and a required flag. So switching a programme to
 * 'interview' produces a working conversation before anybody opens the builder, aimed at
 * exactly the criteria the form was aimed at.
 *
 * That fallback is not a convenience. It is what makes {@see QuestionnaireService::publishEvidence()}
 * need no change at all: evidence still lands per criterion, it just arrives from a quote in a
 * conversation rather than from a field in a form.
 */
final class QuestionnaireStyle
{
    public const FORM      = 'form';
    public const INTERVIEW = 'interview';

    /** The capability the live interview runs under — budget, audit and disclosure. */
    public const CAPABILITY = 'questionnaire.interview';

    /**
     * The interview runs on whichever capable model this deployment has a key for.
     *
     * ── WHY IT IS NO LONGER PINNED TO ONE PROVIDER ───────────────────────────
     *
     * It used to be `openai:gpt-4o-mini`, and {@see interviewPossible()} required an OpenAI key
     * specifically. So a deployment that had paid for Anthropic or Gemini — every other AI
     * feature here working — served the guided form to every nominee of a programme configured
     * for an interview, and the builder said "this will not run" about a platform with keys.
     * That was the questionnaire's headline fault: set up an interview, get a form.
     *
     * The reason for the pin was real and is kept as an ORDER rather than a gate: the interview
     * records evidence through tool calls whose quotes must be copied exactly, and the small
     * fast models quote loosely. So `auto` tries the providers best at exact quoting first
     * ({@see AUTO_ORDER}) and the general key-priority chain — which puts Groq first because it
     * is free — only after them. A programme can still name a `provider:model`; that becomes the
     * first hop, and every other configured provider follows it rather than the interview
     * switching off when that one key is missing.
     */
    public const DEFAULT_ROUTE = 'auto';

    /** Preference when the route is `auto`: strongest at verbatim quoting first. */
    public const AUTO_ORDER = ['anthropic', 'openai', 'gemini', 'groq'];

    /**
     * The model per provider for the interview, when the operator has not chosen one.
     *
     * The SMALLEST model each provider makes that still copies quotes exactly and follows a
     * tool schema — a conversation of short turns does not need a large model, and every turn
     * is paid for. Only where the platform's own default is weaker than that floor (Groq's 8B
     * quotes loosely) is it raised; elsewhere the provider's small model IS the choice. The
     * strongest provider is still tried first ({@see AUTO_ORDER}). An operator's own
     * `ai_<provider>_model` setting always wins.
     */
    public const INTERVIEW_MODELS = [
        'anthropic' => 'claude-haiku-5-5',
        'openai'    => 'gpt-4o-mini',
        'groq'      => 'llama-3.3-70b-versatile',
    ];

    /**
     * The ordered hops to hand {@see AiService::chat()} for one programme.
     *
     * A named pin first (if any), then every tool-capable provider in {@see AUTO_ORDER}.
     * AiService drops hops with no key and appends anything else configured, so this decides
     * preference, never availability.
     *
     * @return list<string>
     */
    public static function routeFor(?int $programmeId): array
    {
        $pin = trim((string) (self::config($programmeId)['route'] ?? self::DEFAULT_ROUTE));
        $out = [];
        if ($pin !== '' && strtolower($pin) !== self::DEFAULT_ROUTE) $out[] = $pin;
        foreach (self::AUTO_ORDER as $p) {
            $chosen = '';
            try { $chosen = AiCapability::chosenModel($p); } catch (\Throwable) {}
            $out[] = ($chosen === '' && isset(self::INTERVIEW_MODELS[$p])) ? $p . ':' . self::INTERVIEW_MODELS[$p] : $p;
        }
        return $out;
    }

    /**
     * Which provider and model would hold the interview right now, for the builder to say so.
     *
     * @return array{provider:string,model:string}|null null when no tool-capable key is configured
     */
    public static function liveModel(?int $programmeId = null): ?array
    {
        try {
            $ai = AiService::boot();
        } catch (\Throwable) { return null; }
        foreach (self::routeFor($programmeId) as $spec) {
            $parts = explode(':', $spec, 2);
            $p = strtolower(trim($parts[0]));
            if (!in_array($p, AiService::TOOL_PROVIDERS, true) || !$ai->hasProvider($p)) continue;
            return ['provider' => $p, 'model' => $ai->modelFor($p, $parts[1] ?? null)];
        }
        return null;
    }

    /**
     * Config for a programme, with every field resolved: its own row, else the platform row,
     * else the shipped default.
     *
     * Returns an ARRAY rather than the database row, because a caller reading `$cfg->brief` on
     * a programme that has no row would get a null it then has to handle at every use site.
     * Nothing here is ever null.
     *
     * @return array<string,mixed>
     */
    public static function config(?int $programmeId): array
    {
        $rows = self::configRows();
        $own    = $programmeId !== null ? ($rows[$programmeId] ?? null) : null;
        $global = $rows[0] ?? null;

        $pick = static function (string $key, mixed $default) use ($own, $global): mixed {
            foreach ([$own, $global] as $r) {
                if ($r === null) continue;
                $v = $r->{$key} ?? null;
                if ($v === null) continue;
                if (is_string($v) && trim($v) === '') continue;
                return $v;
            }
            return $default;
        };

        return [
            'id'              => $own?->id ?? $global?->id ?? null,
            'programme_id'    => $own !== null ? $programmeId : null,
            'style'           => (string) $pick('style', self::FORM),
            'brief'           => (string) $pick('brief', ''),
            'greeting'        => (string) $pick('greeting', self::DEFAULT_GREETING),
            'persona'         => (string) $pick('persona', ''),
            'closing'         => (string) $pick('closing', ''),
            // 18, not 40 (30 Nov 2026): about ten minutes. AI-moderated interviews that work run
            // 10–15 minutes, and the pace rule in the prompt plans two answers per outcome.
            'max_turns'       => max(4, (int) $pick('max_turns', 18)),
            // 60,000: an eighteen-message interview with a 24-turn window runs to roughly
            // 40,000 tokens; the ceiling is a backstop against a runaway, not a budget to use.
            'token_ceiling'   => max(10_000, (int) $pick('token_ceiling', 60_000)),
            'kb_token_budget' => max(0, (int) $pick('kb_token_budget', 3_000)),
            'route'           => (string) $pick('route', self::DEFAULT_ROUTE),
            // Whether a row exists at all, so the builder can say "using the platform default"
            // rather than showing an empty form that looks unconfigured when it is inherited.
            'inherited'       => $own === null,
        ];
    }

    /**
     * The opening line, when nobody has written one.
     *
     * Written rather than generated, and that is deliberate: a first turn that costs an API
     * call is a first turn that can fail, and the worst possible moment for this feature to be
     * unavailable is the moment somebody opens it.
     */
    public const DEFAULT_GREETING =
        'Thank you for making the time — this takes about ten minutes. I will ask a few short '
      . 'questions about your work, in your own words; there are no right answers, and nothing '
      . 'reaches the judges until you have read it back and sent it yourself. To start: what is '
      . 'the work you would most want a panel to understand?';

    /**
     * Which style ONE programme runs right now.
     *
     * `$live` is the question a nominee's page has to ask: is the interview actually going to
     * work? A programme set to 'interview' on a deployment whose AI key has been removed must
     * degrade to the form rather than open an empty chat, and it must be able to say so.
     */
    public static function styleFor(?int $programmeId, bool $live = true): string
    {
        $style = (string) (self::config($programmeId)['style'] ?? self::FORM);
        if ($style !== self::INTERVIEW) return self::FORM;
        if (!$live) return self::INTERVIEW;
        return self::interviewPossible($programmeId) ? self::INTERVIEW : self::FORM;
    }

    /**
     * Can a live interview run at all on this deployment?
     *
     * Two questions. The gateway answers the switches and the daily budget. This adds the one
     * it cannot see: is ANY provider that can carry the interview's tool calls configured?
     *
     * It used to ask for the pinned provider's key specifically, which turned a missing OpenAI
     * key into "no interview" on deployments with a perfectly good Anthropic or Gemini key. See
     * {@see DEFAULT_ROUTE}. With no capable key at all it still fails here, and the programme
     * falls back to the guided form with an explanation rather than opening an empty chat.
     */
    public static function interviewPossible(?int $programmeId = null): bool
    {
        if (!AiGateway::available(self::CAPABILITY)) return false;
        return self::liveModel($programmeId) !== null;
    }

    /** The provider half of the configured route pin, e.g. 'openai'. */
    public static function routeProvider(?int $programmeId = null): string
    {
        $route = trim((string) (self::config($programmeId)['route'] ?? self::DEFAULT_ROUTE));
        if ($route === '') $route = self::DEFAULT_ROUTE;
        return strtolower(trim(explode(':', $route, 2)[0]));
    }

    /**
     * The knowledge the interviewer is allowed to have, in the order it should survive a
     * budget cut.
     *
     * @return list<array{id:int,title:string,body:string}>
     */
    public static function knowledge(?int $programmeId): array
    {
        return self::scoped('gates_questionnaire_knowledge', $programmeId, static fn(object $r): array => [
            'id'    => (int) $r->id,
            'title' => (string) $r->title,
            'body'  => (string) $r->body,
        ]);
    }

    /**
     * Extra instructions captured while rehearsing, appended to the brief.
     *
     * @return list<array{id:int,body:string,source:string}>
     */
    public static function rules(?int $programmeId): array
    {
        return self::scoped('gates_questionnaire_rules', $programmeId, static fn(object $r): array => [
            'id'     => (int) $r->id,
            'body'   => (string) $r->body,
            'source' => (string) ($r->source ?? 'hand'),
        ]);
    }

    /**
     * What this programme's interview must come away with.
     *
     * ── THE FALLBACK IS THE IMPORTANT HALF ───────────────────────────────────
     *
     * With nothing authored, the programme's own QUESTIONS become the outcomes: their slug,
     * their label, their help text as the description, their criterion, their required flag.
     * A programme switched to 'interview' therefore works immediately and aims at exactly the
     * criteria the form aimed at — and an administrator who then writes their own outcomes is
     * refining something that already runs rather than building from an empty screen.
     *
     * Derived outcomes are marked `derived => true` so the builder can say where they came
     * from instead of presenting them as somebody's editorial decision.
     *
     * @return list<array{slug:string,label:string,description:string,criterion_id:?int,
     *                    evidence_kind:string,required:bool,derived:bool}>
     */
    public static function outcomes(?int $programmeId): array
    {
        $stored = self::scoped('gates_questionnaire_outcomes', $programmeId, static fn(object $r): array => [
            'slug'          => (string) $r->slug,
            'label'         => (string) $r->label,
            'description'   => (string) ($r->description ?? ''),
            'criterion_id'  => ($r->criterion_id ?? null) !== null ? (int) $r->criterion_id : null,
            'evidence_kind' => (string) ($r->evidence_kind ?? 'note'),
            'required'      => (int) ($r->is_required ?? 1) === 1,
            'derived'       => false,
        ], 'slug');

        if ($stored !== []) return $stored;

        $out = [];
        foreach (QuestionnaireService::questions((int) ($programmeId ?? 0)) as $q) {
            $slug = (string) ($q['slug'] ?? '');
            if ($slug === '') continue;
            $out[] = [
                'slug'          => $slug,
                'label'         => (string) ($q['label'] ?? $slug),
                'description'   => (string) ($q['help'] ?? ''),
                'criterion_id'  => ($q['criterion_id'] ?? null) !== null ? (int) $q['criterion_id'] : null,
                'evidence_kind' => (string) ($q['evidence_kind'] ?? 'note'),
                'required'      => (int) ($q['is_required'] ?? 0) === 1,
                'derived'       => true,
            ];
        }
        return $out;
    }

    /** The outcomes keyed by slug — the set a tool call is validated against. */
    public static function outcomeSet(?int $programmeId): array
    {
        $by = [];
        foreach (self::outcomes($programmeId) as $o) $by[$o['slug']] = $o;
        return $by;
    }

    // ══ writing (the admin builder) ══════════════════════════════════════════

    /**
     * Save one programme's configuration, creating the row if it is the first edit.
     *
     * `programme_id` null writes the PLATFORM row, which is how an operator sets a default
     * without touching any programme. Deliberately the same method: two would drift.
     *
     * @param array<string,mixed> $fields
     */
    public static function saveConfig(?int $programmeId, array $fields): bool
    {
        $now  = Carbon::now()->toDateTimeString();
        $data = [];

        foreach (['brief', 'greeting', 'persona', 'closing', 'route'] as $k) {
            if (array_key_exists($k, $fields)) $data[$k] = trim((string) $fields[$k]);
        }
        if (array_key_exists('style', $fields)) {
            $data['style'] = (string) $fields['style'] === self::INTERVIEW ? self::INTERVIEW : self::FORM;
        }
        // Clamped rather than validated-and-refused: an administrator who types 5,000,000 into
        // a token ceiling has made a typo, not a decision, and refusing the whole save over it
        // would lose the brief they wrote in the same submission.
        if (array_key_exists('max_turns', $fields)) {
            $data['max_turns'] = max(4, min(200, (int) $fields['max_turns']));
        }
        if (array_key_exists('token_ceiling', $fields)) {
            $data['token_ceiling'] = max(10_000, min(2_000_000, (int) $fields['token_ceiling']));
        }
        if (array_key_exists('kb_token_budget', $fields)) {
            $data['kb_token_budget'] = max(0, min(60_000, (int) $fields['kb_token_budget']));
        }
        if ($data === []) return false;

        try {
            $existing = DB::table('gates_questionnaire_config')
                ->where(static function ($q) use ($programmeId): void {
                    $programmeId === null ? $q->whereNull('programme_id')
                                          : $q->where('programme_id', $programmeId);
                })->first();

            if ($existing) {
                DB::table('gates_questionnaire_config')->where('id', (int) $existing->id)
                    ->update($data + ['updated_at' => $now]);
            } else {
                // The column's DEFAULT is 40 (a forty-message interview); a row created without a
                // length must get the platform's, not the schema's.
                DB::table('gates_questionnaire_config')->insert(
                    $data + ['max_turns' => 18, 'programme_id' => $programmeId, 'created_at' => $now]);
            }
            self::$configCache = null;
            return true;
        } catch (\Throwable $e) {
            error_log('[questionnaire-style] could not save config: ' . $e->getMessage());
            return false;
        }
    }

    /** Add or update one knowledge entry. Returns its id, or 0. */
    public static function saveKnowledge(?int $programmeId, ?int $id, string $title, string $body, int $sort = 0): int
    {
        $title = trim($title);
        $body  = trim($body);
        if ($title === '' || $body === '') return 0;
        return self::upsert('gates_questionnaire_knowledge', $id, [
            'programme_id' => $programmeId, 'title' => mb_substr($title, 0, 160),
            'body' => $body, 'sort_order' => max(0, $sort),
        ]);
    }

    /** Add or update one outcome. Returns its id, or 0. */
    public static function saveOutcome(?int $programmeId, ?int $id, array $f): int
    {
        $slug = self::slug((string) ($f['slug'] ?? ''));
        $label = trim((string) ($f['label'] ?? ''));
        if ($slug === '' || $label === '') return 0;
        return self::upsert('gates_questionnaire_outcomes', $id, [
            'programme_id'  => $programmeId,
            'slug'          => $slug,
            'label'         => mb_substr($label, 0, 160),
            'description'   => trim((string) ($f['description'] ?? '')),
            'criterion_id'  => ($f['criterion_id'] ?? null) ? (int) $f['criterion_id'] : null,
            'evidence_kind' => mb_substr(trim((string) ($f['evidence_kind'] ?? 'note')), 0, 40),
            'is_required'   => !empty($f['required']) ? 1 : 0,
            'sort_order'    => max(0, (int) ($f['sort_order'] ?? 0)),
        ]);
    }

    /** Add one rule. `source` marks whether a failing turn is behind it. */
    public static function addRule(?int $programmeId, string $body, string $source = 'hand',
                                   string $note = '', ?int $adminId = null): int
    {
        $body = trim($body);
        if ($body === '') return 0;
        return self::upsert('gates_questionnaire_rules', null, [
            'programme_id' => $programmeId,
            'body'         => mb_substr($body, 0, 500),
            'source'       => $source === 'rehearsal' ? 'rehearsal' : 'hand',
            'note'         => mb_substr(trim($note), 0, 500),
            'created_by'   => $adminId,
            'sort_order'   => 0,
        ]);
    }

    /** Switch one row off. Never a DELETE: a rule somebody wrote is worth being able to undo. */
    public static function retire(string $table, int $id): bool
    {
        if (!in_array($table, ['gates_questionnaire_knowledge', 'gates_questionnaire_outcomes',
                               'gates_questionnaire_rules'], true)) {
            return false;
        }
        try {
            return DB::table($table)->where('id', $id)
                ->update(['is_active' => 0, 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        } catch (\Throwable) { return false; }
    }

    /** Switch one row back on. */
    public static function restore(string $table, int $id): bool
    {
        if (!in_array($table, ['gates_questionnaire_knowledge', 'gates_questionnaire_outcomes',
                               'gates_questionnaire_rules'], true)) {
            return false;
        }
        try {
            return DB::table($table)->where('id', $id)
                ->update(['is_active' => 1, 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        } catch (\Throwable) { return false; }
    }

    /**
     * Copy the derived outcomes into real rows, so they can be edited.
     *
     * Only ever from the builder, and only when the programme has none — the same rule
     * {@see QuestionnaireService::seedDefaults()} follows. Seeding on read would fill the
     * table on the first page view of a platform that may never want to change a word.
     */
    public static function seedOutcomes(?int $programmeId): int
    {
        try {
            $has = DB::table('gates_questionnaire_outcomes')
                ->where(static function ($q) use ($programmeId): void {
                    $programmeId === null ? $q->whereNull('programme_id')
                                          : $q->where('programme_id', $programmeId);
                })->count();
            if ($has > 0) return 0;
        } catch (\Throwable) { return 0; }

        $n = 0;
        foreach (self::outcomes($programmeId) as $i => $o) {
            if (self::saveOutcome($programmeId, null, $o + ['sort_order' => $i + 1]) > 0) $n++;
        }
        return $n;
    }

    // ══ internals ════════════════════════════════════════════════════════════

    /** @var array<int,object>|null */
    private static ?array $configCache = null;

    /** @return array<int,object> keyed by programme id, with 0 for the platform row */
    private static function configRows(): array
    {
        if (self::$configCache !== null) return self::$configCache;
        $by = [];
        try {
            // Ordered, so which row wins is decided rather than incidental.
            //
            // The UNIQUE on `programme_id` does not constrain NULLs — on either driver — so
            // two platform-default rows are possible, and `saveConfig()` only checks-then-
            // inserts, which a second admin saving at the same moment can slip past. Without
            // an ORDER BY, whichever the engine happened to return last became the live
            // configuration, and the interview would change character between page loads with
            // nothing to point at. Highest id wins: the most recent save is the intended one.
            foreach (DB::table('gates_questionnaire_config')->where('is_active', 1)
                        ->orderBy('id')->get() as $r) {
                $by[(int) ($r->programme_id ?? 0)] = $r;
            }
        } catch (\Throwable) {}
        return self::$configCache = $by;
    }

    /** Clear the per-request config cache. Public so a test can. */
    public static function forget(): void
    {
        self::$configCache = null;
    }

    /**
     * Active rows for a programme plus the global ones, programme-specific winning.
     *
     * When `$dedupeBy` is given the win is per that column, so a programme overriding ONE
     * outcome keeps the rest of the platform set rather than replacing it wholesale — which
     * is what a table-level "own rows if any" rule would do, and is never what anybody means.
     *
     * @param callable(object):array<string,mixed> $shape
     * @return list<array<string,mixed>>
     */
    private static function scoped(string $table, ?int $programmeId, callable $shape,
                                   ?string $dedupeBy = null): array
    {
        try {
            $rows = DB::table($table)->where('is_active', 1)
                ->where(static function ($q) use ($programmeId): void {
                    $q->whereNull('programme_id');
                    if ($programmeId !== null) $q->orWhere('programme_id', $programmeId);
                })
                ->orderBy('sort_order')->orderBy('id')->get();
        } catch (\Throwable) {
            return [];
        }

        if ($dedupeBy === null) {
            return array_values(array_map($shape, $rows->all()));
        }

        $by = [];
        foreach ($rows as $r) {
            $key = (string) ($r->{$dedupeBy} ?? '');
            if ($key === '') continue;
            if (!isset($by[$key]) || !empty($r->programme_id)) $by[$key] = $r;
        }
        return array_values(array_map($shape, array_values($by)));
    }

    /** @param array<string,mixed> $data */
    private static function upsert(string $table, ?int $id, array $data): int
    {
        $now = Carbon::now()->toDateTimeString();
        try {
            if ($id !== null && $id > 0) {
                DB::table($table)->where('id', $id)->update($data + ['updated_at' => $now]);
                return $id;
            }
            return (int) DB::table($table)->insertGetId($data + ['is_active' => 1, 'created_at' => $now]);
        } catch (\Throwable $e) {
            error_log('[questionnaire-style] could not write ' . $table . ': ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * A slug the model can name without ambiguity.
     *
     * Lowercase, underscores, nothing else. The model gets this vocabulary in its system
     * prompt and every tool call is checked against it, so a slug carrying a space or a capital
     * is a slug that will be typed back subtly differently and silently dropped.
     */
    public static function slug(string $raw): string
    {
        $s = strtolower(trim($raw));
        $s = (string) preg_replace('/[^a-z0-9]+/', '_', $s);
        return trim(mb_substr($s, 0, 60), '_');
    }
}
