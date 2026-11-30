<?php
/**
 * The interview's evidence, in pieces — and a way to say "they cannot answer this".
 *
 * `gates_submission_outcomes` held one quote and one heading per outcome. A judge weighing a
 * claim asks the same three things every time — when, how many, who could confirm it — and
 * the interviewer had no way to know which of those it already had, so it either asked for
 * the whole outcome again (a long interview) or stopped at the first sentence (thin evidence).
 *
 * `facts_json`: {"when": "...", "how_many": "...", "who_can_confirm": "..."}, each value the
 *   nominee's OWN words, checked against the transcript before it is stored
 *   (QuestionnaireInterview::doRecord). Absent keys are simply not yet said.
 * `declined`: the nominee said they cannot answer this outcome. It is never asked again, it
 *   does not hold up finishing, and a panel sees "said they could not answer" — not a blank,
 *   which reads as "not asked".
 *
 * Added only where missing, so a re-run does nothing. NEVER exit/die here.
 */
require_once __DIR__ . '/../bootstrap.php';
use Illuminate\Database\Capsule\Manager as DB;

if (!DB::schema()->hasTable('gates_submission_outcomes')) {
    echo "  · submission outcomes: table absent, nothing to add\n";
    return;
}
$sqlite = DB::connection()->getDriverName() === 'sqlite';
if (!DB::schema()->hasColumn('gates_submission_outcomes', 'facts_json')) {
    DB::statement('ALTER TABLE gates_submission_outcomes ADD COLUMN facts_json TEXT NULL');
    echo "  + gates_submission_outcomes.facts_json\n";
}
if (!DB::schema()->hasColumn('gates_submission_outcomes', 'declined')) {
    DB::statement($sqlite
        ? 'ALTER TABLE gates_submission_outcomes ADD COLUMN declined INTEGER NOT NULL DEFAULT 0'
        : 'ALTER TABLE gates_submission_outcomes ADD COLUMN declined TINYINT(1) NOT NULL DEFAULT 0');
    echo "  + gates_submission_outcomes.declined\n";
}

// ── AND THE LENGTH ──────────────────────────────────────────────────────────
//
// gates_questionnaire_config.max_turns DEFAULTS to 40 in the schema, so every programme saved
// without touching that field got a forty-message interview. The platform default is now 18
// (about ten minutes). Only rows still holding exactly the old schema default are moved; any
// other number was typed by somebody and is theirs.
if (DB::schema()->hasTable('gates_questionnaire_config')) {
    $n = DB::table('gates_questionnaire_config')->where('max_turns', 40)->update(['max_turns' => 18]);
    echo "  ~ questionnaire config: $n interview(s) shortened from 40 to 18 messages\n";
}
