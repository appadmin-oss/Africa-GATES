<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Admin\Controllers\EventsController;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * The ticket-design panel's preview is the REAL ticket (30 Nov 2026). It used to be a sketch
 * drawn in the editor; it is now pages/events/ticket.twig, rendered with the form's unsaved
 * values through the same validation as the save.
 */
final class TicketPreviewTest extends TestCase
{
    private function preview(array $q): array
    {
        $_SESSION['admin_id'] = 1; $_SESSION['admin_role'] = 'superadmin';
        $b = new ContainerBuilder();
        $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/admin/events/9301/ticket-preview')->withQueryParams($q);
        $res = $b->build()->get(EventsController::class)->ticketPreview($req, (new ResponseFactory())->createResponse(), ['id' => 9301]);
        return [$res->getStatusCode(), (string) $res->getBody()];
    }

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('gates_site_events')->insert(['id' => 9301, 'slug' => 'gala-9301', 'title' => 'Teachers Gala',
            'event_date' => '2027-02-20 18:00:00', 'venue' => 'Eko Hotel', 'status' => 'published']);
    }

    public function test_it_renders_the_real_ticket_with_the_unsaved_colour_and_saves_nothing(): void
    {
        [$code, $html] = $this->preview(['ticket_accent' => '#7a1fa2', 'ticket_theme' => 'light', 'ticket_show_qr' => '1']);
        $this->assertSame(200, $code);
        $this->assertStringContainsString('Teachers Gala', $html);
        $this->assertStringContainsString('#7A1FA2', strtoupper($html), 'the unsaved accent is not on the ticket');
        $this->assertStringContainsString('<svg', $html, 'the QR the ticket will carry is missing');
        $this->assertStringNotContainsString('class="ag-head', $html, 'the site header is inside the preview');
        $this->assertNull(DB::table('gates_site_events')->where('id', 9301)->value('ticket_accent'), 'a preview wrote to the event');
    }

    public function test_a_colour_the_save_would_refuse_never_reaches_the_ticket(): void
    {
        [, $html] = $this->preview(['ticket_accent' => 'red;background:url(x)']);
        $this->assertStringNotContainsString('url(x)', $html);
    }
}
