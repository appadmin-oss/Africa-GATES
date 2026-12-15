<?php
declare(strict_types=1);

namespace AfricaGates\Support;

use AfricaGates\Services\SpamService;

/**
 * Spam WORDS and spam ACTS in what somebody typed into a form — scored, not matched
 * (owner, Dec 2026: "guard forms against common spam words and acts").
 *
 * ── WHY A SCORE AND NOT A LIST OF BANNED WORDS ──────────────────────────────
 *
 * A single word is almost never proof. "Loan", "investment", "Telegram", "WhatsApp" and
 * "bitcoin" are words honest people write here every day — a nominee runs a microfinance
 * cooperative, a teacher's class learnt about cryptocurrency, every Nigerian reaches people
 * on WhatsApp. A filter that refuses those refuses the people this platform exists for, and
 * they never report it: they just leave. So each signal carries a weight, and only a sum
 * past the threshold refuses. A PHRASE that nobody writes honestly ("guaranteed profit",
 * "spell caster", "buy followers") carries enough weight alone; a merely suggestive one
 * needs company — usually a link, because spam that cannot send you anywhere is rare.
 *
 * ── WORDS ARE COMPARED AFTER UNDOING THE DISGUISES ──────────────────────────
 *
 * `v1agra`, `c.a.s.i.n.o`, `ca$ino` and `CASINO` are one word. `normalise()` lowercases,
 * maps the usual digit-and-symbol swaps back to letters and joins letters split by dots or
 * spaces one at a time, so the list holds each phrase once. It runs on a COPY used only for
 * matching — nothing anybody typed is changed.
 *
 * ── ACTS ─────────────────────────────────────────────────────────────────────
 *
 * Things a person filling in a form does not do: forum link markup (`[url=`), an HTML
 * anchor typed into a plain box, a link shortener hiding where it goes, a run of one
 * character, a message in capitals from end to end, a field that is nothing but links.
 * The repeated identical post is an act too, and is counted where the requests are
 * (FormGuardMiddleware), since one message cannot see the others.
 *
 * A refusal sends the text BACK, with a sentence saying what to change — it is a filter
 * and it will be wrong sometimes; a person it is wrong about must be able to fix it.
 */
final class SpamSignals
{
    /** Refused at this score from a visitor who is not signed in. */
    public const VISITOR = 3;
    /** And from a signed-in member, whose account is accountability already. */
    public const MEMBER = 5;

    /** Phrases nobody writes honestly here: enough on their own. */
    public const STRONG = [
        // money schemes
        'guaranteed profit', 'guaranteed returns', 'double your money', 'double your investment',
        'forex signal', 'binary option', 'crypto giveaway', 'bitcoin doubler', 'bitcoin mining',
        'make money fast', 'earn money from home', 'work from home and earn', 'passive income daily',
        'recover your lost funds', 'recover scammed funds', 'loan offer',
        'instant loan approval', 'you have won', 'claim your prize', 'lottery winner',
        'wire the fee', 'processing fee to claim',
        // the local scams
        'spell caster', 'money ritual', 'join illuminati', 'join the illuminati', 'sugar mummy',
        'sugar daddy', 'hookup', 'hook up tonight', 'herbal cure', 'native doctor', 'love spell',
        // adult and gambling
        'viagra', 'cialis', 'casino', 'onlyfans', 'sex chat', 'escort service', 'xxx', 'porn',
        'betting tips', 'sure odds', 'fixed match',
        // selling the platform itself
        'buy followers', 'buy votes', 'buy likes', 'seo expert', 'seo services', 'backlinks',
        'rank your website on google', 'telegram dm',
        'dm me on telegram', 'contact me on telegram', 'hacker for hire', 'hack any account',
    ];

    /** Suggestive only: weighs one point, so it needs company. */
    public const SOFT = [
        'crypto', 'bitcoin', 'usdt', 'forex', 'loan offer', 'telegram', 'click here',
        'inbox me', 'dm me', 'limited offer', 'act now', 'free money', 'giveaway', 'no risk',
    ];

    private const SHORTENERS = ['bit.ly', 'tinyurl', 't.co/', 'goo.gl', 'is.gd', 'cutt.ly', 'shorturl', 'rb.gy', 'ow.ly', 'rebrand.ly', 'linktr.ee'];

    /**
     * @return array{score:int, reasons:list<string>}
     */
    public static function score(string $text): array
    {
        $score = 0;
        $why = [];
        if (trim($text) === '') return ['score' => 0, 'reasons' => []];
        $plain = self::normalise($text);
        $spaced = ' ' . preg_replace('~[^a-z0-9%]+~', ' ', $plain) . ' ';

        // Whole words only, in a copy whose spaced-out letters normalise() has already joined.
        // Never a match across the squashed text: "you have wonderful" squashed contains
        // "you have won", and that is the kind of refusal nobody ever reports.
        $strong = array_diff(array_unique(array_merge(self::STRONG, SpamService::BLOCKLIST)), self::SOFT);
        foreach ($strong as $p) {
            $p = strtolower($p);
            if (str_contains($spaced, ' ' . $p . ' ')) { $score += 3; $why[] = 'phrase:' . $p; }
        }
        // Suggestive words are worth ONE point between them, however many: a microfinance
        // nominee writes "loan" and "crypto" and links a news story, and that is a nomination.
        foreach (self::SOFT as $p) {
            if (str_contains($spaced, ' ' . strtolower($p) . ' ')) { $why[] = 'word:' . $p; }
        }
        if (preg_grep('~^word:~', $why)) $score += 1;

        $links = preg_match_all('~(https?://|www\.)\S+~i', $text);
        if ($links > 0) { $score += 1; $why[] = 'link'; }
        if ($links >= 4) { $score += 3; $why[] = 'many-links'; }
        if (preg_match('~\[(url|link)[=\]]|<a\s[^>]*href~i', $text)) { $score += 3; $why[] = 'link-markup'; }
        foreach (self::SHORTENERS as $s) {
            if (stripos($text, $s) !== false && $links > 0) { $score += 2; $why[] = 'shortener'; break; }
        }
        if ($links > 0 && trim((string) preg_replace('~(https?://|www\.)\S+~i', '', $text)) === '') { $score += 2; $why[] = 'only-links'; }
        if (preg_match('~(.)\1{9,}~u', $text)) { $score += 1; $why[] = 'char-run'; }
        $letters = preg_replace('~[^\p{L}]~u', '', $text);
        if (mb_strlen((string) $letters) >= 24 && $letters === mb_strtoupper((string) $letters) && $letters !== mb_strtolower((string) $letters)) {
            $score += 1; $why[] = 'all-caps';
        }
        if (preg_match('~[\x{200B}-\x{200D}\x{2060}\x{FEFF}]~u', $text)) { $score += 2; $why[] = 'hidden-characters'; }

        return ['score' => $score, 'reasons' => $why];
    }

    /** True when the text should be sent back, for this kind of sender. */
    public static function refuse(string $text, bool $member): bool
    {
        return self::score($text)['score'] >= ($member ? self::MEMBER : self::VISITOR);
    }

    /** A matching copy with the usual disguises undone. Never shown, never stored. */
    public static function normalise(string $text): string
    {
        $t = mb_strtolower($text);
        $t = (string) preg_replace('~[\x{200B}-\x{200D}\x{2060}\x{FEFF}]~u', '', $t);
        $t = strtr($t, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i', '|' => 'l']);
        // `c.a.s.i.n.o` / `c a s i n o`: single letters joined by a separator, three or more.
        $t = (string) preg_replace_callback('~\b(?:\p{L}[\s.\-_*]){2,}\p{L}\b~u', fn ($m) => preg_replace('~[\s.\-_*]~', '', $m[0]), $t);
        return $t;
    }
}
