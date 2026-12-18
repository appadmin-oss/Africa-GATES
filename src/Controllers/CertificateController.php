<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\CertificateRenderer;
use AfricaGates\Services\CertificateService;
use AfricaGates\Services\RateLimitService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * Public certificate verification + recipient download.
 *   GET /certificate              lookup form (?code=…)
 *   GET /certificate/{code}       verification verdict (valid / revoked / not found /
 *                                 held: issued early, results not yet released)
 *   GET /certificate/{code}/pdf   download — valid certificates only
 *
 * The page shows only what is printed on the certificate itself (never the
 * recipient's email). Codes are random 8-character strings, not sequential.
 */
class CertificateController
{
    public function __construct(
        private readonly Twig                $view,
        private readonly CertificateService  $certs,
        private readonly CertificateRenderer $renderer,
        private readonly ?RateLimitService   $rate = null,
    ) {}

    public function lookup(Request $req, Response $res): Response
    {
        $raw = trim((string) ($req->getQueryParams()['code'] ?? ''));
        if ($raw !== '') {
            $code = CertificateService::normaliseCode($raw);
            if ($code !== '') {
                return $res->withHeader('Location', '/certificate/' . $code)->withStatus(302);
            }
        }
        return $this->render($res, null, $raw !== '' ? 'invalid' : null, $raw);
    }

    public function verify(Request $req, Response $res, array $args): Response
    {
        if ($this->limited($req)) return $this->render($res->withStatus(429), null, 'limited', (string) $args['code']);
        $c = $this->certs->findByCode((string) $args['code']);
        if (!$c) return $this->render($res->withStatus(404), null, 'notfound', (string) $args['code']);
        // Issued early (judging under way) but results not out: confirm nothing yet.
        if (!$this->certs->isReleased((int) $c->cycle_id)) return $this->render($res, null, 'held', (string) $c->code);
        return $this->render($res, $c, null, (string) $args['code']);
    }

    public function pdf(Request $req, Response $res, array $args): Response
    {
        if ($this->limited($req)) return $res->withStatus(429);
        $c = $this->certs->findByCode((string) $args['code']);
        if (!$c || $c->revoked_at || !$this->certs->isReleased((int) $c->cycle_id)) throw new HttpNotFoundException($req);
        $bytes = $this->renderer->pdf($c);
        $this->certs->recordDownload((int) $c->id);
        $res->getBody()->write($bytes);
        return $res->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('X-Robots-Tag', 'noindex')
            ->withHeader('Content-Disposition', 'attachment; filename="' . CertificateRenderer::fileName($c) . '"');
    }

    private function render(Response $res, ?object $c, ?string $error, string $typed): Response
    {
        return $this->view->render($res, 'pages/certificate.twig', [
            'page_title'       => ($c ? 'Certificate ' . $c->code : 'Verify a certificate') . ' — Africa GATES',
            'meta_description' => 'Check that an Africa GATES certificate of award, nomination or participation is genuine.',
            'meta_robots'      => 'noindex, nofollow',
            'gates_page'       => '',
            'has_hero'         => false,
            'cert'             => $c ? (array) $c : null,
            'meta'             => $c ? CertificateRenderer::tierMeta((string) $c->tier) : null,
            'error'            => $error,
            'typed'            => $typed,
        ]);
    }

    /** 60 lookups per IP per 10 minutes — stops code enumeration, not people. */
    private function limited(Request $req): bool
    {
        if (!$this->rate) return false;
        try {
            $ip = (string) ($req->getServerParams()['REMOTE_ADDR'] ?? '0.0.0.0');
            return !$this->rate->check(hash('sha256', $ip), 'certificate_verify', 60, 600);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
