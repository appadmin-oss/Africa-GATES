<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A Pulse post written by staff AS Africa GATES (owner, Dec 2026: "post messages as Africa
 * GATES to promote love exchanges and people's asks").
 *
 * The house voice is a FLAG (`gates_threads.is_official`), written only here and only from
 * an admin route. It is never inferred from `author_name`: any member can register as
 * "Africa GATES", and a mark drawn from a name is a mark anybody can wear.
 *
 * It is a Pulse post like any other — same feed, replies, reactions and share — so there is
 * no second thing to moderate. It skips the spam filter because a member of staff wrote it
 * from the console, and the console's audit log records who.
 *
 * Love Exchange is a separate module the host may not query (LexBoundaryTest), so a post
 * about an offer or an ask carries the words and the link staff write — nothing here reads
 * the module's tables.
 */
final class OfficialPost
{
    public const NAME = 'Africa GATES';
    public const MAX_LEN = 2000;
    /** key => the label drawn on the card */
    public const KINDS = [
        'news'          => 'Announcement',
        'love_exchange' => 'Love Exchange',
        'ask'           => 'An ask',
    ];

    public static function ready(): bool
    {
        return SchemaHas::column('gates_threads', 'is_official');
    }

    public static function label(string $kind): string
    {
        return self::KINDS[$kind] ?? '';
    }

    /** @return array{ok:bool, message?:string, id?:int, slug?:string} */
    public static function publish(string $body, string $kind): array
    {
        if (!self::ready()) return ['ok' => false, 'message' => 'Run the latest database update first (2027_06_29_work_verification).'];
        $body = trim(str_replace("\r\n", "\n", $body));
        if ($body === '') return ['ok' => false, 'message' => 'Write the post first.'];
        if (!isset(self::KINDS[$kind])) $kind = 'news';
        $body = mb_substr($body, 0, self::MAX_LEN);

        $first = trim((string) strtok($body, "\n"));
        $title = mb_strlen($first) > 80 ? rtrim(mb_substr($first, 0, 79)) . '…' : $first;
        $slug = \AfricaGates\Support\Slug::make(mb_substr($title, 0, 60)) ?: 'africa-gates';
        $slug = mb_substr($slug, 0, 60) . '-' . bin2hex(random_bytes(3));
        $now = date('Y-m-d H:i:s');
        $id = (int) DB::table('gates_threads')->insertGetId([
            'slug' => $slug, 'title' => $title, 'body' => $body,
            'author_name' => self::NAME,
            // No person's address: a house post has none. A fixed hash, so the NOT NULL
            // column holds a value that can never collide with a member's.
            'author_email_hash' => hash('sha256', 'house:africa-gates'),
            'author_user_id' => null,
            'status' => 'approved', 'is_official' => 1, 'official_kind' => $kind,
            'last_activity' => $now, 'created_at' => $now,
        ]);
        return ['ok' => true, 'id' => $id, 'slug' => $slug];
    }
}
