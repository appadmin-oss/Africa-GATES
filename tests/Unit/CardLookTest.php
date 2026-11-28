<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Announcements\CardLook;
use AfricaGates\Services\Announcements\PersonalMoments;
use AfricaGates\Services\CommunityReturnMilestone as Milestone;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The 27 Nov pop-up design dressed onto the card the Picker chose (Announcements\CardLook), and
 * the one kind that design added, "target reached" (PersonalMoments::target). One chooser, one
 * look: the design's own chooser was not shipped, so this is where its five kinds have to show.
 */
final class CardLookTest extends TestCase
{
    public function test_each_kind_gets_its_style_tone_words_and_picture(): void
    {
        $staff = CardLook::dress(['stat' => 'a:4', 'image' => null, 'art' => '/assets/img/spark/megaphone-bold.svg', 'art_key' => '']);
        $this->assertSame(['card', 'green', 'staff', 'Announcement', '/assets/img/popup/megaphone.webp'],
            [$staff['style'], $staff['tone'], $staff['look'], $staff['eyebrow'], $staff['pic'][0]], 'no picture chosen: the owner\'s megaphone');

        $chosen = CardLook::dress(['stat' => 'a:4', 'image' => null, 'art' => '/assets/img/spark/xmas-tree.svg', 'art_key' => 'xmas-tree']);
        $this->assertSame(['/assets/img/spark/xmas-tree.svg', 0, 0], $chosen['pic'], 'a picture staff chose stays theirs');

        $launch = CardLook::dress(['stat' => 'a:4', 'image' => '/uploads/x.jpg', 'art' => null, 'art_key' => '']);
        $this->assertSame(['launch', 'gold', 'New on Africa GATES', null], [$launch['style'], $launch['tone'], $launch['eyebrow'], $launch['pic']]);

        $xmas = CardLook::dress(['stat' => 'p:season', 'key' => 'pm:season:2026:christmas', 'art' => '/x.svg']);
        $this->assertSame('/assets/img/popup/santa.webp', $xmas['pic'][0], 'Santa at Christmas');
        $eid = CardLook::dress(['stat' => 'p:season', 'key' => 'pm:season:2026:eid', 'art' => '/assets/img/spark/gift-bold.svg']);
        $this->assertSame('/assets/img/spark/gift-bold.svg', $eid['pic'][0], 'no 3D art for this holiday yet: the illustration it had');

        $this->assertSame('/assets/img/popup/thumbs-up.webp', CardLook::dress(['stat' => 'p:welcome'])['pic'][0]);
        $this->assertSame('/assets/img/popup/trophy.webp', CardLook::dress(['stat' => 'p:moment'])['pic'][0]);
        $t = CardLook::dress(['stat' => 'p:target']);
        $this->assertSame(['sheet', 'gold', 'Vote target', '/assets/img/popup/target.webp'], [$t['style'], $t['tone'], $t['eyebrow'], $t['pic'][0]]);
        foreach (CardLook::ART as [$src]) $this->assertFileExists(dirname(__DIR__, 2) . '/public' . $src);
    }

    public function test_target_reached_is_a_personal_moment_asked_of_the_one_target_answer(): void
    {
        DB::table('gates_award_programmes')->insert(['id' => 71, 'slug' => 'card-award', 'title' => 'Card Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insert(['id' => 71, 'programme_id' => 71, 'year' => (int) date('Y'), 'status' => 'voting',
            'voting_open' => Carbon::now()->subDays(5)->toDateTimeString(), 'voting_close' => Carbon::now()->addDays(5)->toDateTimeString()]);
        DB::table('gates_award_categories')->insert(['id' => 711, 'cycle_id' => 71, 'slug' => 'music', 'title' => 'Music']);
        foreach ([7101 => 'Adaeze Obi', 7102 => 'Bola Ade', 7103 => 'Chuka Eze'] as $id => $n) {
            DB::table('gates_nominees')->insert(['id' => $id, 'category_id' => 711, 'name' => $n, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
        }
        foreach (['paid_voting_enabled' => '1', 'vote_price_naira' => '100'] as $k => $v) DB::table('gates_settings')->updateOrInsert(['key_name' => $k], ['value' => $v]);
        $this->assertTrue(Milestone::saveEditionRules(71, ['model' => 'pool', 'full_pct' => 20, 'milestone_naira' => 30000])['ok']);   // 100 votes each
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Adaeze Obi', 'email' => 'adaeze@card.test', 'status' => 'active', 'email_verified' => 1]);
        DB::table('gates_nominee_details')->insert(['user_id' => $uid, 'nominee_id' => 7101, 'created_at' => Carbon::now()->toDateTimeString(), 'updated_at' => Carbon::now()->toDateTimeString()]);

        $votes = function (int $n): void {
            DB::table('gates_votes')->insert(['nominee_id' => 7101, 'category_id' => 711, 'voter_email_hash' => 'paidvote:' . bin2hex(random_bytes(6)),
                'vote_type' => 'paid', 'weight' => $n, 'fraud_flag' => 0]);
        };
        $votes(99);
        $this->assertNull(PersonalMoments::target($uid, 'Adaeze'), 'one short is not reached');
        $votes(1);
        $c = PersonalMoments::target($uid, 'Adaeze');
        $this->assertNotNull($c);
        $this->assertSame('Target reached, Adaeze!', $c['title']);
        $this->assertSame('pm:target:7101:71', $c['key'], 'once per nominee per edition');
        $this->assertSame(['label' => 'Votes counted', 'value' => 100, 'of' => 100], $c['meter']);
        $this->assertSame('p:target', $c['stat']);

        // And it draws as the sheet with the count, through the real card partial.
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        $html = $b->build()->get(\Slim\Views\Twig::class)->getEnvironment()
            ->render('partials/announce-card.twig', ['_pop' => CardLook::dress($c + ['delay' => 2500, 'id' => 'mabc', 'url' => '/x', 'cta' => 'Share the news']), 'preview' => false]);
        $this->assertStringContainsString('ag-popup--sheet ag-popup--gold ag-popup--k-target', $html);
        $this->assertStringContainsString('data-annc-meter data-to="100"', $html);
        $this->assertStringContainsString('aria-label="100 of 100 votes"', $html);
        $this->assertStringContainsString('<span class="ag-popup__grab"', $html);
    }
}
