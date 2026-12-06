<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Operations;
use AfricaGates\LoveExchange\Places;
use AfricaGates\LoveExchange\Rules;
use AfricaGates\LoveExchange\StationApplications;
use AfricaGates\LoveExchange\Tables;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Where a person is, which station serves them, the seven categories of need, and applying to
 * open a station (owner, 1 Dec 2026).
 *
 * The matcher's rule is the owner's: the person's own Local Government's stations first (chosen
 * for them when there is one, asked to choose when there are several), otherwise the NEAREST, said
 * with its distance and changeable. One matcher answers both the page and the server; the tests
 * ask both and require the same station.
 */
final class LexPlacesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        DB::table('gates_settings')->updateOrInsert(['key_name' => Operations::SETTING], ['value' => '1']);
    }

    private function app(): \Slim\App
    {
        $b = new ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($b->build());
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
    private function post(string $path, array $body, string $ip = ''): ResponseInterface
    {
        $req = (new ServerRequestFactory())->createServerRequest('POST', $path, ['REMOTE_ADDR' => $ip ?: '203.0.113.' . random_int(1, 250)])->withParsedBody($body);
        return $this->app()->handle($req);
    }

    private function asking(array $over = []): array
    {
        return $over + ['country' => 'NG', 'state' => 'Lagos', 'lga' => 'Alimosho', 'item' => 'uniform',
            'summary' => 'School uniform for a 9-year-old', 'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1'];
    }

    // ── the matcher ───────────────────────────────────────────────────────────────────

    public function test_the_pilot_stations_know_where_they_are(): void
    {
        $this->assertSame(7, DB::table(Tables::STATIONS)->where('country', 'NG')->where('state', 'Lagos')->where('lga', 'Alimosho')->count());
    }

    public function test_several_stations_in_their_local_government_means_they_choose(): void
    {
        $m = Places::match('NG', 'Lagos', 'alimosho');                        // however it is cased
        $this->assertSame('local', $m['state']);
        $this->assertNull($m['chosen'], 'seven stations serve Alimosho: we cannot know which street is theirs');
        $this->assertCount(7, $m['stations']);
        // Said back in its own spelling, not as typed (Gazetteer::canonical).
        $this->assertStringContainsString('7 Love Stations serve Alimosho', $m['why']);
    }

    public function test_one_station_in_their_local_government_is_chosen_for_them(): void
    {
        DB::table(Tables::STATIONS)->where('slug', 'mosan')->update(['lga' => 'Ikeja']);
        $m = Places::match('NG', 'Lagos', 'Ikeja');
        $this->assertSame('local', $m['state']);
        $this->assertSame('mosan', $m['chosen']->slug);
    }

    public function test_none_in_their_local_government_means_the_nearest_said_with_its_distance(): void
    {
        $m = Places::match('NG', 'Lagos', 'Ikeja');
        $this->assertSame('nearest', $m['state']);
        $this->assertSame('Alimosho', $m['chosen']->lga);
        $this->assertSame(10, $m['km'], 'Ikeja to Alimosho, rounded to what the coordinates can say');
        $this->assertStringContainsString('There is no Love Station in Ikeja yet. The nearest is', $m['why']);
        $this->assertStringContainsString('You can choose another', $m['why']);

        // A state whose Local Governments this file does not list is measured from its capital.
        $far = Places::match('NG', 'Kano', 'Nassarawa');
        $this->assertSame('nearest', $far['state']);
        $this->assertGreaterThan(700, $far['km'], 'said plainly, so the person can decide');
    }

    // ── the ask form uses the same matcher ──────────────────────────────────────────

    public function test_the_page_and_the_server_choose_the_same_station(): void
    {
        $json = json_decode((string) $this->get('/love-exchange/ask/match?country=NG&state=Lagos&lga=Ikeja')->getBody(), true);
        $this->assertSame('nearest', $json['state']);
        $this->assertContains('Alimosho', $json['lgas'], 'the suggestions follow the state');

        $res = $this->post('/love-exchange/ask', $this->asking(['lga' => 'Ikeja']));
        $this->assertSame(303, $res->getStatusCode());
        $need = DB::table(Tables::NEEDS)->orderByDesc('id')->first();
        $this->assertSame($json['chosen'], (int) $need->station_id);
        $this->assertSame(['NG', 'Lagos', 'Ikeja'], [$need->country, $need->state, $need->lga], 'where they are is kept on the request');
    }

    public function test_several_local_stations_and_no_choice_is_asked_not_guessed(): void
    {
        $res = $this->post('/love-exchange/ask', $this->asking());
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('7 Love Stations serve Alimosho. Choose the one nearest you.', (string) $res->getBody());
        $this->assertSame(0, DB::table(Tables::NEEDS)->count());
    }

    public function test_a_station_the_person_chose_stands(): void
    {
        $igando = (int) DB::table(Tables::STATIONS)->where('slug', 'igando')->value('id');
        $this->assertSame(303, $this->post('/love-exchange/ask', $this->asking(['lga' => 'Ikeja', 'station_id' => (string) $igando]))->getStatusCode());
        $this->assertSame($igando, (int) DB::table(Tables::NEEDS)->orderByDesc('id')->value('station_id'));
    }

    public function test_the_place_is_asked_for_and_the_summary_names_every_problem(): void
    {
        $res = $this->post('/love-exchange/ask', ['summary' => 'x']);
        $page = (string) $res->getBody();
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('Check these and send again', $page);
        $this->assertStringContainsString('href="#lxfState"', $page, 'each problem links to its field');
        $this->assertStringContainsString('href="#lxfItem"', $page);
    }

    // ── the seven categories ─────────────────────────────────────────────────────────

    public function test_the_category_follows_from_the_need_and_paid_needs_take_every_safeguard(): void
    {
        $this->assertSame('education', Needs::kindOf('school_fees'));
        $this->assertNull(Needs::kindOf('cash'), 'there is no cash need to choose');
        $this->assertArrayNotHasKey('money', Needs::KINDS);

        $st = (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
        $r = Needs::ask(['station_id' => $st] + $this->asking(['item' => 'school_fees', 'summary' => 'School fees for one term']));
        $this->assertTrue($r['ok']);
        $n = DB::table(Tables::NEEDS)->where('ref', $r['ref'])->first();
        $this->assertSame(['education', 'school_fees', 1], [$n->kind, $n->item, (int) $n->larger], 'two checks');
        $this->assertContains('safeguarding', Rules::stepsFor($n));
        $this->assertSame('School fees', Needs::itemLabel($n->item, $n->kind));
    }

    public function test_emergency_is_an_urgency_and_the_classification_says_its_purpose(): void
    {
        $this->assertArrayHasKey('emergency', Needs::URGENCIES);
        $this->assertSame(['survival', 'essential', 'developmental', 'transformational', 'desirable'], array_keys(Needs::CATEGORIES));
        $this->assertSame('Creating sustainable independence', Needs::CLASS_PURPOSE['transformational']);
    }

    // ── applying to open a station ──────────────────────────────────────────────────

    private function application(array $over = []): array
    {
        return $over + ['name' => 'Bisi Adebayo', 'phone' => '0803 555 1212', 'country' => 'NG', 'state' => 'Lagos', 'lga' => 'Ikorodu',
            'community' => 'Ijede', 'venue_type' => 'church', 'venue_name' => 'St Paul’s Church, Ijede', 'venue_address' => '12 Church Street, Ijede',
            'venue_hours' => 'Saturdays, 10am to 2pm', 'coordinator2_name' => 'Kunle Ade', 'coordinator2_phone' => '0805 222 3434',
            'reference_name' => 'Pastor Femi, St Paul’s Church', 'reference_phone' => '0802 111 0000',
            'why' => 'Many families here cannot afford school uniforms and books, and there is nowhere nearby to ask for help.', 'agree' => '1'];
    }

    public function test_the_requirements_come_before_the_form(): void
    {
        $page = (string) $this->get('/love-exchange/open-a-station')->getBody();
        $req = strpos($page, 'What it takes');
        $form = strpos($page, 'id="lxaForm"');
        $this->assertNotFalse($req);
        $this->assertLessThan($form, $req);
        foreach (StationApplications::REQUIREMENTS as $r) $this->assertStringContainsString(htmlspecialchars($r, ENT_QUOTES), $page);
        $this->assertStringContainsString('href="/love-exchange/open-a-station"', (string) $this->get('/love-exchange')->getBody(), 'findable from the door');
    }

    public function test_an_application_is_kept_and_the_log_names_nobody(): void
    {
        $res = $this->post('/love-exchange/open-a-station', $this->application());
        $this->assertSame(303, $res->getStatusCode());
        $a = DB::table(Tables::STATION_APPS)->first();
        $this->assertSame(['Ikorodu', 'Ijede', 'church', 'received'], [$a->lga, $a->community, $a->venue_type, $a->status]);
        $this->assertMatchesRegularExpression('/^LS-[2-9A-HJ-NP-Z]{6}$/', (string) $a->ref);
        $e = DB::table(Tables::EVENTS)->where('action', 'station.applied')->first();
        $this->assertNotNull($e);
        foreach (['Bisi', 'Kunle', 'Femi', '0803'] as $private) $this->assertStringNotContainsString($private, json_encode($e), $private);
        $this->assertStringContainsString((string) $a->ref, (string) $this->get('/love-exchange/open-a-station')->getBody(), 'the reference, once');
    }

    public function test_an_incomplete_application_says_what_is_missing_and_keeps_nothing(): void
    {
        $res = $this->post('/love-exchange/open-a-station', $this->application(['coordinator2_phone' => '0803 555 1212', 'agree' => '', 'venue_type' => '']));
        $page = (string) $res->getBody();
        $this->assertSame(422, $res->getStatusCode());
        $this->assertStringContainsString('needs their own phone number', $page, 'two coordinators means two people');
        $this->assertStringContainsString('Tick to confirm', $page);
        $this->assertStringContainsString('Choose what kind of place', $page);
        $this->assertSame(0, DB::table(Tables::STATION_APPS)->count());
    }

    /**
     * The ask form's order is a decision about what asking costs a person (owner, 6 Dec 2026):
     * the need first, the place second, the exposing answers last with the privacy promise said
     * again beside them; how far is left is said; a country with one answer is not asked.
     */
    public function test_the_ask_form_asks_the_need_first_and_the_personal_last(): void
    {
        $html = (string) $this->get('/love-exchange/ask')->getBody();
        $need = strpos($html, 'id="lxfItem"');
        $place = strpos($html, 'id="lxfState"');
        $phone = strpos($html, 'id="lxfPhone"');
        $this->assertNotFalse($need);
        $this->assertTrue($need < $place && $place < $phone, 'need, then place, then contact');
        foreach (['Step 1 of 3', 'Step 2 of 3', 'Step 3 of 3', 'Neighbours never do', 'until your coordinator has met you'] as $words) {
            $this->assertStringContainsString($words, $html);
        }
        $this->assertStringContainsString('<input type="hidden" id="lxfCountry" name="country" value="NG">', $html);
        $this->assertStringNotContainsString('<select id="lxfCountry"', $html);
    }
}
