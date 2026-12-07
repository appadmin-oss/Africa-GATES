<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Admin\Services\AwardChampions;
use AfricaGates\Services\DailyChampion;
use AfricaGates\Services\SupporterSpotlight;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * /admin/champions (owner, 7 Dec 2026): every edition's champions and top supporters, with
 * what they paid and how to reach them, past editions included.
 *
 * What these try to break: a supporter who paid in several orders counted as several people;
 * a refunded order counted; a private supporter missing from the staff list (or marked as
 * public); a champion who cannot be reached; an edition that has closed disappearing; a
 * spreadsheet cell that runs as a formula.
 */
final class AwardChampionsTest extends TestCase
{
    private const P = 94, Y = 9401, OLD = 9400, C = 9411, A = 9421, B = 9422;

    protected function setUp(): void
    {
        parent::setUp();
        SupporterSpotlight::$ttl = 0;
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::P, 'slug' => 'champ-award', 'title' => 'Champ Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::OLD, 'programme_id' => self::P, 'year' => 2025, 'status' => 'archived']);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::Y, 'programme_id' => self::P, 'year' => 2026, 'status' => 'voting',
            'voting_open' => '2026-11-01 00:00:00', 'voting_close' => '2026-12-20 00:00:00']);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::C, 'cycle_id' => self::Y, 'slug' => 'champ-teachers', 'title' => 'Best Teacher']);
        DB::table('gates_nominees')->insert(['id' => self::A, 'name' => 'Chiamaka Eze', 'category_id' => self::C, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
        DB::table('gates_nominees')->insert(['id' => self::B, 'name' => 'Ibrahim Musa', 'category_id' => self::C, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
    }

    protected function tearDown(): void
    {
        SupporterSpotlight::$ttl = 60;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(string $email, int $votes, int $nominee, string $at, string $name = '', string $phone = '', string $donor = 'Supporter'): int
    {
        $id = (int) DB::table('gates_donations')->insertGetId(['donor_name' => $donor, 'donor_email' => $email, 'donor_phone' => $phone,
            'amount_naira' => $votes * 200, 'status' => 'confirmed', 'payment_ref' => 'ac-' . bin2hex(random_bytes(5)),
            'tier' => 'paid-vote', 'created_at' => $at]);
        for ($i = 0; $i < $votes; $i++) {
            DB::table('gates_votes')->insert(['nominee_id' => $nominee, 'category_id' => self::C, 'vote_type' => 'paid', 'weight' => 1,
                'voter_email_hash' => 'paidvote:' . $id . ':' . bin2hex(random_bytes(5)), 'donation_id' => $id,
                'voter_name' => $name, 'show_name' => $name !== '' ? 1 : 0, 'voted_at' => $at]);
        }
        return $id;
    }

    public function test_supporters_are_ranked_with_what_they_paid_and_how_to_reach_them(): void
    {
        // Ada: two orders, one person. Quiet: did not ask to be named, still listed for staff.
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi', '+2348010000001');
        $this->order('ada@example.test', 3, self::B, '2026-11-17 10:00:00', 'Ada Obi');
        $this->order('quiet@example.test', 6, self::B, '2026-11-16 11:00:00', '', '+2348010000002', 'Quiet Giver');
        $gone = $this->order('refund@example.test', 20, self::A, '2026-11-16 12:00:00', 'Refunded Ray');
        DB::table('gates_donations')->where('id', $gone)->update(['refunded_at' => '2026-11-18 00:00:00']);

        $d = AwardChampions::forCycle(self::Y);
        $this->assertSame(2, $d['people'], 'a refunded order counted, or one person counted twice');
        [$first, $second] = $d['supporters'];

        $this->assertSame('Ada Obi', $first['name']);
        $this->assertTrue($first['public']);
        $this->assertSame(8, $first['votes']);
        $this->assertSame(1600, $first['naira']);
        $this->assertSame(2, $first['orders']);
        $this->assertSame('ada@example.test', $first['email']);
        $this->assertSame('+2348010000001', $first['phone']);
        $this->assertSame('Chiamaka Eze', $first['backed'][0]['name']);

        $this->assertSame('Quiet Giver', $second['name'], 'staff cannot see who a private supporter is');
        $this->assertFalse($second['public'], 'a private supporter marked as public');
        $this->assertSame('+2348010000002', $second['phone']);
        $this->assertSame(2800, $d['naira']);
    }

    public function test_champions_carry_a_way_to_reach_them_and_a_claim_code(): void
    {
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi', '+2348010000001');
        $this->order('quiet@example.test', 2, self::B, '2026-11-16 11:00:00');
        DailyChampion::sweep(Carbon::parse('2026-11-17 10:00:00', 'Africa/Lagos'));

        $d = AwardChampions::forCycle(self::Y);
        $this->assertNotEmpty($d['champions'], 'no champion announced');
        $c = $d['champions'][0];
        $this->assertSame('day', $c['kind']);
        $this->assertSame('ada@example.test', $c['email']);
        $this->assertSame('+2348010000001', $c['phone']);
        $this->assertSame(1, $c['rank']);
        $this->assertMatchesRegularExpression('/^CD\d+-[A-F0-9]{10}$/', $c['code']);
        $this->assertContains($c['title'], $d['supporters'][0]['titles']);
    }

    public function test_closed_editions_stay_listed(): void
    {
        $ids = array_column(AwardChampions::editions(), 'id');
        $this->assertContains(self::OLD, $ids, 'an archived edition dropped off the list');
        $this->assertContains(self::Y, $ids);
    }

    public function test_the_staff_page_draws_the_edition(): void
    {
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi', '+2348010000001');
        $this->order('quiet@example.test', 2, self::B, '2026-11-16 11:00:00', '', '', 'Quiet Giver');
        DailyChampion::sweep(Carbon::parse('2026-11-17 10:00:00', 'Africa/Lagos'));
        $_SESSION['admin_id'] = 1; $_SESSION['admin_role'] = 'superadmin'; $_SESSION['csrf_token'] = 't';
        try {
            $b = new \DI\ContainerBuilder();
            $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
            $ctrl = $b->build()->get(\AfricaGates\Admin\Controllers\ChampionsController::class);
            $req = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/admin/champions')
                ->withQueryParams(['cycle' => (string) self::Y]);
            $res = $ctrl->index($req, (new \Slim\Psr7\Factory\ResponseFactory())->createResponse());
            $html = html_entity_decode((string) $res->getBody(), ENT_QUOTES | ENT_HTML5);
        } finally {
            unset($_SESSION['admin_id'], $_SESSION['admin_role'], $_SESSION['csrf_token']);
        }
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('Champion of the Day', $html);
        $this->assertStringContainsString('ada@example.test', $html);
        $this->assertStringContainsString('Quiet Giver', $html);
        $this->assertStringContainsString('Not named in public', $html);
        $this->assertStringContainsString('/admin/champions/' . self::Y . '/export.csv', $html);
        $this->assertStringContainsString('2025', $html, 'a closed edition is not offered');
    }

    public function test_the_csv_never_carries_a_formula(): void
    {
        $this->order('=cmd@example.test', 1, self::A, '2026-11-16 10:00:00', '=HYPERLINK("x")');
        $csv = AwardChampions::csv(self::Y);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=', $csv);
        $this->assertStringContainsString('Paid (NGN)', $csv);
    }
}
