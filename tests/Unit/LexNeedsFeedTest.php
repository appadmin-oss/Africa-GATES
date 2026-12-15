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
 * /love-exchange/needs.json (Dec 2026): the open needs for partners' newsletters. Only needs
 * open for help (checked), only the public columns; the name, phone, detail and offerers never
 * appear; while operations are closed it is an empty list that says so.
 */
final class LexNeedsFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        DB::table('gates_settings')->updateOrInsert(['key_name' => 'lx_operations_open'], ['value' => '1']);
    }

    private function need(string $summary, string $status): string
    {
        $st = (int) DB::table(Tables::STATIONS)->where('slug', 'ayobo')->value('id');
        $r = Needs::ask(['station_id' => $st, 'item' => 'repairs', 'summary' => $summary, 'name' => 'Adaeze Okafor', 'phone' => '0803 111 4567', 'agree' => '1']);
        $this->assertTrue($r['ok']);
        DB::table(Tables::NEEDS)->where('ref', $r['ref'])->update(['status' => $status, 'published_at' => date('Y-m-d H:i:s'), 'detail' => 'Private detail for the station']);
        return $r['ref'];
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

    public function test_only_open_needs_and_only_public_fields(): void
    {
        $open = $this->need('Help painting a classroom wall', Needs::ST_CHECKED);
        $matched = $this->need('Already matched with a neighbour', Needs::ST_MATCHED);
        $waiting = $this->need('Not checked yet by the station', Needs::ST_SUBMITTED);
        $res = $this->get('/love-exchange/needs.json');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        $body = (string) $res->getBody();
        $d = json_decode($body, true);
        $this->assertTrue($d['open']);
        $refs = array_column($d['needs'], 'ref');
        $this->assertContains($open, $refs);
        $this->assertNotContains($matched, $refs);
        $this->assertNotContains($waiting, $refs);
        foreach (['Adaeze', '0803', 'Private detail', 'phone', 'email', 'value_minor'] as $never) $this->assertStringNotContainsString($never, $body);
        $one = $d['needs'][array_search($open, $refs, true)];
        $this->assertSame(['ref', 'status', 'kind', 'item', 'summary', 'station', 'area', 'offers', 'published_at'], array_keys($one));
        $this->assertSame('checked', $one['status']);
    }

    public function test_closed_operations_give_an_empty_list_that_says_so(): void
    {
        $this->need('Help painting a classroom wall', Needs::ST_CHECKED);
        DB::table('gates_settings')->updateOrInsert(['key_name' => 'lx_operations_open'], ['value' => '0']);
        $d = json_decode((string) $this->get('/love-exchange/needs.json')->getBody(), true);
        $this->assertFalse($d['open']);
        $this->assertSame([], $d['needs']);
    }
}
