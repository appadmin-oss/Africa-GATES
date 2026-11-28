<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\AiGateway;
use AfricaGates\Services\AiService;
use AfricaGates\Services\RateLimitService;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A PRESS RELEASE AND THREE POSTS, WRITTEN FROM A NOMINEE'S OWN RECORDED FACTS — by a model
 * where one is configured, by the template where not, and by the template whenever the model
 * says something the facts do not hold.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * THE CHECK IS THE FEATURE
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * A nominee posts this under their own name and a journalist copies it into print, so the one
 * failure that matters is a sentence the platform cannot stand behind: "award-winning", "one of
 * 5,000 entrants", "named a finalist" for somebody who was not. Every text the model returns —
 * the headline, each paragraph, each post — goes through {@see PressKit::unsupported()} (numbers
 * AND award claims the recorded standing does not support). One failing text rejects the WHOLE
 * answer: a release that is right except for its headline is not a release anybody should post.
 * A rejected answer is not stored, and the page shows the template, saying which it is.
 *
 * The stored answer is checked AGAIN on the way out ({@see view()}), against today's facts: a
 * release written while the nominee was "Nominated" that says "shortlisted" is fine once the
 * shortlist is published and not before, and a recognition later withdrawn takes its words with
 * it. A change of facts (`facts_hash`) retires the stored answer outright.
 *
 * ── WHO MAY ASK, AND HOW OFTEN ───────────────────────────────────────────────
 *
 * Only the nominee, from their own page, and {@see perDay()} times a day (/admin/settings,
 * floored on the read). The public press page never calls a model: it shows the stored answer
 * or the template, so a crawler walking every press page costs nothing.
 */
final class PressWriter
{
    public const CAPABILITY = 'nominee.press_writer';
    public const SETTING_PER_DAY = 'press_ai_per_day';
    public const DEFAULT_PER_DAY = 3;

    public const POSTS = ['whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'x' => 'X'];
    private const POST_MAX = ['whatsapp' => 700, 'instagram' => 900, 'x' => 280];

    public static function ready(): bool
    {
        return SchemaHas::table('gates_nominee_press');
    }

    /** How many times a day a nominee may ask — the one reader of the setting. */
    public static function perDay(): int
    {
        try {
            $v = trim((string) (DB::table('gates_settings')->where('key_name', self::SETTING_PER_DAY)->value('value') ?? ''));
        } catch (\Throwable) {
            return self::DEFAULT_PER_DAY;
        }
        return $v !== '' && ctype_digit($v) ? max(1, min(20, (int) $v)) : self::DEFAULT_PER_DAY;
    }

    /** Is a model there to ask at all? Said plainly on both pages when it is not. */
    public static function available(?AiService $ai = null): bool
    {
        try {
            return AiGateway::globallyEnabled() && AiGateway::capabilityEnabled(self::CAPABILITY) && ($ai ?? AiService::boot())->configured();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * What to show: the stored model answer when it still passes against today's facts, else
     * the template.
     *
     * @param list<array{label:string, value:string}> $facts
     * @return array{release:array{headline:string, paragraphs:list<string>, text:string}, posts:array<string,string>, ai:bool}
     */
    public static function view(object $n, ?array $biz, array $facts): array
    {
        $stored = self::stored((int) $n->id, $facts);
        if ($stored !== null) return $stored + ['ai' => true];
        return ['release' => PressKit::release($n, $biz, $facts), 'posts' => self::templatePosts($n, $facts), 'ai' => false];
    }

    /**
     * Ask the model, once, counted against the day's allowance.
     *
     * @param list<array{label:string, value:string}> $facts
     * @return array{ok:bool, error?:string, ai?:bool}
     */
    public static function write(object $n, ?array $biz, array $facts, ?AiGateway $gw = null, ?RateLimitService $limiter = null): array
    {
        if (!self::ready()) return ['ok' => false, 'error' => 'Writing with AI is not set up on this site yet.'];
        $limiter ??= new RateLimitService();
        if (!$limiter->check('nominee:' . (int) $n->id, 'press_ai', self::perDay(), 86400)) {
            return ['ok' => false, 'error' => 'That is today’s ' . self::perDay() . ' tries used. Your last version is kept; try again tomorrow.'];
        }
        $lines = [];
        foreach ($facts as $r) $lines[] = $r['label'] . ': ' . $r['value'];
        $r = ($gw ?? new AiGateway())->run(self::CAPABILITY, [
            'system' => 'You write publicity for a nominee in an African awards programme, from FACTS only. '
                . 'Return JSON: {"headline": string, "paragraphs": [2 to 4 strings], "whatsapp": string, "instagram": string, "x": string}. '
                . 'The press release is third person, plain and factual, under 250 words. The three posts are first person, in the nominee\'s voice, '
                . 'warm and short: WhatsApp under 600 characters and ending with the vote page link; Instagram under 800 characters, no link, '
                . 'at most three hashtags; X under 260 characters including the vote page link. '
                . 'Use ONLY the facts. Do not state any number, date, count or ranking that is not in the facts. '
                . 'Use the words won, winner, runner-up, finalist or shortlisted ONLY if the Standing or Shortlist fact says exactly that. '
                . 'Never say "award-winning". No quotations attributed to anybody.',
            'user'   => implode("\n", $lines),
            'json'   => true,
            'subject_type' => 'nominee', 'subject_id' => (int) $n->id,
            'schema' => static fn (string $raw): ?array => self::accept($raw, $facts),
        ]);
        if (!$r->ok || !is_array($r->value)) {
            return ['ok' => false, 'ai' => false, 'error' => self::available() ? 'The AI answer did not pass our fact check, so your page keeps the version written from your facts. You can try again.'
                                                                    : 'Writing with AI is not set up on this site. Your page uses the version written from your facts.'];
        }
        try {
            DB::table('gates_nominee_press')->updateOrInsert(['nominee_id' => (int) $n->id],
                ['facts_hash' => self::hash($facts), 'body_json' => json_encode($r->value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'That could not be saved just now.'];
        }
        return ['ok' => true, 'ai' => true];
    }

    /**
     * A model's answer, accepted only whole: every field present, plain text, within length,
     * and nothing in any of it that the facts do not hold.
     *
     * @param list<array{label:string, value:string}> $facts
     * @return array{release:array{headline:string, paragraphs:list<string>, text:string}, posts:array<string,string>}|null
     */
    public static function accept(string|array $raw, array $facts): ?array
    {
        $d = is_array($raw) ? $raw : json_decode(trim(preg_replace('/^```(?:json)?|```$/m', '', $raw) ?? ''), true);
        if (!is_array($d)) return null;
        $clean = static fn ($v, int $max): ?string => is_string($v) && ($t = trim(strip_tags($v))) !== '' && mb_strlen($t) <= $max ? $t : null;
        $headline = $clean($d['headline'] ?? ($d['release']['headline'] ?? null), 200);
        $paras = [];
        foreach ((array) ($d['paragraphs'] ?? ($d['release']['paragraphs'] ?? [])) as $p) {
            $p = $clean($p, 1200);
            if ($p === null) return null;
            $paras[] = $p;
        }
        if ($headline === null || count($paras) < 1 || count($paras) > 6) return null;
        $posts = [];
        foreach (self::POST_MAX as $k => $max) {
            $p = $clean($d[$k] ?? ($d['posts'][$k] ?? null), $max);
            if ($p === null) return null;
            $posts[$k] = $p;
        }
        foreach (array_merge([$headline], $paras, array_values($posts)) as $t) {
            if (PressKit::unsupported($t, $facts) !== []) return null;
        }
        return ['release' => ['headline' => $headline, 'paragraphs' => $paras, 'text' => $headline . "\n\n" . implode("\n\n", $paras)], 'posts' => $posts];
    }

    /** The posts without a model: from the facts, in the nominee's voice. @return array<string,string> */
    public static function templatePosts(object $n, array $facts): array
    {
        $f = [];
        foreach ($facts as $r) $f[$r['label']] = $r['value'];
        $cat = $f['Category'] ?? ''; $award = $f['Award'] ?? ''; $url = $f['Vote page'] ?? '';
        $line = match ($f['Standing'] ?? 'Nominated') {
            'Winner'    => 'I won ' . $cat . ' at the ' . $award . '.',
            'Runner-up' => 'I was named runner-up in ' . $cat . ' at the ' . $award . '.',
            'Finalist'  => 'I was named a finalist in ' . $cat . ' at the ' . $award . '.',
            default     => 'I have been nominated for ' . $cat . ' in the ' . $award . '.',
        };
        $biz = ($f['Business'] ?? '') !== '' ? ' ' . $f['Business'] . (($f['What they do'] ?? '') !== '' ? ': ' . rtrim($f['What they do'], '.') : '') . '.' : '';
        $ask = ($f['Voting closes'] ?? '') !== '' ? ' Voting is open until ' . $f['Voting closes'] . '. Please vote for me: ' . $url
                                                    : ' Thank you to everybody who backed me: ' . $url;
        $x = $line . $ask;
        if (mb_strlen($x) > 280) $x = mb_substr($line, 0, 280 - mb_strlen($url) - 2) . ' ' . $url;
        return ['whatsapp' => $line . $biz . $ask, 'instagram' => $line . $biz . ' Link in my bio.', 'x' => $x];
    }

    /** @param list<array{label:string, value:string}> $facts */
    public static function hash(array $facts): string
    {
        // The date moves every day and changes nothing anybody would write differently.
        return hash('sha256', json_encode(array_values(array_filter($facts, static fn ($r) => $r['label'] !== 'Date')), JSON_UNESCAPED_UNICODE) ?: '');
    }

    /** @return array{release:array, posts:array}|null */
    private static function stored(int $nomineeId, array $facts): ?array
    {
        if (!self::ready()) return null;
        try {
            $row = DB::table('gates_nominee_press')->where('nominee_id', $nomineeId)->first();
        } catch (\Throwable) {
            return null;
        }
        if (!$row || !hash_equals((string) $row->facts_hash, self::hash($facts))) return null;
        // Checked again on the way out, against today's facts.
        $d = json_decode((string) $row->body_json, true);
        return is_array($d) ? self::accept(((array) ($d['release'] ?? [])) + ((array) ($d['posts'] ?? [])), $facts) : null;
    }
}
