<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\DisplayTime;
use AfricaGates\Support\Ics;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\SiteUrl;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Love Exchange's "I exchange" door: when it opens, a countdown to it, and the people waiting.
 *
 * ── THE DATE IS A SETTING, NEVER CODE ────────────────────────────────────────
 * `lx_exchange_opens_at`, a module setting ({@see Module::settings()}), stored in UTC and typed and shown in the display
 * zone ({@see DisplayTime}), set from /admin/love-exchange. Unset, the page says the date is
 * not announced — a date typed into a file is a launch nobody can move without a deploy, and
 * this host has no shell. opensAt() is the one reader; the page, the countdown, the calendar
 * file and the launch mail all ask it.
 *
 * ── THE WAITLIST IS A YES, GIVEN TWICE ───────────────────────────────────────
 * As {@see AwardAlert}: the form sends a confirmation link and nothing else until it is
 * pressed, so a stranger cannot put somebody else's address on the list. On the day, sweep()
 * CLAIMS each confirmed row before it sends (two maintenance ticks cannot mail anybody twice),
 * and both mails carry the stop link.
 */
final class Launch
{
    public const SETTING = 'lx_exchange_opens_at';
    public const BATCH = 100;
    private const RESEND_HOURS = 24;

    // ── when ─────────────────────────────────────────────────────────────────────────

    /** The opening moment in UTC, or null when nobody has set it. */
    public static function opensAt(): ?Carbon
    {
        $v = (string) Module::settings()->get(self::SETTING, '');
        if (trim($v) === '') return null;
        try {
            return Carbon::parse($v, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Set or clear the opening moment, typed in the display zone.
     *
     * @return array{0:bool,1:string}
     */
    public static function setOpensAt(string $typed, int $adminId): array
    {
        $typed = trim($typed);
        $stored = $typed === '' ? '' : (string) DisplayTime::toStored($typed);
        if ($typed !== '' && $stored === '') return [false, 'That is not a date and time this page can read.'];
        // Through the module's settings port, so the date travels with an export. WHO set it is
        // the module's own event log now rather than the host's `updated_by` column, which is a
        // host admin id and would mean nothing on another deployment.
        $before = (string) Module::settings()->get(self::SETTING, '');
        Module::settings()->set(self::SETTING, $stored);
        Events::record('programme', 'love-exchange', 'launch.scheduled', $before !== '' ? $before : null,
            $stored !== '' ? $stored : null, $adminId > 0 ? 'staff:' . $adminId : null);
        return [true, $stored === '' ? 'Cleared. The page says the date is not announced yet.' : 'Saved. Exchange opens ' . DisplayTime::show($stored, 'l j F Y, H:i') . ' ' . DisplayTime::abbr() . '.'];
    }

    /**
     * Everything the page shows about the opening, worked out once.
     *
     * The PHRASE is the "smart" part: it reads the way a person would say it at this distance
     * — "in 4 days", "tomorrow at 09:00", "tonight at midnight", "in 42 minutes" — in the
     * display zone, so "tomorrow" means tomorrow where the reader is told the time is.
     *
     * @return array{state:'unscheduled'|'soon'|'open', opens_iso:?string, opens_words:?string,
     *               phrase:?string, days:int, hours:int, minutes:int}
     */
    public static function countdown(?Carbon $now = null): array
    {
        $now = ($now ?? Carbon::now())->copy()->utc();
        $at = self::opensAt();
        $out = ['state' => 'unscheduled', 'opens_iso' => null, 'opens_words' => null, 'phrase' => null, 'days' => 0, 'hours' => 0, 'minutes' => 0];
        if ($at === null) return $out;
        $zone = DisplayTime::zone();
        $local = $at->copy()->setTimezone($zone);
        $out['opens_iso'] = $at->toIso8601ZuluString();
        $out['opens_words'] = $local->format('l j F Y') . ($local->format('H:i') === '00:00' ? '' : ', ' . $local->format('H:i')) . ' ' . DisplayTime::abbr();
        if ($now->gte($at)) return ['state' => 'open'] + $out;

        $secs = $at->getTimestamp() - $now->getTimestamp();
        $out['state'] = 'soon';
        $out['days'] = intdiv($secs, 86400);
        $out['hours'] = intdiv($secs % 86400, 3600);
        $out['minutes'] = intdiv($secs % 3600, 60);
        $out['phrase'] = self::phrase($now->copy()->setTimezone($zone), $local, $secs);
        return $out;
    }

    private static function phrase(Carbon $now, Carbon $at, int $secs): string
    {
        if ($secs < 3600) {
            $m = max(1, (int) ceil($secs / 60));
            return 'in ' . $m . ' minute' . ($m === 1 ? '' : 's');
        }
        $time = $at->format('H:i');
        $today = $now->copy()->startOfDay();
        $daysAway = (int) $today->diffInDays($at->copy()->startOfDay(), false);
        if ($time === '00:00') {
            // "Monday at midnight" is read as Sunday night as often as Monday night, and
            // "tomorrow at midnight" the same. Only the evening before is unambiguous ("tonight
            // at midnight"); further out the phrase names the DAY IT OPENS — the first minute of
            // it — and the full date sits beneath. A countdown that sends people a day early
            // to a station that is not open is worse than no countdown.
            if ($daysAway === 1) return 'tonight at midnight';
            if ($daysAway < 7) return 'on ' . $at->format('l');
        } else {
            if ($daysAway <= 0) return 'today at ' . $time;
            if ($daysAway === 1) return 'tomorrow at ' . $time;
            if ($daysAway < 7) return 'on ' . $at->format('l') . ' at ' . $time;
        }
        return 'in ' . (int) round($secs / 86400) . ' days';
    }

    /** The opening as a calendar file, or null when it is not scheduled. */
    public static function ics(string $site): ?string
    {
        $at = self::opensAt();
        if ($at === null) return null;
        return Ics::event([
            'uid' => Ics::uid('lx-exchange-opens'), 'title' => 'Love Exchange: exchanges open',
            'description' => 'Trade what you have for what you need, at your Love Station.',
            'url' => rtrim($site, '/') . '/love-exchange/exchange',
            'starts_at' => $at->toDateTimeString(), 'ends_at' => $at->copy()->addHour()->toDateTimeString(), 'remind' => true,
        ]);
    }

    // ── who is waiting ───────────────────────────────────────────────────────────────

    private static function ready(): bool
    {
        return SchemaHas::table(Tables::WAITLIST);
    }

    /**
     * @param callable(string $to, string $subject, string $html, string $plain): mixed|null $send
     * @return array{ok:bool, message:string, state?:string}
     */
    public static function want(string $email, ?string $ipHash, string $site, ?callable $send): array
    {
        $email = Module::mailer()->normalise($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'message' => 'Enter your email address, like name@example.com.'];
        if (!self::ready()) return ['ok' => false, 'message' => 'The waiting list is not open yet. Try again soon.'];
        $said = 'Check your inbox: press the link we sent to join the list. Nothing else is sent until you do.';
        $hash = Module::mailer()->addressHash($email);
        $now = Carbon::now()->toDateTimeString();
        $row = DB::table(Tables::WAITLIST)->where('email_hash', $hash)->first();
        if ($row === null) {
            try {
                DB::table(Tables::WAITLIST)->insert(['email' => $email, 'email_hash' => $hash, 'token' => bin2hex(random_bytes(16)),
                    'ip_hash' => $ipHash, 'created_at' => $now]);
            } catch (\Throwable) {
                // A double submit won the UNIQUE key: same person, same outcome.
            }
            $row = DB::table(Tables::WAITLIST)->where('email_hash', $hash)->first();
        } elseif ($row->cancelled_at !== null) {
            // Asking again after stopping is a new request, and needs a new yes.
            DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->update(['cancelled_at' => null, 'confirmed_at' => null, 'notified_at' => null]);
            $row = DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->first();
        }
        if (!$row) return ['ok' => true, 'message' => $said, 'state' => 'raced'];
        // The same sentence whatever happened: a form that answers differently is a lookup.
        if ($row->confirmed_at !== null) return ['ok' => true, 'message' => $said, 'state' => 'confirmed'];
        $recent = $row->confirm_sent_at !== null && Carbon::parse((string) $row->confirm_sent_at)->gt(Carbon::now()->subHours(self::RESEND_HOURS));
        if (!$recent && $send !== null && $site !== '') {
            [$subject, $html, $plain] = self::confirmMail($row, $site);
            try { $send($email, $subject, $html, $plain); } catch (\Throwable) {}
            DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->update(['confirm_sent_at' => $now]);
        }
        return ['ok' => true, 'message' => $said, 'state' => $recent ? 'throttled' : 'asked'];
    }

    /**
     * A signed-in member whose account address is VERIFIED joins in one press: the platform
     * already holds the proof the confirmation mail exists to get, so asking again would only
     * be a second inbox trip for nothing. Every address on the list is still proven — by this,
     * or by the link in want()'s mail. The caller decides that the account is verified; an
     * unverified one goes through want() like anybody else.
     *
     * @return array{ok:bool, message:string}
     */
    public static function wantVerified(string $email, ?string $ipHash): array
    {
        $email = Module::mailer()->normalise($email);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !self::ready()) return ['ok' => false, 'message' => 'The waiting list is not open yet. Try again soon.'];
        $hash = Module::mailer()->addressHash($email);
        $now = Carbon::now()->toDateTimeString();
        $row = DB::table(Tables::WAITLIST)->where('email_hash', $hash)->first();
        if ($row === null) {
            try {
                DB::table(Tables::WAITLIST)->insert(['email' => $email, 'email_hash' => $hash, 'token' => bin2hex(random_bytes(16)),
                    'ip_hash' => $ipHash, 'created_at' => $now, 'confirmed_at' => $now]);
            } catch (\Throwable) {
                // A double press won the UNIQUE key; the update below settles it either way.
            }
        }
        // Rejoining after a stop is a fresh yes, given now; an existing confirmed row is left as it was.
        DB::table(Tables::WAITLIST)->where('email_hash', $hash)
            ->where(fn ($q) => $q->whereNull('confirmed_at')->orWhereNotNull('cancelled_at'))
            ->update(['confirmed_at' => $now, 'cancelled_at' => null, 'notified_at' => null]);
        return ['ok' => true, 'message' => 'You are on the list. We will email ' . $email . ' once, when exchanges open.'];
    }

    /** The row for an address, for a member's own page: on the list, stopped, or nothing. */
    public static function forEmail(string $email): ?object
    {
        if (!self::ready()) return null;
        return DB::table(Tables::WAITLIST)->where('email_hash', Module::mailer()->addressHash(Module::mailer()->normalise($email)))->first() ?: null;
    }

    public static function find(string $token): ?object
    {
        if (!self::ready() || !preg_match('/^[a-f0-9]{32}$/', $token)) return null;
        return DB::table(Tables::WAITLIST)->where('token', $token)->first() ?: null;
    }

    public static function confirm(string $token): ?object
    {
        $row = self::find($token);
        if (!$row) return null;
        DB::table(Tables::WAITLIST)->where('id', (int) $row->id)
            ->update(['confirmed_at' => $row->confirmed_at ?? Carbon::now()->toDateTimeString(), 'cancelled_at' => null]);
        return DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->first();
    }

    public static function stop(string $token): ?object
    {
        $row = self::find($token);
        if (!$row) return null;
        DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->whereNull('cancelled_at')
            ->update(['cancelled_at' => Carbon::now()->toDateTimeString()]);
        return DB::table(Tables::WAITLIST)->where('id', (int) $row->id)->first();
    }

    /** Confirmed and still waiting. A count, never a name. */
    public static function waiting(): int
    {
        if (!self::ready()) return 0;
        return (int) DB::table(Tables::WAITLIST)->whereNotNull('confirmed_at')->whereNull('cancelled_at')->whereNull('notified_at')->count();
    }

    /** @return array{waiting:int, unconfirmed:int, told:int, stopped:int} for the console */
    public static function tally(): array
    {
        if (!self::ready()) return ['waiting' => 0, 'unconfirmed' => 0, 'told' => 0, 'stopped' => 0];
        $q = fn () => DB::table(Tables::WAITLIST);
        return [
            'waiting' => self::waiting(),
            'unconfirmed' => (int) $q()->whereNull('confirmed_at')->whereNull('cancelled_at')->count(),
            'told' => (int) $q()->whereNotNull('notified_at')->count(),
            'stopped' => (int) $q()->whereNotNull('cancelled_at')->count(),
        ];
    }

    // ── the day it opens ─────────────────────────────────────────────────────────────

    /**
     * Tell everybody waiting, once, after the opening moment. Each row is CLAIMED (notified_at
     * stamped where it is still null) before its mail goes, so two ticks never send twice.
     * Returns how many were sent; 0 before the opening or with nobody waiting.
     */
    public static function sweep(?Port\Mailer $mailer, ?string $site = null): int
    {
        if ($mailer === null || !self::ready() || self::countdown()['state'] !== 'open') return 0;
        $site = rtrim($site ?? SiteUrl::base(), '/');
        $sent = 0;
        $rows = DB::table(Tables::WAITLIST)->whereNotNull('confirmed_at')->whereNull('cancelled_at')->whereNull('notified_at')
            ->orderBy('id')->limit(self::BATCH)->get();
        foreach ($rows as $r) {
            $mine = DB::table(Tables::WAITLIST)->where('id', (int) $r->id)->whereNull('notified_at')
                ->update(['notified_at' => Carbon::now()->toDateTimeString()]);
            if ($mine !== 1) continue;
            [$subject, $html, $plain] = self::openMail($r, $site);
            try {
                if ($mailer->send((string) $r->email, $subject, $html, $plain, $mailer->optOutUrl($site, (string) $r->email))) $sent++;
            } catch (\Throwable $e) {
                error_log('[lx-exchange] launch mail failed for waitlist row ' . (int) $r->id . ': ' . $e->getMessage());
            }
        }
        return $sent;
    }

    public static function confirmUrl(string $site, string $token): string
    {
        return rtrim($site, '/') . '/love-exchange/exchange/' . $token . '/confirm';
    }

    public static function stopUrl(string $site, string $token): string
    {
        return rtrim($site, '/') . '/love-exchange/exchange/' . $token . '/stop';
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain */
    private static function confirmMail(object $row, string $site): array
    {
        $c = self::countdown();
        $when = $c['opens_words'] !== null ? ' on ' . $c['opens_words'] : ' when it opens';
        $plain = "You asked to hear when Love Exchange's exchanges open.\n\n"
            . "Press this link to join the list:\n" . self::confirmUrl($site, (string) $row->token) . "\n\n"
            . "We will email you once{$when}, and that is all. Didn't ask? Ignore this — nothing else is sent.";
        return ['Confirm: tell me when Love Exchange opens exchanges', nl2br(htmlspecialchars($plain, ENT_QUOTES)), $plain];
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain */
    private static function openMail(object $row, string $site): array
    {
        $plain = "Exchanges are open on Love Exchange.\n\n"
            . "Trade what you have for what you need, through your Love Station:\n" . $site . "/love-exchange/exchange\n\n"
            . "This is the one email you asked for. To be taken off the list: " . self::stopUrl($site, (string) $row->token);
        return ['Love Exchange: exchanges are open', nl2br(htmlspecialchars($plain, ENT_QUOTES)), $plain];
    }
}
