<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\CertificateRenderer;
use AfricaGates\Services\CertificateService;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Support\ClientIp;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * IS THIS CERTIFICATE REAL? The page its QR code opens, and the holder's own download.
 *
 *   GET /certificate              type the number
 *   GET /certificate/{code}       the answer: stands, no longer stands, not ours, not yet
 *   GET /certificate/{code}/pdf   the file — only while the certificate stands
 *
 * It shows what is printed on the paper and nothing else, never an email address. Before a
 * result is announced it confirms NOTHING about a certificate already printed for the
 * ceremony, because "yes, this winner's certificate is genuine" is announcing the winner.
 */
final class CertificateController
{
    public function __construct(
        private readonly Twig $view,
        private readonly CertificateService $certs,
        private readonly CertificateRenderer $renderer,
        private readonly RateLimitService $rate,
    ) {}

    public function lookup(Request $req, Response $res): Response
    {
        $typed = trim((string) ($req->getQueryParams()['code'] ?? ''));
        $code  = CertificateService::normaliseCode($typed);
        if ($code !== '') return $res->withHeader('Location', '/certificate/' . $code)->withStatus(302);
        return $this->page($res, $typed === '' ? 'ask' : 'malformed', null, $typed);
    }

    public function verify(Request $req, Response $res, array $args): Response
    {
        $typed = (string) $args['code'];
        if ($this->tooMany($req)) return $this->page($res->withStatus(429), 'limited', null, $typed);
        $c = $this->certs->findByCode($typed);
        if (!$c) return $this->page($res->withStatus(404), 'unknown', null, $typed);
        if (!$this->certs->isPublic((int) $c->cycle_id)) return $this->page($res, 'early', null, (string) $c->code);
        return $this->page($res, $c->revoked_at ? 'revoked' : 'stands', $c, (string) $c->code);
    }

    public function pdf(Request $req, Response $res, array $args): Response
    {
        if ($this->tooMany($req)) return $this->page($res->withStatus(429), 'limited', null, (string) $args['code']);
        $c = $this->certs->findByCode((string) $args['code']);
        if (!$c || $c->revoked_at || !$this->certs->isPublic((int) $c->cycle_id)) throw new HttpNotFoundException($req);
        $bytes = $this->renderer->pdf($c);
        $this->certs->recordDownload((int) $c->id);
        $res->getBody()->write($bytes);
        return $res->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Content-Disposition', 'attachment; filename="' . CertificateRenderer::fileName($c) . '"');
    }

    private function page(Response $res, string $state, ?object $c, string $typed): Response
    {
        return $this->view->render($res, 'pages/certificate.twig', [
            'page_title'       => 'Check a certificate — Africa GATES',
            'meta_description' => 'Check that an Africa GATES certificate is genuine and still stands.',
            'state'            => $state,
            'c'                => $c ? ['code' => $c->code, 'name' => $c->recipient_name, 'category' => $c->category_title,
                                        'programme' => $c->programme_title, 'edition' => $c->edition, 'issued_at' => $c->issued_at] : null,
            'tier'             => $c ? CertificateRenderer::tierMeta((string) $c->tier) : null,
            'typed'            => mb_substr($typed, 0, 40),
        ])->withHeader('X-Robots-Tag', 'noindex')->withHeader('Cache-Control', 'private, no-store');
    }

    /** Sixty lookups in ten minutes: a ceremony's worth of scanning, not a crawl of the codes. */
    private function tooMany(Request $req): bool
    {
        try {
            return !$this->rate->check(hash('sha256', ClientIp::from($req)), 'certificate_verify', 60, 600);
        } catch (\Throwable) {
            return false;
        }
    }
}
