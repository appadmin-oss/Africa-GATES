<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Social\Handles;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * A member's public page at `/@handle` (Social\MemberProfile) — OPT-IN, twice over.
 *
 * Each case is a way the page could stop being the member's choice: a handle minted for an
 * account that never asked, a vote listed under the "people can find me" switch alone, an
 * email on the page, a page that keeps answering after it was switched off, a handle freed
 * for somebody else, or a sandbox nominee showing up as somebody's cause.
 */
final class MemberProfileTest extends TestCase
{
    private function member(string $name = 'Chidi Okafor', array $over = []): int
    {
        return (int) DB::table('gates_users')->insertGetId($over + [
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '-' . bin2hex(random_bytes(3)) . '@example.test',
            'points' => 0, 'status' => 'active', 'email_verified' => 1, 'created_at' => '2026-03-01 10:00:00',
            'headline' => 'Secondary school teacher', 'based_in' => 'Enugu']);
    }

    private function nominee(string $name, int $active = 1): int
    {
        $pid = (int) DB::table('gates_award_programmes')->insertGetId(['slug' => 'p' . bin2hex(random_bytes(3)), 'title' => 'Gates Awards', 'is_active' => $active, 'sort_order' => 1]);
        $cy = (int) DB::table('gates_award_cycles')->insertGetId(['programme_id' => $pid, 'year' => 2026, 'status' => 'voting']);
        $cat = (int) DB::table('gates_award_categories')->insertGetId(['cycle_id' => $cy, 'slug' => 'c' . $pid, 'title' => 'Teacher of the Year', 'sort_order' => 1]);
        return (int) DB::table('gates_nominees')->insertGetId(['category_id' => $cat, 'name' => $name, 'status' => 'approved', 'vote_count' => 3, 'country_code' => 'NG']);
    }

    private function vote(int $uid, int $nominee): void
    {
        $email = (string) DB::table('gates_users')->where('id', $uid)->value('email');
        DB::table('gates_votes')->insert(['nominee_id' => $nominee, 'category_id' => (int) DB::table('gates_nominees')->where('id', $nominee)->value('category_id'),
            'voter_email_hash' => hash('sha256', strtolower($email)), 'vote_type' => 'standard']);
    }

    private function container(): \Psr\Container\ContainerInterface
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        return $b->build();
    }

    private function get(string $path): ResponseInterface
    {
        return \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $path));
    }

    private function switches(int $uid, bool $page, bool $backed): void
    {
        $_SESSION['user_id'] = $_SESSION['member_id'] = $_SESSION['account_id'] = $uid;
        $c = $this->container()->get(\AfricaGates\Controllers\AccountController::class);
        $body = array_filter(['public_profile' => $page ? '1' : null, 'public_backed' => $backed ? '1' : null]);
        $c->publicProfileUpdate((new ServerRequestFactory())->createServerRequest('POST', '/account/public-profile')->withParsedBody($body), new \Slim\Psr7\Response());
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id'], $_SESSION['flash_ok'], $_SESSION['flash_error']);
    }

    public function test_nothing_is_public_until_the_member_says_so(): void
    {
        $uid = $this->member();
        $this->assertNull(Handles::forMember($uid));
        $this->assertFalse(DB::table('gates_handles')->where('owner_type', 'user')->exists(), 'no handle is minted for an account that never asked');
        $this->assertSame(404, $this->get('/@chidiokafor')->getStatusCode());
    }

    public function test_switched_on_the_page_shows_who_they_are_and_nothing_private(): void
    {
        $uid = $this->member();
        $this->vote($uid, $this->nominee('Amina Bello'));
        $this->switches($uid, true, false);

        $h = Handles::forMember($uid);
        $this->assertSame('chidiokafor', $h);
        $res = $this->get('/@' . $h);
        $this->assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        $this->assertStringContainsString('Chidi Okafor', $html);
        $this->assertStringContainsString('Secondary school teacher', $html);
        $this->assertStringContainsString('content="noindex"', $html, 'a member is not a search result');
        $this->assertStringNotContainsString((string) DB::table('gates_users')->where('id', $uid)->value('email'), $html);
        $this->assertStringNotContainsString('Amina Bello', $html, 'who they vote for needs its own yes');
        $this->assertStringNotContainsString('votes cast', $html);
        // No follow on a member: the route exists for nominees only.
        $post = \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('POST', 'https://ag.test/@' . $h . '/follow'));
        $this->assertNotSame(303, $post->getStatusCode());
    }

    public function test_the_second_switch_lists_the_nominees_they_back_and_only_live_ones(): void
    {
        $uid = $this->member();
        $live = $this->nominee('Amina Bello');
        $this->vote($uid, $live);
        $this->vote($uid, $this->nominee('Sandbox Person', 0));
        $this->switches($uid, true, true);

        $html = (string) $this->get('/@' . Handles::forMember($uid))->getBody();
        $this->assertStringContainsString('href="/@' . Handles::forNominee($live) . '"', $html);
        $this->assertStringNotContainsString('Sandbox Person', $html, 'a nominee with no public page is nobody\'s cause on a member\'s page');
        $this->assertMatchesRegularExpression('~<strong>1</strong> nominee backed~', $html);
    }

    public function test_backing_cannot_be_shown_while_the_page_is_off(): void
    {
        $uid = $this->member();
        $this->switches($uid, false, true);
        $this->assertSame(0, (int) DB::table('gates_users')->where('id', $uid)->value('public_backed'));
    }

    public function test_switched_off_it_is_gone_and_the_handle_is_never_given_to_anybody_else(): void
    {
        $uid = $this->member();
        $this->switches($uid, true, false);
        $h = Handles::forMember($uid);
        $this->switches($uid, false, false);
        $this->assertSame(404, $this->get('/@' . $h)->getStatusCode());

        $other = $this->member();   // the same name
        $this->switches($other, true, false);
        $this->assertNotSame($h, Handles::forMember($other));
        $this->switches($uid, true, false);
        $this->assertSame($h, Handles::forMember($uid), 'switching back on gives the same address');
    }

    public function test_the_page_shows_their_live_pulse_posts_and_never_a_held_one(): void
    {
        $uid = $this->member();
        $this->switches($uid, true, false);
        foreach ([['Thank you to everyone who voted', 'approved'], ['Still being checked by a moderator', 'quarantined']] as [$b, $st]) {
            DB::table('gates_threads')->insert(['slug' => 's-' . bin2hex(random_bytes(3)), 'title' => $b, 'body' => $b,
                'author_name' => 'Chidi Okafor', 'author_email_hash' => str_repeat('b', 64), 'author_user_id' => $uid,
                'status' => $st, 'created_at' => date('Y-m-d H:i:s'), 'last_activity' => date('Y-m-d H:i:s')]);
        }
        $html = (string) $this->get('/@' . Handles::forMember($uid))->getBody();
        $this->assertStringContainsString('Thank you to everyone who voted', $html);
        $this->assertStringContainsString('class="pl-post"', $html, 'the same card the feed draws');
        $this->assertStringNotContainsString('Still being checked', $html, 'a held post is its author\'s alone');
    }
}
