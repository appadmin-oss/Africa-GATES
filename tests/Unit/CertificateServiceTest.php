<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Console\Commands\CycleAdvanceCommand;
use AfricaGates\Services\CertificateRenderer;
use AfricaGates\Services\CertificateService;
use AfricaGates\Services\OtpService;
use Illuminate\Database\Capsule\Manager as DB;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\TestCase;

/** Records what would have been emailed instead of sending it. */
final class SpyMailer extends OtpService
{
    public array $sent = [];
    public function __construct() { parent::__construct([]); }
    public function smtpConfigured(): bool { return true; }
    public function sendBranded(string $to, string $subject, string $htmlBody, string $plainBody = ''): array
    {
        $this->sent[] = $to;
        return ['success' => true];
    }
}

/**
 * Certificates: who gets which tier, the early-access gate (judging has
 * started), and the promise that nothing leaves the building — no email, no
 * public details — until results are released.
 */
class CertificateServiceTest extends TestCase
{
    private CertificateService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new CertificateService();
    }

    private function seed(string $cycleStatus = 'voting'): void
    {
        DB::table('gates_award_programmes')->insert(['id' => 1, 'slug' => 'p1', 'title' => 'Carol Awards']);
        DB::table('gates_award_cycles')->insert(['id' => 1, 'programme_id' => 1, 'year' => 2026, 'status' => $cycleStatus]);
        DB::table('gates_award_categories')->insert(['id' => 1, 'cycle_id' => 1, 'slug' => 'c1', 'title' => 'Best Choir']);
        DB::table('gates_profiles')->insert(['id' => 7, 'slug' => 'win', 'display_name' => 'Winner Person', 'email' => 'win@example.org']);
        DB::table('gates_nominees')->insert([
            ['id' => 1, 'category_id' => 1, 'name' => 'Winner Person', 'status' => 'winner', 'vote_count' => 9, 'profile_id' => 7],
            ['id' => 2, 'category_id' => 1, 'name' => 'Second Person', 'status' => 'runner_up', 'vote_count' => 5, 'profile_id' => null],
            ['id' => 3, 'category_id' => 1, 'name' => 'Shortlisted Person', 'status' => 'approved', 'vote_count' => 2, 'profile_id' => null],
            ['id' => 4, 'category_id' => 1, 'name' => 'Still Pending', 'status' => 'pending', 'vote_count' => 0, 'profile_id' => null],
        ]);
    }

    private function tierOf(int $nomineeId): ?string
    {
        return $this->svc->activeForNominee($nomineeId)?->tier;
    }

    /* ── early-access gate ───────────────────────────────────── */

    public function test_nothing_is_issued_before_judging_starts(): void
    {
        $this->seed('voting');
        $this->assertFalse($this->svc->judgingStarted(1));
        $r = $this->svc->issueForCycle(1);
        $this->assertSame(0, $r['issued']);
        $this->assertSame(0, DB::table('gates_certificates')->count());
        $this->assertSame('skipped', $this->svc->syncNominee(1, 'admin:1', true), 'admin download must be refused before judging');
    }

    public function test_a_recorded_judge_score_counts_as_judging_started(): void
    {
        $this->seed('voting');
        DB::table('gates_judge_criteria_scores')->insert(['judge_id' => 1, 'nominee_id' => 3, 'category_id' => 1, 'criterion_id' => 1, 'score' => 7]);
        $this->assertTrue($this->svc->judgingStarted(1));
        $this->assertTrue($this->svc->downloadsAllowed(1));
    }

    public function test_once_judging_starts_admins_can_issue_with_the_right_tiers(): void
    {
        $this->seed('judging');
        $r = $this->svc->issueForCycle(1, 'admin:1');
        $this->assertSame(3, $r['issued']);
        $this->assertSame('winner', $this->tierOf(1));
        $this->assertSame('runner_up', $this->tierOf(2));
        $this->assertSame('shortlisted', $this->tierOf(3));
        $this->assertNull($this->tierOf(4), 'a pending nominee is not shortlisted');
        $this->assertSame('win@example.org', $this->svc->activeForNominee(1)->recipient_email);
        $this->assertMatchesRegularExpression('/^AG-2026-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $this->svc->activeForNominee(1)->code);
    }

    /* ── held until release ──────────────────────────────────── */

    public function test_early_certificates_are_not_emailed_until_results_are_released(): void
    {
        $this->seed('judging');
        $this->svc->issueForCycle(1);
        $mailer = new SpyMailer();

        $r = $this->svc->sendPending($mailer);
        $this->assertSame(0, $r['sent']);
        $this->assertSame([], $mailer->sent, 'no email may leave before results are released');
        $this->assertFalse($this->svc->isReleased(1));

        DB::table('gates_award_cycles')->where('id', 1)->update(['status' => 'results']);
        $r = $this->svc->sendPending($mailer);
        $this->assertSame(1, $r['sent'], 'only the winner has an address');
        $this->assertSame(['win@example.org'], $mailer->sent);
        $this->assertSame('sent', $this->svc->activeForNominee(1)->email_status);
    }

    public function test_without_smtp_certificates_stay_queued_instead_of_falsely_sent(): void
    {
        $this->seed('results');
        $this->svc->issueForCycle(1);
        $r = $this->svc->sendPending(new OtpService([]));
        $this->assertSame(0, $r['sent']);
        $this->assertSame('pending', $this->svc->activeForNominee(1)->email_status);
    }

    /* ── keeping certificates in step with results ───────────── */

    public function test_editing_a_nominee_before_release_does_not_create_a_certificate(): void
    {
        $this->seed('judging');
        $this->assertSame('skipped', $this->svc->syncNominee(3), 'an edit alone must not issue early');
        $this->assertSame(0, DB::table('gates_certificates')->count());
    }

    public function test_a_result_change_reissues_and_keeps_the_old_code_revoked(): void
    {
        $this->seed('judging');
        $this->svc->issueForCycle(1);
        $old = $this->svc->activeForNominee(3);

        DB::table('gates_nominees')->where('id', 3)->update(['status' => 'winner']);
        $this->assertSame('reissued', $this->svc->syncNominee(3));

        $this->assertSame('winner', $this->tierOf(3));
        $oldNow = $this->svc->find((int) $old->id);
        $this->assertNotNull($oldNow->revoked_at, 'the superseded certificate must still verify, as revoked');
        $this->assertSame('unchanged', $this->svc->syncNominee(3));
    }

    public function test_leaving_the_shortlist_withdraws_the_certificate(): void
    {
        $this->seed('results');
        $this->svc->issueForCycle(1);
        DB::table('gates_nominees')->where('id', 2)->update(['status' => 'pending']);
        $this->assertSame('revoked', $this->svc->syncNominee(2));
        $this->assertNull($this->tierOf(2));
    }

    /* ── participation (not shortlisted) ─────────────────────── */

    public function test_participation_merges_duplicates_and_skips_shortlisted_names(): void
    {
        $this->seed('judging');
        DB::table('gates_nominations')->insert([
            ['id' => 1, 'cycle_id' => 1, 'nominee_name' => 'Ada Obi', 'nominee_email' => 'ada@example.org', 'status' => 'rejected', 'nominator_name' => 'x', 'nominator_email' => 'x@example.org'],
            ['id' => 2, 'cycle_id' => 1, 'nominee_name' => '  ada  OBI ', 'nominee_email' => null, 'status' => 'pending', 'nominator_name' => 'y', 'nominator_email' => 'y@example.org'],
            ['id' => 3, 'cycle_id' => 1, 'nominee_name' => 'Shortlisted Person', 'nominee_email' => null, 'status' => 'rejected', 'nominator_name' => 'z', 'nominator_email' => 'z@example.org'],
        ]);
        $this->assertSame(1, $this->svc->issueParticipation(1));
        $this->assertSame(0, $this->svc->issueParticipation(1), 'running it twice issues nothing new');
        $c = DB::table('gates_certificates')->where('tier', 'participation')->first();
        $this->assertSame('Ada Obi', $c->recipient_name);
        $this->assertSame('ada@example.org', $c->recipient_email);
    }

    public function test_participation_waits_for_judging_too(): void
    {
        $this->seed('voting');
        DB::table('gates_nominations')->insert(['id' => 1, 'cycle_id' => 1, 'nominee_name' => 'Ada Obi', 'status' => 'rejected', 'nominator_name' => 'x', 'nominator_email' => 'x@example.org']);
        $this->assertSame(0, $this->svc->issueParticipation(1));
    }

    /* ── automatic issue at results (cron) ───────────────────── */

    public function test_cycle_advance_issues_certificates_when_results_are_released(): void
    {
        $this->seed('judging');
        DB::table('gates_award_cycles')->where('id', 1)->update([
            'voting_open' => '2020-02-01 00:00:00', 'voting_close' => '2020-03-01 00:00:00', 'results_date' => '2020-04-01 00:00:00',
        ]);
        (new CommandTester(new CycleAdvanceCommand()))->execute([]);

        $this->assertSame('results', DB::table('gates_award_cycles')->where('id', 1)->value('status'));
        $this->assertSame(3, DB::table('gates_certificates')->whereNull('revoked_at')->count(), 'every shortlisted nominee gets one');
    }

    /* ── codes, signatories, rendering ───────────────────────── */

    public function test_codes_are_normalised_from_loose_input(): void
    {
        $this->assertSame('AG-2026-ABCD-2345', CertificateService::normaliseCode(' ag 2026 abcd 2345 '));
        $this->assertSame('', CertificateService::normaliseCode('not a code'));
    }

    public function test_script_signature_is_initial_and_surname_without_honorifics(): void
    {
        $this->assertSame('B. Adeola', CertificateRenderer::scriptName('Babatunde Adeola'));
        $this->assertSame('B. Adeola', CertificateRenderer::scriptName('Dr. Babatunde Adeola'));
        $this->assertSame('A. Bello-Yusuf', CertificateRenderer::scriptName('Prof Amina Bello-Yusuf, PhD'));
        $this->assertSame('Adeola', CertificateRenderer::scriptName('Adeola'));
    }

    public function test_default_convener_is_babatunde_adeola(): void
    {
        $s = CertificateRenderer::signatories();
        $this->assertCount(1, $s);
        $this->assertSame('Babatunde Adeola', $s[0]['name']);
        $this->assertSame('Convener, Africa GATES', $s[0]['title']);
        $this->assertSame('B. Adeola', $s[0]['script']);
        $this->assertNull($s[0]['image']);
    }

    public function test_a_second_signatory_appears_once_named(): void
    {
        DB::table('gates_settings')->insert(['key_name' => 'certificate_sig2_name', 'value' => 'Amina Bello']);
        DB::table('gates_settings')->insert(['key_name' => 'certificate_sig2_title', 'value' => 'Chair, Judging Panel']);
        $s = CertificateRenderer::signatories();
        $this->assertCount(2, $s);
        $this->assertSame('A. Bello', $s[1]['script']);
    }

    public function test_signature_images_are_only_read_from_public_uploads(): void
    {
        DB::table('gates_settings')->insert(['key_name' => 'certificate_sig1_image', 'value' => '/../resources/certificates/logo.png']);
        $html = (new CertificateRenderer())->html(CertificateRenderer::sample('winner'));
        $this->assertStringNotContainsString('Signature of', $html, 'a path outside public/uploads must fall back to the script name');
        $this->assertStringContainsString('B. Adeola', $html);
    }

    public function test_each_tier_renders_a_pdf_with_its_own_wording(): void
    {
        $r = new CertificateRenderer();
        $words = ['winner' => 'of Award', 'runner_up' => 'of Distinction', 'shortlisted' => 'of Nomination', 'participation' => 'of Participation'];
        foreach ($words as $tier => $sub) {
            $html = $r->html(CertificateRenderer::sample($tier));
            $this->assertStringContainsString($sub, $html);
            if ($tier === 'participation') {
                $this->assertStringNotContainsString('Nominee', $html, 'non-shortlisted people are never called nominees');
            }
        }
        $this->assertStringStartsWith('%PDF', $r->pdf(CertificateRenderer::sample('winner')));
    }
}
