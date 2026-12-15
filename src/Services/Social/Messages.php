<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Services\SpamService;
use AfricaGates\Support\MessageCipher;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Private messages between members (owner, Dec 2026: "you should be able to message people").
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * THE SHAPE IS INSTAGRAM'S, BECAUSE THE RISK IS A STRANGER'S FIRST MESSAGE
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * Several nominees are children, and every nominee is a named real person whose page the
 * platform drives traffic to. So a first message from somebody new is a REQUEST: it sits
 * in the recipient's Requests, they are not told it was read, and it joins their inbox only
 * when they reply or press Accept. Until then the sender may not send a second one — a
 * request is one message, not a channel. Then:
 *   · either side can block; a block hides the conversation from the blocker and refuses
 *     every send in both directions, and the blocked person is told only "cannot be
 *     messaged" (the same words as a closed inbox — a block must not be detectable);
 *   · a report blocks too, and lands in /admin/moderation with the last messages beside it;
 *   · a member can close their inbox to new people (`dm_open`), and a moderator can stop an
 *     account sending at all (`dm_suspended`);
 *   · sends are counted per hour, new conversations per day.
 *
 * WHO CAN BE MESSAGED: anybody with a page — a member whose public profile is on, or the
 * account holding a nominee or profile page (SocialProfile::holdersFor) — and anybody you
 * already have a conversation with. An account with no page has published nothing that
 * invites contact, so it cannot be found to be written to.
 *
 * No email address and no phone number crosses: the conversation knows two account ids.
 *
 * ENCRYPTED, AND MODERATED (owner, Dec 2026). Every body is sealed by MessageCipher before
 * it is stored and opened only to be shown — to its two members, and to a moderator once a
 * member reports the conversation or the send-time screen flags it. That is encryption at
 * rest, not end to end, because the second half of the sentence needs somebody able to read
 * a reported message; the privacy notice says exactly that (LegalDocument::messagesHtml()).
 *
 * The screen ({@see screen()}) runs on our own server and sends nothing to any outside
 * service, AI included: a private message is not something to post to a model provider to
 * catch the rare scam. It REFUSES only the unmistakable (a known scam phrase together with a
 * link) and FLAGS the rest for a person — a flag never stops a message and never blocks
 * anybody, because the screen is a heuristic and a heuristic is not allowed to decide.
 */
final class Messages
{
    public const MAX_LEN = 2000;
    public const PER_HOUR = 60;
    public const NEW_PER_DAY = 20;
    public const PAGE = 50;

    /** One sentence for every refusal a SENDER may not tell apart (closed, blocked, none). */
    public const CANNOT = 'This person cannot be messaged right now.';

    /** Who flagged a report: a member's id, or this for the send-time screen. */
    public const SCREEN = 0;

    /**
     * Our own check on a message as it is sent. Never a network call.
     *
     * @return array{decision:'allow'|'flag'|'refuse', reason:string}
     */
    public static function screen(string $body): array
    {
        $lower = mb_strtolower($body);
        $phrase = null;
        foreach (SpamService::BLOCKLIST as $w) {
            if (str_contains($lower, $w)) { $phrase = $w; break; }
        }
        $links = preg_match_all('~https?://|www\.~i', $body);
        if ($phrase !== null && $links > 0) return ['decision' => 'refuse', 'reason' => "scam phrase '$phrase' with a link"];
        if ($phrase !== null) return ['decision' => 'flag', 'reason' => "phrase '$phrase'"];
        if ($links >= 3) return ['decision' => 'flag', 'reason' => "$links links"];
        // Money asked of somebody in a first message is the commonest shape of fraud here.
        if (preg_match('~\b(send|transfer|pay)\b.{0,40}\b(money|naira|₦|account number|bank|fee)\b~iu', $body)) {
            return ['decision' => 'flag', 'reason' => 'asks for money'];
        }
        return ['decision' => 'allow', 'reason' => 'clean'];
    }

    /** What a stored body reads as; a message that cannot be opened says so, never blank. */
    public static function readable(string $stored): string
    {
        return MessageCipher::open($stored) ?? 'This message cannot be read.';
    }

    public static function ready(): bool
    {
        return SchemaHas::table('gates_dm_threads') && SchemaHas::table('gates_dm_messages');
    }

    private static function now(): string { return date('Y-m-d H:i:s'); }

    /** @return array{0:int,1:int} */
    private static function pair(int $a, int $b): array { return $a < $b ? [$a, $b] : [$b, $a]; }

    public static function other(object $t, int $me): int
    {
        return (int) $t->user_lo === $me ? (int) $t->user_hi : (int) $t->user_lo;
    }

    public static function blocked(int $a, int $b): bool
    {
        if (!SchemaHas::table('gates_dm_blocks')) return false;
        return DB::table('gates_dm_blocks')->where(function ($q) use ($a, $b) {
            $q->where(fn ($w) => $w->where('user_id', $a)->where('blocked_id', $b))
              ->orWhere(fn ($w) => $w->where('user_id', $b)->where('blocked_id', $a));
        })->exists();
    }

    public static function threadBetween(int $a, int $b): ?object
    {
        [$lo, $hi] = self::pair($a, $b);
        return DB::table('gates_dm_threads')->where('user_lo', $lo)->where('user_hi', $hi)->first() ?: null;
    }

    /** A thread this member is in, or null — never somebody else's. */
    public static function threadFor(int $threadId, int $me): ?object
    {
        $t = DB::table('gates_dm_threads')->where('id', $threadId)->first();
        if (!$t || ((int) $t->user_lo !== $me && (int) $t->user_hi !== $me)) return null;
        return $t;
    }

    /** Is this a request on MY side — started by the other person and not yet accepted? */
    public static function isRequestFor(object $t, int $me): bool
    {
        return (int) $t->accepted === 0 && (int) $t->started_by !== $me;
    }

    /**
     * May $from send to $to now? Null when yes, else the sentence to show.
     * The order matters only for the sender's own faults, which they are told plainly;
     * everything about the recipient answers CANNOT.
     */
    public static function refusal(int $from, int $to, ?object $thread = null): ?string
    {
        if (!self::ready()) return 'Messages are not available yet.';
        if ($from < 1) return 'Sign in to send a message.';
        if ($to < 1 || $from === $to) return self::CANNOT;
        $me = DB::table('gates_users')->where('id', $from)->first();
        if (!$me || (string) ($me->status ?? 'active') !== 'active') return 'Sign in to send a message.';
        if ((int) ($me->dm_suspended ?? 0) === 1) return 'Your account cannot send messages. Contact support if you think this is a mistake.';
        $them = DB::table('gates_users')->where('id', $to)->first();
        if (!$them || (string) ($them->status ?? 'active') !== 'active') return self::CANNOT;
        if (self::blocked($from, $to)) return self::CANNOT;

        $thread ??= self::threadBetween($from, $to);
        if ($thread === null) {
            // A first message: they must be findable, and open to people they have not met.
            if ((int) ($them->dm_open ?? 1) !== 1) return self::CANNOT;
            if (!Handles::memberIsPublic($to) && !self::holdsAPage($to)) return self::CANNOT;
        } elseif ((int) $thread->accepted === 0 && (int) $thread->started_by === $from) {
            // A request is ONE message until they answer it.
            return 'Your message is waiting for them to accept it. You can send more once they reply.';
        }
        return null;
    }

    /** Does this account hold a nominee or profile page somebody could have found? */
    private static function holdsAPage(int $userId): bool
    {
        try {
            if (SchemaHas::table('gates_nominee_claims') && DB::table('gates_nominee_claims')->where('user_id', $userId)
                    ->where('status', \AfricaGates\Services\NomineeClaimService::ST_ACTIVE)->exists()) return true;
            $email = strtolower(trim((string) DB::table('gates_users')->where('id', $userId)->where('email_verified', 1)->value('email')));
            return $email !== '' && DB::table('gates_profiles')->whereRaw('LOWER(email) = ?', [$email])->where('status', 'approved')->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Send. Creates the conversation on a first message. Rate limits are the caller's
     * (RateLimitService), because they are per connection as well as per account.
     *
     * @return array{ok:bool, message?:string, thread_id?:int}
     */
    public static function send(int $from, int $to, string $body): array
    {
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') return ['ok' => false, 'message' => 'Write a message first.'];
        $body = mb_substr($body, 0, self::MAX_LEN);
        $screen = self::screen($body);
        if ($screen['decision'] === 'refuse') {
            return ['ok' => false, 'message' => 'That message looks like a scam, so it was not sent. If it is genuine, send it without the link.'];
        }
        $thread = self::ready() ? self::threadBetween($from, $to) : null;
        if (($why = self::refusal($from, $to, $thread)) !== null) return ['ok' => false, 'message' => $why];

        $now = self::now();
        if ($thread === null) {
            if (self::startedToday($from) >= self::NEW_PER_DAY) {
                return ['ok' => false, 'message' => 'You have started a lot of new conversations today. Try again tomorrow.'];
            }
            [$lo, $hi] = self::pair($from, $to);
            try {
                $tid = (int) DB::table('gates_dm_threads')->insertGetId(['user_lo' => $lo, 'user_hi' => $hi, 'started_by' => $from,
                    'accepted' => 0, 'last_at' => $now, 'created_at' => $now]);
            } catch (\Throwable) {
                // Both started one at the same moment: the UNIQUE pair kept one; use it.
                $thread = self::threadBetween($from, $to);
                if ($thread === null) return ['ok' => false, 'message' => 'That did not send. Try again.'];
                $tid = (int) $thread->id;
            }
        } else {
            $tid = (int) $thread->id;
            // Replying to a request IS accepting it.
            $upd = ['last_at' => $now];
            if ((int) $thread->accepted === 0 && (int) $thread->started_by !== $from) $upd['accepted'] = 1;
            DB::table('gates_dm_threads')->where('id', $tid)->update($upd);
        }
        DB::table('gates_dm_messages')->insert(['thread_id' => $tid, 'sender_id' => $from,
            'body' => MessageCipher::seal($body), 'created_at' => $now]);
        if ($screen['decision'] === 'flag' && SchemaHas::table('gates_dm_reports')) {
            // One open flag per conversation is enough for a person to look; a flag per
            // message would bury a moderator under one chatty thread.
            $open = DB::table('gates_dm_reports')->where('thread_id', $tid)->where('reporter_id', self::SCREEN)->whereNull('resolved_at')->exists();
            if (!$open) {
                DB::table('gates_dm_reports')->insert(['thread_id' => $tid, 'reporter_id' => self::SCREEN, 'reported_id' => $from,
                    'reason' => 'Flagged automatically: ' . $screen['reason'], 'created_at' => $now]);
            }
        }
        return ['ok' => true, 'thread_id' => $tid];
    }

    private static function startedToday(int $from): int
    {
        return (int) DB::table('gates_dm_threads')->where('started_by', $from)
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - 86400))->count();
    }

    /**
     * The inbox: 'chats' (accepted, or ones I started) or 'requests' (somebody new wrote to
     * me). Blocked conversations are in neither. Each row carries the other person's name,
     * picture and handle, the last message and whether it is unread.
     *
     * @return list<array<string,mixed>>
     */
    public static function inbox(int $me, string $box = 'chats', int $limit = 50): array
    {
        if (!self::ready() || $me < 1) return [];
        $q = DB::table('gates_dm_threads')->where(fn ($w) => $w->where('user_lo', $me)->orWhere('user_hi', $me));
        if ($box === 'requests') {
            $q->where('accepted', 0)->where('started_by', '!=', $me);
        } else {
            $q->where(fn ($w) => $w->where('accepted', 1)->orWhere('started_by', $me));
        }
        $threads = $q->orderByDesc('last_at')->orderByDesc('id')->limit($limit * 2)->get()->all();
        $blocked = SchemaHas::table('gates_dm_blocks')
            ? array_map('intval', DB::table('gates_dm_blocks')->where('user_id', $me)->pluck('blocked_id')->all()) : [];

        $out = [];
        foreach ($threads as $t) {
            $other = self::other($t, $me);
            if (in_array($other, $blocked, true)) continue;
            $last = DB::table('gates_dm_messages')->where('thread_id', $t->id)->orderByDesc('id')->first();
            if (!$last) continue;
            $out[] = [
                'id'      => (int) $t->id,
                'with'    => self::person($other),
                'last'    => mb_substr(self::readable((string) $last->body), 0, 120),
                'mine'    => (int) $last->sender_id === $me,
                'at'      => (string) $last->created_at,
                'unread'  => (int) $last->sender_id !== $me && $last->read_at === null,
            ];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** What the inbox and a conversation show about the other person — never an address. */
    public static function person(int $id): array
    {
        $u = DB::table('gates_users')->where('id', $id)->first();
        return [
            'id'     => $id,
            'name'   => $u ? (string) $u->name : 'A member',
            'avatar' => $u ? (string) (($u->photo_path ?? '') ?: ($u->avatar_path ?? '')) : '',
            'handle' => Handles::forMember($id),
        ];
    }

    /** @return list<array{id:int,mine:bool,body:string,at:string}> oldest first */
    public static function messages(object $t, int $me, int $limit = self::PAGE): array
    {
        $rows = DB::table('gates_dm_messages')->where('thread_id', $t->id)->orderByDesc('id')->limit($limit)->get()->all();
        $out = [];
        foreach (array_reverse($rows) as $m) {
            $out[] = ['id' => (int) $m->id, 'mine' => (int) $m->sender_id === $me, 'body' => self::readable((string) $m->body), 'at' => (string) $m->created_at];
        }
        return $out;
    }

    /**
     * Mark the other person's messages read — but NOT on a request. Instagram's rule, and a
     * safety one: a stranger must not learn their message was seen until it is accepted.
     */
    public static function markRead(object $t, int $me): void
    {
        if (self::isRequestFor($t, $me)) return;
        DB::table('gates_dm_messages')->where('thread_id', $t->id)->where('sender_id', '!=', $me)
            ->whereNull('read_at')->update(['read_at' => self::now()]);
    }

    /** Unread messages in accepted chats, plus waiting requests: the badge. */
    public static function unread(int $me): array
    {
        $out = ['chats' => 0, 'requests' => 0];
        if (!self::ready() || $me < 1) return $out;
        try {
            foreach (self::inbox($me, 'chats', 100) as $r) if ($r['unread']) $out['chats']++;
            $out['requests'] = count(self::inbox($me, 'requests', 100));
        } catch (\Throwable) {}
        return $out;
    }

    public static function accept(object $t, int $me): void
    {
        if (self::isRequestFor($t, $me)) {
            DB::table('gates_dm_threads')->where('id', $t->id)->update(['accepted' => 1]);
        }
    }

    public static function block(int $me, int $other): void
    {
        if ($me < 1 || $other < 1 || $me === $other || !SchemaHas::table('gates_dm_blocks')) return;
        DB::table('gates_dm_blocks')->insertOrIgnore(['user_id' => $me, 'blocked_id' => $other, 'created_at' => self::now()]);
    }

    public static function unblock(int $me, int $other): void
    {
        if (!SchemaHas::table('gates_dm_blocks')) return;
        DB::table('gates_dm_blocks')->where('user_id', $me)->where('blocked_id', $other)->delete();
    }

    public static function hasBlocked(int $me, int $other): bool
    {
        return SchemaHas::table('gates_dm_blocks')
            && DB::table('gates_dm_blocks')->where('user_id', $me)->where('blocked_id', $other)->exists();
    }

    /** Report a conversation: recorded for a moderator, and the reporter blocks them. */
    public static function report(object $t, int $me, string $reason): int
    {
        $other = self::other($t, $me);
        $id = (int) DB::table('gates_dm_reports')->insertGetId([
            'thread_id' => (int) $t->id, 'reporter_id' => $me, 'reported_id' => $other,
            'reason' => mb_substr(trim($reason), 0, 300) ?: null, 'created_at' => self::now(),
        ]);
        self::block($me, $other);
        return $id;
    }

    /**
     * Open reports for /admin/moderation, each with the conversation's last messages — the
     * moderator has to read what was said to decide, and nobody else can show it to them.
     *
     * @return list<array<string,mixed>>
     */
    public static function openReports(int $limit = 50): array
    {
        if (!SchemaHas::table('gates_dm_reports')) return [];
        $out = [];
        foreach (DB::table('gates_dm_reports')->whereNull('resolved_at')->orderByDesc('id')->limit($limit)->get() as $r) {
            $msgs = [];
            foreach (array_reverse(DB::table('gates_dm_messages')->where('thread_id', $r->thread_id)->orderByDesc('id')->limit(10)->get()->all()) as $m) {
                $msgs[] = ['from_reported' => (int) $m->sender_id === (int) $r->reported_id, 'body' => self::readable((string) $m->body), 'at' => (string) $m->created_at];
            }
            $reported = DB::table('gates_users')->where('id', $r->reported_id)->first();
            $out[] = [
                'id'        => (int) $r->id,
                'reason'    => (string) ($r->reason ?? ''),
                'at'        => (string) $r->created_at,
                'reporter'  => (int) $r->reporter_id === self::SCREEN ? 'The automatic check'
                    : (string) (DB::table('gates_users')->where('id', $r->reporter_id)->value('name') ?? 'A member'),
                'reported'  => $reported ? (string) $reported->name : 'A member',
                'reported_id' => (int) $r->reported_id,
                'suspended' => $reported ? (int) ($reported->dm_suspended ?? 0) === 1 : false,
                'messages'  => $msgs,
            ];
        }
        return $out;
    }

    /** A moderator's decision: close the report, and optionally stop them sending. */
    public static function resolve(int $reportId, bool $suspend): ?int
    {
        $r = DB::table('gates_dm_reports')->where('id', $reportId)->first();
        if (!$r) return null;
        DB::table('gates_dm_reports')->where('id', $reportId)->update(['resolved_at' => self::now()]);
        if ($suspend && SchemaHas::column('gates_users', 'dm_suspended')) {
            DB::table('gates_users')->where('id', $r->reported_id)->update(['dm_suspended' => 1]);
        }
        return (int) $r->reported_id;
    }

    /** Resolve a handle to the account a Message button reaches, or 0. */
    public static function recipientFor(string $handle): int
    {
        $r = Handles::resolve($handle);
        if ($r === null) return 0;
        return SocialProfile::holdersFor((string) $r['type'], (int) $r['id'])[0] ?? 0;
    }
}
