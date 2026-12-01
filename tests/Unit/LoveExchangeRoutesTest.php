<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Launch;
use AfricaGates\LoveExchange\Needs;
use Carbon\Carbon;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * The Love Exchange flows through the real router: every door on /love-exchange leads to a page
 * that works, the forms post and redirect, the private link is shown once and never indexed,
 * and the public pages never carry a name.
 */
final class LoveExchangeRoutesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The full flow (publish, offer, accept) is OPEN operations; LexOperationsTest holds
        // what is refused while they are off.
        DB::table('gates_settings')->updateOrInsert(['key_name' => \AfricaGates\LoveExchange\Operations::SETTING], ['value' => '1']);
        $_SESSION = [];
    }

    private function app(): \Slim\App
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($builder->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app;
    }

    private function get(string $path): ResponseInterface
    {
        return $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    /** @param array<string,string> $body */
    private function post(string $path, array $body): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', $path, ['REMOTE_ADDR' => '203.0.113.' . random_int(1, 250)])
            ->withParsedBody($body);
        return $this->app()->handle($req);
    }

    public function test_every_door_on_the_page_leads_to_a_working_page(): void
    {
        $page = (string) $this->get('/love-exchange')->getBody();
        $this->assertStringNotContainsString('href="#"', $page, 'a door that goes nowhere');
        foreach (['/love-exchange/needs', '/love-exchange/ask', '/love-exchange/exchange', '/volunteer/apply'] as $href) {
            $this->assertStringContainsString('href="' . $href . '"', $page);
        }
        foreach (['/love-exchange/needs', '/love-exchange/ask', '/love-exchange/exchange'] as $path) {
            $this->assertSame(200, $this->get($path)->getStatusCode(), $path);
        }
    }

    public function test_asking_through_the_form_shows_the_private_link_once_and_unindexed(): void
    {
        $station = (int) DB::table('lx_stations')->where('slug', 'egbeda')->value('id');
        $res = $this->post('/love-exchange/ask', ['state' => 'Lagos', 'lga' => 'Alimosho', 'station_id' => (string) $station, 'item' => 'groceries',
            'summary' => 'Food for a family of five this week', 'name' => 'Musa Bello', 'phone' => '0809 555 0100', 'agree' => '1']);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/love-exchange/ask?sent=1', $res->getHeaderLine('Location'));

        $sent = $this->get('/love-exchange/ask?sent=1');
        $this->assertSame(200, $sent->getStatusCode());
        $this->assertStringContainsString('noindex', $sent->getHeaderLine('X-Robots-Tag'));
        $this->assertSame('no-referrer', $sent->getHeaderLine('Referrer-Policy'));
        $this->assertMatchesRegularExpression('#/love-exchange/mine/([a-f0-9]{48})#', (string) $sent->getBody());
        preg_match('#/love-exchange/mine/([a-f0-9]{48})#', (string) $sent->getBody(), $m);

        $again = (string) $this->get('/love-exchange/ask?sent=1')->getBody();
        $this->assertStringNotContainsString($m[1], $again, 'the private link is shown once');
        $this->assertStringContainsString('Send my request', $again, 'a reload falls back to the form');

        $mine = $this->get('/love-exchange/mine/' . $m[1]);
        $this->assertSame(200, $mine->getStatusCode());
        $this->assertStringContainsString('Food for a family of five this week', (string) $mine->getBody());
        $this->assertStringContainsString('noindex', $mine->getHeaderLine('X-Robots-Tag'));
        $this->assertSame(404, $this->get('/love-exchange/mine/' . str_repeat('b', 48))->getStatusCode());
    }

    public function test_a_refused_form_keeps_what_was_typed_and_says_what_to_fix(): void
    {
        $res = $this->post('/love-exchange/ask', ['summary' => 'Hi', 'name' => 'Musa Bello', 'phone' => '']);
        $this->assertSame(422, $res->getStatusCode());
        $html = (string) $res->getBody();
        $this->assertStringContainsString('value="Musa Bello"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
        $this->assertStringContainsString('Choose the Love Station nearest you.', $html);
    }

    public function test_giving_through_the_form_and_the_public_page_never_names_anybody(): void
    {
        $r = Needs::ask(['station_id' => (int) DB::table('lx_stations')->where('slug', 'idimu')->value('id'),
            'item' => 'uniform', 'summary' => 'A pair of school shoes, size 34', 'name' => 'Chiamaka Eze',
            'phone' => '0807 444 0101', 'detail' => 'Lives behind the market', 'agree' => '1']);
        $this->assertSame(404, $this->get('/love-exchange/needs/' . $r['ref'])->getStatusCode(), 'unchecked is not public');
        Needs::check((int) DB::table('lx_needs')->where('ref', $r['ref'])->value('id'), 3);

        $list = (string) $this->get('/love-exchange/needs')->getBody();
        $page = (string) $this->get('/love-exchange/needs/' . $r['ref'])->getBody();
        $this->assertStringContainsString('A pair of school shoes, size 34', $list);
        foreach ([$list, $page] as $html) {
            foreach (['Chiamaka', 'Eze', '0807', 'behind the market'] as $private) $this->assertStringNotContainsString($private, $html);
        }

        $res = $this->post('/love-exchange/needs/' . $r['ref'], ['name' => 'Ngozi', 'phone' => '0803 000 0000', 'what' => 'New school shoes, size 34', 'agree' => '1']);
        $this->assertSame(303, $res->getStatusCode());
        $after = (string) $this->get('/love-exchange/needs/' . $r['ref'])->getBody();
        $this->assertMatchesRegularExpression('/Your offer LG-[2-9A-HJ-NP-Z]{6} reached the Idimu Love Station/', $after);
        $this->assertSame(1, DB::table('lx_offers')->count());
    }

    public function test_a_guest_joins_the_exchange_list_only_through_the_link_in_the_mail(): void
    {
        $res = $this->post('/love-exchange/exchange', ['email' => 'ada@example.org']);
        $this->assertSame(303, $res->getStatusCode());
        $page = (string) $this->get('/love-exchange/exchange?sent=1')->getBody();
        $this->assertStringContainsString('press the link we sent', $page);
        $this->assertSame(422, $this->post('/love-exchange/exchange', ['email' => 'nope'])->getStatusCode());

        $token = (string) DB::table('lx_waitlist')->value('token');
        $this->assertSame(0, Launch::waiting());
        $show = $this->get('/love-exchange/exchange/' . $token . '/confirm');
        $this->assertSame(200, $show->getStatusCode());
        $this->assertStringContainsString('noindex', $show->getHeaderLine('X-Robots-Tag'));
        $this->assertSame(0, Launch::waiting(), 'a mail scanner fetching the link confirms nothing');
        $this->post('/love-exchange/exchange/' . $token . '/confirm', []);
        $this->assertSame(1, Launch::waiting());
        $this->assertStringContainsString('You are on the list', (string) $this->get('/love-exchange/exchange/' . $token . '/confirm')->getBody());

        $this->post('/love-exchange/exchange/' . $token . '/stop', []);
        $this->assertSame(0, Launch::waiting());
        $this->assertSame(404, $this->get('/love-exchange/exchange/' . str_repeat('a', 32) . '/confirm')->getStatusCode());
    }

    public function test_a_signed_in_member_joins_with_their_verified_address_in_one_press(): void
    {
        $id = (int) DB::table('gates_users')->insertGetId(['name' => 'Bola Ade', 'email' => 'bola@example.org', 'email_verified' => 1]);
        $_SESSION['user_id'] = $id;
        $form = (string) $this->get('/love-exchange/exchange')->getBody();
        $this->assertStringContainsString('bola@example.org, the address on your account', $form);
        $this->assertStringNotContainsString('name="email"', $form, 'nothing to type');

        $this->post('/love-exchange/exchange', ['email' => 'someone-else@example.org']);
        $this->assertSame(1, Launch::waiting(), 'on the list at once: the account already proved the address');
        $this->assertNull(Launch::forEmail('someone-else@example.org'), 'a posted field never replaces the account');
        $this->assertStringContainsString('You are on the list. We will email bola@example.org once', (string) $this->get('/love-exchange/exchange?sent=1')->getBody());
        $this->assertStringContainsString('Take me off the list', (string) $this->get('/love-exchange/exchange')->getBody(), 'and every later visit says so');

        // An account whose address is NOT verified proves nothing: it goes through the mail like a guest.
        DB::table('gates_users')->where('id', $id)->update(['email' => 'new@example.org', 'email_verified' => 0]);
        $this->assertStringContainsString('value="new@example.org"', (string) $this->get('/love-exchange/exchange')->getBody());
        $this->post('/love-exchange/exchange', ['email' => 'new@example.org']);
        $this->assertNull(Launch::forEmail('new@example.org')->confirmed_at);
    }

    public function test_the_countdown_and_the_door_read_the_setting(): void
    {
        $this->assertStringContainsString('not announced yet', (string) $this->get('/love-exchange/exchange')->getBody());
        $this->assertSame(404, $this->get('/love-exchange/exchange/opening.ics')->getStatusCode());

        $at = Carbon::now('Africa/Lagos')->addDays(12)->setTime(0, 0);
        Launch::setOpensAt($at->format('Y-m-d\TH:i'), 1);
        $page = (string) $this->get('/love-exchange/exchange')->getBody();
        $this->assertStringContainsString('data-opens="' . $at->copy()->utc()->format('Y-m-d\TH:i:s\Z') . '"', $page);
        $this->assertMatchesRegularExpression('/data-lx-d>1[12]</', $page);
        $this->assertStringContainsString('Add it to my calendar', $page);
        $this->assertMatchesRegularExpression('/Opens in 1[12] days/', (string) $this->get('/love-exchange')->getBody());
        $ics = $this->get('/love-exchange/exchange/opening.ics');
        $this->assertSame(200, $ics->getStatusCode());
        $this->assertStringContainsString('DTSTART:' . $at->copy()->utc()->format('Ymd\THis\Z'), (string) $ics->getBody());

        Launch::setOpensAt(Carbon::now('Africa/Lagos')->subMinute()->format('Y-m-d\TH:i'), 1);
        $this->assertStringContainsString('Open now', (string) $this->get('/love-exchange')->getBody());
    }

    public function test_lovex_is_a_permanent_address_for_the_page(): void
    {
        $res = $this->get('/lovex');
        $this->assertSame(301, $res->getStatusCode());
        $this->assertSame('/love-exchange', $res->getHeaderLine('Location'));
    }

    public function test_refused_presses_do_not_use_up_the_hourly_limit(): void
    {
        $station = (string) DB::table('lx_stations')->where('slug', 'ayobo')->value('id');
        $fixed = fn (string $path, array $body) => $this->app()->handle((new ServerRequestFactory())
            ->createServerRequest('POST', $path, ['REMOTE_ADDR' => '198.51.100.7'])->withParsedBody($body));
        for ($i = 0; $i < 8; $i++) $this->assertSame(422, $fixed('/love-exchange/ask', ['summary' => 'x'])->getStatusCode());
        $ok = $fixed('/love-exchange/ask', ['state' => 'Lagos', 'lga' => 'Alimosho', 'station_id' => $station, 'item' => 'repairs', 'summary' => 'A hand moving a wardrobe upstairs',
            'name' => 'Tunde Bakare', 'phone' => '0805 222 3333', 'agree' => '1']);
        $this->assertSame(303, $ok->getStatusCode(), 'eight refused presses must not lock out the real request');

        $ref = Needs::ask(['station_id' => (int) $station, 'item' => 'uniform', 'summary' => 'A school bag for a nine year old',
            'name' => 'Ife', 'phone' => '0805 999 0000', 'agree' => '1'])['ref'];
        Needs::check((int) DB::table('lx_needs')->where('ref', $ref)->value('id'), 3);
        for ($i = 0; $i < 8; $i++) $this->assertSame(422, $fixed('/love-exchange/needs/' . $ref, ['what' => ''])->getStatusCode());
        $this->assertSame(303, $fixed('/love-exchange/needs/' . $ref, ['name' => 'Kemi', 'phone' => '0803 111 2222',
            'what' => 'A blue school bag', 'agree' => '1'])->getStatusCode());
    }

    public function test_the_page_is_the_only_announcement_on_itself(): void
    {
        DB::table('gates_settings')->insert(['key_name' => 'announce_text', 'value' => 'Voting closes on Friday for the operator banner']);
        $this->assertStringContainsString('Voting closes on Friday for the operator banner', (string) $this->get('/awards')->getBody(), 'the banner shows elsewhere');
        $lx = (string) $this->get('/love-exchange')->getBody();
        $this->assertStringNotContainsString('Voting closes on Friday for the operator banner', $lx, 'two announcements stacked on one phone screen');
        $this->assertStringContainsString('Find a station', $lx, 'the page keeps its own');
    }
}
