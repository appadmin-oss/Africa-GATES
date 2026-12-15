<?php
declare(strict_types=1);

namespace AfricaGates\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Lets a form that POSTs swap the next page in instead of reloading (owner, Dec 2026: "NO
 * reloads. FULL SPA, everywhere").
 *
 * site-nav.js and console-nav.js send a form with `X-Site-Nav-Post: 1`. Almost every POST
 * here answers with a redirect (post → redirect → get), and a script cannot be trusted to
 * FOLLOW one: a redirect to a payment gateway is cross-origin, fetch refuses it after the
 * POST has already been carried out, and the only fallback left — submitting the form again
 * natively — would pay twice. So for those requests the redirect is not followed by anybody:
 * it is answered 200 with the destination in `X-Site-Nav-Location`, and the script decides.
 * Same origin: fetched and swapped. Anywhere else (a gateway, a provider's sign-in): a normal
 * navigation to it, which is exactly what the browser would have done.
 *
 * Every other response passes untouched, so a request without the header — every native
 * form, every test, every API caller — behaves exactly as before. Cookies set alongside the
 * redirect (a new session after signing in) are kept: only the status and Location change.
 */
final class SiteNavPostMiddleware implements MiddlewareInterface
{
    public const HEADER = 'X-Site-Nav-Post';
    public const LOCATION = 'X-Site-Nav-Location';

    public function process(Request $req, Handler $h): Response
    {
        $res = $h->handle($req);
        if ($req->getMethod() !== 'POST' || $req->getHeaderLine(self::HEADER) !== '1') return $res;
        $status = $res->getStatusCode();
        if ($status < 300 || $status >= 400 || !$res->hasHeader('Location')) return $res;
        return $res->withStatus(200)
            ->withHeader(self::LOCATION, $res->getHeaderLine('Location'))
            ->withoutHeader('Location')
            ->withHeader('Cache-Control', 'no-store');
    }
}
