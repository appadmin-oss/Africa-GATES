<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Admin\Services\SettingsService;
use AfricaGates\Admin\Services\UploadService;
use AfricaGates\Services\CertificateRenderer;
use AfricaGates\Services\CertificateService;
use AfricaGates\Services\OtpService;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Stream;
use Slim\Views\Twig;

/**
 * `/admin/certificates` — print, check, correct and revoke. The rules are
 * {@see CertificateService}'s; this screen decides nothing about who is owed what.
 *
 * Unmapped in `Permissions::PATH_SECTIONS`, so the guard fails it closed to superadmin, as it
 * does Result release and Recognitions beside it: before a release this page names the
 * winners. Opening it to another role is the owner's decision.
 */
final class CertificatesController
{
    private const PER = 50;
    /** Sent inside the request; the 15-minute maintenance run sends the rest. */
    private const BATCH = 10;

    public function __construct(
        private readonly Twig $view,
        private readonly AuditService $audit,
        private readonly CertificateService $certs,
        private readonly CertificateRenderer $renderer,
        private readonly SettingsService $settings,
        private readonly UploadService $uploads,
        private readonly OtpService $mailer,
    ) {}

    public function index(Request $req, Response $res): Response
    {
        $p = $req->getQueryParams();
        $cycles = DB::table('gates_award_cycles as c')->join('gates_award_programmes as p', 'p.id', '=', 'c.programme_id')
            ->where('p.is_active', 1)->orderByDesc('c.year')->orderBy('p.title')->get(['c.id', 'c.year', 'c.edition_label', 'c.status', 'p.title'])
            ->map(static fn ($r) => (array) $r)->all();
        $ids = array_map(static fn ($c) => (int) $c['id'], $cycles);
        $cycleId = (int) ($p['cycle'] ?? 0);
        if (!in_array($cycleId, $ids, true)) {
            $cycleId = 0;
            foreach ($cycles as $c) if ($this->certs->canIssue((int) $c['id'])) { $cycleId = (int) $c['id']; break; }
            $cycleId = $cycleId ?: ($ids[0] ?? 0);
        }
        $f = ['cycle' => $cycleId, 'tier' => (string) ($p['tier'] ?? ''), 'state' => (string) ($p['state'] ?? 'active'), 'q' => trim((string) ($p['q'] ?? ''))];
        if (!in_array($f['state'], ['active', 'revoked', 'all'], true)) $f['state'] = 'active';
        $page = max(1, (int) ($p['page'] ?? 1));
        [$rows, $total] = $this->certs->search($cycleId, $f['tier'], $f['state'], $f['q'], $page, self::PER);

        return $this->view->render($res, 'admin/certificates/index.twig', [
            'page_title'   => 'Certificates — Admin',
            'admin_page'   => 'certificates',
            'ready'        => CertificateService::ready(),
            'cycles'       => $cycles,
            'stage'        => $this->certs->stage($cycleId),
            'summary'      => $this->certs->summary($cycleId),
            'participants' => count($this->certs->participants($cycleId)),
            'rows'         => $rows,
            'total'        => $total,
            'page_no'      => $page,
            'pages'        => max(1, (int) ceil($total / self::PER)),
            'filters'      => $f,
            'qs'           => http_build_query(array_filter($f)),
            'tiers'        => array_map(static fn ($t) => CertificateRenderer::tierMeta($t)['label'], array_combine(CertificateService::TIERS, CertificateService::TIERS)),
            'sigs'         => array_map(static fn (int $n) => ['n' => $n] + CertificateRenderer::signatory($n)
                + ['hint' => CertificateRenderer::DEFAULT_SIGNATORIES[$n]], [1, 2]),
            'mail_ready'   => $this->mailer->canSend(),
        ]);
    }

    public function issue(Request $req, Response $res, array $args): Response
    {
        $cycleId = (int) $args['id'];
        $stage = $this->certs->stage($cycleId);
        if (!in_array($stage, ['early', 'released'], true)) {
            $_SESSION['flash_error'] = $stage === 'unsealed'
                ? 'This edition was never announced, so there is no final standing to print from. Release it on Result release first.'
                : 'Certificates can be issued once this edition is with the judges.';
            return $this->back($res, $cycleId);
        }
        $who = 'admin:' . $this->admin();
        if ((((array) $req->getParsedBody())['scope'] ?? '') === 'participation') {
            $n = $this->certs->issueParticipation($cycleId, $who);
            $this->audit->record($this->admin(), 'certificate.issue_participation', 'cycle', $cycleId, ['issued' => $n]);
            $msg = $n . ' participation certificate' . ($n === 1 ? '' : 's') . ' issued.';
        } else {
            $r = $this->certs->syncCycle($cycleId, $who);
            $this->audit->record($this->admin(), 'certificate.issue', 'cycle', $cycleId, $r);
            $parts = [$r['issued'] . ' issued'];
            foreach (['reissued' => 'replaced', 'unchanged' => 'already right', 'revoked' => 'withdrawn', 'held' => 'left revoked, because an administrator revoked them'] as $k => $w) {
                if ($r[$k]) $parts[] = $r[$k] . ' ' . $w;
            }
            $msg = ucfirst(implode(', ', $parts)) . '.';
        }
        $_SESSION['flash_ok'] = $msg . ($stage === 'released' ? $this->mailed($this->certs->sendPending($this->mailer, self::BATCH))
            : ' Nothing was emailed: that waits for the release.');
        return $this->back($res, $cycleId);
    }

    /** From a nominee's More menu: issue or refresh just theirs, and show it. */
    public function nominee(Request $req, Response $res, array $args): Response
    {
        $id = (int) $args['id'];
        $c  = $this->certs->forNominee($id, 'admin:' . $this->admin());
        if (!$c) {
            $_SESSION['flash_error'] = 'No certificate for this nominee yet. They need a placing or a published shortlist, and the edition must be with the judges or released.';
            return $res->withHeader('Location', '/admin/nominees')->withStatus(302);
        }
        $this->audit->record($this->admin(), 'certificate.issue_one', 'nominee', $id, ['code' => $c->code]);
        return $res->withHeader('Location', '/admin/certificates?cycle=' . (int) $c->cycle_id . '&q=' . $c->code)->withStatus(302);
    }

    public function pdf(Request $req, Response $res, array $args): Response
    {
        $c = $this->certs->find((int) $args['id']);
        if (!$c) throw new HttpNotFoundException($req);
        return $this->file($res, $this->renderer->pdf($c), CertificateRenderer::fileName($c), isset($req->getQueryParams()['view']));
    }

    public function sample(Request $req, Response $res, array $args): Response
    {
        return $this->file($res, $this->renderer->pdf(CertificateRenderer::sample((string) $args['tier'])), 'sample-' . $args['tier'] . '.pdf', true);
    }

    public function zip(Request $req, Response $res, array $args): Response
    {
        $cycleId = (int) $args['id'];
        $tier  = (string) ($req->getQueryParams()['tier'] ?? '');
        $certs = $this->certs->standing($cycleId, $tier);
        if ($certs === []) {
            $_SESSION['flash_error'] = 'There are no certificates to download yet.';
            return $this->back($res, $cycleId);
        }
        @set_time_limit(300);
        $path = $this->renderer->zip($certs);
        $size = (int) filesize($path);
        $this->audit->record($this->admin(), 'certificate.zip', 'cycle', $cycleId, ['count' => count($certs), 'tier' => $tier ?: 'all']);
        $h = fopen($path, 'rb');
        // Unlinked while open: the bytes stay readable and nothing is left behind on the disk.
        @unlink($path);
        return $res->withBody(new Stream($h))->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Length', (string) $size)->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Disposition', 'attachment; filename="africa-gates-certificates-' . $cycleId . '.zip"');
    }

    /** resend · revoke · restore · email, on one certificate. */
    public function act(Request $req, Response $res, array $args): Response
    {
        $c = $this->certs->find((int) $args['id']);
        if (!$c) throw new HttpNotFoundException($req);
        $id = (int) $c->id;
        $b  = (array) $req->getParsedBody();
        switch ($args['action']) {
            case 'resend':
                if ($c->revoked_at) { $_SESSION['flash_error'] = 'A revoked certificate is not emailed. Restore it first.'; break; }
                $this->certs->requeue($id);
                $_SESSION['flash_ok'] = trim($this->mailed($this->certs->sendPending($this->mailer, 1, '', $id))) ?: 'Queued. It goes when the result is released.';
                break;
            case 'email':
                if (!$this->certs->setEmail($id, (string) ($b['email'] ?? ''))) { $_SESSION['flash_error'] = 'That is not an email address.'; break; }
                $_SESSION['flash_ok'] = 'Address saved.' . ($c->revoked_at ? '' : $this->mailed($this->certs->sendPending($this->mailer, 1, '', $id)));
                break;
            case 'revoke':
                $why = trim((string) ($b['_reason'] ?? ''));
                if ($why === '') { $_SESSION['flash_error'] = 'Say why it is being revoked.'; break; }
                $this->certs->revoke($id, $why);
                $_SESSION['flash_ok'] = $c->code . ' revoked. Its public page now says it no longer stands.';
                break;
            default:
                if (!$this->certs->restore($id)) {
                    $_SESSION['flash_error'] = 'Not restored. Only a certificate an administrator revoked can be restored, and only while the person holds no other.';
                    return $this->back($res, (int) $c->cycle_id);
                }
                $_SESSION['flash_ok'] = $c->code . ' restored.';
        }
        // No address on the audit row: the certificate holds it.
        if (empty($_SESSION['flash_error'])) $this->audit->record($this->admin(), 'certificate.' . $args['action'], 'certificate', $id, ['code' => $c->code]);
        return $this->back($res, (int) $c->cycle_id);
    }

    public function signatories(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $files = $req->getUploadedFiles();
        $wrong = [];
        foreach ([1, 2] as $n) {
            foreach (['name', 'title'] as $f) $this->settings->set("certificate_sig{$n}_{$f}", mb_substr(trim((string) ($b["sig{$n}_{$f}"] ?? '')), 0, 80), $this->admin());
            if (!empty($b["sig{$n}_remove"])) $this->settings->set("certificate_sig{$n}_image", '', $this->admin());
            $file = $files["sig{$n}_image"] ?? null;
            if ($file && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                try {
                    $up = $this->uploads->uploadImage($file, 'signatures', 900, 90, $this->admin() ?: null, 'certificate_signatory', $n);
                    // On a cloud disk there is no file here for the PDF to draw.
                    if (!str_starts_with((string) $up['path'], '/uploads/')) throw new \RuntimeException('it was stored off this server, where certificates cannot read it.');
                    $this->settings->set("certificate_sig{$n}_image", (string) $up['path'], $this->admin());
                } catch (\Throwable $e) {
                    $wrong[] = 'Signature ' . $n . ' was not saved: ' . $e->getMessage();
                }
            }
        }
        $this->audit->record($this->admin(), 'certificate.signatories', 'settings', null);
        if ($wrong) $_SESSION['flash_error'] = implode(' ', $wrong);
        else $_SESSION['flash_ok'] = 'Signatories saved. Every certificate downloaded from now on carries them.';
        return $this->back($res, (int) ($b['cycle'] ?? 0));
    }

    private function admin(): int
    {
        return (int) ($_SESSION['admin_id'] ?? 0);
    }

    private function back(Response $res, int $cycleId): Response
    {
        return $res->withHeader('Location', '/admin/certificates' . ($cycleId ? '?cycle=' . $cycleId : ''))->withStatus(302);
    }

    private function file(Response $res, string $bytes, string $name, bool $inline): Response
    {
        $res->getBody()->write($bytes);
        return $res->withHeader('Content-Type', 'application/pdf')->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
    }

    /** @param array{sent:int, failed:int, remaining:int} $r */
    private function mailed(array $r): string
    {
        $out = [];
        if ($r['sent'])      $out[] = $r['sent'] . ' emailed';
        if ($r['failed'])    $out[] = $r['failed'] . ' could not be sent (see the Email column)';
        if ($r['remaining']) $out[] = $r['remaining'] . ($this->mailer->canSend() ? ' still to go, sent automatically every 15 minutes' : ' waiting, because email is not set up');
        return $out ? ' ' . ucfirst(implode(', ', $out)) . '.' : '';
    }
}
