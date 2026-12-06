<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Http\ConsoleController;
use AfricaGates\Admin\Services\AuditService;
use AfricaGates\LoveExchange\Needs;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Tests\TestCase;

/**
 * The Love Stations' queue in the console, rendered with the app's own Twig and driven through
 * its own controller: every tab draws with needs in every state, every action posts, is
 * audited, and refuses what the rules refuse — a second check by the first checker, a
 * viewer changing anything.
 */
final class LoveExchangeAdminTest extends TestCase
{
    private ConsoleController $c;

    protected function setUp(): void
    {
        parent::setUp();
        $builder = new ContainerBuilder();
        $builder->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        $container = $builder->build();
        $this->c = new ConsoleController($container->get(Twig::class), new \AfricaGates\LoveExchange\Host\GatesAudit($container->get(AuditService::class)),
            new \AfricaGates\LoveExchange\Host\GatesIdentity());
        $_SESSION = ['admin_id' => 7, 'admin_role' => 'superadmin', 'admin_name' => 'Coordinator'];
        // These walk the full flow (offer, accept, hand over), which is OPEN operations.
        // LexOperationsTest holds what is refused while they are off.
        DB::table('gates_settings')->updateOrInsert(['key_name' => \AfricaGates\LoveExchange\Operations::SETTING], ['value' => '1']);
    }

    private function page(string $tab): string
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/admin/love-exchange?tab=' . $tab)->withQueryParams(['tab' => $tab]);
        $res = $this->c->index($req, (new ResponseFactory())->createResponse());
        $this->assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    /** @param array<string,string> $body */
    private function act(array $body): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/admin/love-exchange')->withParsedBody($body);
        return $this->c->act($req, (new ResponseFactory())->createResponse());
    }

    private function ask(string $summary, string $item = 'uniform'): array
    {
        return Needs::ask(['station_id' => (int) DB::table('lx_stations')->where('slug', 'mosan')->value('id'),
            'item' => $item, 'summary' => $summary, 'name' => 'Funke Adeyemi', 'phone' => '0806 111 2222', 'agree' => '1']);
    }

    public function test_the_queue_draws_every_tab_empty_and_full(): void
    {
        foreach (array_keys(ConsoleController::TABS) as $tab) $this->page($tab);

        $a = $this->ask('Help painting a classroom wall', 'repairs');
        $b = $this->ask('Rent support this month', 'rent');
        $check = $this->page('check');
        $this->assertStringContainsString('Help painting a classroom wall', $check);
        $this->assertStringContainsString('Funke Adeyemi · 08061112222', $check, 'the station sees who asked');
        $this->assertStringContainsString('larger need, two checks', $check);
        $this->assertStringContainsString('I met them and checked it', $check);
    }

    public function test_coordinators_check_accept_and_hand_over_and_each_write_is_audited(): void
    {
        $r = $this->ask('A wheelchair ramp for the front step');
        $id = (int) DB::table('lx_needs')->where('ref', $r['ref'])->value('id');

        $res = $this->act(['do' => 'check', 'id' => (string) $id, 'tab' => 'check']);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/admin/love-exchange?tab=check', $res->getHeaderLine('Location'));
        $this->assertSame('checked', DB::table('lx_needs')->where('id', $id)->value('status'));

        $o = Needs::offer($r['ref'], ['name' => 'Emeka', 'phone' => '0802 333 4444', 'what' => 'Timber and an afternoon', 'agree' => '1']);
        $offerId = (int) DB::table('lx_offers')->where('ref', $o['ref'])->value('id');
        $open = $this->page('open');
        $this->assertStringContainsString('Accept this offer', $open);
        $this->assertStringContainsString('Emeka · 08023334444', $open);

        $this->act(['do' => 'accept', 'id' => (string) $offerId, 'tab' => 'open']);
        $this->assertStringContainsString('Handed over at the station', $this->page('open'));
        $this->act(['do' => 'handover', 'id' => (string) $id, 'tab' => 'open']);
        $handed = $this->page('handed');
        $this->assertStringContainsString('Waiting for Funke Adeyemi to say it arrived', $handed);
        $this->assertDoesNotMatchRegularExpression('/name="do" value="(close|thank)"/', $handed, 'there is no staff control that closes a need');

        $actions = DB::table('gates_audit_log')->where('action', 'like', 'love_exchange.%')->orderBy('id')->pluck('action')->all();
        $this->assertSame(['love_exchange.check', 'love_exchange.accept', 'love_exchange.handover'], $actions);
    }

    public function test_the_first_checker_cannot_give_a_larger_need_its_second_check(): void
    {
        $r = $this->ask('School fees for one term', 'school_fees');
        $id = (int) DB::table('lx_needs')->where('ref', $r['ref'])->value('id');
        $this->act(['do' => 'check', 'id' => (string) $id, 'tab' => 'check']);
        $this->assertStringContainsString('You checked this. A larger need waits for a second coordinator.', $this->page('check'));

        $this->act(['do' => 'check', 'id' => (string) $id, 'tab' => 'check']);
        $this->assertSame('first_checked', DB::table('lx_needs')->where('id', $id)->value('status'));

        $_SESSION['admin_id'] = 9;
        $this->assertStringContainsString('Second check — publish it', $this->page('check'));
        $this->act(['do' => 'check', 'id' => (string) $id, 'tab' => 'check']);
        $this->assertSame('checked', DB::table('lx_needs')->where('id', $id)->value('status'));
    }

    public function test_staff_give_a_station_role_to_an_address_and_take_it_away_with_a_reason(): void
    {
        $ayobo = (int) DB::table('lx_stations')->where('slug', 'ayobo')->value('id');
        $this->act(['do' => 'grant', 'email' => 'Manager@Example.org', 'role' => \AfricaGates\LoveExchange\Roles::MANAGER, 'place' => 'station:' . $ayobo, 'tab' => 'check']);
        $this->assertTrue(\AfricaGates\LoveExchange\Roles::can('manager@example.org', \AfricaGates\LoveExchange\Roles::MANAGER, $ayobo));
        $page = $this->page('check');
        $this->assertStringContainsString('manager@example.org', $page);
        $this->assertStringContainsString('Ayobo station', $page);
        $role = DB::table('lx_roles')->first();
        $this->assertSame('gates:admin:7', $role->granted_by);
        $this->assertSame(1, DB::table('gates_audit_log')->where('action', 'love_exchange.grant')->count());

        // A Station Manager is given for ONE station, never the whole programme.
        $prog = (int) DB::table('lx_programmes')->value('id');
        $this->act(['do' => 'grant', 'email' => 'x@example.org', 'role' => \AfricaGates\LoveExchange\Roles::MANAGER, 'place' => 'programme:' . $prog, 'tab' => 'check']);
        $this->assertSame(1, DB::table('lx_roles')->count());

        $this->act(['do' => 'revoke', 'id' => (string) $role->id, 'reason' => '', 'tab' => 'check']);
        $this->assertNull(DB::table('lx_roles')->where('id', $role->id)->value('revoked_at'), 'no reason, no revoke');
        $this->act(['do' => 'revoke', 'id' => (string) $role->id, 'reason' => 'Moved away.', 'tab' => 'check']);
        $this->assertFalse(\AfricaGates\LoveExchange\Roles::can('manager@example.org', \AfricaGates\LoveExchange\Roles::MANAGER, $ayobo));
        $this->assertStringNotContainsString('manager@example.org', $this->page('check'));
    }

    public function test_a_viewer_can_look_but_not_change_anything(): void
    {
        $r = $this->ask('A ride to the clinic on Tuesday', 'transport');
        $id = (int) DB::table('lx_needs')->where('ref', $r['ref'])->value('id');
        $_SESSION['admin_role'] = 'viewer';
        $this->act(['do' => 'check', 'id' => (string) $id, 'tab' => 'check']);
        $this->assertSame('submitted', DB::table('lx_needs')->where('id', $id)->value('status'));
        $this->assertStringContainsString('Your role can look here but not change anything.', $this->page('check'));
    }

    /**
     * The network tab draws the place centres, takes a centre through the console's own action
     * (audited, staff-only), and lists a branch measured from a capital as work to do.
     */
    public function test_the_network_tab_sets_a_place_centre(): void
    {
        $region = (int) DB::table('lx_regions')->value('id');
        \AfricaGates\LoveExchange\Network::addBranch(['region_id' => $region, 'name' => 'Dala', 'code' => 'DAL', 'state' => 'Kano', 'lga' => 'Dala'], 'staff@test');
        $html = $this->page('network');
        $this->assertStringContainsString('Local Government centres', $html);
        $this->assertStringContainsString('Dala, Kano · 1 branch', $html);

        $res = $this->act(['tab' => 'network', 'do' => 'place_save', 'state' => 'Kano', 'lga' => 'Dala', 'lat' => '12.05, 8.50']);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame(1, DB::table('gates_audit_log')->where('action', 'love_exchange.place_save')->count());
        $html = $this->page('network');
        $this->assertStringContainsString('Every branch is measured from a pin or a Local Government centre.', $html);
        $this->assertStringContainsString('12.05', $html);
    }
}
