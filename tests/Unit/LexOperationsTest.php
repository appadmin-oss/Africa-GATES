<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Events;
use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Tables;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Phase 0 (plan §0): launching the campaign is not authorising operations. This is the guard's
 * "done means": while full operations are OFF — the default, with no setting at all —
 * requests are received and checked, and nothing is published, nobody can offer, no offer is
 * accepted, and nobody can ask for money. Switching on is the owner's written exception.
 */
final class LexOperationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    private const OWNER = ['subject' => 'gates:admin:1', 'owner' => true];

    private function station(): int
    {
        return (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
    }

    /** @return array<string,mixed> */
    private function ask(string $item = 'uniform'): array
    {
        return Needs::ask(['station_id' => $this->station(), 'item' => $item, 'summary' => 'School uniform for a 9-year-old',
            'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1']);
    }

    private function get(string $path): ResponseInterface
    {
        $b = new ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    public function test_off_is_the_default_with_no_setting_at_all(): void
    {
        DB::table('gates_settings')->where('key_name', Operations::SETTING)->delete();
        $this->assertFalse(Operations::open());
    }

    public function test_while_off_a_need_is_received_and_checked_and_nothing_goes_public(): void
    {
        $r = $this->ask();
        $this->assertTrue($r['ok'], 'asking for help is never closed');
        $id = (int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id');

        [$ok, $msg] = Needs::check($id, 7);
        $this->assertTrue($ok);
        $this->assertStringContainsString('goes public when full operations start', $msg);

        $this->assertSame([], Needs::openNeeds(), 'nothing is listed');
        $this->assertNull(Needs::publicNeed($r['ref']), 'nothing is shown');
        $o = Needs::offer($r['ref'], ['name' => 'Tunde', 'phone' => '0802 000 1111', 'what' => 'Two uniforms', 'agree' => '1']);
        $this->assertFalse($o['ok'], 'nobody can offer');
        $this->assertSame(Operations::CLOSED_WORDS, $o['errors']['need']);
        $this->assertSame(0, DB::table(Tables::OFFERS)->count());
    }

    public function test_while_off_nobody_can_ask_for_a_paid_need_and_the_form_does_not_offer_it(): void
    {
        // A need met by paying a provider (fees, bills, rent) waits for full operations: nothing can be paid yet.
        $this->assertArrayNotHasKey('school_fees', Needs::items()['education']);
        $this->assertArrayHasKey('uniform', Needs::items()['education'], 'the rest of the category stays open');
        $r = $this->ask('school_fees');
        $this->assertFalse($r['ok']);
        $this->assertArrayHasKey('item', $r['errors']);
        $this->assertSame(0, DB::table(Tables::NEEDS)->count());
        $this->assertStringNotContainsString('value="school_fees"', (string) $this->get('/love-exchange/ask')->getBody());
    }

    public function test_an_accept_is_refused_while_off_even_for_an_offer_made_while_on(): void
    {
        DB::table('gates_settings')->updateOrInsert(['key_name' => Operations::SETTING], ['value' => '1']);
        $r = $this->ask();
        $id = (int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id');
        Needs::check($id, 7);
        $o = Needs::offer($r['ref'], ['name' => 'Tunde', 'phone' => '0802 000 1111', 'what' => 'Two uniforms', 'agree' => '1']);
        $this->assertTrue($o['ok']);
        DB::table('gates_settings')->updateOrInsert(['key_name' => Operations::SETTING], ['value' => '0']);
        [$ok] = Needs::accept((int) DB::table(Tables::OFFERS)->value('id'), 7);
        $this->assertFalse($ok);
        $this->assertSame('checked', DB::table(Tables::NEEDS)->where('id', $id)->value('status'));
    }

    public function test_the_public_pages_say_so_rather_than_show_an_empty_list_or_a_404(): void
    {
        $list = $this->get('/love-exchange/needs');
        $this->assertSame(200, $list->getStatusCode());
        $this->assertStringContainsString(htmlspecialchars(Operations::CLOSED_WORDS, ENT_QUOTES), (string) $list->getBody());
        $this->assertStringNotContainsString('No needs are waiting right now', (string) $list->getBody());

        $one = $this->get('/love-exchange/needs/LX-ABCDEF');
        $this->assertSame(200, $one->getStatusCode(), 'a shared address is not "not found" while closed');
        $this->assertStringContainsString(htmlspecialchars(Operations::CLOSED_WORDS, ENT_QUOTES), (string) $one->getBody());
    }

    public function test_only_the_owner_switches_and_on_needs_a_reason(): void
    {
        [$ok, $msg] = Operations::set(true, ['subject' => 'gates:admin:2', 'owner' => false], 'Stations are staffed and trained.');
        $this->assertFalse($ok);
        $this->assertStringContainsString('Only the platform owner', $msg);

        [$ok] = Operations::set(true, self::OWNER, 'ready');
        $this->assertFalse($ok, 'a reason under ten characters is not a written exception');
        $this->assertFalse(Operations::open());

        [$ok] = Operations::set(true, self::OWNER, 'Ayobo station staffed and trained; owner exception for 1 Dec.');
        $this->assertTrue($ok);
        $this->assertTrue(Operations::open());

        [$ok] = Operations::set(false, self::OWNER, '');
        $this->assertTrue($ok, 'switching OFF never needs a reason: closing must always be easy');
        $this->assertFalse(Operations::open());
    }

    public function test_each_switch_is_in_the_event_log_with_who_and_why_and_reaches_the_outbox(): void
    {
        Operations::set(true, self::OWNER, 'Ayobo station staffed and trained.');
        Operations::set(false, self::OWNER, 'Paused for the audit.');
        $log = Events::of('programme', 'love-exchange');
        $this->assertSame(['operations.opened', 'operations.closed'], array_map(static fn ($e) => $e->action, $log));
        $this->assertSame('gates:admin:1', $log[0]->actor);
        $this->assertSame('Ayobo station staffed and trained.', $log[0]->reason);
        $this->assertSame(['operations.opened', 'operations.closed'],
            array_map(static fn ($o) => $o->event, Events::undelivered()));
    }
}
