<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * Certificates of nomination / award / participation.
 *
 * Who gets what (one ACTIVE certificate per recipient per cycle):
 *   nominee status winner     → tier 'winner'        (Certificate of Award)
 *   nominee status runner_up  → tier 'runner_up'     (Certificate of Distinction)
 *   nominee status approved   → tier 'shortlisted'   (Certificate of Nomination)
 *   nomination not shortlisted→ tier 'participation' (Certificate of Participation)
 *                                — opt-in only, never automatic.
 *
 * Shortlisted certificates are issued automatically when a cycle enters
 * 'results' (cron or admin), and re-issued if an admin later changes a
 * nominee's result.
 *
 * Early access: once judging has started (cycle status 'judging' or later, or
 * any judge score recorded) admins may issue and download certificates ahead
 * of the ceremony. Until results are released nothing leaves the building:
 * emails stay queued and the public verification page reveals no details. A superseded or withdrawn certificate is never deleted:
 * it is marked revoked so its printed code still verifies honestly.
 *
 * Emails are tracked on the certificate row itself (email_status) and sent in
 * small batches by sendPending(), so a large cycle never blocks a request.
 */
class CertificateService
{
    public const TIERS = ['winner', 'runner_up', 'shortlisted', 'participation'];

    /** Nominee status → certificate tier. 'pending' nominees are not shortlisted. */
    public const STATUS_TO_TIER = [
        'winner'    => 'winner',
        'runner_up' => 'runner_up',
        'approved'  => 'shortlisted',
    ];

    /** Cycle statuses in which results are public and certificates may exist. */
    public const RELEASED_STATUSES = ['results', 'archived'];

    /** Cycle statuses from which admins may issue/download certificates early. */
    public const JUDGING_STARTED_STATUSES = ['judging', 'results', 'archived'];

    /** Unambiguous alphabet (no 0/O, 1/I/L) for codes people may type. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const MAX_EMAIL_ATTEMPTS = 3;

    /* ══════════════════════════════════════════════════════════
       GATES
    ══════════════════════════════════════════════════════════ */

    public function cycleStatus(int $cycleId): ?string
    {
        $s = DB::table('gates_award_cycles')->where('id', $cycleId)->value('status');
        return $s === null ? null : (string) $s;
    }

    /** Results are public: certificates may be emailed and verified. */
    public function isReleased(int $cycleId): bool
    {
        return in_array($this->cycleStatus($cycleId), self::RELEASED_STATUSES, true);
    }

    /** Judging has started: the cycle reached 'judging', or a judge has scored. */
    public function judgingStarted(int $cycleId): bool
    {
        if (in_array($this->cycleStatus($cycleId), self::JUDGING_STARTED_STATUSES, true)) return true;
        return DB::table('gates_judge_criteria_scores as s')
            ->join('gates_award_categories as c', 'c.id', '=', 's.category_id')
            ->where('c.cycle_id', $cycleId)->exists();
    }

    /** Admins may issue and download certificates (emails still wait for release). */
    public function downloadsAllowed(int $cycleId): bool
    {
        return $this->judgingStarted($cycleId);
    }

    /* ══════════════════════════════════════════════════════════
       ISSUANCE
    ══════════════════════════════════════════════════════════ */

    /**
     * Issue (or refresh) certificates for every shortlisted nominee of a cycle.
     * Idempotent: an unchanged nominee keeps its existing certificate.
     *
     * @return array{issued:int, reissued:int, unchanged:int, revoked:int, participation:int}
     */
    public function issueForCycle(int $cycleId, string $actor = 'system', bool $includeParticipation = false): array
    {
        $out = ['issued' => 0, 'reissued' => 0, 'unchanged' => 0, 'revoked' => 0, 'participation' => 0];
        if (!$this->downloadsAllowed($cycleId)) return $out;
        $nomineeIds = DB::table('gates_nominees as n')
            ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->where('c.cycle_id', $cycleId)
            ->orderBy('n.id')
            ->pluck('n.id');

        foreach ($nomineeIds as $nid) {
            $r = $this->syncNominee((int) $nid, $actor, true);
            if (isset($out[$r])) $out[$r]++;
        }

        if ($includeParticipation) {
            $out['participation'] = $this->issueParticipation($cycleId, $actor);
        }
        return $out;
    }

    /**
     * Bring one nominee's certificate in line with their current status.
     * Returns 'issued' | 'reissued' | 'unchanged' | 'revoked' | 'skipped'.
     *
     * @param bool $force false (used after an admin edits a nominee): before
     *        release, only refresh a certificate that already exists, so it
     *        never shows a stale result. true (bulk issue / admin download):
     *        issue whenever judging has started.
     */
    public function syncNominee(int $nomineeId, string $actor = 'system', bool $force = false): string
    {
        $n = DB::table('gates_nominees as n')
            ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
            ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
            ->leftJoin('gates_profiles as pr', 'pr.id', '=', 'n.profile_id')
            ->where('n.id', $nomineeId)
            ->select([
                'n.id', 'n.name', 'n.status', 'c.title as category', 'cy.id as cycle_id', 'cy.year',
                'cy.edition_label', 'cy.status as cycle_status', 'p.title as programme', 'pr.email as profile_email',
            ])
            ->first();
        if (!$n) return 'skipped';
        $active   = $this->activeForNominee($nomineeId);
        $released = in_array($n->cycle_status, self::RELEASED_STATUSES, true);
        if (!$released) {
            if (!$force && !$active) return 'skipped';
            if ($force && !$this->downloadsAllowed((int) $n->cycle_id)) return 'skipped';
        }

        $tier   = self::STATUS_TO_TIER[$n->status] ?? null;

        if ($tier === null) {
            // No longer shortlisted (e.g. moved back to pending) → withdraw.
            if ($active) {
                $this->revoke((int) $active->id, 'Nominee no longer shortlisted');
                return 'revoked';
            }
            return 'skipped';
        }

        if ($active && $active->tier === $tier) return 'unchanged';

        $reissue = false;
        if ($active) {
            $this->revoke((int) $active->id, 'Superseded: result changed to ' . $tier);
            $reissue = true;
        }

        $email = $this->emailForNominee($n);
        $this->insert([
            'cycle_id'        => (int) $n->cycle_id,
            'nominee_id'      => (int) $n->id,
            'nomination_id'   => null,
            'tier'            => $tier,
            'recipient_name'  => (string) $n->name,
            'recipient_email' => $email,
            'category_title'  => $n->category,
            'programme_title' => (string) $n->programme,
            'cycle_year'      => (int) $n->year,
            'edition_label'   => $n->edition_label ?: null,
            'issued_by'       => $actor,
        ]);
        return $reissue ? 'reissued' : 'issued';
    }

    /**
     * Opt-in: Certificates of Participation for people nominated in this cycle
     * who were NOT shortlisted. De-duplicated by name (many people may nominate
     * the same person); anyone already holding a shortlist certificate in the
     * cycle, or already holding a participation certificate, is skipped.
     */
    public function issueParticipation(int $cycleId, string $actor = 'system'): int
    {
        $cycle = DB::table('gates_award_cycles as cy')
            ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
            ->where('cy.id', $cycleId)
            ->select(['cy.id', 'cy.year', 'cy.edition_label', 'p.title as programme'])
            ->first();
        if (!$cycle || !$this->downloadsAllowed($cycleId)) return 0;

        $norm = static fn (?string $s): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $s)));

        // Names already shortlisted in this cycle (any nominee row, even pending,
        // is excluded: a pending nominee is still under consideration).
        $taken = [];
        $shortlisted = DB::table('gates_nominees as n')
            ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->where('c.cycle_id', $cycleId)->pluck('n.name');
        foreach ($shortlisted as $name) $taken[$norm($name)] = true;
        $existing = DB::table('gates_certificates')->where('cycle_id', $cycleId)
            ->where('tier', 'participation')->whereNull('revoked_at')->pluck('recipient_name');
        foreach ($existing as $name) $taken[$norm($name)] = true;

        $noms = DB::table('gates_nominations')
            ->where('cycle_id', $cycleId)
            ->whereIn('status', ['rejected', 'pending'])
            ->orderByRaw('CASE WHEN nominee_email IS NULL OR nominee_email = \'\' THEN 1 ELSE 0 END')
            ->orderBy('id')
            ->get(['id', 'nominee_name', 'nominee_email']);

        $count = 0;
        foreach ($noms as $nom) {
            $key = $norm($nom->nominee_name);
            if ($key === '' || isset($taken[$key])) continue;
            $taken[$key] = true;
            $email = strtolower(trim((string) $nom->nominee_email));
            $this->insert([
                'cycle_id'        => (int) $cycle->id,
                'nominee_id'      => null,
                'nomination_id'   => (int) $nom->id,
                'tier'            => 'participation',
                'recipient_name'  => trim((string) $nom->nominee_name),
                'recipient_email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
                'category_title'  => null,
                'programme_title' => (string) $cycle->programme,
                'cycle_year'      => (int) $cycle->year,
                'edition_label'   => $cycle->edition_label ?: null,
                'issued_by'       => $actor,
            ]);
            $count++;
        }
        return $count;
    }

    /** Withdraw every active certificate tied to a nominee (e.g. nominee deleted). */
    public function revokeForNominee(int $nomineeId, string $reason): int
    {
        return DB::table('gates_certificates')->where('nominee_id', $nomineeId)->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now()->toDateTimeString(), 'revoked_reason' => mb_substr($reason, 0, 200)]);
    }

    public function revoke(int $id, string $reason): void
    {
        DB::table('gates_certificates')->where('id', $id)->whereNull('revoked_at')->update([
            'revoked_at'     => Carbon::now()->toDateTimeString(),
            'revoked_reason' => mb_substr($reason, 0, 200),
        ]);
    }

    /**
     * Undo a revocation — refused when the recipient already holds another
     * active certificate in the cycle (that would make two valid ones).
     */
    public function restore(int $id): bool
    {
        $c = $this->find($id);
        if (!$c || $c->revoked_at === null) return false;
        $q = DB::table('gates_certificates')->where('cycle_id', $c->cycle_id)->whereNull('revoked_at')->where('id', '!=', $id);
        $clash = $c->nominee_id
            ? (clone $q)->where('nominee_id', $c->nominee_id)->exists()
            : (clone $q)->where('tier', 'participation')
                ->whereRaw('LOWER(recipient_name) = ?', [mb_strtolower((string) $c->recipient_name)])->exists();
        if ($clash) return false;
        DB::table('gates_certificates')->where('id', $id)->update(['revoked_at' => null, 'revoked_reason' => null]);
        return true;
    }

    /** Set or correct the address a certificate is emailed to, and queue it. */
    public function setEmail(int $id, ?string $email): bool
    {
        $email = strtolower(trim((string) $email));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        DB::table('gates_certificates')->where('id', $id)->update([
            'recipient_email' => $email ?: null,
            'email_status'    => $email ? 'pending' : 'no_email',
            'email_attempts'  => 0,
            'last_error'      => null,
        ]);
        return true;
    }

    /** Queue a certificate to be emailed again. */
    public function requeue(int $id): void
    {
        $c = $this->find($id);
        if (!$c) return;
        DB::table('gates_certificates')->where('id', $id)->update([
            'email_status'   => $c->recipient_email ? 'pending' : 'no_email',
            'email_attempts' => 0,
            'last_error'     => null,
        ]);
    }

    /* ══════════════════════════════════════════════════════════
       LOOKUP
    ══════════════════════════════════════════════════════════ */

    public function find(int $id): ?object
    {
        return DB::table('gates_certificates')->where('id', $id)->first() ?: null;
    }

    public function findByCode(string $code): ?object
    {
        $code = self::normaliseCode($code);
        if ($code === '') return null;
        return DB::table('gates_certificates')->where('code', $code)->first() ?: null;
    }

    public function activeForNominee(int $nomineeId): ?object
    {
        return DB::table('gates_certificates')->where('nominee_id', $nomineeId)->whereNull('revoked_at')
            ->orderByDesc('id')->first() ?: null;
    }

    public function recordDownload(int $id): void
    {
        DB::table('gates_certificates')->where('id', $id)->increment('download_count');
    }

    /** Uppercase, strip spaces, accept codes typed without the dashes. */
    public static function normaliseCode(string $code): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        if (!preg_match('/^AG(\d{4})([A-Z0-9]{4})([A-Z0-9]{4})$/', $c, $m)) return '';
        return "AG-{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** Counts for the admin summary card. */
    public function summary(int $cycleId): array
    {
        $rows = DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNull('revoked_at')
            ->get(['tier', 'email_status']);
        $s = ['total' => 0, 'tiers' => array_fill_keys(self::TIERS, 0),
              'email' => ['pending' => 0, 'sent' => 0, 'failed' => 0, 'no_email' => 0]];
        foreach ($rows as $r) {
            $s['total']++;
            $s['tiers'][$r->tier] = ($s['tiers'][$r->tier] ?? 0) + 1;
            $s['email'][$r->email_status] = ($s['email'][$r->email_status] ?? 0) + 1;
        }
        $s['revoked'] = (int) DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNotNull('revoked_at')->count();
        return $s;
    }

    /* ══════════════════════════════════════════════════════════
       EMAIL
    ══════════════════════════════════════════════════════════ */

    /**
     * Email up to $limit pending certificates. Each certificate is attempted
     * at most MAX_EMAIL_ATTEMPTS times before it is marked failed (admin can
     * fix the address and resend).
     *
     * @return array{sent:int, failed:int, remaining:int}
     */
    public function sendPending(?OtpService $mailer, int $limit = 50, string $baseUrl = ''): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'remaining' => 0];
        // No mailer, or SMTP not configured: OtpService would only write to the
        // dev log and report success — keep everything pending instead of
        // falsely marking certificates as emailed.
        if (!$mailer || !$mailer->smtpConfigured()) {
            $out['remaining'] = $this->pendingCount();
            return $out;
        }
        $baseUrl = rtrim($baseUrl !== '' ? $baseUrl : self::baseUrl(), '/');

        $rows = $this->pendingQuery()->orderBy('gates_certificates.id')->limit(max(1, $limit))
            ->get(['gates_certificates.*']);
        foreach ($rows as $c) {
            if (!$c->recipient_email || !filter_var($c->recipient_email, FILTER_VALIDATE_EMAIL)) {
                DB::table('gates_certificates')->where('id', $c->id)->update(['email_status' => 'no_email']);
                continue;
            }
            [$subject, $html, $plain] = $this->emailContent($c, $baseUrl);
            $r = $mailer->sendBranded((string) $c->recipient_email, $subject, $html, $plain);
            $attempts = (int) $c->email_attempts + 1;
            if (!empty($r['success'])) {
                DB::table('gates_certificates')->where('id', $c->id)->update([
                    'email_status' => 'sent', 'email_attempts' => $attempts,
                    'emailed_at' => Carbon::now()->toDateTimeString(), 'last_error' => null,
                ]);
                $out['sent']++;
            } else {
                DB::table('gates_certificates')->where('id', $c->id)->update([
                    'email_status'   => $attempts >= self::MAX_EMAIL_ATTEMPTS ? 'failed' : 'pending',
                    'email_attempts' => $attempts,
                    'last_error'     => mb_substr((string) ($r['error'] ?? 'unknown error'), 0, 500),
                ]);
                $out['failed']++;
            }
        }
        $out['remaining'] = $this->pendingCount();
        return $out;
    }

    public function pendingCount(): int
    {
        return (int) $this->pendingQuery()->count();
    }

    /** Pending emails of released cycles only: early certificates are held until results are out. */
    private function pendingQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('gates_certificates')
            ->join('gates_award_cycles as cy', 'cy.id', '=', 'gates_certificates.cycle_id')
            ->whereIn('cy.status', self::RELEASED_STATUSES)
            ->where('gates_certificates.email_status', 'pending')
            ->whereNull('gates_certificates.revoked_at');
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain */
    public function emailContent(object $c, string $baseUrl): array
    {
        $meta    = CertificateRenderer::tierMeta((string) $c->tier);
        $e       = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $verify  = $baseUrl . '/certificate/' . rawurlencode((string) $c->code);
        $pdf     = $verify . '/pdf';
        $edition = trim($c->programme_title . ' ' . $c->cycle_year);
        $what    = match ((string) $c->tier) {
            'winner'        => 'You have been named <strong>Winner</strong>' . ($c->category_title ? ' of the <strong>' . $e($c->category_title) . '</strong> category' : '') . '.',
            'runner_up'     => 'You placed <strong>Runner-up</strong>' . ($c->category_title ? ' in the <strong>' . $e($c->category_title) . '</strong> category' : '') . '.',
            'shortlisted'   => 'You were shortlisted as an <strong>Official Nominee</strong>' . ($c->category_title ? ' in the <strong>' . $e($c->category_title) . '</strong> category' : '') . '.',
            default         => 'You were nominated by the community — thank you for the work that inspired it.',
        };
        $subject = '[Africa GATES] Your ' . $meta['title'] . ' — ' . $edition;
        $html = '<p>Hi <strong>' . $e($c->recipient_name) . '</strong>,</p>'
            . '<p>The results of the <strong>' . $e($edition) . '</strong> are out. ' . $what . '</p>'
            . '<p>Your <strong>' . $e($meta['title']) . '</strong> is ready to download, print and share.</p>'
            . '<p style="text-align:center;margin:24px 0"><a href="' . $e($pdf) . '" style="display:inline-block;padding:12px 28px;background:#10292C;color:#fff;border-radius:999px;font-weight:600;text-decoration:none;font-size:15px">Download your certificate (PDF)</a></p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0;background:#f7f4ec;border-left:4px solid #C9A227;border-radius:0 8px 8px 0;padding:12px 16px"><tr><td style="font-size:14px;color:#10292C;line-height:1.7">'
            . 'Certificate No.: <strong>' . $e($c->code) . '</strong><br>'
            . 'Verify online: <a href="' . $e($verify) . '" style="color:#10292C">' . $e($verify) . '</a></td></tr></table>'
            . '<p style="font-size:13px;color:#4a5256">Adding it to LinkedIn? Use <em>Licenses &amp; certifications</em> → Issuing organisation “Africa GATES”, Credential ID <strong>' . $e($c->code) . '</strong> and the verification link above.</p>';
        $plain = "Hi {$c->recipient_name},\n\nThe results of the {$edition} are out. " . strip_tags($what)
            . "\n\nDownload your {$meta['title']}: {$pdf}\nCertificate No.: {$c->code}\nVerify: {$verify}\n\n— Africa GATES";
        return [$subject, $html, $plain];
    }

    public static function baseUrl(): string
    {
        return rtrim((string) ($_ENV['APP_URL'] ?? 'https://afg.afrovanguard.org.ng'), '/');
    }

    /* ══════════════════════════════════════════════════════════
       INTERNALS
    ══════════════════════════════════════════════════════════ */

    /** Profile email first (the nominee's own), then the email on their approved nomination. */
    private function emailForNominee(object $n): ?string
    {
        $cands = [(string) ($n->profile_email ?? '')];
        $nomEmails = DB::table('gates_nominations')
            ->where('cycle_id', (int) $n->cycle_id)
            ->whereRaw('LOWER(TRIM(nominee_name)) = ?', [mb_strtolower(trim((string) $n->name))])
            ->whereNotNull('nominee_email')->where('nominee_email', '!=', '')
            ->orderByRaw("CASE WHEN status = 'approved' THEN 0 ELSE 1 END")->orderBy('id')
            ->pluck('nominee_email')->all();
        foreach (array_merge($cands, $nomEmails) as $e) {
            $e = strtolower(trim((string) $e));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) return $e;
        }
        return null;
    }

    private function insert(array $row): int
    {
        $row['code']         = $this->newCode((int) $row['cycle_year']);
        $row['issued_at']    = Carbon::now()->toDateTimeString();
        $row['email_status'] = $row['recipient_email'] ? 'pending' : 'no_email';
        return (int) DB::table('gates_certificates')->insertGetId($row);
    }

    private function newCode(int $year): string
    {
        $len = strlen(self::CODE_ALPHABET);
        for ($try = 0; $try < 10; $try++) {
            $s = '';
            for ($i = 0; $i < 8; $i++) $s .= self::CODE_ALPHABET[random_int(0, $len - 1)];
            $code = sprintf('AG-%04d-%s-%s', $year, substr($s, 0, 4), substr($s, 4, 4));
            if (!DB::table('gates_certificates')->where('code', $code)->exists()) return $code;
        }
        throw new \RuntimeException('Could not allocate a unique certificate code');
    }
}
