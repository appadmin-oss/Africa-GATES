<?php
declare(strict_types=1);
namespace Tests\Unit;

use AfricaGates\Controllers\PulseController;
use AfricaGates\Services\MemberActivityService;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\TestCase;

/**
 * Members post to the Pulse from their own account page (owner, Dec 2026: "they can post on
 * pulse — add the post feature to their account page").
 *
 * What is held:
 *   • the account overview draws a real composer — a form posting to the ONE Pulse handler,
 *     with the token, the return field and the handler's own length limit — so the two
 *     composers cannot accept different things;
 *   • a post sent from it lands back on /account, and the return field is an ALLOWLIST:
 *     a forged `back` of somebody else's site falls back to the feed rather than turning a
 *     POST handler into an open redirect;
 *   • the member's own posts are listed, a held one said to be held, and a rejected one
 *     nowhere — and the PUBLIC page shows only what the Pulse itself shows.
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
        $_SESSION['user_id'] = $uid;
        $_SESSION['member_id'] = $uid;
        $_SESSION['account_id'] = $uid;
    }

    protected function tearDown(): void
    {
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id']);
        parent::tearDown();
    }

    private function thread(int $uid, string $body, string $status, string $at): void
    {
        DB::table('gates_threads')->insert([
            'slug' => 'p-' . bin2hex(random_bytes(4)), 'title' => mb_substr($body, 0, 40), 'body' => $body,
            'author_name' => 'Ngozi Eze', 'author_email_hash' => str_repeat('a', 64), 'author_user_id' => $uid,
            'status' => $status, 'created_at' => $at, 'last_activity' => $at,
        ]);
    }

    private function post(array $body): \Psr\Http\Message\ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/pulse')->withParsedBody($body);
        return $this->container()->get(PulseController::class)->post($req, new Response());
    }

    public function test_the_overview_draws_a_composer_that_posts_to_the_pulse_handler(): void
    {
        $this->signIn($this->member());
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/account');
        $html = (string) $this->container()->get(\AfricaGates\Controllers\AccountController::class)->dashboard($req, new Response())->getBody();

        $this->assertMatchesRegularExpression('~<form class="acw-form" method="post" action="/pulse" enctype="multipart/form-data">~', $html);
        $this->assertMatchesRegularExpression('~<input type="hidden" name="_token" value="[^"]*">\s*<input type="hidden" name="back" value="/account">~', $html);
        $this->assertStringContainsString('maxlength="' . PulseController::MAX_LEN . '"', $html, 'the limit is the handler\'s, not a second copy');
        $this->assertStringContainsString('name="media"', $html);
        $this->assertStringContainsString('Nothing posted yet', $html);
    }

    public function test_a_post_from_the_account_page_returns_there_and_is_stored(): void
    {
        DB::table('gates_threads')->delete();
        $uid = $this->member();
        $this->signIn($uid);

        $res = $this->post(['body' => 'Proud to have nominated our school librarian this year.', 'back' => '/account']);
        $this->assertSame(302, $res->getStatusCode());
        $this->assertSame('/account', $res->getHeaderLine('Location'));
        $row = DB::table('gates_threads')->orderByDesc('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($uid, (int) $row->author_user_id);

        // Refused input comes back to the same place too: an empty post from the account
        // page must not bounce the author to the feed to read why.
        $this->assertSame('/account', $this->post(['body' => '', 'back' => '/account'])->getHeaderLine('Location'));
    }

    public function test_the_return_field_is_an_allowlist_not_a_url(): void
    {
        $this->signIn($this->member());
        foreach (['https://evil.example/', '//evil.example', '/account/../admin', '/account?x=1', ['x']] as $forged) {
            $this->assertSame('/pulse', PulseController::returnTo($forged));
        }
        $this->assertSame('/pulse', $this->post(['body' => 'hello there', 'back' => 'https://evil.example/'])->getHeaderLine('Location'));
        $this->assertSame('/pulse', $this->post(['body' => 'hello again'])->getHeaderLine('Location'), 'the feed\'s own composer is unchanged');

        // A guest from the account composer signs in and comes back to it.
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id']);
        $this->assertSame('/account/login?next=%2Faccount', $this->post(['body' => 'x', 'back' => '/account'])->getHeaderLine('Location'));
    }

    public function test_the_member_sees_their_posts_held_ones_marked_and_the_public_sees_only_live_ones(): void
    {
        DB::table('gates_threads')->delete();
        $uid = $this->member();
        $this->thread($uid, 'Our first post about the awards', 'approved', '2026-12-01 10:00:00');
        $this->thread($uid, 'A post a moderator is checking', 'quarantined', '2026-12-02 10:00:00');
        $this->thread($uid, 'A post that was turned down', 'rejected', '2026-12-03 10:00:00');
        $this->thread($uid + 999, 'Somebody else entirely', 'approved', '2026-12-04 10:00:00');

        $own = MemberActivityService::posts($uid);
        $this->assertSame(['A post a moderator is checking', 'Our first post about the awards'], array_column($own, 'body'), 'newest first, rejected nowhere, nobody else\'s');
        $this->assertTrue($own[0]['held']);

        $public = MemberActivityService::posts($uid, true);
        $this->assertSame(['Our first post about the awards'], array_column($public, 'body'));

        $this->signIn($uid);
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/account');
        $html = (string) $this->container()->get(\AfricaGates\Controllers\AccountController::class)->dashboard($req, new Response())->getBody();
        $this->assertStringContainsString('Our first post about the awards', $html);
        $this->assertStringContainsString('A moderator is checking this post', $html);
        $this->assertStringNotContainsString('turned down', $html);
    }
}
