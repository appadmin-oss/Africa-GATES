<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\NomineeDetails;
use AfricaGates\Services\OtpService;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Support\Accent;
use AfricaGates\Support\Phone;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\SiteUrl;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * "WORK WITH ME" — a visitor's enquiry, delivered to the nominee without either side's
 * address being published.
 *
 * ── WHAT A VISITOR SEES, AND WHAT THEY NEVER SEE ─────────────────────────────
 *
 * A form on the vote page and the registry profile: a name, an email or a phone, a message.
 * The nominee's own email and phone are the platform's to hold (NomineeDetails: "Only the
 * Africa GATES team sees these") and are never printed, never put in an attribute, never
 * echoed back. The message is mailed to the nominee, who replies from their own inbox — at
 * which point they have chosen to share their address with this one person.
 *
 * ── STORED FIRST, MAILED SECOND ──────────────────────────────────────────────
 *
 * The row is written before the mail is tried, and `mailed_at` is stamped only when the
 * transport says yes. A lead is worth more than the email about it: a bounce, an outage or a
 * nominee with no address on file still leaves the enquiry in their self-service page, where
 * they can read it and mark it read.
 *
 * ── TWO LIMITS, BOTH SETTABLE ────────────────────────────────────────────────
 *
 * Per connection (one person, or one script, cannot fill twenty inboxes) and per nominee (a
 * flood aimed at one nominee stops at their door rather than in their inbox). Both live in
 * `/admin/settings`, read by {@see limits()} and nowhere else, floored on the READ so a zero
 * typed there cannot switch the form off without anybody noticing.
 *
 * A honeypot field (`company_site`) catches the cheapest bots: it is visually hidden and
 * `tabindex=-1`, and a submission that fills it is THANKED and dropped — telling a bot it was
 * caught teaches it to stop filling the field.
 */
final class Enquiries
{
    public const MAX_NAME    = 120;
    public const MAX_MESSAGE = 2000;
    public const MIN_MESSAGE = 10;

    /** The honeypot's field name. Plausible to a bot, meaningless to a person (it is hidden). */
    public const HONEYPOT = 'company_site';

    public const SETTING_PER_IP      = 'enquiries_per_ip_hour';
    public const SETTING_PER_NOMINEE = 'enquiries_per_nominee_day';
    public const DEFAULT_PER_IP      = 5;
    public const DEFAULT_PER_NOMINEE = 40;

    public static function ready(): bool
    {
        return SchemaHas::table('gates_nominee_enquiries');
    }

    /**
     * The two limits, as the operator set them — the one reader of both settings.
     *
     * @return array{per_ip_hour:int, per_nominee_day:int}
     */
    public static function limits(): array
    {
        $read = static function (string $key, int $default, int $min, int $max): int {
            try {
                $v = trim((string) (DB::table('gates_settings')->where('key_name', $key)->value('value') ?? ''));
            } catch (\Throwable) {
                return $default;
            }
            return $v !== '' && ctype_digit($v) ? max($min, min($max, (int) $v)) : $default;
        };
        return [
            'per_ip_hour'     => $read(self::SETTING_PER_IP, self::DEFAULT_PER_IP, 1, 100),
            'per_nominee_day' => $read(self::SETTING_PER_NOMINEE, self::DEFAULT_PER_NOMINEE, 1, 1000),
        ];
    }

    /**
     * Take an enquiry for a nominee (`$type = 'nominee'`) or a profile (`'profile'`).
     *
     * @param callable|null $send fn(string $to, string $subject, string $html, string $plain): bool — tests
     * @return array{ok:bool, error?:string, field?:string, quiet?:bool}
     */
    public static function submit(string $type, int $id, array $in, string $ip, ?RateLimitService $limiter = null,
                                  ?OtpService $mailer = null, ?callable $send = null): array
    {
        if (!self::ready() || $id < 1 || !in_array($type, ['nominee', 'profile'], true)) {
            return ['ok' => false, 'error' => 'Enquiries are not available just now.'];
        }
        // The honeypot: thanked, and nothing happens.
        if (trim((string) ($in[self::HONEYPOT] ?? '')) !== '') return ['ok' => true, 'quiet' => true];

        $name = mb_substr(trim(preg_replace('~\s+~u', ' ', strip_tags((string) ($in['name'] ?? ''))) ?? ''), 0, self::MAX_NAME);
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $phoneRaw = trim((string) ($in['phone'] ?? ''));
        $message = trim(str_replace(["\r\n", "\r"], "\n", strip_tags((string) ($in['message'] ?? ''))));

        if ($name === '') return ['ok' => false, 'field' => 'name', 'error' => 'Tell them your name.'];
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191)) {
            return ['ok' => false, 'field' => 'email', 'error' => 'That email address does not look right.'];
        }
        $phone = '';
        if ($phoneRaw !== '') {
            $phone = (string) (Phone::normalize($phoneRaw, 'NG') ?? '');
            if ($phone === '') return ['ok' => false, 'field' => 'phone', 'error' => 'That phone number could not be read. Include the country code if it is not Nigerian.'];
        }
        if ($email === '' && $phone === '') {
            return ['ok' => false, 'field' => 'email', 'error' => 'Leave an email address or a phone number, so they can answer you.'];
        }
        if (mb_strlen($message) < self::MIN_MESSAGE) {
            return ['ok' => false, 'field' => 'message', 'error' => 'Say a little about what you would like to work on together.'];
        }
        if (mb_strlen($message) > self::MAX_MESSAGE) {
            return ['ok' => false, 'field' => 'message', 'error' => 'Keep the message to ' . number_format(self::MAX_MESSAGE) . ' characters.'];
        }

        $target = self::target($type, $id);
        if ($target === null) return ['ok' => false, 'error' => 'That page is not taking enquiries.'];

        $limits = self::limits();
        $limiter ??= new RateLimitService();
        $ipHash = hash('sha256', 'enquiry|' . $ip);
        if (!$limiter->check($ipHash, 'enquiry', $limits['per_ip_hour'], 3600)) {
            return ['ok' => false, 'error' => 'You have sent several enquiries in the last hour. Please try again later.'];
        }
        if (!$limiter->check($type . ':' . $id, 'enquiry_to', $limits['per_nominee_day'], 86400)) {
            return ['ok' => false, 'error' => 'They have had a lot of enquiries today. Please try again tomorrow.'];
        }

        $now = date('Y-m-d H:i:s');
        try {
            $rowId = (int) DB::table('gates_nominee_enquiries')->insertGetId([
                'nominee_id' => $type === 'nominee' ? $id : null,
                'profile_id' => $type === 'profile' ? $id : null,
                'name' => $name, 'email' => $email !== '' ? $email : null, 'phone' => $phone !== '' ? $phone : null,
                'message' => $message, 'ip_hash' => $ipHash, 'created_at' => $now,
            ]);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'That could not be sent just now. Please try again.'];
        }

        // Mail second. A failure here is not the visitor's problem: the enquiry is kept.
        $to = self::recipient($type, $id);
        if ($to !== '' && ($mailer !== null || $send !== null)) {
            [$subject, $html, $plain] = self::compose($target['name'], $name, $email, $phone, $message, $target['manage']);
            $sent = false;
            try {
                $sent = $send ? (bool) $send($to, $subject, $html, $plain)
                              : (($mailer->sendBranded($to, $subject, $html, $plain, 'Awards')['success'] ?? false) === true);
            } catch (\Throwable $e) {
                error_log('[enquiry] send failed: ' . $e->getMessage());
            }
            if ($sent) DB::table('gates_nominee_enquiries')->where('id', $rowId)->update(['mailed_at' => date('Y-m-d H:i:s')]);
        }
        return ['ok' => true];
    }

    /**
     * Who an enquiry is for, if they are taking them: a public nominee or an approved profile.
     *
     * @return array{name:string, manage:string}|null
     */
    public static function target(string $type, int $id): ?array
    {
        try {
            if ($type === 'profile') {
                $p = DB::table('gates_profiles')->where('id', $id)->where('status', 'approved')->first(['display_name', 'slug']);
                return $p ? ['name' => (string) $p->display_name, 'manage' => '/registry/' . rawurlencode((string) $p->slug)] : null;
            }
            $q = DB::table('gates_nominees as n')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
                ->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
                ->where('p.is_active', 1)->where('n.id', $id)
                ->whereIn('n.status', ['approved', 'winner', 'runner_up'])->whereNull('n.merged_into');
            $n = $q->first(['n.id', 'n.name']);
            return $n ? ['name' => (string) $n->name, 'manage' => '/account/nomination/' . (int) $n->id] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The address an enquiry is mailed to, never shown anywhere. A nominee: the first address
     * they gave us on their own page, else their account's, else their profile's. A profile:
     * the address it was registered with.
     */
    public static function recipient(string $type, int $id): string
    {
        try {
            if ($type === 'profile') {
                return self::valid((string) (DB::table('gates_profiles')->where('id', $id)->value('email') ?? ''));
            }
            if (NomineeDetails::ready()) {
                $d = DB::table('gates_nominee_details')->where('nominee_id', $id)->orderByDesc('id')->first(['emails', 'user_id']);
                if ($d) {
                    foreach (NomineeDetails::list($d->emails) as $e) if (self::valid($e) !== '') return self::valid($e);
                    if (!empty($d->user_id)) {
                        $u = self::valid((string) (DB::table('gates_users')->where('id', (int) $d->user_id)->value('email') ?? ''));
                        if ($u !== '') return $u;
                    }
                }
            }
            $pid = (int) (DB::table('gates_nominees')->where('id', $id)->value('profile_id') ?? 0);
            return $pid > 0 ? self::valid((string) (DB::table('gates_profiles')->where('id', $pid)->value('email') ?? '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * A nominee's enquiries — sent to the nominee row and, where they stand as a profile, to
     * that profile — newest first.
     *
     * @return list<object>
     */
    public static function forNominee(int $nomineeId, int $limit = 50): array
    {
        if (!self::ready() || $nomineeId < 1) return [];
        try {
            $q = self::scope(DB::table('gates_nominee_enquiries'), $nomineeId);
            return $q->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
                ->get(['id', 'name', 'email', 'phone', 'message', 'created_at', 'read_at', 'mailed_at'])->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public static function unread(int $nomineeId): int
    {
        if (!self::ready() || $nomineeId < 1) return 0;
        try {
            return (int) self::scope(DB::table('gates_nominee_enquiries'), $nomineeId)->whereNull('read_at')->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /** Mark one read — only one of THIS nominee's, whatever id was posted. */
    public static function markRead(int $nomineeId, int $enquiryId): bool
    {
        if (!self::ready() || $nomineeId < 1 || $enquiryId < 1) return false;
        try {
            return self::scope(DB::table('gates_nominee_enquiries'), $nomineeId)
                ->where('id', $enquiryId)->whereNull('read_at')
                ->update(['read_at' => date('Y-m-d H:i:s')]) > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The one clause for "this nominee's enquiries", so the list, the count, the insights and
     * mark-read cannot disagree about whose they are.
     */
    public static function scope(object $q, int $nomineeId): object
    {
        $pid = 0;
        try {
            $pid = (int) (DB::table('gates_nominees')->where('id', $nomineeId)->value('profile_id') ?? 0);
        } catch (\Throwable) {
        }
        return $q->where(function ($w) use ($nomineeId, $pid) {
            $w->where('nominee_id', $nomineeId);
            if ($pid > 0) $w->orWhere('profile_id', $pid);
        });
    }

    /** @return array{0:string,1:string,2:string} */
    public static function compose(string $to, string $from, string $email, string $phone, string $message, string $manage): array
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $site = rtrim(SiteUrl::base(), '/');
        $subject = 'New enquiry from ' . mb_substr($from, 0, 60) . ' on Africa GATES';
        $reach = implode(' · ', array_filter([$email, $phone]));
        [$ink, $ink2, $line, $soft] = [Accent::hex('ink'), Accent::hex('ink-2'), Accent::hex('line'), Accent::hex('soft')];
        $html = '<h1 style="margin:0;font-family:Helvetica,Arial,sans-serif;font-weight:700;font-size:24px;line-height:30px;color:' . $ink . '">'
              . $e($from) . ' would like to work with you</h1>'
              . '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . $ink2 . '">They found you through your Africa GATES page and sent this:</p>'
              . '<blockquote style="margin:16px 0 0;padding:4px 0 4px 16px;border-left:3px solid ' . $line . ';font-size:16px;line-height:1.6;color:' . $ink . '">' . nl2br($e($message)) . '</blockquote>'
              . '<p style="margin:16px 0 0;font-size:16px;line-height:1.6;color:' . $ink . '">Reach them at: <b>' . $e($reach) . '</b></p>'
              . '<p style="margin:20px 0 0;font-size:13px;line-height:1.6;color:' . $soft . '">We did not give them your email or phone number. Replying shares your address with them; that is your choice. '
              . 'Every enquiry is also kept on <a href="' . $e($site . $manage) . '" style="color:' . $ink2 . '">your page</a>.</p>';
        $plain = $from . " would like to work with you\n\nThey found you through your Africa GATES page and sent this:\n\n" . $message
               . "\n\nReach them at: " . $reach
               . "\n\nWe did not give them your email or phone number. Replying shares your address with them; that is your choice. Every enquiry is also kept on your page: " . $site . $manage;
        return [$subject, $html, $plain];
    }

    private static function valid(string $email): string
    {
        $e = strtolower(trim($email));
        return $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : '';
    }
}
