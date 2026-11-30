<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\AiService;
use AfricaGates\Services\QuestionnaireAwardFacts as F;
use AfricaGates\Services\QuestionnaireSetup as Setup;
use AfricaGates\Services\QuestionnaireStyle as S;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * Setting a questionnaire up by talking it through, and the award facts the interviewer falls
 * back on when nobody wrote it a knowledge base.
 *
 * The writes are driven directly through {@see Setup::apply()} (what a tool call does), and one
 * whole turn is driven through a fake provider, so what is asserted is the rows the builder
 * will show — never the model's prose.
 */
final class QuestionnaireSetupTest extends TestCase
{
    private const PROG = 97;
    private const CYCLE = 97;
    private const CAT = 9701;

    protected function setUp(): void
    {
        parent::setUp();
        S::forget();
        DB::table('gates_award_programmes')->insertOrIgnore([
            'id' => self::PROG, 'title' => 'Rural Teachers', 'slug' => 'rural-teachers-97',
            'description' => 'Honours teachers who keep rural schools open.']);
        DB::table('gates_award_cycles')->insertOrIgnore([
            'id' => self::CYCLE, 'programme_id' => self::PROG, 'year' => 2026, 'status' => 'nominations',
            'nominations_close' => '2026-12-15 23:59:00', 'results_date' => '2027-02-20 18:00:00']);
        DB::table('gates_award_categories')->insertOrIgnore([
            'id' => self::CAT, 'cycle_id' => self::CYCLE, 'slug' => 'stem', 'title' => 'STEM teaching',
            'description' => 'Science taught with almost nothing.']);
        DB::table('gates_settings')->updateOrInsert(['key_name' => 'ai_openai_key'],
                                                    ['value' => 'sk-test-not-a-real-key']);
    }

    private function outcomes(): array
    {
        S::forget();
        return array_column(S::outcomes(self::PROG), null, 'slug');
    }

    // ══ the writes ═══════════════════════════════════════════════════════════

    public function test_settings_change_only_what_is_named(): void
    {
        S::saveConfig(self::PROG, ['persona' => 'a programme officer', 'brief' => 'Old brief.']);
        $r = Setup::apply(self::PROG, 'update_settings', ['style' => 'interview', 'brief' => 'You are talking to teachers.']);
        $this->assertTrue($r['ok']);
        S::forget();
        $cfg = S::config(self::PROG);
        $this->assertSame('interview', $cfg['style']);
        $this->assertSame('You are talking to teachers.', $cfg['brief']);
        $this->assertSame('a programme officer', $cfg['persona'], 'a field the assistant did not name must survive');
    }

    public function test_outcomes_are_replaced_as_a_set_and_the_dropped_one_is_retired_not_deleted(): void
    {
        Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'pupils', 'label' => 'How many pupils', 'description' => 'A count.', 'required' => true],
            ['slug' => 'years', 'label' => 'How long', 'description' => 'Years.', 'required' => false],
        ]]);
        $this->assertSame(['pupils', 'years'], array_keys($this->outcomes()));
        $this->assertFalse($this->outcomes()['years']['required']);

        Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'pupils', 'label' => 'Pupils reached', 'description' => 'A count, with a source.', 'required' => true],
            ['slug' => 'voucher', 'label' => 'Who can vouch', 'description' => 'A name.', 'required' => true],
        ]]);
        $o = $this->outcomes();
        $this->assertSame(['pupils', 'voucher'], array_keys($o));
        $this->assertSame('Pupils reached', $o['pupils']['label'], 'a kept slug is updated in place');
        $this->assertSame(0, (int) DB::table('gates_questionnaire_outcomes')
            ->where('programme_id', self::PROG)->where('slug', 'years')->value('is_active'),
            'the dropped outcome must be retired — restorable — not deleted');
        $this->assertSame(1, DB::table('gates_questionnaire_outcomes')
            ->where('programme_id', self::PROG)->where('slug', 'years')->count());
    }

    public function test_a_retired_slug_comes_back_rather_than_colliding_with_itself(): void
    {
        // UNIQUE (programme_id, slug): inserting a second 'years' row would throw and be
        // swallowed, and the outcome the operator asked for back would silently not exist.
        Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'years', 'label' => 'How long', 'description' => 'x', 'required' => true]]]);
        Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'pupils', 'label' => 'Pupils', 'description' => 'x', 'required' => true]]]);
        $r = Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'pupils', 'label' => 'Pupils', 'description' => 'x', 'required' => true],
            ['slug' => 'years', 'label' => 'How long, again', 'description' => 'x', 'required' => true]]]);
        $this->assertTrue($r['ok']);
        $this->assertArrayHasKey('years', $this->outcomes());
        $this->assertSame('How long, again', $this->outcomes()['years']['label']);
    }

    public function test_an_empty_outcome_list_is_refused(): void
    {
        Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => [
            ['slug' => 'pupils', 'label' => 'Pupils', 'description' => 'x', 'required' => true]]]);
        $r = Setup::apply(self::PROG, 'set_outcomes', ['outcomes' => []]);
        $this->assertFalse($r['ok']);
        $this->assertArrayHasKey('pupils', $this->outcomes(), 'a refused call must not retire anything');
    }

    public function test_knowledge_and_rules_land_as_ordinary_rows(): void
    {
        $this->assertTrue(Setup::apply(self::PROG, 'add_knowledge', ['title' => 'Eligibility', 'body' => 'Five years in post.'])['ok']);
        $this->assertTrue(Setup::apply(self::PROG, 'add_rule', ['rule' => 'Ask for the year the work started.'])['ok']);
        S::forget();
        $this->assertSame('Eligibility', S::knowledge(self::PROG)[0]['title'] ?? null);
        $this->assertSame('Ask for the year the work started.', S::rules(self::PROG)[0]['body'] ?? null);
        $this->assertFalse(Setup::apply(self::PROG, 'drop_table', [])['ok'], 'an unknown tool does nothing');
    }

    // ══ one whole turn ═══════════════════════════════════════════════════════

    public function test_a_turn_applies_the_tool_calls_and_reports_them(): void
    {
        $ai = new class extends AiService {
            public array $sent = [];
            private int $n = 0;
            public function __construct() { parent::__construct(openaiKey: 'test-key'); }
            protected function httpPost(string $url, array $headers, array $payload): ?array
            {
                $this->sent[] = $payload;
                $this->n++;
                $calls = $this->n === 1 ? [
                    ['id' => 'a', 'type' => 'function', 'function' => ['name' => 'update_settings',
                        'arguments' => json_encode(['style' => 'interview', 'brief' => 'You talk to rural teachers.'])]],
                    ['id' => 'b', 'type' => 'function', 'function' => ['name' => 'set_outcomes',
                        'arguments' => json_encode(['outcomes' => [['slug' => 'pupils', 'label' => 'Pupils reached',
                            'description' => 'A count.', 'required' => true]]])]],
                ] : [];
                return ['choices' => [['finish_reason' => $calls ? 'tool_calls' : 'stop', 'message' => [
                    'content' => $calls ? 'Set up — try it with the Test button.' : 'ok', 'tool_calls' => $calls]]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]];
            }
        };

        $r = Setup::turn(self::PROG, [], 'It honours rural teachers. Judges want pupil numbers.', 1, $ai);
        $this->assertTrue($r['ok']);
        $this->assertCount(2, $r['applied']);
        $this->assertStringContainsString('Pupils reached', implode(' ', $r['applied']));
        S::forget();
        $this->assertSame('interview', S::config(self::PROG)['style']);

        // The model is shown what is configured now, the award's own description included,
        // so it edits rather than starting over.
        $system = implode("\n", array_map(static fn($m) => is_string($m['content'] ?? null) ? $m['content'] : '',
            $ai->sent[0]['messages'] ?? []));
        $this->assertStringContainsString('Honours teachers who keep rural schools open.', $system);
    }

    public function test_with_no_key_the_turn_says_so_and_writes_nothing(): void
    {
        DB::table('gates_settings')->where('key_name', 'ai_openai_key')->update(['value' => '']);
        $r = Setup::turn(self::PROG, [], 'Set it up.');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('Settings', $r['message']);
        $this->assertSame([], $r['applied']);
    }

    // ══ the award facts ══════════════════════════════════════════════════════

    public function test_award_facts_carry_the_programme_edition_and_category(): void
    {
        $raw = F::raw(self::PROG, self::CAT);
        $this->assertStringContainsString('Honours teachers who keep rural schools open.', $raw);
        $this->assertStringContainsString('nominations close 2026-12-15', $raw);
        $this->assertStringContainsString('results are due 2027-02-20', $raw);
        $this->assertStringContainsString('STEM teaching', $raw);
        $this->assertStringContainsString('Science taught with almost nothing.', $raw);
        $this->assertSame('', F::raw(null));
    }

    public function test_the_linked_event_and_its_theme_are_included_only_when_published(): void
    {
        DB::table('gates_site_events')->insert(['id' => 9797, 'slug' => 'gala-97', 'title' => 'Teachers Gala',
            'tagline' => 'Light in every classroom', 'event_date' => '2027-02-20', 'status' => 'published']);
        DB::table('gates_event_programmes')->insert(['event_id' => 9797, 'programme_id' => self::PROG]);
        $this->assertStringContainsString('theme: Light in every classroom', F::raw(self::PROG));

        DB::table('gates_site_events')->where('id', 9797)->update(['status' => 'draft']);
        $this->assertStringNotContainsString('Teachers Gala', F::raw(self::PROG),
            'an unpublished event is not something the interviewer may tell a nominee about');
    }

    public function test_short_facts_are_used_as_they_are_without_calling_a_model(): void
    {
        $ai = new class extends AiService {
            public int $calls = 0;
            public function __construct() { parent::__construct(groqKey: 'g-test'); }
            protected function httpPost(string $url, array $headers, array $payload): ?array { $this->calls++; return null; }
        };
        $this->assertSame(F::raw(self::PROG, self::CAT), F::block(self::PROG, self::CAT, $ai));
        $this->assertSame(0, $ai->calls);
    }

    public function test_long_facts_go_to_the_free_tier_first_and_fall_back_to_trimmed_raw(): void
    {
        DB::table('gates_award_programmes')->where('id', self::PROG)
            ->update(['description' => str_repeat('Rural schools stay open because of these teachers. ', 120)]);
        $ai = new class extends AiService {
            public array $urls = [];
            public function __construct() { parent::__construct(groqKey: 'g-test', anthropicKey: 'a-test'); }
            protected function httpPost(string $url, array $headers, array $payload): ?array { $this->urls[] = $url; return null; }
        };
        $out = F::block(self::PROG, self::CAT, $ai);
        $this->assertNotSame('', $out, 'no model answering must still leave the interviewer the facts');
        $this->assertStringContainsString('groq', $ai->urls[0] ?? '', 'the free tier is asked first');
    }

    public function test_only_a_shortlisted_nominee_can_be_sent_the_questionnaire(): void
    {
        DB::table('gates_nominees')->insert(['id' => 9771, 'category_id' => self::CAT, 'name' => 'Below the cut', 'status' => 'approved']);
        $this->assertFalse(\AfricaGates\Services\QuestionnaireService::open(9771)['ok'], 'a nominee off the shortlist was asked');
        $this->assertNotContains(9771, array_map('intval', array_column(\AfricaGates\Services\QuestionnaireService::candidates(), 'id')));

        $this->shortlistNominees(9771);
        $this->assertTrue(\AfricaGates\Services\QuestionnaireService::open(9771)['ok']);
    }

    public function test_what_the_chat_asks_for_replaces_the_default_outcomes_one_at_a_time(): void
    {
        // A programme on the defaults: outcomes derived from the default questions.
        $this->assertTrue((S::outcomes(self::PROG)[0]['derived'] ?? false) || S::outcomes(self::PROG) === []);

        $r = Setup::apply(self::PROG, 'save_outcome', ['slug' => 'pupils', 'label' => 'Pupils taught',
            'description' => 'A count, with who keeps the register.', 'required' => true]);
        $this->assertTrue($r['ok']);
        $this->assertSame(['pupils'], array_keys($this->outcomes()), 'the defaults must give way to what was asked for');
        $this->assertFalse($this->outcomes()['pupils']['derived']);

        Setup::apply(self::PROG, 'save_outcome', ['slug' => 'years', 'label' => 'Years in post', 'description' => 'x', 'required' => false]);
        Setup::apply(self::PROG, 'save_outcome', ['slug' => 'pupils', 'label' => 'Pupils reached', 'description' => 'y', 'required' => false]);
        $o = $this->outcomes();
        $this->assertSame(['pupils', 'years'], array_keys($o), 'overwriting by slug must not add a second row or reorder');
        $this->assertSame('Pupils reached', $o['pupils']['label']);
        $this->assertFalse($o['pupils']['required']);

        $this->assertTrue(Setup::apply(self::PROG, 'remove_outcome', ['slug' => 'years'])['ok']);
        $this->assertSame(['pupils'], array_keys($this->outcomes()));
        $this->assertFalse(Setup::apply(self::PROG, 'remove_outcome', ['slug' => 'pupils'])['ok'], 'the last outcome cannot go');
    }
}
