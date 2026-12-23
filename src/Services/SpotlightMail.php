<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\Accent;
use AfricaGates\Support\AwardCampaign;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\SiteUrl;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;

/**
 * TELLING THE PEOPLE THE SPOTLIGHT CELEBRATES (owner, 16 Nov 2026: "mails should be sent to
 * them"). A board somebody never sees is a board that thanks nobody.
 *
 * Three messages, each sent once, each CLAIMED before it is composed
 * (gates_spotlight_notices' UNIQUE key is the mutex, as in SupporterHonours):
 *
 *   champion    "You were Champion of the Day" (or of the Week, or of the Award), once
 *               DailyChampion has announced it. For a day: once the West Africa Time
 *               day is over — a champion named at 15:00 can still be overtaken at 23:00,
 *               and the framework's rule is to publish after the day closes
 *   mobiliser   the Monday after: "You were Mobiliser of the Week"
 *   top         the first time somebody enters the edition's top supporters
 *
 * ── EVERY MESSAGE CARRIES THE WAY OFF ────────────────────────────────────────
 * An account holder is shown with their own name and photo by default, and may ask not to
 * be. So each message says what is shown and why, and carries a signed one-tap link to be
 * taken off the Spotlight ({@see self::hideUrl()}). Somebody who has already asked is not
 * written to at all.
 *
 * ── WHO CAN BE WRITTEN TO ────────────────────────────────────────────────────
 * The address a checkout was given, or a member account's verified address. A free vote is
 * stored as a hash only, deliberately (SupporterHonours says why), so a free voter with no
 * account is celebrated on the board and simply cannot be emailed — their claim is never
 * taken, so they are not marked as told.
 */
final class SpotlightMail
{
    public const BATCH = 40;

    public static function sweep(?OtpService $mailer, ?Carbon $now = null, ?string $site = null): int
    {
        if ($mailer === null || !SchemaHas::table('gates_spotlight_notices') || !SchemaHas::column('gates_award_programmes', 'campaign_json')) return 0;
        $now ??= Carbon::now();
        $site = rtrim($site ?? SiteUrl::base(), '/');
        $sent = 0;

        try {
            $progs = DB::table('gates_award_programmes')->where('is_active', 1)->whereNotNull('campaign_json')->get(['id', 'slug', 'title', 'campaign_json']);
        } catch (\Throwable) {
            return 0;
        }
        foreach ($progs as $prog) {
            $c = AwardCampaign::of($prog);
            if (!$c['spotlight']) continue;
            $cycle = BallotGuard::currentCycleForProgramme((int) $prog->id);
            if (!$cycle) continue;
            $phase = CyclePolicy::phaseFor($cycle)->value;
            if (in_array($phase, ['upcoming', 'nominations', 'archived'], true)) continue;
            $cid = (int) $cycle->id;

            $lagos = $now->copy()->setTimezone(SupporterSpotlight::ZONE);
            // The week that has ENDED, read at its last second (the Mobiliser of the Week).
            $endOfLastWeek  = $lagos->copy()->startOfWeek(Carbon::MONDAY)->subSecond();

            // The champion is told once the day is ANNOUNCED (DailyChampion seals it the morning
            // after, once payments have settled), and told the announced name — never a live
            // reading that a refund could have changed since. The board is read again only for
            // the address, and only when it still names the same person.
            // Days, then weeks, then the award: each told once its period is announced.
            // Optional per award; switched off, nothing is claimed, so nobody is marked as told.
            if ($c['champion_email']) foreach ([...DailyChampion::due($now), ...DailyChampion::dueWeeks($now), DailyChampion::AWARD] as $day) {
                $row = DailyChampion::day($cid, $day);
                if ($row === null) continue;
                $who = DailyChampion::leaderAt($cid, $day);
                if (!$who || (string) $who['key'] !== (string) $row->person_key) continue;
                $sent += self::send($mailer, 'champion', $cid, $day, $who + ['row' => $row], $prog, $c, $site);
            }

            if ($lagos->isMonday()) {
                $w = SupporterSpotlight::build($cid, $endOfLastWeek->copy()->setTimezone(date_default_timezone_get()));
                if ($w['mobiliser']) $sent += self::send($mailer, 'mobiliser', $cid, $endOfLastWeek->format('o-\WW'), $w['mobiliser'], $prog, $c, $site);
            }

            foreach (SupporterSpotlight::build($cid, $now)['top'] as $t) {
                if ($sent >= self::BATCH) return $sent;
                $sent += self::send($mailer, 'top', $cid, 'edition', $t, $prog, $c, $site);
            }
            if ($sent >= self::BATCH) return $sent;
        }
        return $sent;
    }

    /** Claim, compose, send, record. 1 when a message went, 0 otherwise. */
    private static function send(OtpService $mailer, string $kind, int $cycleId, string $period, array $who, object $prog, array $c, string $site): int
    {
        $email = trim((string) ($who['email'] ?? ''));
        $key = (string) ($who['key'] ?? '');
        if ($key === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return 0;
        if (self::hidden($key)) return 0;
        try {
            $mine = DB::table('gates_spotlight_notices')->insertOrIgnore(['kind' => $kind, 'cycle_id' => $cycleId, 'period' => $period,
                'person_key' => $key, 'delivered' => 0, 'created_at' => Carbon::now()->toDateTimeString()]);
        } catch (\Throwable) {
            return 0;
        }
        if ($mine !== 1) return 0;

        [$subject, $html, $plain] = self::compose($kind, $who, $prog, $c, $site);
        $ok = false;
        try {
            $r = $mailer->sendBranded($email, $subject, $html, $plain, 'Awards');
            $ok = (bool) ($r['success'] ?? false);
        } catch (\Throwable $e) {
            error_log('[spotlight-mail] ' . $kind . ' send failed: ' . $e->getMessage());
        }
        try {
            DB::table('gates_spotlight_notices')->where(['kind' => $kind, 'cycle_id' => $cycleId, 'period' => $period, 'person_key' => $key])
                ->update(['delivered' => $ok ? 1 : 0]);
        } catch (\Throwable) {}
        return $ok ? 1 : 0;
    }

    /** The champion's email as saved, for a made-up champion with a gift due. @return array{0:string,1:string,2:string} */
    public static function sample(string $kind, object $prog, string $site): array
    {
        $kind = isset(DailyChampion::KINDS[$kind]) ? $kind : 'award';
        $day = match ($kind) { 'award' => DailyChampion::AWARD, 'week' => Carbon::now()->subWeek()->format('o-\WW'), default => Carbon::now()->subDay()->format('Y-m-d') };
        $row = (object) ['id' => 0, 'person_key' => 'sample', 'day' => $day, 'kind' => $kind, 'gift' => 1];
        $c = AwardCampaign::of($prog);
        $mail = self::compose('champion', ['key' => 'sample', 'name' => 'Ada Obi', 'votes' => 1240, 'for' => 'Chiamaka Eze', 'row' => $row], $prog, $c, rtrim($site, '/'));
        // The made-up champion has no page to fetch a card from, so theirs is drawn here.
        $png = (new ChampionCard())->png(['name' => 'Ada Obi', 'photo' => '', 'title' => AwardCampaign::championName($c, $kind),
            'kicker' => $c['community'] !== '' ? $c['community'] . ' is celebrating its own' : '', 'line' => 'Backing Chiamaka Eze', 'seal' => '1,240 votes',
            'foot' => ($kind === 'award' ? '' : ucfirst(DailyChampion::words($day)) . ' · ') . $prog->title]);
        if ($png !== null) $mail[1] = (string) preg_replace('~src="[^"]+/champion/[^"]+\.png"~', 'src="data:image/png;base64,' . base64_encode($png) . '"', $mail[1]);
        return $mail;
    }

    /** @return array{0:string,1:string,2:string} subject, html, plain */
    public static function compose(string $kind, array $who, object $prog, array $c, string $site): array
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $title = (string) $prog->title;
        $place = $c['community'] !== '' ? $c['community'] : $title;
        $votes = (int) ($who['votes'] ?? 0);
        $for = (string) ($who['for'] ?? '');
        $board = $site . '/vote/' . rawurlencode((string) $prog->slug) . '/spotlight';
        $off = self::hideUrl($site, (string) $who['key']);
        $named = ($who['name'] ?? null) !== null;

        $row = $who['row'] ?? null;
        $ckind = is_object($row) ? (string) ($row->kind ?? 'day') : 'day';
        $ctitle = AwardCampaign::championName($c, $ckind);
        $gave = 'You gave ' . number_format($votes) . ($votes === 1 ? ' vote' : ' votes') . ($for !== '' ? ' to ' . $for : '');
        [$subject, $lead] = match ($kind) {
            'champion'  => match ($ckind) {
                'week'  => ["You were {$place}’s {$ctitle}", $gave . ' last week. Nobody gave more, so you’re the ' . $ctitle . ' in ' . $title . '. Thank you.'],
                'award' => ["You are {$place}’s {$ctitle}", $gave . ' in ' . $title . '. Nobody gave more, so you’re the ' . $ctitle . '. Thank you.'],
                default => ["You were {$place}’s {$ctitle}", $gave . ' yesterday. Nobody gave more, so you’re the ' . $ctitle . ' in ' . $title . '. Thank you.'],
            },
            'mobiliser' => ["You were {$place}’s Mobiliser of the Week",
                            number_format((int) ($who['people'] ?? 0)) . ((int) ($who['people'] ?? 0) === 1 ? ' person' : ' people') . ' voted through your link last week. Nobody brought more, so you’re Mobiliser of the Week in ' . $title . '. Thank you.'],
            default     => ["You’re in the Supporter Spotlight for {$title}",
                            $gave . '. That puts you at number ' . (int) ($who['rank'] ?? 0) . ' among our supporters in ' . $title . '. Thank you.'],
        };
        // The host's own words, where they have written them (AwardCampaign::CHAMPIONS).
        if ($kind === 'champion') {
            $facts = AwardCampaign::facts($c, $ckind, is_object($row) ? DailyChampion::words((string) $row->day) : '', $who['name'] ?? null, $votes, $title);
            if (($c['email_subject'] ?? '') !== '') $subject = trim((string) preg_replace('/\s+/u', ' ', AwardCampaign::fill($c['email_subject'], $facts)));
            if (($c['email_message'] ?? '') !== '') $lead = AwardCampaign::fill($c['email_message'], $facts);
        }
        $shown = $named
            ? ((int) ($who['uid'] ?? 0) > 0
                ? 'We show your name' . (($who['photo'] ?? null) ? ' and photo' : '') . ' from your Africa GATES account on the vote page, so people can thank you.'
                : 'Your name is on the vote page because you said we could show it.')
            : 'We haven’t shown your name, because you didn’t ask us to.';

        // The champion's own extras: the announcement to share, and — once per campaign — the
        // gift, with the code to quote and where to send it (AwardCampaign, DailyChampion).
        $extraH = ''; $extraP = '';
        if ($kind === 'champion' && is_object($row)) {
            $page = $site . '/vote/' . rawurlencode((string) $prog->slug) . '/champion/' . $row->day;
            $extraH .= '<p style="margin:20px 0 0"><a href="' . $e($page) . '"><img src="' . $e($page) . '.png" width="512" alt="' . $e('Your card: ' . $ctitle . ', ' . number_format($votes) . ($votes === 1 ? ' vote' : ' votes')) . '" style="display:block;width:100%;max-width:512px;height:auto;border:0;border-radius:12px"></a></p>';
            $extraP .= "See your page and share your card: " . $page . "\n\n";
            if ((int) $row->gift === 1) {
                $code = DailyChampion::code($row);
                $claim = AwardCampaign::claimLink($c, $ctitle . ': claiming my gift ' . $code);
                $gifts = $c[['day' => 'champion_gifts', 'week' => 'week_gifts', 'award' => 'award_gifts'][$ckind] ?? 'champion_gifts'] ?? [];
                $collect = trim((string) ($c['claim_note'] ?? ''));
                $how = $claim ? ' Send it to us to get your gift: ' . $claim['label'] . '.' : ($collect !== '' ? '' : ' Keep it safe. We’ll get in touch about your gift.'); // the host's own instructions stand alone
                $extraH .= '<div style="margin:20px 0 0;padding:20px;background:' . Accent::hex('gold-wash') . ';border:1px solid ' . Accent::hex('gold-edge') . ';border-radius:12px">'
                         . ($gifts ? '<p style="margin:0;font-size:16px;line-height:1.6;color:' . Accent::hex('ink') . '"><strong>Your prize as ' . $e($ctitle) . '</strong></p><ul style="margin:6px 0 0;padding-left:20px;font-size:16px;line-height:1.6;color:' . Accent::hex('ink') . '">'
                              . implode('', array_map(static fn ($g) => '<li>' . $e((string) $g) . '</li>', $gifts)) . '</ul>' : '')
                         . '<p style="margin:' . ($gifts ? '14px' : '0') . ' 0 0;font-size:14px;line-height:1.5;color:' . Accent::hex('ink-2') . '">Your claim code</p>'
                         . '<p style="margin:2px 0 0;font-family:Consolas,monospace;font-weight:700;font-size:20px;line-height:1.4;color:' . Accent::hex('ink') . '">' . $e($code) . '</p>'
                         . ($how !== '' ? '<p style="margin:8px 0 0;font-size:15px;line-height:1.6;color:' . Accent::hex('ink-2') . '">' . $e(trim($how)) . '</p>' : '')
                         . ($collect !== '' ? '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . Accent::hex('ink-2') . '">' . nl2br($e($collect), false) . '</p>' : '')
                         . '</div>';
                $extraP .= ($gifts ? "Your prize as {$ctitle}:\n- " . implode("\n- ", $gifts) . "\n\n" : '') . 'Your claim code is ' . $code . '.' . $how . "\n\n" . ($collect !== '' ? $collect . "\n\n" : '');
            } else {
                $extraH .= '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . Accent::hex('ink-2') . '">You already have this gift from an earlier win, so there isn’t a second one. This moment is still yours to share.</p>';
                $extraP .= "You already have this gift from an earlier win, so there isn’t a second one. This moment is still yours to share.\n\n";
            }
        }

        [$ink, $ink2, $go, $on, $soft] = [Accent::hex('ink'), Accent::hex('ink-2'), Accent::hex('green'), Accent::hex('surface'), Accent::hex('soft')];
        $html = '<h1 style="margin:0;font-family:Helvetica,Arial,sans-serif;font-weight:700;font-size:24px;line-height:30px;color:' . $ink . '">' . $e($subject) . '</h1>'
              . implode('', array_map(static fn (string $p): string => '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . $ink2 . '">' . nl2br($e(trim($p)), false) . '</p>',
                    preg_split('/\R\s*\R/u', $lead) ?: [$lead]))
              . $extraH
              . ($c['rally'] !== '' ? '<p style="margin:13px 0 0;font-size:16px;line-height:1.6;color:' . $ink . '"><strong>' . $e($c['rally']) . '</strong></p>' : '')
              . '<p style="text-align:center;margin:24px 0"><a href="' . $e($page ?? $board) . '" style="display:inline-block;padding:13px 28px;background:' . $go . ';color:' . $on . ';border-radius:999px;font-weight:700;text-decoration:none;font-size:16px">' . (isset($page) ? 'Share your card' : 'See the Spotlight') . '</a></p>'
              . '<p style="margin:0;font-size:13px;line-height:1.6;color:' . $soft . '">' . $e($shown) . ' Don’t want to be on it? <a href="' . $e($off) . '" style="color:' . $ink2 . '">Take me off the Spotlight</a>.</p>';
        $plain = $subject . "\n\n" . $lead . "\n\n" . $extraP . ($c['rally'] !== '' ? $c['rally'] . "\n\n" : '')
               . 'See the Spotlight: ' . $board . "\n\n" . $shown . "\nDon’t want to be on it? Take me off the Spotlight: " . $off;
        return [$subject, $html, $plain];
    }

    /** The signed, one-tap way off the Spotlight. */
    public static function hideUrl(string $site, string $key): string
    {
        return rtrim($site, '/') . '/spotlight/hide?k=' . rawurlencode($key) . '&t=' . EmailOptOut::sign($key, 'spotlight-hide');
    }

    public static function validHide(string $key, string $token): bool
    {
        return $key !== '' && $token !== '' && hash_equals(EmailOptOut::sign($key, 'spotlight-hide'), $token);
    }

    private static function hidden(string $key): bool
    {
        try {
            return SchemaHas::table('gates_spotlight_hidden') && DB::table('gates_spotlight_hidden')->where('person_key', $key)->exists();
        } catch (\Throwable) {
            return true;
        }
    }
}
