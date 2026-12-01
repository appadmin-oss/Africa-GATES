<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Verification and approval (plan §3.3). One resolver, {@see stepsFor()}, decides which steps a
 * need takes after verification, and nothing else does: the /stations screen draws its buttons
 * from it and {@see approve()} refuses anything it does not list.
 *
 *   ≤ ₦10,000              → Assistant Station Manager approves
 *   ₦10,001 – ₦100,000     → Station Manager approves
 *   > ₦100,000             → Station Manager → Programme Director → Finance Officer confirms funds
 *   HIGH-RISK (cash, rent, medical, a child, a pattern flag — and every request for money)
 *                          → also a Safeguarding Officer, whatever the value
 *
 * SEPARATION OF DUTIES is here, in the service, so a second console or an API cannot step round
 * it (plan §2.2): nobody approves a need they registered or verified, and nobody approves two
 * steps of the same need. Who holds which role is {@see Roles}; who did what on this need is
 * lx_approvals and the need row — the record, never the screen.
 *
 * Amounts are integer kobo throughout.
 */
final class Rules
{
    public const ASSISTANT_LIMIT = 10_000_00;
    public const MANAGER_LIMIT   = 100_000_00;

    /** Steps, in the order they are taken, and the roles that may take each. */
    public const STEPS = [
        'assistant'    => ['label' => 'Assistant Station Manager approves', 'roles' => [Roles::ASSISTANT, Roles::MANAGER, Roles::DIRECTOR]],
        'manager'      => ['label' => 'Station Manager approves',            'roles' => [Roles::MANAGER, Roles::DIRECTOR]],
        'director'     => ['label' => 'Programme Director approves',         'roles' => [Roles::DIRECTOR]],
        'finance'      => ['label' => 'Finance Officer confirms funds',      'roles' => [Roles::FINANCE]],
        'safeguarding' => ['label' => 'Safeguarding Officer approves',       'roles' => [Roles::SAFEGUARDING]],
    ];

    /** The five tests of the verification form, in the form's order. */
    public const TESTS = [
        'identity'     => 'Identity: they are who they say they are',
        'area'         => 'They live in this station’s area',
        'genuine'      => 'The need is genuine',
        'not_met'      => 'It is not already met, or registered twice',
        'proportion'   => 'The evidence is proportionate to the need',
    ];
    public const RESULTS = ['pass' => 'Pass', 'fail' => 'Fail', 'na' => 'Not applicable'];

    /** Verification decides within this many hours of registration (the 48-hour clock). */
    public const CLOCK_HOURS = 48;

    /** @return list<string> the approval steps this need takes, in order */
    public static function stepsFor(object $need): array
    {
        $value = (int) ($need->value_minor ?? 0);
        $steps = $value <= self::ASSISTANT_LIMIT ? ['assistant']
            : ($value <= self::MANAGER_LIMIT ? ['manager'] : ['manager', 'director', 'finance']);
        if ((int) ($need->high_risk ?? 0) === 1 || (string) ($need->kind ?? '') === 'money') $steps[] = 'safeguarding';
        return $steps;
    }

    /** @return array<string,string> step => the subject who approved it, for this need */
    public static function approved(int $needId): array
    {
        return DB::table(Tables::APPROVALS)->where('need_id', $needId)->orderBy('id')->pluck('actor', 'step')->all();
    }

    /** The first step not yet approved, or null when every step is. */
    public static function nextStep(object $need): ?string
    {
        $done = self::approved((int) $need->id);
        foreach (self::stepsFor($need) as $s) if (!isset($done[$s])) return $s;
        return null;
    }

    // ── verification ─────────────────────────────────────────────────────────────────

    /**
     * Record the 5-test form. Every test needs a result; a FAIL needs a note saying why, and
     * declines the request with that reason (the person reads it on their link). No fail: the
     * need is verified and waits for its approvals.
     *
     * @param array<string,array{result?:string, note?:string}> $results test => result and note
     * @return array{0:bool,1:string}
     */
    public static function verify(int $needId, string $actor, array $results): array
    {
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        if ($n->status !== Needs::ST_SUBMITTED) return [false, 'Only a request waiting for verification can be verified.'];
        if (property_exists($n, 'consent_at') && $n->consent_at === null) return [false, 'The person this is for has not agreed to it yet. Record their consent first.'];
        $clean = [];
        $failed = [];
        foreach (self::TESTS as $k => $label) {
            $r = (string) ($results[$k]['result'] ?? '');
            $note = trim((string) preg_replace('/\s+/u', ' ', (string) ($results[$k]['note'] ?? '')));
            if (!isset(self::RESULTS[$r])) return [false, 'Answer every test: ' . $label . '.'];
            if ($r === 'fail' && mb_strlen($note) < 4) return [false, 'Say why it failed: ' . $label . '.'];
            $clean[$k] = ['result' => $r, 'note' => mb_substr($note, 0, 300)];
            if ($r === 'fail') $failed[] = $label . ' — ' . $note;
        }
        $now = Carbon::now()->toDateTimeString();
        $outcome = $failed === [] ? 'pass' : 'fail';
        try {
            return self::recordVerification($n, $needId, $actor, $clean, $failed, $now, $outcome);
        } catch (\Throwable) {
            return [false, 'Somebody changed it a moment ago — reload the queue.'];
        }
    }

    /**
     * @param array<string,array{result:string,note:string}> $clean
     * @param list<string> $failed
     * @return array{0:bool,1:string}
     */
    private static function recordVerification(object $n, int $needId, string $actor, array $clean, array $failed, string $now, string $outcome): array
    {
        return DB::transaction(static function () use ($n, $needId, $actor, $clean, $failed, $now, $outcome): array {
            DB::table(Tables::VERIFICATIONS)->insert(['need_id' => $needId, 'verifier' => $actor,
                'results_json' => (string) json_encode($clean, JSON_UNESCAPED_UNICODE), 'outcome' => $outcome, 'created_at' => $now]);
            if ($outcome === 'fail') {
                [$ok, $msg] = Needs::decline($needId, 'Not verified: ' . implode('; ', $failed), $actor);
                return [$ok, $ok ? 'Recorded. It did not pass verification, and the person sees why on their link.' : $msg];
            }
            $done = DB::table(Tables::NEEDS)->where('id', $needId)->where('status', Needs::ST_SUBMITTED)->update([
                'status' => Needs::ST_FIRST, 'first_check_subject' => $actor, 'first_check_at' => $now, 'updated_at' => $now]) > 0;
            if (!$done) throw new \RuntimeException('raced');
            Events::record('need', (string) ($n->lex_id ?: $n->ref), 'need.verified', Needs::ST_SUBMITTED, Needs::ST_FIRST, $actor, '',
                ['tests' => implode(',', array_map(static fn ($k, $v) => $k . ':' . $v['result'], array_keys($clean), $clean))]);
            $first = self::STEPS[self::stepsFor($n)[0]]['label'];
            return [true, 'Verified. Next: ' . $first . '.'];
        });
    }

    /** @return ?object the latest verification of a need, with its results decoded */
    public static function verification(int $needId): ?object
    {
        $v = DB::table(Tables::VERIFICATIONS)->where('need_id', $needId)->orderByDesc('id')->first();
        if (!$v) return null;
        $v->results = (array) json_decode((string) $v->results_json, true);
        return $v;
    }

    // ── approval ─────────────────────────────────────────────────────────────────────

    /**
     * May this person approve the need's NEXT step? The reason when not.
     *
     * @return array{0:bool,1:string}
     */
    public static function mayApprove(object $need, string $actor, string $email): array
    {
        if ($need->status !== Needs::ST_FIRST) return [false, 'Only a verified request waiting for approval can be approved.'];
        if ($need->category === null || $need->urgency === null) return [false, 'Categorise it first: category, urgency and the estimated cost decide who approves it.'];
        $step = self::nextStep($need);
        if ($step === null) return [false, 'Every step is already approved.'];
        $held = false;
        foreach (Roles::held($email) as $r) {
            if (in_array($r->role, Roles::READ_ONLY, true) && Roles::covers($r, (int) $need->station_id)) return [false, 'A read-only role approves nothing.'];
            if (in_array($r->role, self::STEPS[$step]['roles'], true) && Roles::covers($r, (int) $need->station_id)) $held = true;
        }
        if (!$held) return [false, 'The next step is: ' . self::STEPS[$step]['label'] . '. Your role here does not take it.'];
        if (($need->registered_by ?? null) === $actor) return [false, 'You registered this request, so somebody else approves it.'];
        if (($need->first_check_subject ?? null) === $actor) return [false, 'You verified this request, so somebody else approves it.'];
        if (in_array($actor, self::approved((int) $need->id), true)) return [false, 'You already approved a step of this request; the next one is somebody else’s.'];
        return [true, $step];
    }

    /**
     * Approve the next step. The last one publishes the need (Needs::publishApproved), in the
     * same transaction, so a need is never fully approved and unpublished.
     *
     * @return array{0:bool,1:string}
     */
    public static function approve(int $needId, string $actor, string $email): array
    {
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        [$ok, $stepOrWhy] = self::mayApprove($n, $actor, $email);
        if (!$ok) return [false, $stepOrWhy];
        $step = $stepOrWhy;
        try {
            return DB::transaction(static function () use ($n, $needId, $actor, $step): array {
                DB::table(Tables::APPROVALS)->insert(['need_id' => $needId, 'step' => $step, 'actor' => $actor,
                    'created_at' => Carbon::now()->toDateTimeString()]);
                Events::record('need', (string) ($n->lex_id ?: $n->ref), 'need.approved', Needs::ST_FIRST, Needs::ST_FIRST, $actor, '', ['step' => $step]);
                $next = self::nextStep($n);
                if ($next !== null) return [true, 'Approved. Next: ' . self::STEPS[$next]['label'] . '.'];
                if (!Needs::publishApproved($needId, $actor)) throw new \RuntimeException('raced');
                return [true, 'Approved — every step is done. ' . (Operations::open() ? 'It is published.' : 'It goes public when full operations start.')];
            });
        } catch (\Throwable) {
            // The UNIQUE (need, step) key: somebody approved this step a moment ago.
            return [false, 'Somebody approved this a moment ago — reload the queue.'];
        }
    }

    /** Did this person approve any step of this need? (A Director never fulfils what they approved.) */
    public static function approvedBy(int $needId, string $actor): bool
    {
        return in_array($actor, self::approved($needId), true);
    }

    // ── the 48-hour clock ────────────────────────────────────────────────────────────

    /**
     * When the station's 48 hours START: registration — or, for a nomination, the moment the
     * person consented, if that was later, because before it nothing may happen to the request
     * and the station cannot be late for what it was not allowed to do. Null while a nomination
     * still waits for consent. The ONE definition: the queue, the backlog and the dashboard all
     * ask it, so "overdue" means the same thing on every screen.
     */
    public static function clockStart(object $need): ?Carbon
    {
        $reg = Carbon::parse((string) $need->created_at);
        if (!property_exists($need, 'consent_at')) return $reg;
        if ($need->consent_at === null) return null;
        $c = Carbon::parse((string) $need->consent_at);
        return $c->gt($reg) ? $c : $reg;
    }

    /**
     * Hours left to decide verification (negative once overdue), or null once it is decided.
     * Runs from registration to the verification decision (plan §3.3).
     */
    public static function hoursLeft(object $need): ?int
    {
        if ($need->status !== Needs::ST_SUBMITTED) return null;
        $start = self::clockStart($need);
        if ($start === null) return null;   // waiting for the person's consent: not the station's clock yet
        $due = $start->copy()->addHours(self::CLOCK_HOURS);
        // Whole hours toward zero: 12h40m overdue is "overdue by 12 hours", not 13.
        return intdiv((int) Carbon::now()->diffInMinutes($due, false), 60);
    }
}
