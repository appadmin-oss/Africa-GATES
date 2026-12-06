<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Gazetteer;
use AfricaGates\LoveExchange\Network;
use AfricaGates\LoveExchange\Places;
use AfricaGates\LoveExchange\Tables;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * Where a place is (LoveExchange\Gazetteer), and what that does to "which station is nearest"
 * (owner, 6 Dec 2026: "make the location feature smarter and scalable").
 *
 * Each test is about a source being ASKED, not present: a centre staff set must move a distance,
 * a branch pin must give its Local Government a centre, a hyphen must not send somebody whose
 * Local Government has a branch to "none here". The pilot fixture is seven stations in Alimosho.
 */
final class LexGazetteerTest extends TestCase
{
    private function station(string $slug, string $state, string $lga, ?float $lat = null, ?float $lng = null, int $active = 1): int
    {
        $region = (int) DB::table(Tables::REGIONS)->value('id');
        return (int) DB::table(Tables::STATIONS)->insertGetId([
            'region_id' => $region, 'slug' => $slug, 'name' => ucfirst($slug), 'code' => strtoupper(substr($slug, 0, 4)),
            'area' => $lga, 'level' => 0, 'active' => $active, 'sort_order' => 0, 'country' => 'NG', 'state' => $state,
            'lga' => $lga, 'lat' => $lat, 'lng' => $lng, 'created_at' => '2026-12-06 09:00:00',
        ]);
    }

    public function test_a_name_is_compared_by_key_not_by_spelling(): void
    {
        $k = Gazetteer::key('Ifako-Ijaiye');
        foreach (['Ifako Ijaiye', 'ifako ijaiye', 'IFAKO-IJAIYE LGA', 'Ifako Ijaiye Local Government Area', ' ifako  ijaiye '] as $typed) {
            $this->assertSame($k, Gazetteer::key($typed), $typed);
        }
        $this->assertNotSame(Gazetteer::key('Ikeja'), Gazetteer::key('Ikorodu'));
        $this->assertSame('Ifako-Ijaiye', Gazetteer::canonical('Lagos', 'ifako ijaiye lga'));
        $this->assertSame('Nassarawa', Gazetteer::canonical('Kano', '  Nassarawa '), 'unknown: kept as typed, tidied');
    }

    public function test_a_hyphen_does_not_hide_the_local_station(): void
    {
        $this->station('ifako', 'Lagos', 'Ifako-Ijaiye');
        $m = Places::match('NG', 'Lagos', 'Ifako Ijaiye');
        $this->assertSame('local', $m['state'], 'their Local Government HAS a branch; the spelling differed');
        $this->assertSame('ifako', $m['chosen']->slug);
    }

    public function test_sources_are_asked_best_first_and_say_which_answered(): void
    {
        $this->assertSame(Gazetteer::P_BUILTIN, Gazetteer::centre('NG', 'Lagos', 'Ikeja')[2]);
        $this->assertSame(Gazetteer::P_STATE, Gazetteer::centre('NG', 'Kano', 'Nassarawa')[2]);
        $this->assertNull(Gazetteer::centre('NG', 'Atlantis', 'Nowhere'));

        // A pinned branch gives its Local Government a centre, with nobody asked.
        $this->station('nass', 'Kano', 'Nassarawa', 12.000, 8.560);
        $c = Gazetteer::centre('NG', 'Kano', 'nassarawa');
        $this->assertSame([12.0, 8.56, Gazetteer::P_BRANCHES], $c);

        // A centre staff set outranks everything, including the built-in table.
        [$ok] = Gazetteer::save(['state' => 'Lagos', 'lga' => 'ikeja', 'lat' => '6.6000', 'lng' => '3.3400'], 'staff@test');
        $this->assertTrue($ok);
        $this->assertSame([6.6, 3.34, Gazetteer::P_STAFF], Gazetteer::centre('NG', 'Lagos', 'Ikeja'));
    }

    public function test_a_staff_centre_moves_the_distance_and_saving_again_moves_it(): void
    {
        DB::table(Tables::STATIONS)->where('lga', 'Alimosho')->update(['active' => 0]);
        $this->station('kanobranch', 'Kano', 'Kano Municipal', 12.000, 8.520);
        $before = Places::match('NG', 'Kano', 'Dala');
        $this->assertSame('nearest', $before['state']);
        $this->assertSame(Gazetteer::P_STATE, $before['precision']);
        $this->assertStringContainsString('rough guide', $before['why'], 'a capital-to-branch distance is said to be one');

        Gazetteer::save(['state' => 'Kano', 'lga' => 'Dala', 'lat' => '12.270', 'lng' => '8.520'], 'staff@test');
        $after = Places::match('NG', 'Kano', 'Dala');
        $this->assertSame(Gazetteer::P_STAFF, $after['precision']);
        $this->assertSame(30, $after['km']);
        $this->assertStringNotContainsString('rough guide', $after['why']);

        Gazetteer::save(['state' => 'Kano', 'lga' => 'dala', 'lat' => '12.090', 'lng' => '8.520'], 'staff@test');
        $this->assertSame(1, DB::table(Tables::PLACE_CENTRES)->count(), 'a second save is a move, not a second centre');
        $this->assertSame(10, Places::match('NG', 'Kano', 'Dala')['km']);

        [$ok] = Gazetteer::save(['state' => 'Kano', 'lga' => 'Dala', 'lat' => '', 'lng' => ''], 'staff@test');
        $this->assertTrue($ok);
        $this->assertSame(0, DB::table(Tables::PLACE_CENTRES)->count(), 'both empty clears it');
        $this->assertSame(2, DB::table(Tables::EVENTS)->where('action', 'place.centred')->count());
        $this->assertSame(1, DB::table(Tables::EVENTS)->where('action', 'place.cleared')->count());
    }

    public function test_the_nearest_comes_with_the_next_ones_in_order(): void
    {
        $m = Places::match('NG', 'Lagos', 'Ikeja');
        $this->assertSame('nearest', $m['state']);
        $this->assertCount(1 + Places::ALTERNATIVES, $m['nearby']);
        $this->assertSame($m['chosen'], $m['nearby'][0]['station'], 'the chosen one leads the list');
        $kms = array_column($m['nearby'], 'km');
        $sorted = $kms; sort($sorted);
        $this->assertSame($sorted, $kms);
        $this->assertSame(Places::ALTERNATIVES + 1, count(array_unique(array_map(static fn ($n) => $n['station']->id, $m['nearby']))));
    }

    public function test_a_pin_is_read_whole_and_refused_when_it_cannot_be_right(): void
    {
        $this->assertSame([6.6018, 3.3515], Gazetteer::pin('6.6018, 3.3515', ''), 'pasted from a map in one field');
        $this->assertNull(Gazetteer::pin('', ''));
        $this->assertStringContainsString('swapped', (string) Gazetteer::pin('3.3515', '6.6018'));
        $this->assertStringContainsString('outside Nigeria', (string) Gazetteer::pin('51.5', '-0.12'));
        $this->assertStringContainsString('both', (string) Gazetteer::pin('6.6', ''));

        $region = (int) DB::table(Tables::REGIONS)->value('id');
        $base = ['region_id' => $region, 'name' => 'Far Away', 'code' => 'FAR', 'state' => 'Lagos', 'lga' => 'Ikeja'];
        [$ok, $msg] = Network::addBranch($base + ['lat' => '11.0', 'lng' => '8.0'], 'staff@test');
        $this->assertFalse($ok, 'a Kano pin on an Ikeja branch is a typing mistake');
        $this->assertStringContainsString('km from Ikeja', $msg);
        [$ok] = Network::addBranch($base + ['lat' => '6.61', 'lng' => '3.36', 'lga' => 'ikeja lga'], 'staff@test');
        $this->assertTrue($ok);
        $this->assertSame('Ikeja', DB::table(Tables::STATIONS)->where('code', 'FAR')->value('lga'), 'stored in its own spelling');
    }

    public function test_suggestions_grow_with_the_network_and_gaps_are_named(): void
    {
        $this->assertNotContains('Dala', Places::lgas('Kano'));
        $this->station('dala', 'Kano', 'Dala');
        $this->assertContains('Dala', Places::lgas('Kano'), 'a branch’s Local Government is suggested from then on');
        $this->assertCount(20, Places::lgas('Lagos'), 'one entry per key: the pilot stations add no duplicate Alimosho');

        $gaps = Gazetteer::gaps();
        $this->assertSame([['state' => 'Kano', 'lga' => 'Dala', 'branches' => 1]], $gaps, 'measured from a capital, so listed');
        Gazetteer::save(['state' => 'Kano', 'lga' => 'Dala', 'lat' => '12.05', 'lng' => '8.50'], 'staff@test');
        $this->assertSame([], Gazetteer::gaps());
    }

    public function test_the_match_endpoint_carries_the_alternatives(): void
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(dirname(__DIR__, 2) . '/config/container.php');
        \Slim\Factory\AppFactory::setContainer($b->build());
        $app = \Slim\Factory\AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $res = $app->handle((new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/love-exchange/ask/match?country=NG&state=Lagos&lga=Ikeja'));
        $j = json_decode((string) $res->getBody(), true);
        $this->assertSame('nearest', $j['state']);
        $this->assertCount(1 + Places::ALTERNATIVES, $j['nearby']);
        $this->assertSame($j['chosen'], $j['nearby'][0]['id']);
        $this->assertFalse($j['rough']);
    }
}
