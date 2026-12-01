<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Needs;
use AfricaGates\LoveExchange\Tables;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * The public need card and page (1 Dec 2026) say how many neighbours have offered, the social
 * proof a giving page runs on. It is a COUNT and nothing else: the public may learn that somebody
 * stepped forward, never who, and an offer the station released is no longer coming, so it is not
 * counted. Seen to fail with the `released` exclusion removed and with the giver's name printed.
 */
final class LexPublicNeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        DB::table('gates_settings')->updateOrInsert(['key_name' => 'lx_operations_open'], ['value' => '1']);
    }

    private function published(): array
    {
        $st = (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
        $r = Needs::ask(['station_id' => $st, 'item' => 'repairs', 'summary' => 'Help painting a classroom wall', 'name' => 'Adaeze Okafor', 'phone' => '0803 111 4567', 'agree' => '1']);
        $this->assertTrue($r['ok']);
        $id = (int) DB::table(Tables::NEEDS)->where('ref', $r['ref'])->value('id');
        DB::table(Tables::NEEDS)->where('id', $id)->update(['status' => Needs::ST_CHECKED, 'published_at' => date('Y-m-d H:i:s')]);
        return [$id, $r['ref']];
    }

    private function offer(int $needId, string $status, string $name): void
    {
        DB::table(Tables::OFFERS)->insert(['need_id' => $needId, 'ref' => 'LG-' . strtoupper(substr(md5($name), 0, 6)), 'name' => $name,
            'phone' => '0809 222 ' . random_int(1000, 9999), 'what' => 'Two hours on Saturday', 'status' => $status, 'created_at' => date('Y-m-d H:i:s')]);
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

    public function test_a_need_says_how_many_offered_and_not_who(): void
    {
        [$id, $ref] = $this->published();
        $this->offer($id, 'offered', 'Tunde Bakare');
        $this->offer($id, 'offered', 'Chioma Eze');
        $this->offer($id, 'released', 'Musa Ibrahim');

        $list = Needs::openNeeds();
        $this->assertCount(1, $list);
        $this->assertSame(2, (int) $list[0]->offers, 'a released offer is no longer coming');
        $this->assertSame(2, (int) Needs::publicNeed($ref)->offers);

        foreach (['/love-exchange/needs' => '2 offered', '/love-exchange/needs/' . $ref => '2 neighbours have offered'] as $path => $said) {
            $page = (string) $this->get($path)->getBody();
            $this->assertStringContainsString($said, $page, $path);
            foreach (['Tunde', 'Chioma', 'Musa', 'Adaeze', '0809', '0803'] as $private) $this->assertStringNotContainsString($private, $page, $path . ': ' . $private);
        }
    }

    public function test_nobody_yet_is_an_invitation_not_a_zero(): void
    {
        [, $ref] = $this->published();
        $this->assertStringNotContainsString('offered', (string) $this->get('/love-exchange/needs')->getBody(), 'the row says nothing rather than "0 offered"');
        $this->assertStringContainsString('Be the first to offer', (string) $this->get('/love-exchange/needs/' . $ref)->getBody());
    }
}
