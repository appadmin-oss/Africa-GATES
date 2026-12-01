<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Http;

use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Stations;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The door every /stations page shares — the queue, the dashboard, the Auditor's records — so
 * there is ONE gate and a new page cannot be added with a weaker one. The using class has
 * `$this->view` (Twig) and `$this->identity` (Port\Identity).
 */
trait StationPages
{
    /**
     * The checks every /stations request passes, in order. Returns the member, or the response
     * that stops the request.
     *
     * @return array{0:array{subject:string, email:string, verified:bool}|null, 1:?Response}
     */
    protected function gate(Request $req, Response $res): array
    {
        $path = $req->getUri()->getPath();
        $m = $this->identity->member();
        if ($m === null) return [null, $this->to($res, '/account/login?next=' . rawurlencode($path))];
        if (!$m['verified']) {
            return [null, $this->page($res->withStatus(403), 'love-exchange/stations/index.twig', [
                'page_title' => 'Love Stations — Love Exchange', 'state' => 'unverified', 'stations' => [], 'waiting' => []])];
        }
        if (Roles::held($m['email']) === []) {
            return [null, $this->page($res->withStatus(403), 'love-exchange/stations/index.twig', [
                'page_title' => 'Love Stations — Love Exchange', 'state' => 'no_role', 'stations' => [], 'waiting' => []])];
        }
        if (Stations::privileged($m['email']) && !$this->identity->strong()) {
            return [null, $this->to($res, $this->identity->stepUp($req->getMethod() === 'GET' ? $path : '/stations'))];
        }
        return [$m, null];
    }

    protected function missing(Response $res): Response
    {
        return $this->page($res->withStatus(404), 'love-exchange/stations/index.twig', [
            'page_title' => 'Love Stations — Love Exchange', 'state' => 'missing', 'stations' => [], 'waiting' => []]);
    }

    /** @param array<string,mixed> $data */
    protected function page(Response $res, string $tpl, array $data): Response
    {
        return $this->view->render($res, $tpl, $data + ['gates_page' => 'love-exchange'])
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    protected function to(Response $res, string $url): Response
    {
        return $res->withHeader('Location', $url)->withStatus(303);
    }

    protected function take(string $key): mixed
    {
        $v = $_SESSION[$key] ?? null;
        unset($_SESSION[$key]);
        return $v;
    }
}
