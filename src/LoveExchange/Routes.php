<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\LoveExchange\Http\ConsoleController;
use AfricaGates\LoveExchange\Http\PublicController;

/**
 * Every Love Exchange route, in the module. src/routes.php mounts each group with one line, so
 * on its own domain or deployment the same two calls mount it there (plan §1B) and nothing
 * about a route is decided outside this file.
 *
 * Refs and tokens are constrained, so a mistyped one is a 404 rather than a lookup. The
 * private link is a 48-hex token (only its hash is stored); the waiting-list links are 32-hex.
 */
final class Routes
{
    /** @param object $g the public route group (Slim RouteCollectorProxy) */
    public static function publicRoutes(object $g): void
    {
        $c = PublicController::class;
        $g->get('/love-exchange', $c . ':landing');
        $g->get('/love-exchange/needs', $c . ':needs');
        $g->get('/love-exchange/needs/{ref:LX-[2-9A-HJ-NP-Z]{6}}', $c . ':need');
        $g->post('/love-exchange/needs/{ref:LX-[2-9A-HJ-NP-Z]{6}}', $c . ':offer');
        $g->get('/love-exchange/ask', $c . ':askForm');
        $g->post('/love-exchange/ask', $c . ':ask');
        $g->get('/love-exchange/mine/{token:[a-f0-9]{48}}', $c . ':mine');
        $g->post('/love-exchange/mine/{token:[a-f0-9]{48}}/thank', $c . ':thank');
        $g->post('/love-exchange/mine/{token:[a-f0-9]{48}}/withdraw', $c . ':withdraw');
        $g->get('/love-exchange/exchange', $c . ':exchange');
        $g->post('/love-exchange/exchange', $c . ':exchangeJoin');
        // The two links in the waiting-list mails: GET shows a button, POST acts (mail scanners).
        $g->map(['GET', 'POST'], '/love-exchange/exchange/{token:[a-f0-9]{32}}/{action:confirm|stop}', $c . ':exchangeAnswer');
        $g->get('/love-exchange/exchange/opening.ics', $c . ':exchangeIcs');
    }

    /**
     * The Love Stations' queue: check, categorise, accept an offer, record the hand-over (never
     * close), and the Phase 0 switch. Mounted inside /admin, so the host's guard gates it.
     *
     * @param object $a the admin route group
     */
    public static function consoleRoutes(object $a): void
    {
        $a->get('/love-exchange', ConsoleController::class . ':index');
        $a->post('/love-exchange', ConsoleController::class . ':act');
    }
}
