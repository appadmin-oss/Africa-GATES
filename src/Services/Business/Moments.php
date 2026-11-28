<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\BallotGuard;
use AfricaGates\Services\NomineeMilestones;
use AfricaGates\Services\NomineePortrait;
use AfricaGates\Services\OtpService;
use AfricaGates\Services\Recognitions;
use AfricaGates\Services\StandingsService;
use AfricaGates\Support\Accent;
use AfricaGates\Support\BroadcastLog;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\SiteUrl;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * A NOMINEE'S MOMENTS — "100 people voted for me", "top 3", "on the shortlist", "I won" — each
 * as a card sized for a status and a feed, a caption in their own voice, one-tap share links,
 * and an email telling them it is ready (owner, phase 2).
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * WHERE A MOMENT COMES FROM — AND THE TWO SOURCES IT MAY NOT COME FROM
 * ══════════════════════════════════════════════════════════════════════════════
 *
 *   · supporters (`people`, NomineeMilestones::PEOPLE) — counted by VoterReach: PEOPLE, so a
 *     bought bundle is one person, as everywhere a nominee's support is counted;
 *   · `top3` / `lead` — recorded by NomineeMilestones from the public tally, and shareable
 *     ONLY while voting is open AND StandingsService says it is still true now. The ballot
 *     prints rank and totals to anybody, so this says nothing the public cannot see — and a
 *     "Top 3" card posted after the nominee has dropped to fifth is a claim the platform made
 *     that stopped being true;
 *   · `shortlist` — a PUBLISHED shortlist (ShortlistService), recorded by the same sweep;
 *   · `winner` / `runner_up` / `finalist` — from {@see Recognitions} ONLY: the sealed, released,
 *     withdrawable record. Never `gates_nominees.status`, never today's recomputation.
 *
 * Contained by {@see PressKit::nominee()}: the sandbox has no moments, no cards and no mail.
 *
 * ── THE EMAIL: CLAIMED BEFORE IT IS SENT ─────────────────────────────────────
 *
 * {@see sweep()} runs on every maintenance tick and two ticks can overlap. Each moment is
 * claimed in `gates_broadcast_log` under `moment:{nominee}:{kind}-{value}` before the send,
 * so the UNIQUE (campaign, address) decides who sends it: once per moment, ever. One moment
 * per nominee per tick (the biggest), so a nominee who passes three thresholds in a morning
 * hears about them over three ticks rather than in three emails at once.
 */
final class Moments
{
    /** A moment older than this is recorded but not announced: it is no longer news. */
    public const FRESH_HOURS = 72;

    public const KINDS = ['people', 'top3', 'lead', 'shortlist', 'finalist', 'runner_up', 'winner'];

    /** @return list<array<string,mixed>> newest first */
    public static function forNominee(int $nomineeId, ?string $site = null): array
    {
        $n = PressKit::nominee($nomineeId);
        if ($n === null) return [];
        $raw = [];
        foreach (NomineeMilestones::forNominee($nomineeId) as $m) {
            if (in_array((string) $m->kind, ['people', 'top3', 'lead', 'shortlist'], true)) {
                $raw[(string) $m->kind . '-' . (int) $m->value] = [(string) $m->kind, (int) $m->value, (string) $m->reached_at, (int) ($m->quiet ?? 0) === 1];
            }
        }
        foreach (Recognitions::forNominee($nomineeId)['active'] as $r) {
            $k = (string) ($r['standing'] ?? '');
            if (in_array($k, ['winner', 'runner_up', 'finalist'], true)) $raw[$k . '-1'] = [$k, 1, (string) ($r['issued_at'] ?? ''), false];
        }
        $race = null;
        $out = [];
        foreach ($raw as [$kind, $value, $at, $quiet]) {
            if (in_array($kind, ['top3', 'lead'], true)) {
                $race ??= self::race($n);
                if (!($race[$kind] ?? false)) continue;
            }
            // `quiet`: recorded on the sweep's first look at an edition — already true before
            // anybody was watching, so it is shown here but never announced as news.
            $out[] = self::shape($n, $kind, $value, $at, $site) + ['quiet' => $quiet];
        }
        usort($out, static fn ($a, $b) => [self::weight($b['kind'], $b['value']), $b['at']] <=> [self::weight($a['kind'], $a['value']), $a['at']]);
        return $out;
    }

    /** One moment, only if the record holds it today. */
    public static function find(int $nomineeId, string $kind, int $value, ?string $site = null): ?array
    {
        foreach (self::forNominee($nomineeId, $site) as $m) {
            if ($m['kind'] === $kind && $m['value'] === $value) return $m;
        }
        return null;
    }

    /** The card for a moment, or null when there is no such moment (a 404, never a drawing). */
    public static function png(int $nomineeId, string $kind, int $value, string $format): ?string
    {
        if (!isset(MomentCard::FORMATS[$format])) return null;
        $m = self::find($nomineeId, $kind, $value);
        $n = $m ? PressKit::nominee($nomineeId) : null;
        if ($m === null || $n === null) return null;
        $photo = (string) (NomineePortrait::gallery($nomineeId, (string) ($n->photo_path ?? ''), 1)[0] ?? '');
        $site = (string) (parse_url(SiteUrl::base(), PHP_URL_HOST) ?: 'africagates');
        return (new MomentCard())->draw(['photo' => $photo, 'name' => (string) $n->name, 'title' => $m['title'],
            'sub' => (string) $n->category, 'kicker' => PressKit::edition($n),
            'foot' => in_array($kind, ['winner', 'runner_up', 'finalist'], true) ? 'Thank you to everybody who backed me' : 'Thank you for backing me',
            'link' => $site . NomineeUrl::of((string) $n->programme_slug, $nomineeId, (string) $n->name)], $format);
    }

    /**
     * Email each nominee their newest unannounced moment. Returns how many went.
     *
     * @param callable|null $send fn(string $to, string $subject, string $html, string $plain): bool — tests
     */
    public static function sweep(?OtpService $mailer, ?Carbon $now = null, ?callable $send = null, ?string $site = null): int
    {
        if ($mailer === null && $send === null) return 0;
        $now ??= Carbon::now();
        $since = $now->copy()->subHours(self::FRESH_HOURS)->toDateTimeString();
        $ids = [];
        try {
            if (NomineeMilestones::ready()) {
                foreach (DB::table('gates_nominee_milestones')->where('nominee_id', '>', 0)->where('quiet', 0)->where('reached_at', '>=', $since)
                             ->distinct()->pluck('nominee_id') as $id) $ids[(int) $id] = true;
            }
            if (SchemaHas::table('gates_recognitions')) {
                foreach (DB::table('gates_recognitions')->whereNull('withdrawn_at')->whereNotNull('recipient_nominee_id')->where('issued_at', '>=', $since)
                             ->distinct()->pluck('recipient_nominee_id') as $id) $ids[(int) $id] = true;
            }
        } catch (\Throwable) {
            return 0;
        }
        $sent = 0;
        foreach (array_keys($ids) as $nid) {
            $to = Enquiries::recipient('nominee', $nid);
            if ($to === '') continue;
            foreach (self::forNominee($nid, $site) as $m) {
                if ($m['quiet'] || $m['at'] < $since) continue;
                $key = 'moment:' . $nid . ':' . $m['kind'] . '-' . $m['value'];
                // Claimed FIRST: the UNIQUE (campaign, address) is what makes it once.
                if (!BroadcastLog::claim($key, $to, $nid)) continue;
                [$subject, $html, $plain] = self::compose($m, $site);
                $ok = false;
                try {
                    $ok = $send ? (bool) $send($to, $subject, $html, $plain)
                                : (($mailer->sendBranded($to, $subject, $html, $plain, 'Awards')['success'] ?? false) === true);
                } catch (\Throwable $e) {
                    error_log('[moments] send failed: ' . $e->getMessage());
                }
                if ($ok) {
                    BroadcastLog::settle($key, $to, true);
                    $sent++;
                } else {
                    // Not said is not sent: free it so a later tick can try again.
                    BroadcastLog::release($key, $to);
                }
                break;   // one per nominee per tick
            }
        }
        return $sent;
    }

    /** @return array{0:string,1:string,2:string} */
    public static function compose(array $m, ?string $site = null): array
    {
        $x = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $site = rtrim($site ?? SiteUrl::base(), '/');
        $page = $site . '/account/nomination/' . (int) $m['nominee_id'] . '#nm-moments';
        $subject = 'Ready to post: ' . $m['words'];
        $lead = 'We made you a card for it, sized for your WhatsApp status and your feed, with a caption you can post as it is or change.';
        [$ink, $ink2, $go, $on] = [Accent::hex('ink'), Accent::hex('ink-2'), Accent::hex('green'), Accent::hex('surface')];
        $html = '<h1 style="margin:0;font-family:Helvetica,Arial,sans-serif;font-weight:700;font-size:24px;line-height:30px;color:' . $ink . '">' . $x($m['words']) . '</h1>'
              . '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . $ink2 . '">' . $x($lead) . '</p>'
              . '<blockquote style="margin:16px 0 0;padding:4px 0 4px 16px;border-left:3px solid ' . Accent::hex('line') . ';font-size:16px;line-height:1.6;color:' . $ink . '">' . $x($m['caption']) . '</blockquote>'
              . '<p style="text-align:center;margin:24px 0"><a href="' . $x($page) . '" style="display:inline-block;padding:13px 28px;background:' . $go . ';color:' . $on . ';border-radius:999px;font-weight:700;text-decoration:none;font-size:16px">Get your card</a></p>';
        $plain = $m['words'] . "\n\n" . $lead . "\n\n" . $m['caption'] . "\n\nGet your card: " . $page;
        return [$subject, $html, $plain];
    }

    /** @return array<string,mixed> */
    private static function shape(object $n, string $kind, int $value, string $at, ?string $site): array
    {
        $site = rtrim($site ?? SiteUrl::base(), '/');
        $url = $site . NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name);
        $cat = (string) $n->category; $award = PressKit::edition($n);
        [$title, $words, $caption] = match ($kind) {
            'people'    => [number_format($value) . ' supporters', $n->name . ' has passed ' . number_format($value) . ' supporters',
                            number_format($value) . ' people have now backed me in ' . $cat . ', ' . $award . '. Thank you. If you have not voted yet: ' . $url],
            'top3'      => ['Top 3', $n->name . ' is in the top 3 of ' . $cat,
                            'I am in the top 3 of ' . $cat . ' at ' . $award . ' right now. Every vote counts: ' . $url],
            'lead'      => ['In the lead', $n->name . ' is leading ' . $cat,
                            'I am leading ' . $cat . ' at ' . $award . ' right now. Help me hold it: ' . $url],
            'shortlist' => ['Shortlisted', $n->name . ' made the shortlist for ' . $cat,
                            'I have made the shortlist for ' . $cat . ' at ' . $award . '. Thank you for backing me: ' . $url],
            'finalist'  => ['Finalist', $n->name . ' is a finalist in ' . $cat,
                            'I was named a finalist in ' . $cat . ' at ' . $award . '. Thank you to everybody who backed me: ' . $url],
            'runner_up' => ['Runner-up', $n->name . ' was named runner-up in ' . $cat,
                            'I was named runner-up in ' . $cat . ' at ' . $award . '. Thank you to everybody who backed me: ' . $url],
            default     => ['Winner', $n->name . ' won ' . $cat,
                            'I won ' . $cat . ' at ' . $award . '. Thank you to everybody who backed me: ' . $url],
        };
        $card = NomineeUrl::of((string) $n->programme_slug, (int) $n->id, (string) $n->name) . '/moment/' . $kind . '-' . $value;
        $enc = rawurlencode($caption);
        return ['nominee_id' => (int) $n->id, 'kind' => $kind, 'value' => $value, 'at' => $at, 'title' => $title, 'words' => $words, 'caption' => $caption,
                'cards' => ['status' => $card . '-status.png', 'square' => $card . '-square.png'],
                'share' => ['whatsapp' => 'https://wa.me/?text=' . $enc, 'x' => 'https://x.com/intent/post?text=' . $enc,
                            'facebook' => 'https://www.facebook.com/sharer/sharer.php?u=' . rawurlencode($url)]];
    }

    /** Is the race moment still true, from the public tally, while voting is open? */
    private static function race(object $n): array
    {
        try {
            if (!(BallotGuard::stateForCategory((int) $n->category_id)['is_voting_open'] ?? false)) return ['top3' => false, 'lead' => false];
            $s = (new StandingsService())->forNominee((int) $n->id, (int) $n->category_id);
        } catch (\Throwable) {
            return ['top3' => false, 'lead' => false];
        }
        return ['top3' => (bool) ($s['is_top_three'] ?? false) && (int) ($s['field'] ?? 0) >= 4,
                'lead' => (bool) ($s['is_leader'] ?? false) && !($s['shared_top'] ?? false) && (int) ($s['field'] ?? 0) >= 2];
    }

    private static function weight(string $kind, int $value): int
    {
        return match ($kind) { 'winner' => 9_000_000, 'runner_up' => 8_000_000, 'finalist' => 7_000_000, 'lead' => 3_000_000,
                               'top3' => 2_000_000, 'shortlist' => 1_000_000, default => $value };
    }
}
