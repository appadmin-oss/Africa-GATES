<?php
declare(strict_types=1);
namespace Tests\Unit;

use AfricaGates\Controllers\PulseController;
use AfricaGates\Services\Social\MemberProfile;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\TestCase;

/**
 * A member posts to the Pulse from a Post button on their account page (owner, Dec 2026:
 * "just a button, it takes them to the pulse"), and their posts appear on their public
 * page as the feed's own cards ("profile posts will get the same card as the feed").
 *
 *   • the button lands on `/pulse?compose=1`, and that address OPENS the composer — the
 *     template always read `compose_open` and nothing passed it, so on a phone the link
 *     arrived at a closed sheet;
 *   • the profile's posts are the feed's query scoped to the author: approved only, nobody
 *     else's, newest first.
 */
final class AccountPulsePostTest extends TestCase
{
    private function container(): \Psr\Container\ContainerInterface
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        return $b->build();
    }

    private function member(): int
    {
        return (int) DB::table('gates_users')->insertGetId([
            'name' => 'Ngozi Eze', 'email' => 'n-' . bin2hex(random_bytes(4)) . '@example.test',
            'status' => 'active', 'email_verified' => 1, 'points' => 0,
            'created_at' => date('Y-m-d H:i:s', strtotime('-2 months')),
        ]);
    }

    private function signIn(int $uid): void
    {
        $_SESSION['user_id'] = $_SESSION['member_id'] = $_SESSION['account_id'] = $uid;
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id']);
        parent::tearDown();
    }

    private function thread(int $uid, string $body, string $status): void
    {
        DB::table('gates_threads')->insert([
            'slug' => 'p-' . bin2hex(random_bytes(4)), 'title' => mb_substr($body, 0, 40), 'body' => $body,
            'author_name' => 'Ngozi Eze', 'author_email_hash' => str_repeat('a', 64), 'author_user_id' => $uid,
            'status' => $status, 'created_at' => date('Y-m-d H:i:s'), 'last_activity' => date('Y-m-d H:i:s'),
        ]);
    }

    public function test_the_account_page_has_a_post_button_to_the_pulse_composer(): void
    {
        $this->signIn($this->member());
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/account');
        $html = (string) $this->container()->get(\AfricaGates\Controllers\AccountController::class)->dashboard($req, new Response())->getBody();
        $this->assertMatchesRegularExpression('~<a class="acp-btn acp-btn--go acp-btn--post" href="/pulse\?compose=1" aria-label="Post to the Pulse">~s', $html);
        $this->assertStringNotContainsString('action="/pulse"', $html, 'the composer lives on the Pulse, not here');
    }

    public function test_compose_1_opens_the_composer_for_a_member_and_only_then(): void
    {
        $c = $this->container()->get(PulseController::class);
        $open = fn (string $qs) => str_contains((string) $c->index(
            (new ServerRequestFactory())->createServerRequest('GET', '/pulse' . $qs)->withQueryParams($qs === '' ? [] : ['compose' => '1']),
            new Response())->getBody(), 'pl-composeW is-open');

        $this->signIn($this->member());
        $this->assertTrue($open('?compose=1'));
        $this->assertFalse($open(''), 'the feed does not open on a sheet by itself');
    }

    public function test_the_profile_shows_the_feeds_cards_for_this_author_only_and_never_a_held_post(): void
    {
        DB::table('gates_threads')->delete();
        $uid = $this->member();
        $this->thread($uid, 'Thank you to everyone who voted', 'approved');
        $this->thread($uid, 'Still being checked by a moderator', 'quarantined');
        $this->thread($uid + 999, 'Somebody else entirely', 'approved');

        $this->assertSame(['Thank you to everyone who voted'], array_column(MemberProfile::posts($uid), 'body'));
    }
}
