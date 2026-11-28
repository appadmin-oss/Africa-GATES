<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\AiGateway;
use AfricaGates\Services\AiService;
use AfricaGates\Services\Business\Marketplace;
use AfricaGates\Services\Business\Moments;
use AfricaGates\Services\Business\PressKit;
use AfricaGates\Services\Business\PressWriter;
use AfricaGates\Services\Business\Showcase;
use AfricaGates\Services\MobiliserHonours;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Services\SupporterRecord;
use AfricaGates\Services\VoteService;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * PHASE 2 OF THE NOMINEE'S GROWTH (owner-approved): moments to post, AI press releases and posts
 * held to the facts, the winners' marketplace, and recognition for the supporters who bring
 * others to vote.
 *
 * What these try to break: a "Top 3" card for a nominee who has dropped out of the top three or
 * whose voting has closed; a "Winner" moment from the live status column or an unannounced cycle;
 * the nominee emailed twice for one moment, or about a moment that was already true before
 * anybody watched; a model's press release that says "award-winning" or invents a number reaching
 * the page; a stored AI draft outliving the facts it was written from; the AI allowance ignored;
 * the marketplace listing an unannounced, withdrawn or sandbox result; a mobiliser credited for a
 * fraud-flagged voter or for every vote a buyer bought; a supporter named without consent; an
 * honour given while the places can still change.
 *
 * Programme ids below 255 (TINYINT clamp on MySQL); one ballot row per vote.
 */
final class NomineeGrowthTest extends TestCase
{
    private const P = 98, Y = 9801, C = 9811, A = 9821, B = 9822, D = 9823, E = 9824;
    private const SP = 99, SY = 9901, SC = 9911, S = 9921;

    protected function setUp(): void
    {
        parent::setUp();
        \AfricaGates\Services\SupporterSpotlight::$ttl = 0;   // the board is cached; every figure here is read fresh
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::P, 'slug' => 'grow-award', 'title' => 'Grow Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::Y, 'programme_id' => self::P, 'year' => (int) date('Y'), 'status' => 'voting',
            'voting_open' => date('Y-m-d H:i:s', strtotime('-10 days')), 'voting_close' => date('Y-m-d H:i:s', strtotime('+5 days'))]);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::C, 'cycle_id' => self::Y, 'slug' => 'makers', 'title' => 'Best Maker']);
        foreach ([self::A => ['Ada Obi', 50], self::B => ['Bola Ade', 40], self::D => ['Dayo Eze', 30], self::E => ['Efe Uko', 20]] as $id => [$name, $v]) {
            DB::table('gates_nominees')->insert(['id' => $id, 'name' => $name, 'category_id' => self::C, 'status' => 'approved', 'country_code' => 'NG',
                'vote_count' => $v, 'organic_vote_count' => $v]);
        }
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::SP, 'slug' => 'sandbox-grow', 'title' => 'Sandbox', 'is_active' => 0]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::SY, 'programme_id' => self::SP, 'year' => (int) date('Y'), 'status' => 'results']);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::SC, 'cycle_id' => self::SY, 'slug' => 'demo', 'title' => 'Demo']);
        DB::table('gates_nominees')->insert(['id' => self::S, 'name' => 'Sandy Box', 'category_id' => self::SC, 'status' => 'winner', 'vote_count' => 0, 'organic_vote_count' => 0]);
        $now = date('Y-m-d H:i:s');
        DB::table('gates_nominee_details')->insert(['nominee_id' => self::A, 'emails' => json_encode(['ada.private@example.com']), 'created_at' => $now, 'updated_at' => $now]);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        \AfricaGates\Services\SupporterSpotlight::$ttl = 60;
        parent::tearDown();
    }

    private function milestone(int $nid, string $kind, int $value, string $ago = '-1 hour', int $quiet = 0): void
    {
        DB::table('gates_nominee_milestones')->insert(['nominee_id' => $nid, 'cycle_id' => self::Y, 'kind' => $kind, 'value' => $value,
            'reached_at' => date('Y-m-d H:i:s', strtotime($ago)), 'quiet' => $quiet, 'notified_at' => null]);
    }

    private function recognise(int $nid, string $standing, int $cycle = self::Y, int $cat = self::C, int $prog = self::P): int
    {
        $iss = (int) (DB::table('gates_recognition_issuers')->where('programme_id', $prog)->value('id') ?? 0);
        if ($iss === 0) {
            $iss = (int) DB::table('gates_recognition_issuers')->insertGetId(['issuer_type' => 'organisation', 'name' => 'Award', 'programme_id' => $prog,
                'verified_at' => date('Y-m-d H:i:s'), 'verified_basis' => 'platform_count', 'created_at' => date('Y-m-d H:i:s')]);
        }
        return (int) DB::table('gates_recognitions')->insertGetId(['issuer_id' => $iss, 'recipient_nominee_id' => $nid, 'recipient_name' => 'x',
            'kind' => 'award', 'standing' => $standing, 'title' => $standing, 'citation' => 'Sealed.', 'issued_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'reference' => 'AGR-' . $cycle . '-' . $nid, 'visibility' => 'public', 'cycle_id' => $cycle, 'category_id' => $cat, 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function release(): void
    {
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'results', 'voting_close' => date('Y-m-d H:i:s', strtotime('-3 days'))]);
    }

    /** @return array{0:callable, 1:\ArrayObject} */
    private function outbox(bool $ok = true): array
    {
        $box = new \ArrayObject();
        return [static function (string $to, string $s, string $h, string $p) use ($box, $ok): bool { $box[] = ['to' => $to, 'subject' => $s, 'plain' => $p]; return $ok; }, $box];
    }

    private function hit(string $uri): \Psr\Http\Message\ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $uri, ['REMOTE_ADDR' => '10.3.3.3', 'HTTP_ACCEPT' => 'text/html']);
        return \Tests\Support\TestApp::build()->handle($req);
    }

    private function fakeAi(?string $reply): AiService
    {
        return new class ($reply) extends AiService {
            public function __construct(private readonly ?string $reply) { parent::__construct(groqKey: 'test-key'); }
            public function complete(string $system, string $user, int $maxTokens = 512, bool $json = false, float $temperature = 0.2, array $route = [], int $maxAttempts = 0): ?string { return $this->reply; }
            public function lastUsage(): array { return ['in' => 10, 'out' => 10]; }
            public function lastProvider(): ?string { return 'groq'; }
            public function lastModel(): ?string { return 'test'; }
        };
    }

    // ── moments ──────────────────────────────────────────────────────────────────

    public function test_moments_come_only_from_the_record_and_a_race_moment_only_while_it_is_still_true(): void
    {
        $this->milestone(self::A, 'people', 10);
        $this->milestone(self::A, 'top3', 3);
        $this->milestone(self::E, 'top3', 3);       // recorded once; Efe is fourth of four now
        $this->milestone(self::E, 'lead', 1);
        DB::table('gates_nominees')->where('id', self::A)->update(['status' => 'winner']);   // live column only

        $kinds = array_map(fn ($m) => $m['kind'] . '-' . $m['value'], Moments::forNominee(self::A));
        $this->assertSame(['top3-3', 'people-10'], $kinds, 'a winner moment from the live status, or the race moment missing');
        $this->assertSame([], Moments::forNominee(self::E), 'a Top 3 card for somebody no longer in the top three');

        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'judging', 'voting_close' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        $this->assertSame(['people'], array_column(Moments::forNominee(self::A), 'kind'), 'a race moment outlived the race');

        $this->recognise(self::A, 'winner');
        $this->assertSame([], array_values(array_filter(Moments::forNominee(self::A), fn ($m) => $m['kind'] === 'winner')), 'a recognition in an unreleased cycle');
        $this->release();
        $w = Moments::find(self::A, 'winner', 1);
        $this->assertNotNull($w);
        $this->assertStringStartsWith('I won Best Maker at ', $w['caption']);
        $this->assertStringStartsWith('https://wa.me/?text=', $w['share']['whatsapp']);
    }

    public function test_the_cards_are_status_and_feed_sized_and_nothing_unrecorded_is_drawn(): void
    {
        $this->milestone(self::A, 'people', 10);
        $status = Moments::png(self::A, 'people', 10, 'status');
        $square = Moments::png(self::A, 'people', 10, 'square');
        $this->assertSame([1080, 1920], array_slice(getimagesizefromstring((string) $status), 0, 2));
        $this->assertSame([1080, 1080], array_slice(getimagesizefromstring((string) $square), 0, 2));
        $this->assertNull(Moments::png(self::A, 'people', 100, 'status'), 'a card for a threshold never reached');
        $this->assertNull(Moments::png(self::A, 'winner', 1, 'status'), 'a winner card nobody announced');

        $res = $this->hit('/vote/grow-award/' . self::A . '-ada-obi/moment/people-10-status.png');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('image/png', $res->getHeaderLine('Content-Type'));
        $this->assertSame(404, $this->hit('/vote/grow-award/' . self::A . '-ada-obi/moment/lead-1-square.png')->getStatusCode());
    }

    public function test_the_sandbox_has_no_moments(): void
    {
        $this->recognise(self::S, 'winner', self::SY, self::SC, self::SP);
        DB::table('gates_nominee_milestones')->insert(['nominee_id' => self::S, 'cycle_id' => self::SY, 'kind' => 'people', 'value' => 10,
            'reached_at' => date('Y-m-d H:i:s'), 'quiet' => 0]);
        $this->assertSame([], Moments::forNominee(self::S));
        $this->assertSame(404, $this->hit('/vote/sandbox-grow/' . self::S . '-sandy-box/moment/people-10-square.png')->getStatusCode());
    }

    public function test_the_nominee_is_emailed_once_per_moment_and_never_about_one_already_true(): void
    {
        $this->milestone(self::A, 'people', 10, '-1 hour', 1);    // the first look's quiet record: recent, still not news
        $this->milestone(self::A, 'people', 25);
        [$send, $box] = $this->outbox();
        $this->assertSame(1, Moments::sweep(null, null, $send, 'https://ag.test'));
        $this->assertSame('ada.private@example.com', $box[0]['to']);
        $this->assertStringContainsString('25 supporters', $box[0]['subject']);
        $this->assertSame(0, Moments::sweep(null, null, $send, 'https://ag.test'), 'a second tick sent it again');
        $this->assertCount(1, $box, 'the quiet first-look record was announced as news');

        // Two moments at once: one per tick, the bigger first.
        $this->milestone(self::A, 'people', 50);
        $this->milestone(self::A, 'shortlist', 1);
        Moments::sweep(null, null, $send, 'https://ag.test');
        $this->assertStringContainsString('shortlist', $box[1]['subject']);
        Moments::sweep(null, null, $send, 'https://ag.test');
        $this->assertStringContainsString('50 supporters', $box[2]['subject']);
    }

    public function test_a_failed_send_is_tried_again_and_a_claim_already_held_is_not(): void
    {
        $this->milestone(self::A, 'people', 25);
        [$fail] = $this->outbox(false);
        $this->assertSame(0, Moments::sweep(null, null, $fail, 'https://ag.test'));
        [$send, $box] = $this->outbox();
        $this->assertSame(1, Moments::sweep(null, null, $send, 'https://ag.test'), 'a failed send was recorded as said');
        // An overlapping tick that claimed it first owns it.
        $this->milestone(self::A, 'people', 50);
        \AfricaGates\Support\BroadcastLog::claim('moment:' . self::A . ':people-50', 'ada.private@example.com', self::A);
        Moments::sweep(null, null, $send, 'https://ag.test');
        $this->assertCount(1, $box);
    }

    public function test_the_nominee_page_carries_moments_the_writer_and_the_vote_page_its_mobilisers(): void
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Ada Obi', 'email' => 'ada@example.test', 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        DB::table('gates_nominee_details')->where('nominee_id', self::A)->update(['user_id' => $uid]);
        $this->milestone(self::A, 'people', 10);
        $html = \Tests\Support\ChromeRender::html('/account/nomination/' . self::A, ['user_id' => $uid]);
        foreach (['id="nm-moments"', '/moment/people-10-status.png', 'https://wa.me/?text=', 'id="nm-writer"', 'Written from your recorded facts by a template',
                  'writing with AI is not set up on this site'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle . ' missing from the nominee\'s page');
        }
        $this->assertStringNotContainsString('name="do" value="press_ai"', $html, 'a button offered for a model that is not there');

        $this->vote('named@example.com', self::A, 'Bisi Named', 1);
        $this->link('named@example.com', self::A, $this->people('n', 2, self::A));
        $res = $this->hit('/vote/grow-award/' . self::A . '-ada-obi');
        $this->assertSame(200, $res->getStatusCode());
        $ballot = (string) $res->getBody();
        $this->assertStringContainsString('Bisi Named · 2 people', $ballot);
        $this->assertStringContainsString('/vote/grow-award/mobilisers', $ballot);
    }

    // ── AI press releases and posts ──────────────────────────────────────────────

    private function facts(int $nid = self::A): array
    {
        return PressKit::facts(PressKit::nominee($nid), Showcase::forNominee($nid), 'https://ag.test');
    }

    private function answer(array $over = []): string
    {
        return json_encode($over + ['headline' => 'Ada Obi nominated for Best Maker',
            'paragraphs' => ['Ada Obi has been nominated for Best Maker in the Grow Award.', 'Supporters can vote at https://ag.test/vote/grow-award/' . self::A . '-ada-obi.'],
            'whatsapp' => 'I have been nominated for Best Maker! Please vote: https://ag.test/vote/grow-award/' . self::A . '-ada-obi',
            'instagram' => 'Nominated for Best Maker. Link in bio. #GrowAward',
            'x' => 'Nominated for Best Maker. Vote: https://ag.test/vote/grow-award/' . self::A . '-ada-obi']);
    }

    public function test_the_template_passes_its_own_check_for_every_standing(): void
    {
        Showcase::saveForNominee(self::A, ['biz_name' => 'Ada Leather', 'biz_tagline' => 'Shoes', 'biz_sector' => 'fashion']);
        foreach ([null, 'finalist', 'runner_up', 'winner'] as $standing) {
            DB::table('gates_recognitions')->delete();
            if ($standing) { $this->release(); $this->recognise(self::A, $standing); }
            $n = PressKit::nominee(self::A); $f = $this->facts();
            $v = PressWriter::view($n, Showcase::forNominee(self::A), $f);
            foreach (array_merge([$v['release']['text']], array_values($v['posts'])) as $t) {
                $this->assertSame([], PressKit::unsupported($t, $f), ($standing ?? 'nominee') . ': the template says what the facts do not: ' . $t);
            }
        }
    }

    public function test_the_check_names_an_invented_claim_but_not_a_recorded_name(): void
    {
        $f = $this->facts();
        $this->assertSame(['winning'], PressKit::unsupported('The award-winning maker Ada Obi.', $f));
        $this->assertSame(['finalist'], PressKit::unsupported('Ada Obi, a finalist.', $f));
        $this->assertSame(['top three'], PressKit::unsupported('Ada is in the top three.', $f));
        $this->assertSame(['5,000'], PressKit::unsupported('She serves 5,000 customers.', $f));
        DB::table('gates_award_categories')->where('id', self::C)->update(['title' => 'Community Champion']);
        $f = $this->facts();
        $this->assertSame([], PressKit::unsupported('Ada Obi is nominated for Community Champion.', $f), 'a category name was read as a claim');
        $this->assertSame(['champion'], PressKit::unsupported('Ada Obi is the champion.', $f));
    }

    public function test_a_model_answer_is_kept_only_whole_and_only_if_true(): void
    {
        $n = PressKit::nominee(self::A);
        $bad = (new AiGateway($this->fakeAi($this->answer(['x' => 'Award-winning maker Ada Obi. Vote: https://ag.test/vote/grow-award/' . self::A . '-ada-obi']))));
        $r = PressWriter::write($n, null, $this->facts(), $bad, new RateLimitService());
        $this->assertFalse($r['ok']);
        $this->assertFalse(PressWriter::view($n, null, $this->facts())['ai'], 'an answer with one false post was stored');

        $good = new AiGateway($this->fakeAi('Here it is: ' . $this->answer()));
        $this->assertTrue(PressWriter::write($n, null, $this->facts(), $good, new RateLimitService())['ok']);
        $v = PressWriter::view($n, null, $this->facts());
        $this->assertTrue($v['ai']);
        $this->assertSame('Ada Obi nominated for Best Maker', $v['release']['headline']);

        // The facts move: the draft written from the old ones is retired.
        Showcase::saveForNominee(self::A, ['biz_name' => 'Ada Leather', 'biz_sector' => 'fashion']);
        $this->assertFalse(PressWriter::view($n, Showcase::forNominee(self::A), $this->facts())['ai'], 'a draft outlived its facts');

        $res = $this->hit('/vote/grow-award/' . self::A . '-ada-obi/press');
        $this->assertStringContainsString('Written from the facts above.', (string) $res->getBody());
    }

    public function test_with_no_provider_the_template_is_used_and_said(): void
    {
        $r = PressWriter::write(PressKit::nominee(self::A), null, $this->facts(), new AiGateway(new AiService()), new RateLimitService());
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not set up', $r['error']);
        $this->assertFalse(PressWriter::view(PressKit::nominee(self::A), null, $this->facts())['ai']);
    }

    public function test_the_daily_allowance_is_the_settings_and_is_floored(): void
    {
        DB::table('gates_settings')->insert(['key_name' => PressWriter::SETTING_PER_DAY, 'value' => '0']);
        $this->assertSame(1, PressWriter::perDay(), 'a 0 in settings switched the feature off silently');
        $gw = new AiGateway($this->fakeAi($this->answer()));
        $rl = new RateLimitService();
        $this->assertTrue(PressWriter::write(PressKit::nominee(self::A), null, $this->facts(), $gw, $rl)['ok']);
        $r = PressWriter::write(PressKit::nominee(self::A), null, $this->facts(), $gw, $rl);
        $this->assertFalse($r['ok'], 'the allowance did not hold');
        $this->assertStringContainsString('tries used', $r['error']);
    }

    // ── the winners' marketplace ─────────────────────────────────────────────────

    public function test_the_marketplace_lists_only_announced_results_with_a_business(): void
    {
        foreach ([self::A => 'fashion', self::B => 'food', self::D => 'food'] as $id => $sec) {
            Showcase::saveForNominee($id, ['biz_name' => 'Biz ' . $id, 'biz_sector' => $sec, 'biz_country' => $id === self::B ? 'GH' : 'NG']);
        }
        Showcase::saveForNominee(self::S, ['biz_name' => 'Sandbox Biz', 'biz_sector' => 'food']);
        DB::table('gates_nominees')->where('id', self::S)->update(['business_json' => Showcase::encode(Showcase::validate(['biz_name' => 'Sandbox Biz', 'biz_sector' => 'food'])['doc']), 'business_sector' => 'food']);
        $this->recognise(self::A, 'winner');
        $this->recognise(self::B, 'runner_up');
        $wd = $this->recognise(self::D, 'finalist');
        $this->recognise(self::E, 'finalist');                       // no business: not a marketplace entry
        $this->recognise(self::S, 'winner', self::SY, self::SC, self::SP);
        $this->assertSame([], Marketplace::page()['items'], 'a result nobody announced is in the marketplace');
        $this->assertStringContainsString('noindex', (string) $this->hit('/winners/businesses')->getBody());

        $this->release();
        $all = Marketplace::page();
        $this->assertSame(['Ada Obi', 'Bola Ade', 'Dayo Eze'], array_column($all['items'], 'name'), 'not winner-first, or the sandbox or a business-less finalist listed');
        $this->assertSame(['Winner', 'Runner-up', 'Finalist'], array_column($all['items'], 'standing'));
        $this->assertStringEndsWith('#enquire', $all['items'][0]['enquire']);
        $this->assertSame(['Bola Ade', 'Dayo Eze'], array_column(Marketplace::page('', 0, 'food')['items'], 'name'));
        $this->assertSame(['Bola Ade'], array_column(Marketplace::page('', 0, '', 'gh')['items'], 'name'));
        $this->assertSame(3, Marketplace::page('grow-award', (int) date('Y'))['total']);
        $this->assertSame(0, Marketplace::page('', 1999)['total']);

        DB::table('gates_recognitions')->where('id', $wd)->update(['withdrawn_at' => date('Y-m-d H:i:s'), 'withdrawn_reason' => 'Test']);
        $this->assertSame(2, Marketplace::page()['total'], 'a withdrawn result stayed in the marketplace');

        $html = (string) $this->hit('/winners/businesses')->getBody();
        $this->assertStringContainsString('index, follow', $html);
        $this->assertStringContainsString('Biz ' . self::A, $html);
        $this->assertStringNotContainsString('Sandbox Biz', $html);
    }

    // ── supporters who bring others ──────────────────────────────────────────────

    private function vote(string $email, int $nominee, string $name = '', int $show = 0, int $fraud = 0): void
    {
        DB::table('gates_votes')->insert(['nominee_id' => $nominee, 'category_id' => self::C, 'vote_type' => 'standard', 'weight' => 1, 'fraud_flag' => $fraud,
            'voter_email_hash' => VoteService::voterHash($email), 'voter_name' => $name, 'show_name' => $show, 'voted_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]);
    }

    private function link(string $email, int $nominee, array $brought): void
    {
        $rid = (int) DB::table('gates_vote_recruits')->insertGetId(['code' => 'g' . random_int(100000, 999999), 'email_hash' => VoteService::voterHash($email),
            'nominee_id' => $nominee, 'created_at' => date('Y-m-d H:i:s')]);
        foreach ($brought as $who) {
            DB::table('gates_vote_recruit_credits')->insert(['recruit_id' => $rid, 'voter_hash' => VoteService::voterHash($who), 'vote_ref' => 'x', 'created_at' => date('Y-m-d H:i:s')]);
        }
    }

    private function people(string $prefix, int $n, int $nominee, int $fraud = 0): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) { $e = $prefix . $i . '@example.com'; $this->vote($e, $nominee, '', 0, $fraud); $out[] = $e; }
        return $out;
    }

    public function test_mobilisers_count_people_who_still_count_and_are_named_only_by_consent(): void
    {
        $this->vote('named@example.com', self::A, 'Bisi Named', 1);
        $this->vote('quiet@example.com', self::A, 'Quiet Person', 0);
        $this->link('named@example.com', self::A, $this->people('n', 4, self::A));
        // Six "brought", but four of those votes were flagged as fraud: two people.
        $this->link('quiet@example.com', self::A, array_merge($this->people('q', 2, self::A), $this->people('f', 4, self::A, 1)));

        $list = MobiliserHonours::forNominee(self::A);
        $this->assertSame([['Bisi Named', 4, 1], ['A supporter', 2, 2]], array_map(fn ($m) => [$m['name'], $m['people'], $m['rank']], $list),
            'fraud-flagged voters counted as people brought, or a name shown without consent');

        $html = (string) $this->hit('/vote/grow-award/mobilisers')->getBody();
        $this->assertStringContainsString('Nothing here can be bought, nobody is paid, and nothing is exchanged for votes.', $html);
        $this->assertStringContainsString('places so far', $html);
        $this->assertStringNotContainsString('Quiet Person', $html);
        $this->assertSame(404, $this->hit('/vote/sandbox-grow/mobilisers')->getStatusCode());
    }

    public function test_a_buyer_is_one_person_however_many_votes_they_bought(): void
    {
        $this->vote('mob@example.com', self::A, 'Mobi', 1);
        $don = (int) DB::table('gates_donations')->insertGetId(['donor_name' => 'Buyer', 'donor_email' => 'buyer@example.com', 'amount_naira' => 2000,
            'status' => 'confirmed', 'payment_ref' => 'grow-' . bin2hex(random_bytes(4)), 'tier' => 'paid-vote', 'created_at' => date('Y-m-d H:i:s')]);
        for ($i = 0; $i < 10; $i++) {
            DB::table('gates_votes')->insert(['nominee_id' => self::A, 'category_id' => self::C, 'vote_type' => 'paid', 'weight' => 1,
                'voter_email_hash' => 'paidvote:' . $don . ':' . bin2hex(random_bytes(5)), 'donation_id' => $don, 'voter_name' => '', 'show_name' => 0,
                'voted_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
        }
        $this->link('mob@example.com', self::A, ['buyer@example.com']);
        $this->assertSame(1, MobiliserHonours::forNominee(self::A)[0]['people'] ?? null);
    }

    public function test_honours_wait_for_voting_to_close_and_reach_the_certificate_and_the_badge(): void
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Bisi Named', 'email' => 'named@example.com', 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $this->vote('named@example.com', self::A, 'Bisi Named', 1);
        $this->link('named@example.com', self::A, $this->people('n', 3, self::A));
        $this->vote('small@example.com', self::B);
        $this->link('small@example.com', self::B, $this->people('s', 2, self::B));    // under the minimum

        $this->assertSame([], MobiliserHonours::honoursOf('named@example.com', self::Y), 'honoured while the places can still change');
        $this->release();
        $why = MobiliserHonours::honoursOf('named@example.com', self::Y);
        $this->assertContains('Number 1 mobiliser in the award: brought 3 people to vote', $why);
        $this->assertContains('Top mobiliser for Ada Obi: brought 3 people to vote', $why);
        $this->assertSame([], MobiliserHonours::honoursOf('small@example.com', self::Y), 'two people is not an honour');

        $cert = SupporterRecord::certificateFor($uid, self::Y);
        $this->assertNotNull($cert);
        $this->assertContains('Top mobiliser for Ada Obi: brought 3 people to vote', $cert['why']);
        $badges = array_column(SupporterRecord::forMember($uid, 'named@example.com')['badges'], 'earned', 'key');
        $this->assertTrue($badges['top_mobiliser'], 'the badge was not earned');
    }
}
