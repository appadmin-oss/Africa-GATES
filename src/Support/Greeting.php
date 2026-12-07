<?php

declare(strict_types=1);

namespace AfricaGates\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * How Africa GATES says hello to somebody it knows by name (owner, 7 Dec 2026: "Africa GATES
 * should be able to greet in Pidgin, like 'What's good?'").
 *
 * One resolver for every greeting that carries a first name — the member's "welcome back" card
 * and the console's Home — so the two never drift into different voices. Some days it is the
 * time of day ("Good morning, Bisi"); other days it is how people here actually greet each other
 * ("How far, Bisi?", "How you dey, Bisi?", "What's good, Bisi?").
 *
 * The pick is DETERMINISTIC per person per Lagos day, never random per render: the console's Home
 * re-renders on every visit and on every page swap, and a greeting that changes each time you
 * look at it reads as a glitch rather than as warmth.
 *
 * Staff can switch the casual lines off for the whole site from /admin/settings
 * (`greetings_casual`), because whether a formal occasion wants "How far?" is a decision about the
 * brand, not a fact. Missing means ON — the owner asked for it — and only a stored '0' turns it off.
 */
final class Greeting
{
    public const SETTING = 'greetings_casual';

    /**
     * The casual lines, with a name and without one. Nigerian Pidgin first, then "What's good?",
     * which the owner asked for by name. Each carries its own punctuation: "How far, Bisi?" is a
     * question and "Good morning, Bisi" is not, so a template must never append a comma and a name.
     */
    public const CASUAL = [
        ['How far, %s?',          'How far?'],
        ['How you dey, %s?',      'How you dey?'],
        ['Wetin dey happen, %s?', 'Wetin dey happen?'],
        ['What\'s good, %s?',     'What\'s good?'],
        // "It's been a while" — not "Welcome back o", which the card's own body already says.
        ['%s! E don tey o.',      'E don tey o!'],
    ];

    /** Memo per process; tests reset it. */
    private static ?bool $enabled = null;

    /**
     * The greeting line, name included.
     *
     * @param string      $firstName Empty for no name.
     * @param int         $hour      Local hour, 0–23, as the caller already reads it.
     * @param string      $seed      Who is being greeted (a user or admin id) — the same person
     *                               gets the same line all day; two people usually do not.
     * @param string|null $day       Y-m-d in Lagos time; today when null.
     * @param bool|null   $casual    Override the setting (tests, previews).
     */
    public static function line(string $firstName, int $hour, string $seed, ?string $day = null, ?bool $casual = null): string
    {
        $first = trim($firstName);
        $day ??= (new \DateTimeImmutable('now', new \DateTimeZone('Africa/Lagos')))->format('Y-m-d');
        $casual ??= self::enabled();

        $h = crc32($seed . '|' . $day);
        // Half the days are the time of day, so "Good morning" stays the house's own voice.
        if ($casual && $h % 2 === 1) {
            [$named, $bare] = self::CASUAL[intdiv($h, 2) % count(self::CASUAL)];
            return $first !== '' ? sprintf($named, $first) : $bare;
        }

        $part = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        return $first !== '' ? $part . ', ' . $first : $part;
    }

    /** Whether the casual lines are on. The one reader of {@see SETTING}. */
    public static function enabled(): bool
    {
        if (self::$enabled !== null) return self::$enabled;
        try {
            $v = DB::table('gates_settings')->where('key_name', self::SETTING)->value('value');
        } catch (\Throwable) {
            return true; // not memoised: a dropped connection is not the operator's answer
        }
        return self::$enabled = ($v === null || trim((string) $v) !== '0');
    }

    public static function reset(): void
    {
        self::$enabled = null;
    }
}
