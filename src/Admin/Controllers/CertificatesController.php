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
 * Admin → Certificates. Lists, downloads, (re)issues, emails and revokes
 * certificates. Shortlisted certificates are issued automatically at result
 * release (CycleAdvanceCommand / cycle save); this screen is for oversight,
 * downloads, signatories and the opt-in participation batch.
 *
 * Once judging has started, admins may issue and download certificates
 * early (e.g. to print for the ceremony). Emails and public verification
 * still wait for the results release.
 */
class CertificatesController
{
    /** Emails sent inside one admin request; the hourly cron drains the rest. */
    private const EMAIL_BATCH = 25;

    public function __construct(
        private readonly Twig                $view,
        private readonly AuditService        $audit,
        private readonly CertificateService  $certs,
        private readonly CertificateRenderer $renderer,
        private readonly SettingsService     $settings,
        private readonly ?UploadService      $uploads = null,
        private readonly ?OtpService         $mailer = null,
    ) {}

    public function index(Request $req, Response $res): Response
    {
        $p       = $req->getQueryParams();
        $cycleId = (int) ($p['cycle'] ?? 0);
        $tier    = (string) ($p['tier'] ?? '');
        $state   = (string) ($p['state'] ?? 'active');
        $q       = trim((string) ($p['q'] ?? ''));

        $cycles = DB::table('gates_award_cycles as c')
            ->join('gates_award_programmes as p', 'p.id', '=', 'c.programme_id')
            ->select(['c.id', 'c.year', 'c.status', 'p.title'])->orderByDesc('c.year')->orderBy('p.title')->get()
            ->map(fn ($r) => (array) $r)->all();
        if (!$cycleId && $cycles) {
            // Default to the most recent cycle whose results are out, else the newest.
            foreach ($cycles as $c) {
                if (in_array($c['status'], CertificateService::RELEASED_STATUSES, true)) { $cycleId = (int) $c['id']; break; }
            }
            $cycleId = $cycleId ?: (int) $cycles[0]['id'];
        }
        $cycle = null;
        foreach ($cycles as $c) if ((int) $c['id'] === $cycleId) $cycle = $c;

        $rows = DB::table('gates_certificates')->where('cycle_id', $cycleId);
        if (in_array($tier, CertificateService::TIERS, true)) $rows->where('tier', $tier);
        if ($state === 'active')  $rows->whereNull('revoked_at');
        if ($state === 'revoked') $rows->whereNotNull('revoked_at');
        if ($q !== '') $rows->where(function ($x) use ($q) {
            $x->where('recipient_name', 'like', "%$q%")->orWhere('code', 'like', "%$q%")->orWhere('recipient_email', 'like', "%$q%");
        });
        $list = $rows->orderByRaw("CASE tier WHEN 'winner' THEN 0 WHEN 'runner_up' THEN 1 WHEN 'shortlisted' THEN 2 ELSE 3 END")
            ->orderBy('category_title')->orderBy('recipient_name')->limit(500)->get()->map(fn ($r) => (array) $r)->all();

        $notShortlisted = 0;
        if ($cycleId) {
            $notShortlisted = (int) DB::table('gates_nominations')->where('cycle_id', $cycleId)
                ->whereIn('status', ['rejected', 'pending'])->count();
        }

        return $this->view->render($res, 'admin/certificates/index.twig', [
            'page_title'      => 'Certificates — Admin',
            'admin_page'      => 'certificates',
            'cycles'          => $cycles,
            'cycle'           => $cycle,
            'released'        => $cycle && in_array($cycle['status'], CertificateService::RELEASED_STATUSES, true),
            'downloads_allowed' => $cycleId && $this->certs->downloadsAllowed($cycleId),
            'summary'         => $cycleId ? $this->certs->summary($cycleId) : null,
            'rows'            => $list,
            'not_shortlisted' => $notShortlisted,
            'filters'         => ['cycle' => $cycleId, 'tier' => $tier, 'state' => $state, 'q' => $q],
            'tiers'           => CertificateService::TIERS,
            'signatories'     => CertificateRenderer::signatories(),
            'sig_form'        => $this->signatoryForm(),
            'mail_ready'      => (bool) $this->mailer?->smtpConfigured(),
        ]);
    }

    /** Issue / refresh shortlisted certificates for a released cycle, optionally + participation. */
    public function issue(Request $req, Response $res, array $args): Response
    {
        $cycleId = (int) $args['cycleId'];
        $b = (array) $req->getParsedBody();
        if ($this->certs->cycleStatus($cycleId) === null) throw new HttpNotFoundException($req);
        if (!$this->certs->downloadsAllowed($cycleId)) {
            $_SESSION['flash_error'] = 'Certificates become available once judging has started for this cycle.';
            return $this->back($res, $cycleId);
        }
        $participation = ($b['scope'] ?? '') === 'participation';
        $actor = 'admin:' . (int) ($_SESSION['admin_id'] ?? 0);

        if ($participation) {
            $n = $this->certs->issueParticipation($cycleId, $actor);
            $this->audit->record((int) $_SESSION['admin_id'], 'certificate.issue_participation', 'cycle', $cycleId, ['issued' => $n]);
            $msg = "$n participation certificate(s) issued.";
        } else {
            $r = $this->certs->issueForCycle($cycleId, $actor);
            $this->audit->record((int) $_SESSION['admin_id'], 'certificate.issue', 'cycle', $cycleId, $r);
            $msg = "{$r['issued']} issued, {$r['reissued']} re-issued, {$r['unchanged']} already up to date"
                 . ($r['revoked'] ? ", {$r['revoked']} withdrawn" : '') . '.';
        }
        if ($this->certs->isReleased($cycleId)) {
            $msg .= $this->emailNote($this->certs->sendPending($this->mailer, self::EMAIL_BATCH));
        } else {
            $msg .= ' Results are not released yet, so nothing has been emailed: recipients get their certificates when results go out.';
        }
        $_SESSION['flash_ok'] = $msg;
        return $this->back($res, $cycleId);
    }

    public function sendPending(Request $req, Response $res, array $args): Response
    {
        $cycleId = (int) $args['cycleId'];
        $sent = $this->certs->sendPending($this->mailer, self::EMAIL_BATCH);
        $this->audit->record((int) $_SESSION['admin_id'], 'certificate.send_pending', 'cycle', $cycleId, $sent);
        $_SESSION['flash_ok'] = 'Email batch processed.' . $this->emailNote($sent);
        return $this->back($res, $cycleId);
    }

    /** Admin download — works for any certificate, revoked ones carry a REVOKED flag. */
    public function pdf(Request $req, Response $res, array $args): Response
    {
        $c = $this->certs->find((int) $args['id']);
        if (!$c) throw new HttpNotFoundException($req);
        $inline = ($req->getQueryParams()['inline'] ?? '') === '1';
        return $this->sendPdf($res, $this->renderer->pdf($c), CertificateRenderer::fileName($c), $inline);
    }

    /**
     * Download a nominee's certificate (from the Nominees screen). Issues it
     * on the spot if judging has started and it does not exist yet, or
     * refreshes it if the nominee's result changed.
     */
    public function nomineePdf(Request $req, Response $res, array $args): Response
    {
        $id = (int) $args['id'];
        $this->certs->syncNominee($id, 'admin:' . (int) ($_SESSION['admin_id'] ?? 0), true);
        $c = $this->certs->activeForNominee($id);
        if (!$c) {
            $_SESSION['flash_error'] = 'No certificate for this nominee: they must be shortlisted (approved, runner-up or winner) and judging must have started for their cycle.';
            return $res->withHeader('Location', '/admin/nominees')->withStatus(302);
        }
        return $this->sendPdf($res, $this->renderer->pdf($c), CertificateRenderer::fileName($c), false);
    }

    /** Design preview with sample data (never stored, flagged SAMPLE). */
    public function preview(Request $req, Response $res): Response
    {
        $tier = (string) ($req->getQueryParams()['tier'] ?? 'shortlisted');
        $c = CertificateRenderer::sample($tier);
        return $this->sendPdf($res, $this->renderer->pdf($c), 'sample-' . $c->tier . '.pdf', true);
    }

    /** ZIP of every active certificate in a cycle (optionally one tier). */
    public function zip(Request $req, Response $res, array $args): Response
    {
        $cycleId = (int) $args['cycleId'];
        $tier = (string) ($req->getQueryParams()['tier'] ?? '');
        $q = DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNull('revoked_at');
        if (in_array($tier, CertificateService::TIERS, true)) $q->where('tier', $tier);
        $certs = $q->orderBy('tier')->orderBy('recipient_name')->get();
        if ($certs->isEmpty()) {
            $_SESSION['flash_error'] = 'No active certificates to download.';
            return $this->back($res, $cycleId);
        }
        @set_time_limit(300);
        $path = $this->renderer->zip($certs);
        $this->audit->record((int) $_SESSION['admin_id'], 'certificate.zip', 'cycle', $cycleId, ['count' => $certs->count(), 'tier' => $tier ?: 'all']);
        $year = DB::table('gates_award_cycles')->where('id', $cycleId)->value('year');
        $body = new Stream(fopen($path, 'rb'));
        register_shutdown_function(static fn () => @unlink($path));
        return $res->withBody($body)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Length', (string) filesize($path))
            ->withHeader('Content-Disposition', 'attachment; filename="africa-gates-certificates-' . $year . '-cycle' . $cycleId . ($tier ? "-$tier" : '') . '.zip"');
    }

    /** Per-certificate actions: resend | revoke | restore | email. */
    public function action(Request $req, Response $res, array $args): Response
    {
        $id = (int) $args['id'];
        $c = $this->certs->find($id);
        if (!$c) throw new HttpNotFoundException($req);
        $b = (array) $req->getParsedBody();
        $admin = (int) $_SESSION['admin_id'];

        switch ($args['action']) {
            case 'resend':
                if ($c->revoked_at) { $_SESSION['flash_error'] = 'Restore the certificate before emailing it.'; break; }
                $this->certs->requeue($id);
                $sent = $this->certs->sendPending($this->mailer, self::EMAIL_BATCH);
                $this->audit->record($admin, 'certificate.resend', 'certificate', $id);
                $_SESSION['flash_ok'] = 'Certificate queued for email.' . $this->emailNote($sent);
                break;
            case 'revoke':
                $reason = trim((string) ($b['reason'] ?? '')) ?: 'Revoked by admin';
                $this->certs->revoke($id, $reason);
                $this->audit->record($admin, 'certificate.revoke', 'certificate', $id, ['reason' => $reason]);
                $_SESSION['flash_ok'] = 'Certificate ' . $c->code . ' revoked. Its verification page now says so.';
                break;
            case 'restore':
                if ($this->certs->restore($id)) {
                    $this->audit->record($admin, 'certificate.restore', 'certificate', $id);
                    $_SESSION['flash_ok'] = 'Certificate restored.';
                } else {
                    $_SESSION['flash_error'] = 'Cannot restore: the recipient already holds another active certificate for this cycle.';
                }
                break;
            case 'email':
                if ($this->certs->setEmail($id, (string) ($b['email'] ?? ''))) {
                    $this->audit->record($admin, 'certificate.set_email', 'certificate', $id);
                    $sent = $c->revoked_at ? null : $this->certs->sendPending($this->mailer, self::EMAIL_BATCH);
                    $_SESSION['flash_ok'] = 'Email address updated.' . ($sent ? $this->emailNote($sent) : '');
                } else {
                    $_SESSION['flash_error'] = 'That is not a valid email address.';
                }
                break;
            default:
                throw new HttpNotFoundException($req);
        }
        return $this->back($res, (int) $c->cycle_id);
    }

    /**
     * Signatories printed on every certificate (superadmin): name, title and
     * an optional signature image. Without an image the name is drawn in a
     * script face ("Babatunde Adeola" → "B. Adeola").
     */
    public function saveSignatories(Request $req, Response $res): Response
    {
        $b = (array) $req->getParsedBody();
        $files = $req->getUploadedFiles();
        $admin = (int) $_SESSION['admin_id'];
        $errors = [];
        foreach ([1, 2] as $n) {
            foreach (['name', 'title'] as $f) {
                $k = "certificate_sig{$n}_{$f}";
                $this->settings->set($k, mb_substr(trim((string) ($b[$k] ?? '')), 0, 80), $admin);
            }
            if (!empty($b["certificate_sig{$n}_image_remove"])) {
                $this->settings->set("certificate_sig{$n}_image", '', $admin);
            }
            $file = $files["certificate_sig{$n}_image"] ?? null;
            if ($file && $file->getError() !== UPLOAD_ERR_NO_FILE) {
                try {
                    if (!$this->uploads) throw new \RuntimeException('Uploads are not available.');
                    if (!in_array((string) $file->getClientMediaType(), ['image/png', 'image/jpeg'], true)) {
                        throw new \RuntimeException('use a PNG (ideally with a transparent background) or JPG');
                    }
                    $up = $this->uploads->uploadImage($file, 'signatures', 900, 90, $admin, 'certificate_signatory', $n);
                    $this->settings->set("certificate_sig{$n}_image", $up['path'], $admin);
                } catch (\Throwable $e) {
                    $errors[] = "Signature {$n}: " . $e->getMessage();
                }
            }
        }
        $this->audit->record($admin, 'certificate.signatories', 'settings', null);
        if ($errors) $_SESSION['flash_error'] = implode(' ', $errors);
        $_SESSION['flash_ok'] = 'Signatories saved. They apply to every certificate downloaded from now on.';
        $cycle = (int) ($b['cycle'] ?? 0);
        return $res->withHeader('Location', '/admin/certificates' . ($cycle ? "?cycle=$cycle" : ''))->withStatus(302);
    }

    /* ── helpers ─────────────────────────────────────────── */

    /** Current stored values for the signatories form (defaults shown as placeholders). */
    private function signatoryForm(): array
    {
        $out = [];
        foreach (CertificateRenderer::DEFAULT_SIGNATORIES as $n => $def) {
            $row = ['n' => $n, 'default_name' => $def['name'], 'default_title' => $def['title']];
            foreach (['name', 'title', 'image'] as $f) {
                $row[$f] = (string) ($this->settings->get("certificate_sig{$n}_{$f}") ?? '');
            }
            $row['script'] = CertificateRenderer::scriptName($row['name'] !== '' ? $row['name'] : $def['name']);
            $out[] = $row;
        }
        return $out;
    }

    private function sendPdf(Response $res, string $bytes, string $name, bool $inline): Response
    {
        $res->getBody()->write($bytes);
        return $res->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Length', (string) strlen($bytes))
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Disposition', ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
    }

    private function back(Response $res, int $cycleId): Response
    {
        return $res->withHeader('Location', '/admin/certificates?cycle=' . $cycleId)->withStatus(302);
    }

    private function emailNote(array $sent): string
    {
        if (!$this->mailer) return '';
        $parts = [];
        if ($sent['sent'])      $parts[] = "{$sent['sent']} emailed";
        if ($sent['failed'])    $parts[] = "{$sent['failed']} failed";
        if ($sent['remaining']) $parts[] = "{$sent['remaining']} still queued (sent hourly by the cron, or press “Send pending emails”)";
        return $parts ? ' ' . ucfirst(implode(', ', $parts)) . '.' : '';
    }
}
