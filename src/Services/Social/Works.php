<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A member's WORKS — Pulse posts they marked "this is my work" — and the person who
 * verifies each one (owner, Dec 2026: "people should be able to post more of their works
 * (AI moderates)" and "when AI verifies a work, people still have to do a final
 * verification").
 *
 * Two checks, in order, and only the second one awards the mark:
 *   1. The machine: the moderation classifier every Pulse post already passes (SpamService,
 *      heuristics then the AI model for the borderline). It decides whether the POST is
 *      published, exactly as for any post. Nothing new is sent to any provider for a work.
 *   2. A person: a moderator reads the work, sees the machine's verdict beside it, and
 *      verifies it or declines it. Only a verified work is listed under "Works" on a profile.
 *
 * Why the person is not optional: a work on a profile reads as "this platform checked this",
 * and a classifier can say a post is clean, not that the person who posted it made the
 * thing in it. Declining never hides the post itself — it stays on the Pulse as an ordinary
 * post, because "not verified as your work" is not "removed".
 */
final class Works
{
    public const PENDING  = 'pending';
    public const VERIFIED = 'verified';
    public const DECLINED = 'declined';
    public const STATES   = [self::PENDING, self::VERIFIED, self::DECLINED];

    public static function ready(): bool
    {
        return SchemaHas::column('gates_threads', 'work_state');
    }

    /** Mark a freshly posted thread as a work awaiting a person. */
    public static function submit(int $threadId): void
    {
        if ($threadId < 1 || !self::ready()) return;
        $row = ['work_state' => self::PENDING];
        if (SchemaHas::column('gates_threads', 'is_work')) $row['is_work'] = 1;
        DB::table('gates_threads')->where('id', $threadId)->update($row);
    }

    /**
     * Works waiting for a person, oldest first, with the machine's verdict beside each.
     * Only posts that are LIVE (approved, locked) or held (quarantined) — a rejected or deleted
     * post is not a work anybody should verify. These are the words gates_threads.status can
     * hold; a filter on any other word is zero rows on MySQL, silently (CLAUDE.md).
     *
     * @return list<array<string,mixed>>
     */
    public static function queue(int $limit = 50): array
    {
        if (!self::ready()) return [];
        $out = [];
        foreach (DB::table('gates_threads')->where('work_state', self::PENDING)
                     ->whereIn('status', ['approved', 'locked', 'quarantined'])
                     ->orderBy('id')->limit($limit)->get() as $t) {
            $out[] = [
                'id'     => (int) $t->id,
                'slug'   => (string) ($t->slug ?? ''),
                'author' => (string) ($t->author_name ?? 'A member'),
                'body'   => mb_substr((string) ($t->body ?? ''), 0, 500),
                'media'  => (string) ($t->media_type ?? ''),
                'at'     => (string) ($t->created_at ?? ''),
                // The machine's word, as the moderator should read it: advisory.
                'machine' => (string) $t->status === 'quarantined'
                    ? 'The automatic check held it for review'
                    : 'The automatic check passed it',
                'score' => isset($t->ai_score) ? round((float) $t->ai_score, 2) : null,
            ];
        }
        return $out;
    }

    /** A person's decision. Returns the author's account id, or null when there was nothing to decide. */
    public static function decide(int $threadId, bool $verify, int $adminId): ?int
    {
        if (!self::ready()) return null;
        $t = DB::table('gates_threads')->where('id', $threadId)->where('work_state', self::PENDING)->first();
        if (!$t) return null;
        // Verifying a work that is still held would put an unreviewed post on a profile, so a
        // verify also approves the post: the moderator has just read it.
        $row = ['work_state' => $verify ? self::VERIFIED : self::DECLINED,
                'work_checked_by' => $adminId ?: null, 'work_checked_at' => date('Y-m-d H:i:s')];
        if ($verify && (string) $t->status === 'quarantined') $row['status'] = 'approved';
        DB::table('gates_threads')->where('id', $threadId)->update($row);
        return (int) ($t->author_user_id ?? 0);
    }

    /** @return list<int> a member's verified works, newest first */
    public static function verifiedIds(int $userId, int $limit = 30): array
    {
        if ($userId < 1 || !self::ready()) return [];
        return array_map('intval', DB::table('gates_threads')->where('author_user_id', $userId)
            ->where('work_state', self::VERIFIED)->whereIn('status', ['approved', 'locked'])
            ->orderByDesc('id')->limit($limit)->pluck('id')->all());
    }

    public static function pendingCount(int $userId): int
    {
        if ($userId < 1 || !self::ready()) return 0;
        return (int) DB::table('gates_threads')->where('author_user_id', $userId)->where('work_state', self::PENDING)->count();
    }
}
