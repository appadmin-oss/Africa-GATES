<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\CertificateRenderer;
use AfricaGates\Services\CertificateService;
use AfricaGates\Services\OtpService;
use AfricaGates\Services\Recognitions;
use AfricaGates\Services\ReleasedStanding;
use AfricaGates\Services\SnapshotService;
use AfricaGates\Support\OptionalColumn;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * THE PRINTED CERTIFICATE. What matters is what it must never do: say something the announced
 * result does not, tell anybody before the announcement, be issued twice, or be mailed twice.
 */
final class CertificateServiceTest extends TestCase
{
    private const PROG = 71;     // TINYINT programme ids: under 255 (CLAUDE.md)
    private CertificateService $certs;

    protected function setUp(): void
    {
        parent::setUp();
        ReleasedStanding::forget();
        SchemaHas::forget();
        OptionalColumn::forget();
        $this->certs = new CertificateService();
    }

    /** @return array{0:int, 1:array<string,int>} cycle id, nominee ids by name */
    private function edition(string $status, bool $seal, bool $active = true): array
    {
        DB::table('gates_award_programmes')->insert(['id' => self::PROG, 'slug' => 'certs', 'title' => 'Community Champions',
            'is_active' => $active ? 1 : 0, 'scope' => 'continental']);
        $cy = (int) DB::table('gates_award_cycles')->insertGetId(['programme_id' => self::PROG, 'year' => 2026, 'edition_label' => '4th Edition', 'status' => $status]);
        $cat = (int) DB::table('gates_award_categories')->insertGetId(['cycle_id' => $cy, 'slug' => 'teacher', 'title' => 'Teacher of the Year']);
        $ids = [];
        foreach (['Ada Win', 'Bola Second', 'Chi Third', 'Dele Fourth'] as $i => $name) {
            $ids[$name] = (int) DB::table('gates_nominees')->insertGetId(['category_id' => $cat, 'name' => $name, 'status' => 'approved']);
            DB::table('gates_nominations')->insert(['cycle_id' => $cy, 'category_id' => $cat, 'nominee_name' => $name, 'status' => 'approved',
                'nominee_email' => strtolower(strtok($name, ' ')) . '@people.test', 'nominator_name' => 'N', 'nominator_email' => 'n@people.test', 'reference' => 'R' . $i]);
        }
        if ($seal) $this->seal($cy, array_values($ids));
        $sl = (int) DB::table('gates_shortlists')->insertGetId(['cycle_id' => $cy, 'category_id' => $cat, 'status' => 'published']);
        foreach (['Ada Win', 'Bola Second', 'Chi Third'] as $k => $n) DB::table('gates_shortlist_entries')->insert(['shortlist_id' => $sl, 'nominee_id' => $ids[$n], 'rank_no' => $k + 1]);
        return [$cy, $ids];
    }

    private function seal(int $cy, array $order): void
    {
        foreach ($order as $i => $id) {
            DB::table('gates_vote_snapshots')->insert(['cycle_id' => $cy, 'nominee_id' => $id, 'vote_count' => 10 - $i, 'cpi_score' => 500 - $i,
                'capture_kind' => 'release', 'standing_rank' => $i < 3 ? $i + 1 : null, 'in_running' => $i < 3 ? 1 : 0, 'snapshot_at' => '2026-08-01 10:00:00']);
        }
        ReleasedStanding::forget();
    }

    /** @return array<string,string> name => tier, certificates that stand */
    private function held(): array
    {
        return DB::table('gates_certificates')->whereNull('revoked_at')->orderBy('id')->pluck('tier', 'recipient_name')->all();
    }

    /** A transport that records instead of sending. $answer is what it says back. */
    private function mailer(array &$sent, array $answer = ['success' => true], bool $road = true): OtpService
    {
        $m = $this->createMock(OtpService::class);
        $m->method('canSend')->willReturn($road);
        $m->method('sendBranded')->willReturnCallback(function (string $to, string $subject, string $html, string $plain) use (&$sent, $answer) {
            $sent[] = compact('to', 'subject', 'html', 'plain');
            return $answer;
        });
        return $m;
    }

    // ══ What it says ═════════════════════════════════════════════════════════

    public function test_an_announced_standing_issues_each_placing_and_only_once(): void
    {
        [$cy] = $this->edition('results', true);
        $this->assertSame(3, $this->certs->syncCycle($cy)['issued']);
        $this->assertSame(['Ada Win' => 'winner', 'Bola Second' => 'runner_up', 'Chi Third' => 'shortlisted'], $this->held());
        $again = $this->certs->syncCycle($cy);
        $this->assertSame([0, 3], [$again['issued'], $again['unchanged']]);
        $this->assertSame(3, DB::table('gates_certificates')->count());
    }

    public function test_the_status_column_cannot_print_a_winner_the_result_did_not_name(): void
    {
        [$cy, $id] = $this->edition('results', true);
        DB::table('gates_nominees')->where('id', $id['Dele Fourth'])->update(['status' => 'winner']);
        $this->certs->syncCycle($cy);
        $this->assertArrayNotHasKey('Dele Fourth', $this->held());
        $this->assertNull($this->certs->forNominee($id['Dele Fourth'], 'admin:1'));
    }

    public function test_the_certificate_and_the_public_recognition_name_the_same_placing(): void
    {
        [$cy] = $this->edition('results', true);
        Recognitions::syncCycle($cy);
        $this->certs->syncCycle($cy);
        $public = DB::table('gates_recognitions')->pluck('standing', 'recipient_name')->map(fn ($s) => $s === 'finalist' ? 'shortlisted' : $s)->all();
        $this->assertEquals($public, $this->held());
    }

    // ══ When ═════════════════════════════════════════════════════════════════

    public function test_nothing_is_issued_too_early_unannounced_or_for_the_sandbox(): void
    {
        [$cy] = $this->edition('voting', false);
        $this->assertSame('closed', $this->certs->stage($cy));
        $this->certs->syncCycle($cy);
        DB::table('gates_award_cycles')->where('id', $cy)->update(['status' => 'results']);
        $this->assertSame('unsealed', $this->certs->stage($cy));
        $this->certs->syncCycle($cy);
        DB::table('gates_award_programmes')->where('id', self::PROG)->update(['is_active' => 0]);
        $this->assertSame('sandbox', $this->certs->stage($cy));
        $this->certs->syncCycle($cy);
        $this->certs->issueParticipation($cy);
        $this->assertSame([], $this->held());
    }

    public function test_an_early_certificate_is_printed_but_neither_mailed_nor_confirmed(): void
    {
        [$cy, $id] = $this->edition('judging', false);
        $this->certs->syncCycle($cy, 'admin:1');
        $this->assertSame('shortlisted', $this->held()['Chi Third'] ?? null);
        $sent = [];
        $this->assertSame(0, $this->certs->sendPending($this->mailer($sent))['sent']);
        $this->assertSame([], $sent);
        $this->assertFalse($this->certs->isPublic($cy));

        // The announcement: Chi won. The early page stops standing, and the new one is Chi's.
        $code = DB::table('gates_certificates')->where('recipient_name', 'Chi Third')->value('code');
        DB::table('gates_award_cycles')->where('id', $cy)->update(['status' => 'results']);
        $this->seal($cy, [$id['Chi Third'], $id['Ada Win'], $id['Bola Second'], $id['Dele Fourth']]);
        $this->certs->syncCycle($cy, 'release');
        $this->assertSame('winner', $this->held()['Chi Third']);
        $this->assertSame('superseded', $this->certs->findByCode((string) $code)->revoked_kind);
        $this->assertTrue($this->certs->isPublic($cy));
    }

    public function test_the_release_itself_issues_them(): void
    {
        [$cy] = $this->edition('results', false);
        (new SnapshotService())->captureRelease($cy);
        $this->assertArrayHasKey('Chi Third', $this->held());
    }

    // ══ Revoking ═════════════════════════════════════════════════════════════

    public function test_an_administrators_refusal_survives_a_refresh_and_only_they_undo_it(): void
    {
        [$cy, $id] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $c = $this->certs->forNominee($id['Ada Win'], 'admin:1');
        $this->assertTrue($this->certs->revoke((int) $c->id, 'Under review'));
        $this->assertSame(1, $this->certs->syncCycle($cy)['held']);
        $this->assertArrayNotHasKey('Ada Win', $this->held());
        $this->assertTrue($this->certs->restore((int) $c->id));
        $this->assertSame('winner', $this->held()['Ada Win']);
    }

    public function test_a_withdrawn_recognition_takes_the_paper_with_it(): void
    {
        [$cy] = $this->edition('results', true);
        Recognitions::syncCycle($cy);
        $this->certs->syncCycle($cy);
        Recognitions::withdraw((int) DB::table('gates_recognitions')->where('recipient_name', 'Ada Win')->value('id'), 'Found ineligible');
        $c = DB::table('gates_certificates')->where('recipient_name', 'Ada Win')->first();
        $this->assertSame('withdrawn', $c->revoked_kind);
        $this->assertFalse($this->certs->restore((int) $c->id), 'a certificate for a withdrawn award must not verify again');
        $this->certs->syncCycle($cy);
        $this->assertArrayNotHasKey('Ada Win', $this->held());
    }

    public function test_a_deleted_nominees_certificate_is_kept_and_stops_standing(): void
    {
        [$cy, $id] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        DB::table('gates_nominees')->where('id', $id['Ada Win'])->delete();
        $this->certs->nomineeDeleted($id['Ada Win']);
        $this->assertSame('deleted', DB::table('gates_certificates')->where('recipient_name', 'Ada Win')->value('revoked_kind'));
    }

    public function test_a_corrected_name_replaces_the_certificate(): void
    {
        [$cy, $id] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        DB::table('gates_nominees')->where('id', $id['Ada Win'])->update(['name' => 'Adaeze Win']);
        $this->assertSame(1, $this->certs->syncCycle($cy)['reissued']);
        $this->assertSame('winner', $this->held()['Adaeze Win']);
        $this->assertCount(3, $this->held());
    }

    public function test_the_database_itself_refuses_two_standing_certificates(): void
    {
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $row = (array) DB::table('gates_certificates')->first();
        unset($row['id']);
        $this->expectException(\Throwable::class);
        DB::table('gates_certificates')->insert(['code' => 'AG-2026-AAAA-BBBB'] + $row);
    }

    // ══ Participation ════════════════════════════════════════════════════════

    public function test_participation_is_one_per_name_and_never_picks_between_two_addresses(): void
    {
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        foreach ([['Efe Osa', 'efe@people.test'], ['efe  OSA', 'other-efe@people.test'], ['Ada Win', 'ada@people.test'], ['Femi Ojo', 'femi@people.test']] as $i => [$n, $e]) {
            DB::table('gates_nominations')->insert(['cycle_id' => $cy, 'nominee_name' => $n, 'nominee_email' => $e, 'status' => 'rejected',
                'nominator_name' => 'N', 'nominator_email' => 'n@people.test', 'reference' => 'P' . $i]);
        }
        $this->assertSame(3, $this->certs->issueParticipation($cy), 'Dele, Efe once and Femi; Ada already holds better');
        $this->assertSame(0, $this->certs->issueParticipation($cy));
        $this->assertSame('no_email', DB::table('gates_certificates')->where('recipient_name', 'Efe Osa')->value('email_status'));
        $this->assertSame('femi@people.test', DB::table('gates_certificates')->where('recipient_name', 'Femi Ojo')->value('recipient_email'));
    }

    // ══ Email ════════════════════════════════════════════════════════════════

    public function test_each_is_mailed_once_and_claimed_before_it_leaves(): void
    {
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $sent = [];
        $m = $this->createMock(OtpService::class);
        $m->method('canSend')->willReturn(true);
        $m->method('sendBranded')->willReturnCallback(function (string $to) use (&$sent) {
            $sent[$to] = DB::table('gates_certificates')->where('recipient_email', $to)->value('email_status');
            return ['success' => true];
        });
        $this->assertSame(3, $this->certs->sendPending($m, 50, 'https://site.test')['sent']);
        $this->assertSame(['ada@people.test' => 'sending', 'bola@people.test' => 'sending', 'chi@people.test' => 'sending'], $sent);
        $this->assertSame(0, $this->certs->sendPending($m, 50, 'https://site.test')['sent']);
    }

    public function test_with_no_way_to_send_they_wait_rather_than_reading_as_sent(): void
    {
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $sent = [];
        $this->assertSame(3, $this->certs->sendPending($this->mailer($sent, ['success' => true], false))['remaining']);
        $this->assertSame([], $sent);
    }

    public function test_a_refusal_is_final_a_deferral_waits_and_a_failure_stops_at_three(): void
    {
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $sent = [];
        $state = fn () => array_values(array_unique(DB::table('gates_certificates')->pluck('email_status')->all()));
        $this->certs->sendPending($this->mailer($sent, ['success' => false, 'held' => 'deferred']));
        $this->assertSame(['pending'], $state());
        $this->assertSame(0, (int) DB::table('gates_certificates')->max('email_attempts'), 'being held is not a failed try');
        for ($i = 0; $i < 3; $i++) $this->certs->sendPending($this->mailer($sent, ['success' => false, 'error' => 'timeout']));
        $this->assertSame(['failed'], $state());

        $id = (int) DB::table('gates_certificates')->value('id');
        $this->certs->setEmail($id, 'right@people.test');
        $this->certs->sendPending($this->mailer($sent, ['success' => false, 'held' => 'refused', 'error' => 'dead address']), 1, '', $id);
        $this->assertSame('failed', $this->certs->find($id)->email_status);
    }

    // ══ Numbers, names and the page ══════════════════════════════════════════

    public function test_a_number_is_read_however_it_was_typed(): void
    {
        $this->assertSame('AG-2026-K7QM-R4XW', CertificateService::normaliseCode(' ag 2026 k7qm-r4xw '));
        $this->assertSame('', CertificateService::normaliseCode('AG-2026-K7QM'));
        [$cy] = $this->edition('results', true);
        $this->certs->syncCycle($cy);
        $code = (string) DB::table('gates_certificates')->value('code');
        $this->assertNotNull($this->certs->findByCode(strtolower(str_replace('-', '', $code))));
    }

    public function test_the_script_signature(): void
    {
        foreach (['Babatunde Adeola' => 'B. Adeola', 'Prof. Dr Ngozi Eze, PhD' => 'N. Eze', 'Asa' => 'Asa', 'Chief' => 'Chief'] as $in => $out) {
            $this->assertSame($out, CertificateRenderer::scriptName($in));
        }
        $this->assertSame('Babatunde Adeola', CertificateRenderer::signatories()[0]['name']);
    }

    public function test_every_tier_draws_and_a_settings_row_cannot_read_a_file_outside_uploads(): void
    {
        DB::table('gates_settings')->updateOrInsert(['key_name' => 'certificate_sig1_image'], ['value' => '/../resources/certificates/logo.png']);
        $r = new CertificateRenderer();
        $images = static fn (string $pdf): int => substr_count($pdf, '/Subtype /Image');
        foreach (CertificateService::TIERS as $t) {
            $pdf = $r->pdf(CertificateRenderer::sample($t), 'https://site.test');
            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertSame(1, $images($pdf), 'the logo, and no picture named from outside public/uploads');
        }
    }

    /** "Adébáyọ̀" lost its last accent, silently, in every face bundled here. */
    public function test_tone_marks_over_a_dotted_letter_are_drawn(): void
    {
        $undot = new \ReflectionMethod(CertificateRenderer::class, 'undot');
        $this->assertSame(['Adébáyò', [6]], $undot->invoke(null, 'Adébáyọ̀'));
        $this->assertSame(['Uche', [0]], $undot->invoke(null, 'Ụche'));
    }

    /** Production keeps uploads on Cloudinary, and every signature was refused there. */
    public function test_a_signature_saves_and_prints_with_cloud_storage_on(): void
    {
        $root = sys_get_temp_dir() . '/ag-sig-' . bin2hex(random_bytes(5));
        mkdir($root . '/uploads', 0775, true);
        $png = $root . '/in.png';
        $im = imagecreatetruecolor(300, 90);
        imagefilledrectangle($im, 20, 40, 280, 50, (int) imagecolorallocate($im, 10, 200, 30));
        imagepng($im, $png);
        $_ENV['CLOUDINARY_URL'] = 'cloudinary://12345:secret@testcloud';
        try {
            $url = 'https://res.cloudinary.com/testcloud/image/upload/v1/signatures/x.png';
            $http = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(200, [], (string) json_encode(['public_id' => 'signatures/x', 'secure_url' => $url, 'width' => 300, 'height' => 90, 'bytes' => 900])),
            ]))]);
            $c = new \AfricaGates\Admin\Controllers\CertificatesController($this->createMock(\Slim\Views\Twig::class), new \AfricaGates\Admin\Services\AuditService(),
                $this->certs, new CertificateRenderer(), new \AfricaGates\Admin\Services\SettingsService(),
                new \AfricaGates\Admin\Services\UploadService($root, new \AfricaGates\Services\CloudinaryService(null, $http)), $this->createMock(OtpService::class));
            unset($_SESSION['flash_error']);
            $c->signatories((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', '/admin/certificates/signatories')
                ->withParsedBody(['sig1_name' => 'Ada Obi', 'sig1_title' => 'Director'])
                ->withUploadedFiles(['sig1_image' => new \Slim\Psr7\UploadedFile($png, 'sig.png', 'image/png', (int) filesize($png), UPLOAD_ERR_OK)]), new \Slim\Psr7\Response());

            $this->assertArrayNotHasKey('flash_error', $_SESSION);
            $this->assertSame($url, DB::table('gates_uploads')->where('attached_to_type', 'certificate_signatory')->value('path'), 'the cloud was not on, so this proves nothing');
            $pdf = (new CertificateRenderer($root))->pdf(CertificateRenderer::sample('winner'), 'https://site.test');
            $this->assertSame(2, substr_count($pdf, '/Subtype /Image'), 'the logo and the signature');
        } finally {
            unset($_ENV['CLOUDINARY_URL'], $_SESSION['flash_error'], $_SESSION['flash_ok']);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }
}
