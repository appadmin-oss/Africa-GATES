<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Support\Phone;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A member's WhatsApp button, and the words a visitor's WhatsApp opens with.
 *
 * The number is private until the member ticks "show a WhatsApp button" (owner, Dec 2026:
 * "a private WhatsApp number with an opt-in public button"). The opening message is the
 * member's own when they wrote one, else the SITE's — `whatsapp_default_greeting`, settable
 * from /admin/settings because there is no shell on production — else the line below. ONE
 * resolver, so the settings screen, the profile button and the member's own preview cannot
 * describe three different defaults.
 *
 * `{name}` in either greeting becomes the member's first name, so the site's default can
 * read like the person wrote it.
 */
final class WhatsApp
{
    public const SETTING = 'whatsapp_default_greeting';
    public const FALLBACK = 'Hello {name}, I found you on Africa GATES.';
    public const MAX_GREETING = 300;

    /** The site's default greeting: the operator's, or the built-in line. */
    public static function siteGreeting(?string $raw = null): string
    {
        if ($raw === null) {
            try {
                $v = DB::table('gates_settings')->where('key_name', self::SETTING)->value('value');
                $raw = is_scalar($v) ? (string) $v : null;
            } catch (\Throwable) {
                // No settings table yet: the built-in line stands.
            }
        }
        $raw = trim((string) $raw);
        return $raw === '' ? self::FALLBACK : mb_substr($raw, 0, self::MAX_GREETING);
    }

    /** The words this member's button opens with: theirs, or the site's. */
    public static function greetingFor(string $ownGreeting, string $memberName): string
    {
        $g = trim($ownGreeting) !== '' ? trim($ownGreeting) : self::siteGreeting();
        $first = trim(explode(' ', trim($memberName))[0] ?? '');
        return strtr($g, ['{name}' => $first !== '' ? $first : $memberName]);
    }

    /** A number as stored: E.164, or null when it is not one. */
    public static function normalise(string $raw): ?string
    {
        return Phone::normalize($raw, 'NG');
    }

    /**
     * The click-to-chat address. `wa.me` takes the number as bare digits — a `+` or a
     * space in it opens WhatsApp on an error screen rather than the chat.
     */
    public static function link(string $e164, string $greeting): string
    {
        $digits = preg_replace('/\D+/', '', $e164) ?? '';
        return 'https://wa.me/' . $digits . ($greeting !== '' ? '?text=' . rawurlencode($greeting) : '');
    }

    /**
     * The button for a member's public page, or null: off unless they ticked it, and never
     * for a number that does not normalise.
     *
     * @param object|array<string,mixed> $u a gates_users row
     */
    public static function button(object|array $u): ?array
    {
        $u = (array) $u;
        if ((int) ($u['public_whatsapp'] ?? 0) !== 1) return null;
        $n = self::normalise((string) ($u['whatsapp'] ?? ''));
        if ($n === null) return null;
        $greeting = self::greetingFor((string) ($u['whatsapp_greeting'] ?? ''), (string) ($u['name'] ?? ''));
        return ['href' => self::link($n, $greeting), 'greeting' => $greeting];
    }
}
