<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Services\Mail\MailLog;
use AfricaGates\Support\Accent;
use AfricaGates\Support\EditionName;
use AfricaGates\Support\Like;
use AfricaGates\Support\NominationStatus as NS;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\SiteUrl;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * THE PRINTED CERTIFICATE: who holds one, what it says, and whether it still stands.
 *
 *   winner         Certificate of Award
 *   runner_up      Certificate of Distinction
 *   shortlisted    Certificate of Nomination      — on a PUBLISHED shortlist
 *   participation  Certificate of Participation   — opt-in, one press by an administrator
 *
 * ── WHERE A PLACING COMES FROM ───────────────────────────────────────────────
 *
 * The announced one, and nothing else: the release seal, read through
 * {@see Recognitions::standingOf()}, which is the same answer the public profile prints. The
 * nominee's `status` column is deliberately not read — it can be set by hand from a list, and
 * a framed certificate must not disagree with the published result.
 *
 * ── BEFORE THE ANNOUNCEMENT ──────────────────────────────────────────────────
 *
 * Certificates have to be printed before the ceremony, so once a cycle is with the judges an
 * administrator can issue from the standing as it is drawn that minute. Nothing leaves the
 * building: no email is sent and the public page confirms nothing until the result is both
 * released AND sealed. If the announced standing differs, the early certificate is superseded
 * and its number says so.
 *
 * ── THREE RULES ABOUT RECORDS ────────────────────────────────────────────────
 *
 *   · Revoked, never deleted. The paper may be on a wall.
 *   · One standing certificate per person per category, held by UNIQUE(active_key), so two
 *     releases or two presses cannot print two.
 *   · A certificate an administrator revoked is not quietly re-issued by the next refresh.
 *
 * Only a release issues without somebody asking ({@see SnapshotService::captureRelease()}).
 * An older edition is issued from /admin/certificates, never by a sweep: that would email
 * people about an award announced months ago.
 */
final class CertificateService
{
    public const TIERS = ['winner', 'runner_up', 'shortlisted', 'participation'];

    private const TIER_OF = [
        Recognitions::WINNER    => 'winner',
        Recognitions::RUNNER_UP => 'runner_up',
        Recognitions::FINALIST  => 'shortlisted',
    ];

    public const SUPERSEDED = 'superseded';
    public const BY_ADMIN   = 'admin';
    public const WITHDRAWN  = 'withdrawn';
    public const DELETED    = 'deleted';

    /** email_status words. `sending` is the claim: written before the message leaves. */
    public const EMAIL = ['pending', 'sending', 'sent', 'failed', 'no_email'];

    /** No 0/O, 1/I/L: these codes are read off paper and typed. */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const MAX_EMAIL_ATTEMPTS = 3;

    public static function ready(): bool
    {
        return SchemaHas::table('gates_certificates');
    }

    // ══ What a cycle allows ══════════════════════════════════════════════════

    /**
     * 'released'  announced and sealed: emails go out, numbers verify
     * 'early'     with the judges: administrators may print, nothing is public
     * 'unsealed'  marked released but never announced, so there is no standing to print from
     * 'sandbox'   the programme is not live
     * 'closed'    too early
     */
    public function stage(int $cycleId): string
    {
        $cy = $this->cycle($cycleId);
        if (!$cy) return 'closed';
        if ((int) $cy->is_active !== 1) return 'sandbox';
        if (in_array((string) $cy->status, PublicResults::RELEASED, true)) {
            return ReleasedStanding::forCycle($cycleId) === null ? 'unsealed' : 'released';
        }
        // The computed phase, not a stray early score: while voting is open there is no
        // standing, only a lead.
        return CyclePolicy::phaseFor($cy) === CyclePhase::Judging ? 'early' : 'closed';
    }

    public function canIssue(int $cycleId): bool
    {
        return in_array($this->stage($cycleId), ['released', 'early'], true);
    }

    /**
     * May the public be told about this cycle's certificates? A programme retired since is
     * not asked about: a certificate that was genuine when it was framed is still genuine.
     */
    public function isPublic(int $cycleId): bool
    {
        $cy = $this->cycle($cycleId);
        return $cy !== null && in_array((string) $cy->status, PublicResults::RELEASED, true)
            && ReleasedStanding::forCycle($cycleId) !== null;
    }

    private function cycle(int $cycleId): ?object
    {
        return DB::table('gates_award_cycles as cy')
            ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
            ->where('cy.id', $cycleId)->select('cy.*', 'p.title as programme', 'p.is_active')->first() ?: null;
    }

    /**
     * Who is owed a placed certificate in this cycle, by nominee id.
     *
     * @return array<int,string> nominee id => tier
     */
    private function entitled(int $cycleId, string $stage): array
    {
        $out = [];
        if ($stage === 'released') {
            $seal      = ReleasedStanding::forCycle($cycleId);
            $finalists = Recognitions::finalistsOf($cycleId);
            $withdrawn = SchemaHas::table('gates_recognitions')
                ? array_flip(array_map('intval', DB::table('gates_recognitions')->where('cycle_id', $cycleId)
                    ->whereNotNull('withdrawn_at')->whereNotNull('recipient_nominee_id')->pluck('recipient_nominee_id')->all()))
                : [];
            foreach ($seal['rows'] ?? [] as $nid => $row) {
                $standing = Recognitions::standingOf($row, isset($finalists[(int) $nid]));
                if ($standing !== null && !isset($withdrawn[(int) $nid])) $out[(int) $nid] = self::TIER_OF[$standing];
            }
        } elseif ($stage === 'early') {
            foreach (ResultRelease::forCycle($cycleId) as $cat) {
                foreach ($cat['rows'] as $r) {
                    // Nothing measured the public's half yet, so there is no first or second
                    // to print — but a published shortlist is already public.
                    $row = !empty($cat['community_dark']) ? ['rank' => null, 'in_running' => false]
                        : ['rank' => $r['rank'] === null ? null : (int) $r['rank'], 'in_running' => !empty($r['in_running'])];
                    $standing = Recognitions::standingOf($row, ($r['on_shortlist'] ?? null) === true);
                    if ($standing !== null) $out[(int) $r['nominee_id']] = self::TIER_OF[$standing];
                }
            }
        }
        return $out;
    }

    // ══ Issuing ══════════════════════════════════════════════════════════════

    /**
     * Bring every placed certificate in a cycle into line. Safe to run again: an unchanged
     * nominee keeps the certificate already printed.
     *
     * @return array{issued:int, reissued:int, unchanged:int, revoked:int, held:int}
     */
    public function syncCycle(int $cycleId, string $actor = 'system'): array
    {
        $out = ['issued' => 0, 'reissued' => 0, 'unchanged' => 0, 'revoked' => 0, 'held' => 0];
        if (!self::ready()) return $out;
        $stage = $this->stage($cycleId);
        if (!in_array($stage, ['released', 'early'], true)) return $out;

        $owed  = $this->entitled($cycleId, $stage);
        $facts = $this->nominees($cycleId);
        $ctx   = $this->context($cycleId);
        foreach ($facts as $nid => $n) {
            if (!isset($owed[$nid])) continue;
            $out[$this->bring($n, $owed[$nid], $ctx, $actor)]++;
        }
        // Whoever holds a placed certificate and is no longer owed one, a deleted or merged
        // nominee included.
        foreach (DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNull('revoked_at')
                     ->where('tier', '!=', 'participation')->get(['id', 'nominee_id']) as $c) {
            if (isset($owed[(int) $c->nominee_id], $facts[(int) $c->nominee_id])) continue;
            if ($this->revoke((int) $c->id, 'The result this certificate was printed for changed.', self::SUPERSEDED)) $out['revoked']++;
        }
        return $out;
    }

    /** One nominee's certificate, issued or refreshed on the spot; null when none is owed. */
    public function forNominee(int $nomineeId, string $actor): ?object
    {
        if (!self::ready()) return null;
        $cycleId = (int) (DB::table('gates_nominees as n')->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->where('n.id', $nomineeId)->value('c.cycle_id') ?? 0);
        $stage = $this->stage($cycleId);
        if (in_array($stage, ['released', 'early'], true)) {
            $tier = $this->entitled($cycleId, $stage)[$nomineeId] ?? null;
            $n    = $this->nominees($cycleId, $nomineeId)[$nomineeId] ?? null;
            if ($n) {
                if ($tier !== null) {
                    $this->bring($n, $tier, $this->context($cycleId), $actor);
                } else {
                    foreach (DB::table('gates_certificates')->where('nominee_id', $nomineeId)->whereNull('revoked_at')
                                 ->where('tier', '!=', 'participation')->pluck('id') as $id) {
                        $this->revoke((int) $id, 'The result this certificate was printed for changed.', self::SUPERSEDED);
                    }
                }
            }
        }
        return DB::table('gates_certificates')->where('nominee_id', $nomineeId)->whereNull('revoked_at')
            ->orderByDesc('id')->first() ?: null;
    }

    /** @return 'issued'|'reissued'|'unchanged'|'held' */
    private function bring(object $n, string $tier, array $ctx, string $actor): string
    {
        $key    = 'n' . (int) $n->id;
        $active = DB::table('gates_certificates')->where('active_key', $key)->first();
        $name   = self::cleanName((string) $n->name);
        if ($active && $active->tier === $tier && $active->recipient_name === $name
            && (string) $active->category_title === (string) $n->category) return 'unchanged';
        if (!$active) {
            // An administrator said no to exactly this. Restore is their button, not ours.
            $last = DB::table('gates_certificates')->where('nominee_id', (int) $n->id)->where('tier', $tier)
                ->orderByDesc('id')->value('revoked_kind');
            if ($last === self::BY_ADMIN) return 'held';
        }
        try {
            DB::transaction(function () use ($n, $tier, $ctx, $actor, $key, $name, $active): void {
                if ($active) $this->revoke((int) $active->id, 'Replaced by a corrected certificate.', self::SUPERSEDED);
                // Placed since a participation certificate was given: one page each, the better one.
                foreach (DB::table('gates_certificates')->where('active_key', self::partKey($ctx['cycle_id'], $name))->pluck('id') as $id) {
                    $this->revoke((int) $id, 'Replaced by a higher certificate.', self::SUPERSEDED);
                }
                $this->insert($ctx + [
                    'active_key' => $key, 'nominee_id' => (int) $n->id, 'nomination_id' => null, 'tier' => $tier,
                    'recipient_name' => $name, 'category_title' => (string) $n->category, 'issued_by' => $actor,
                    'recipient_email' => NomineeVotingNotice::addressFor($n, $ctx['cycle_id']) ?: null,
                ]);
            });
        } catch (\Throwable $e) {
            // Somebody else issued it between the read and the write: theirs stands.
            if (DB::table('gates_certificates')->where('active_key', $key)->exists()) return 'unchanged';
            throw $e;
        }
        return $active ? 'reissued' : 'issued';
    }

    /**
     * Everybody nominated in this cycle who holds nothing better, once each by name.
     *
     * Two people can share a name, and an address typed by two nominators can differ. When it
     * does the certificate is issued with NO address and an administrator types the right one:
     * a certificate in the wrong inbox cannot be called back.
     *
     * @return list<array{name:string, nominee_id:?int, nomination_id:?int, email:?string}>
     */
    public function participants(int $cycleId): array
    {
        if (!self::ready() || !$this->canIssue($cycleId)) return [];
        $stage = $this->stage($cycleId);
        $owed  = $this->entitled($cycleId, $stage);
        $taken = [];
        foreach (DB::table('gates_certificates')->where('cycle_id', $cycleId)
                     ->where(fn ($q) => $q->whereNull('revoked_at')->orWhere('revoked_kind', self::BY_ADMIN))
                     ->pluck('recipient_name') as $held) $taken[self::nameKey((string) $held)] = true;

        $people = [];
        $nominees = $this->nominees($cycleId);
        foreach ($nominees as $nid => $n) if (isset($owed[$nid])) $taken[self::nameKey((string) $n->name)] = true;
        foreach ($nominees as $nid => $n) {
            $k = self::nameKey((string) $n->name);
            if ($k === '' || isset($taken[$k]) || isset($people[$k])) continue;
            $people[$k] = ['name' => self::cleanName((string) $n->name), 'nominee_id' => $nid, 'nomination_id' => null,
                           'emails' => array_filter([NomineeVotingNotice::addressFor($n, $cycleId)])];
        }
        foreach (DB::table('gates_nominations')->where('cycle_id', $cycleId)->whereIn('status', [NS::PENDING, NS::REJECTED])
                     ->orderBy('id')->get(['id', 'nominee_name', 'nominee_email']) as $nom) {
            $k = self::nameKey((string) $nom->nominee_name);
            if ($k === '' || isset($taken[$k])) continue;
            $people[$k] ??= ['name' => self::cleanName((string) $nom->nominee_name), 'nominee_id' => null,
                             'nomination_id' => (int) $nom->id, 'emails' => []];
            $e = mb_strtolower(trim((string) $nom->nominee_email));
            if (filter_var($e, FILTER_VALIDATE_EMAIL)) $people[$k]['emails'][] = $e;
        }
        return array_values(array_map(static function (array $p): array {
            $emails = array_values(array_unique($p['emails']));
            unset($p['emails']);
            return $p + ['email' => count($emails) === 1 ? $emails[0] : null];
        }, $people));
    }

    public function issueParticipation(int $cycleId, string $actor = 'system'): int
    {
        $ctx = $this->context($cycleId);
        $n = 0;
        foreach ($this->participants($cycleId) as $p) {
            $key = self::partKey($cycleId, $p['name']);
            if (DB::table('gates_certificates')->where('active_key', $key)->exists()) continue;
            $this->insert($ctx + ['active_key' => $key, 'nominee_id' => $p['nominee_id'], 'nomination_id' => $p['nomination_id'],
                'tier' => 'participation', 'recipient_name' => $p['name'], 'category_title' => null,
                'issued_by' => $actor, 'recipient_email' => $p['email']]);
            $n++;
        }
        return $n;
    }

    /** @return array<int,object> live nominees of a cycle; a merged-away row is nobody */
    private function nominees(int $cycleId, ?int $only = null): array
    {
        $q = DB::table('gates_nominees as n')->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->where('c.cycle_id', $cycleId);
        if ($only !== null) $q->where('n.id', $only);
        if (SchemaHas::column('gates_nominees', 'merged_into')) $q->whereNull('n.merged_into');
        $out = [];
        foreach ($q->orderBy('n.id')->get(['n.id', 'n.name', 'n.profile_id', 'c.title as category']) as $n) $out[(int) $n->id] = $n;
        return $out;
    }

    /** What every certificate of a cycle shares, read once. */
    private function context(int $cycleId): array
    {
        $cy = $this->cycle($cycleId);
        $w  = (new RuleEngine())->weights((int) ($cy->programme_id ?? 0), $cycleId);
        return ['cycle_id' => $cycleId, 'programme_title' => (string) ($cy->programme ?? ''),
                'edition' => $cy ? EditionName::full($cy) : '', 'cycle_year' => (int) ($cy->year ?? date('Y')),
                'community_pct' => (int) round($w['community'] * 100)];
    }

    private function insert(array $row): int
    {
        return (int) DB::table('gates_certificates')->insertGetId($row + [
            'code' => $this->newCode((int) $row['cycle_year']), 'issued_at' => Carbon::now()->toDateTimeString(),
            'email_status' => $row['recipient_email'] ? 'pending' : 'no_email',
        ]);
    }

    private function newCode(int $year): string
    {
        for ($try = 0; $try < 10; $try++) {
            $s = '';
            for ($i = 0; $i < 8; $i++) $s .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            $code = sprintf('AG-%04d-%s-%s', $year, substr($s, 0, 4), substr($s, 4));
            if (!DB::table('gates_certificates')->where('code', $code)->exists()) return $code;
        }
        throw new \RuntimeException('Could not allocate a certificate number.');
    }

    /** One spelling of a name: accents composed (é, not e + ´), spaces single. */
    public static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (class_exists(\Normalizer::class)) $name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
        return mb_substr($name, 0, 255);
    }

    private static function nameKey(string $name): string
    {
        return mb_strtolower(self::cleanName($name));
    }

    private static function partKey(int $cycleId, string $name): string
    {
        return 'p' . $cycleId . ':' . md5(self::nameKey($name));
    }

    // ══ Revoking and restoring ═══════════════════════════════════════════════

    public function revoke(int $id, string $reason, string $kind = self::BY_ADMIN): bool
    {
        return DB::table('gates_certificates')->where('id', $id)->whereNull('revoked_at')->update([
            'revoked_at' => Carbon::now()->toDateTimeString(), 'revoked_kind' => $kind,
            'revoked_reason' => mb_substr(trim($reason), 0, 255), 'active_key' => null,
        ]) > 0;
    }

    /** Undo a revocation; refused where the person already holds another that stands. */
    public function restore(int $id): bool
    {
        $c = $this->find($id);
        if (!$c || $c->revoked_at === null) return false;
        $key = $c->tier === 'participation' ? self::partKey((int) $c->cycle_id, (string) $c->recipient_name) : 'n' . (int) $c->nominee_id;
        if (DB::table('gates_certificates')->where('active_key', $key)->exists()) return false;
        // Only an administrator's own refusal is theirs to undo. The others were revoked by
        // the result itself, and restoring one would make a false certificate verify.
        if ($c->revoked_kind !== self::BY_ADMIN) return false;
        return DB::table('gates_certificates')->where('id', $id)->whereNotNull('revoked_at')
            ->update(['revoked_at' => null, 'revoked_kind' => null, 'revoked_reason' => null, 'active_key' => $key]) > 0;
    }

    /** {@see Recognitions::withdraw()} took the honour back; the paper goes with it. */
    public function recognitionWithdrawn(int $recognitionId): void
    {
        if (!self::ready()) return;
        $nid = (int) (DB::table('gates_recognitions')->where('id', $recognitionId)->value('recipient_nominee_id') ?? 0);
        if ($nid > 0) $this->revokeNominee($nid, 'The recognition was withdrawn.', self::WITHDRAWN);
    }

    public function nomineeDeleted(int $nomineeId): void
    {
        if (self::ready()) $this->revokeNominee($nomineeId, 'The nominee was removed from the award.', self::DELETED);
    }

    private function revokeNominee(int $nomineeId, string $reason, string $kind): void
    {
        foreach (DB::table('gates_certificates')->where('nominee_id', $nomineeId)->whereNull('revoked_at')->pluck('id') as $id) {
            $this->revoke((int) $id, $reason, $kind);
        }
    }

    // ══ Finding ══════════════════════════════════════════════════════════════

    public function find(int $id): ?object
    {
        return self::ready() ? (DB::table('gates_certificates')->where('id', $id)->first() ?: null) : null;
    }

    public function findByCode(string $code): ?object
    {
        $code = self::normaliseCode($code);
        return $code !== '' && self::ready() ? (DB::table('gates_certificates')->where('code', $code)->first() ?: null) : null;
    }

    /** Typed off paper: any case, with or without the dashes. '' when it cannot be one of ours. */
    public static function normaliseCode(string $code): string
    {
        $c = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        return preg_match('/^AG(\d{4})([A-Z0-9]{4})([A-Z0-9]{4})$/', $c, $m) ? "AG-{$m[1]}-{$m[2]}-{$m[3]}" : '';
    }

    public function recordDownload(int $id): void
    {
        DB::table('gates_certificates')->where('id', $id)->increment('download_count');
    }

    /** @return array{0:list<array<string,mixed>>,1:int} a page of rows, and how many match */
    public function search(int $cycleId, string $tier, string $state, string $q, int $page, int $per): array
    {
        if (!self::ready()) return [[], 0];
        $rows = DB::table('gates_certificates')->where('cycle_id', $cycleId);
        if (in_array($tier, self::TIERS, true)) $rows->where('tier', $tier);
        if ($state === 'active')  $rows->whereNull('revoked_at');
        if ($state === 'revoked') $rows->whereNotNull('revoked_at');
        if ($q !== '') {
            $rows->where(static function ($w) use ($q): void {
                foreach (['recipient_name', 'code', 'recipient_email'] as $col) $w->orWhereRaw(Like::clause($col), [Like::contains($q)]);
            });
        }
        $total = (int) (clone $rows)->count();
        $list = $rows->orderByRaw("CASE tier WHEN 'winner' THEN 0 WHEN 'runner_up' THEN 1 WHEN 'shortlisted' THEN 2 ELSE 3 END")
            ->orderBy('category_title')->orderBy('recipient_name')->orderByDesc('id')
            ->offset(max(0, $page - 1) * $per)->limit($per)->get()->map(static fn ($r) => (array) $r)->all();
        return [$list, $total];
    }

    /** @return list<object> the certificates that stand, for the ZIP */
    public function standing(int $cycleId, string $tier = ''): array
    {
        if (!self::ready()) return [];
        $q = DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNull('revoked_at');
        if (in_array($tier, self::TIERS, true)) $q->where('tier', $tier);
        return $q->orderBy('tier')->orderBy('recipient_name')->orderBy('id')->get()->all();
    }

    /** @return array{total:int, revoked:int, tiers:array<string,int>, email:array<string,int>} */
    public function summary(int $cycleId): array
    {
        $s = ['total' => 0, 'revoked' => 0, 'tiers' => array_fill_keys(self::TIERS, 0), 'email' => array_fill_keys(self::EMAIL, 0)];
        if (!self::ready()) return $s;
        $live = DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNull('revoked_at');
        foreach ((clone $live)->selectRaw('tier, COUNT(*) as n')->groupBy('tier')->get() as $r) {
            $s['tiers'][(string) $r->tier] = (int) $r->n;
            $s['total'] += (int) $r->n;
        }
        foreach ((clone $live)->selectRaw('email_status, COUNT(*) as n')->groupBy('email_status')->get() as $r) $s['email'][(string) $r->email_status] = (int) $r->n;
        $s['revoked'] = (int) DB::table('gates_certificates')->where('cycle_id', $cycleId)->whereNotNull('revoked_at')->count();
        return $s;
    }

    // ══ Email ════════════════════════════════════════════════════════════════

    /** Correct an address and queue the certificate again. '' takes the address away. */
    public function setEmail(int $id, string $email): bool
    {
        $email = mb_strtolower(trim($email));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
        DB::table('gates_certificates')->where('id', $id)->update(['recipient_email' => $email ?: null]);
        $this->requeue($id);
        return true;
    }

    public function requeue(int $id): void
    {
        $c = $this->find($id);
        if ($c) DB::table('gates_certificates')->where('id', $id)->update([
            'email_status' => $c->recipient_email ? 'pending' : 'no_email', 'email_attempts' => 0, 'last_error' => null]);
    }

    /**
     * Send what is queued for announced results, claiming each row BEFORE the message leaves
     * (CLAUDE.md): two ticks can read the same list, and only one of them can turn `pending`
     * into `sending`. A run killed in between leaves `sending`, which is shown and has a
     * Resend button — a certificate sent twice is a nuisance, but not knowing is worse.
     *
     * With no road out nothing is claimed: the development log is not delivery.
     *
     * @return array{sent:int, failed:int, remaining:int}
     */
    public function sendPending(?OtpService $mailer, int $limit = 50, string $site = '', ?int $onlyId = null): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'remaining' => 0];
        if (!self::ready()) return $out;
        $cycles = array_values(array_filter(array_map('intval', DB::table('gates_certificates')->where('email_status', 'pending')
            ->whereNull('revoked_at')->distinct()->pluck('cycle_id')->all()), fn (int $id): bool => $this->isPublic($id)));
        if ($cycles === []) return $out;
        $queue = static fn () => DB::table('gates_certificates')->whereIn('cycle_id', $cycles)
            ->where('email_status', 'pending')->whereNull('revoked_at');

        if ($mailer !== null && $mailer->canSend()) {
            $site = rtrim($site !== '' ? $site : SiteUrl::base(), '/');
            $rows = $queue()->when($onlyId !== null, static fn ($q) => $q->where('id', $onlyId))->orderBy('id')->limit(max(1, $limit))->get();
            foreach ($rows as $c) {
                $at = Carbon::now()->toDateTimeString();
                if (DB::table('gates_certificates')->where('id', $c->id)->where('email_status', 'pending')
                        ->update(['email_status' => 'sending', 'emailed_at' => $at]) < 1) continue;
                [$subject, $html, $plain] = self::compose($c, $site);
                try {
                    $r = $mailer->sendBranded((string) $c->recipient_email, $subject, $html, $plain, 'Awards');
                } catch (\Throwable $e) {
                    $r = ['success' => false, 'error' => $e->getMessage()];
                }
                $tries = (int) $c->email_attempts + 1;
                $held  = (string) ($r['held'] ?? '');
                if (!empty($r['success'])) {
                    $set = ['email_status' => 'sent', 'email_attempts' => $tries, 'last_error' => null];
                    $out['sent']++;
                } elseif ($held === MailLog::DEFERRED) {
                    $set = ['email_status' => 'pending', 'emailed_at' => null];
                } else {
                    $give = $held === MailLog::REFUSED || $tries >= self::MAX_EMAIL_ATTEMPTS;
                    $set = ['email_status' => $give ? 'failed' : 'pending', 'email_attempts' => $tries, 'emailed_at' => null,
                            'last_error' => mb_substr((string) ($r['error'] ?? 'The mail server refused it.'), 0, 500)];
                    $out['failed']++;
                }
                DB::table('gates_certificates')->where('id', $c->id)->update($set);
            }
        }
        $out['remaining'] = (int) $queue()->count();
        return $out;
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain */
    public static function compose(object $c, string $site): array
    {
        $e     = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $title = CertificateRenderer::tierMeta((string) $c->tier)['title'];
        $page  = $site . '/certificate/' . $c->code;
        $award = trim($c->programme_title . ', ' . $c->edition, ', ');
        $in    = $c->category_title ? ' ' . $c->category_title . ',' : '';
        $what  = match ((string) $c->tier) {
            'winner'      => "You won{$in} {$award}.",
            'runner_up'   => "You are the runner-up for{$in} {$award}.",
            'shortlisted' => "You were shortlisted for{$in} {$award}.",
            default       => "You were nominated by the community for {$award}. Thank you for the work that led people to put your name forward.",
        };
        $subject = 'Your ' . $title . ' from Africa GATES';
        [$ink, $ink2, $line, $soft] = [Accent::hex('ink'), Accent::hex('ink-2'), Accent::hex('line'), Accent::hex('soft')];
        $p = static fn (string $html, string $style = ''): string => '<p style="margin:14px 0 0;font-size:16px;line-height:1.6;color:' . $ink2 . ';' . $style . '">' . $html . '</p>';
        $html = '<h1 style="margin:0;font-family:Helvetica,Arial,sans-serif;font-weight:700;font-size:24px;line-height:30px;color:' . $ink . '">' . $e($title) . '</h1>'
            . $p($e('Dear ' . $c->recipient_name . ',')) . $p($e($what)) . $p('Your certificate is ready to download, print and share.')
            . '<p style="margin:22px 0 0"><a href="' . $e($page . '/pdf') . '" style="display:inline-block;padding:13px 26px;background:' . $ink . ';color:' . Accent::hex('surface') . ';border-radius:999px;font-weight:700;font-size:15px;text-decoration:none">Download your certificate (PDF)</a></p>'
            . '<p style="margin:22px 0 0;padding:14px 0 0;border-top:1px solid ' . $line . ';font-size:14px;line-height:1.7;color:' . $ink2 . '">Certificate number: <strong style="color:' . $ink . '">' . $e((string) $c->code) . '</strong><br>Anybody can check it at <a href="' . $e($page) . '" style="color:' . $ink . '">' . $e($page) . '</a></p>'
            . '<p style="margin:12px 0 0;font-size:13px;line-height:1.6;color:' . $soft . '">On LinkedIn, add it under Licenses &amp; certifications: the issuing organisation is Africa GATES, the credential ID is the number above, and the credential URL is the address above.</p>';
        $plain = "Dear {$c->recipient_name},\n\n{$what}\n\nDownload your certificate: {$page}/pdf\nCertificate number: {$c->code}\nAnybody can check it at {$page}\n\nAfrica GATES";
        return [$subject, $html, $plain];
    }
}
