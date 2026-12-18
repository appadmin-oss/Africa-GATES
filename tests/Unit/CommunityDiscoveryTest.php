<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use AfricaGates\Controllers\{RegistryController, CommunityController};
use AfricaGates\Admin\Controllers\CommunityController as AdminCommunityController;
use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Services\{CacheService, ProfileService, RateLimitService, CommunityService, SpamService};

/**
 * Renders the real registry and community pages against a seeded database,
 * so a template reading the wrong variable or column shows up as a failure.
 */
class CommunityDiscoveryTest extends TestCase
{
    private Twig $twig;

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = ['csrf_token' => 't'];
        $this->twig = Twig::create(__DIR__ . '/../../templates', ['cache' => false]);
        $this->twig->getEnvironment()->addGlobal('csrf_token', 't');
        $this->twig->getEnvironment()->addGlobal('asset_version', 'test');

        DB::table('gates_award_programmes')->insert([
            ['id' => 1, 'slug' => 'principals', 'title' => 'Principals Awards', 'is_active' => 1, 'sort_order' => 1],
            ['id' => 2, 'slug' => 'carol', 'title' => 'Carol Awards', 'is_active' => 1, 'sort_order' => 2],
        ]);
        $n = 0;
        foreach ([['Amara Nwosu','NG','gold','Choir director','Lagos'], ['Kofi Mensah','GH','silver','EdTech founder','Accra'], ['Zanele Dube','ZA','gold','Poet','Durban']] as [$name,$cc,$tier,$cat,$city]) {
            $n++;
            DB::table('gates_profiles')->insert([
                'slug' => strtolower(str_replace(' ', '-', $name)), 'display_name' => $name, 'category' => $cat,
                'email' => "p$n@example.test", 'country_code' => $cc, 'cpi_tier' => $tier, 'cpi_score' => 900 - $n * 100,
                'location_city' => $city, 'status' => 'approved',
            ]);
        }
        DB::table('gates_profiles')->insert(['slug' => 'hidden-person', 'display_name' => 'Hidden Person', 'email' => 'h@example.test', 'status' => 'pending']);
    }

    private function get(string $path, array $query = []): \Psr\Http\Message\ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $path)->withQueryParams($query);
    }

    private function body(Response|\Psr\Http\Message\ResponseInterface $r): string { return (string)$r->getBody(); }

    private function registry(): RegistryController
    {
        return new RegistryController($this->twig, new CacheService(), new ProfileService(), new RateLimitService(), null, new CommunityService(new SpamService()));
    }

    private function community(): CommunityController
    {
        return new CommunityController($this->twig, new CommunityService(new SpamService()), new CacheService());
    }

    public function test_registry_lists_approved_members(): void
    {
        $html = $this->body($this->registry()->index($this->get('/registry'), new Response()));
        $this->assertStringContainsString('Amara Nwosu', $html);
        $this->assertStringContainsString('/registry/kofi-mensah', $html);
        $this->assertStringNotContainsString('Hidden Person', $html);
        $this->assertStringNotContainsString('just getting started', $html);
        $this->assertStringContainsString('3 profiles', $html);
    }

    public function test_registry_search_and_filters_run_on_the_server(): void
    {
        $html = $this->body($this->registry()->index($this->get('/registry', ['q' => 'Accra']), new Response()));
        $this->assertStringContainsString('Kofi Mensah', $html);           // matched by city
        $this->assertStringNotContainsString('/registry/amara-nwosu', $html);

        $html = $this->body($this->registry()->index($this->get('/registry', ['tier' => 'gold', 'country' => 'ZA']), new Response()));
        $this->assertStringContainsString('/registry/zanele-dube', $html);
        $this->assertStringNotContainsString('/registry/amara-nwosu', $html);

        $html = $this->body($this->registry()->index($this->get('/registry', ['q' => 'nobody-matches-this']), new Response()));
        $this->assertStringContainsString('No profiles match', $html);
    }

    public function test_registry_pages_through_every_member(): void
    {
        for ($i = 0; $i < 30; $i++) {
            DB::table('gates_profiles')->insert(['slug' => "m$i", 'display_name' => "Member $i", 'email' => "m$i@example.test", 'status' => 'approved', 'cpi_score' => 1]);
        }
        $html = $this->body($this->registry()->index($this->get('/registry'), new Response()));
        $this->assertStringContainsString('Page 1 of 2', $html);
        $html = $this->body($this->registry()->index($this->get('/registry', ['page' => '2']), new Response()));
        $this->assertStringContainsString('Page 2 of 2', $html);
        $this->assertSame(9, substr_count($html, 'class="profile-card"'));
    }

    public function test_profile_page_shows_messages_and_a_form(): void
    {
        $id = (int)DB::table('gates_profiles')->where('slug', 'amara-nwosu')->value('id');
        $svc = new CommunityService(new SpamService());
        $r = $svc->postComment('profile', $id, ['author_name' => 'Tunde', 'author_email' => 't@example.test', 'body' => 'Congratulations on the choir performance last night']);
        $this->assertTrue($r['ok']);
        $this->assertSame('approved', $r['status']);

        $html = $this->body($this->registry()->profile($this->get('/registry/amara-nwosu'), new Response(), ['slug' => 'amara-nwosu']));
        $this->assertStringContainsString('Congratulations on the choir performance', $html);
        $this->assertStringContainsString('Messages for Amara', $html);
        $this->assertStringContainsString('/api/community/comment', $html);
    }

    public function test_comments_on_hidden_or_missing_pages_are_refused(): void
    {
        $svc = new CommunityService(new SpamService());
        $hidden = (int)DB::table('gates_profiles')->where('slug', 'hidden-person')->value('id');
        $this->assertFalse($svc->postComment('profile', $hidden, ['author_name' => 'X', 'body' => 'hello there friend'])['ok']);
        $this->assertFalse($svc->postComment('thread', 999, ['author_name' => 'X', 'body' => 'hello there friend'])['ok']);
        $this->assertSame(0, (int)DB::table('gates_comments')->count());
    }

    public function test_forum_shows_threads_with_author_channel_and_counts(): void
    {
        $svc = new CommunityService(new SpamService());
        $r = $svc->postThread(['title' => 'Who should win the Principals award this year', 'body' => 'Share the school leaders you think made the biggest difference this year and why.', 'author_name' => 'Ngozi', 'author_email' => 'n@example.test', 'programme_id' => '1']);
        $this->assertSame('approved', $r['status']);
        $tid = $r['id'];
        $svc->replyToThread($tid, ['author_name' => 'Ade', 'author_email' => 'a@example.test', 'body' => 'Mrs Okafor in Enugu transformed her school completely']);

        $html = $this->body($this->community()->threadsIndex($this->get('/community'), new Response()));
        $this->assertStringContainsString('Who should win the Principals award', $html);
        $this->assertStringContainsString('Principals Awards · Ngozi', $html);
        $this->assertStringContainsString('1 reply', $html);
        $this->assertStringContainsString('Meet the', $html);              // members strip links into the registry
        $this->assertStringContainsString('/registry/amara-nwosu', $html);

        $html = $this->body($this->community()->threadsIndex($this->get('/community', ['programme' => '2']), new Response()));
        $this->assertStringNotContainsString('Who should win', $html);
        $html = $this->body($this->community()->threadsIndex($this->get('/community', ['q' => 'Principals award']), new Response()));
        $this->assertStringContainsString('Who should win', $html);

        $html = $this->body($this->community()->threadShow($this->get('/community/x'), new Response(), ['slug' => $r['slug']]));
        $this->assertStringContainsString('Started by Ngozi', $html);
        $this->assertStringContainsString('Mrs Okafor in Enugu', $html);
        $this->assertStringContainsString('/community?programme=1', $html);
    }

    public function test_new_thread_form_offers_the_real_channels_and_shows_errors(): void
    {
        $_SESSION['flash_error'] = 'Please fill in every field.';
        $html = $this->body($this->community()->threadNew($this->get('/community/new', ['programme' => '2']), new Response()));
        $this->assertStringContainsString('<option value="2" selected>Carol Awards</option>', $html);
        $this->assertStringNotContainsString('Incorruptible Awards', $html);   // no hard-coded channels
        $this->assertStringContainsString('Please fill in every field.', $html);
    }

    public function test_threads_on_unknown_channels_go_to_general(): void
    {
        $svc = new CommunityService(new SpamService());
        $r = $svc->postThread(['title' => 'A question about voting rules', 'body' => 'How many votes can a single person cast during the voting window for awards?', 'author_name' => 'Bisi', 'author_email' => 'b@example.test', 'programme_id' => '77']);
        $this->assertNull(DB::table('gates_threads')->where('id', $r['id'])->value('programme_id'));
    }

    public function test_held_posts_can_be_approved_by_an_admin(): void
    {
        DB::table('gates_threads')->insert(['id' => 5, 'slug' => 'held', 'title' => 'Held thread', 'body' => 'b', 'author_name' => 'Q', 'author_email_hash' => 'x', 'status' => 'approved', 'reply_count' => 0, 'cheer_count' => 0, 'last_activity' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00']);
        DB::table('gates_comments')->insert(['id' => 9, 'target_type' => 'thread', 'target_id' => 5, 'author_name' => 'Q', 'body' => 'held reply', 'status' => 'quarantined', 'created_at' => '2026-01-01 00:00:00']);
        $_SESSION['admin_id'] = 1;
        $admin = new AdminCommunityController($this->twig, new AuditService(), new CommunityService(new SpamService()));

        $html = $this->body($admin->index($this->get('/admin/community'), new Response()));
        $this->assertStringContainsString('held reply', $html);

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/admin/community/comment/9/approve')->withParsedBody(['back' => 'quarantined']);
        $admin->action($req, new Response(), ['kind' => 'comment', 'id' => '9', 'action' => 'approve']);
        $this->assertSame('approved', DB::table('gates_comments')->where('id', 9)->value('status'));
        $this->assertSame(1, (int)DB::table('gates_threads')->where('id', 5)->value('reply_count'));

        $req = $req->withUri($req->getUri()->withPath('/admin/community/comment/9/reject'));
        $admin->action($req, new Response(), ['kind' => 'comment', 'id' => '9', 'action' => 'reject']);
        $this->assertSame(0, (int)DB::table('gates_threads')->where('id', 5)->value('reply_count'));
    }

    public function test_short_names_are_not_treated_as_spam(): void
    {
        $spam = new SpamService();
        foreach (['Ade', 'Ola', 'Ike', 'Bo'] as $name) {
            $this->assertSame('allow', $spam->evaluate($name, ['author' => true])['decision'], $name);
        }
        $this->assertNotSame('allow', $spam->evaluate('ok')['decision']);   // a two-letter message is still caught
    }
}
