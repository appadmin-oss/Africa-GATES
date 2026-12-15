<?php
declare(strict_types=1);

namespace AfricaGates\Support;

/**
 * Encryption at rest for private messages (owner, Dec 2026: "chats should be encrypted, but
 * moderated").
 *
 * ── WHAT THIS IS, AND WHAT IT IS NOT ─────────────────────────────────────────
 *
 * Each message body is sealed with XChaCha20-Poly1305 (libsodium's secretbox) under a key
 * the SERVER holds, before it is written to `gates_dm_messages`. So a database dump, a
 * backup file, a stolen export or a curious query in a console shows ciphertext, and a
 * tampered row fails authentication rather than reading as something somebody said.
 *
 * It is NOT end-to-end encryption, and the privacy notice says so in as many words. The two
 * halves of the owner's sentence cannot both be true otherwise: a message nobody but its
 * two members can read is a message no moderator can read either, and on a platform whose
 * nominees include children "moderated" has to win that trade. The server opens a message
 * to show it to the two people in the conversation, to screen it for scams as it is sent,
 * and to show a moderator a conversation that one of its members REPORTED — never as a
 * browse. LegalDocument::messagesHtml() is generated from the same constants.
 *
 * ── THE KEY ──────────────────────────────────────────────────────────────────
 *
 * Derived from APP_KEY (HKDF, its own context string, so it is not the same bytes as any
 * other use of APP_KEY). Where APP_KEY is unset — a fresh install — a random key is made
 * once and kept in `var/data/`, which is outside the database on purpose: a key stored in
 * `gates_settings` would ride along in the very dump it exists to protect. Never in a
 * setting, for that reason, even though operational values belong in /admin/settings.
 *
 * Every sealed value names the key it was sealed with (eight hex characters of a hash of
 * the key, never the key), so a key that changed is REPORTED as "this message cannot be
 * read" rather than decrypting to nothing, or throwing on a page somebody is reading.
 */
final class MessageCipher
{
    public const PREFIX = 'dm1';
    public const ALGORITHM = 'XChaCha20-Poly1305';
    private const CONTEXT = 'africa-gates/private-messages/v1';

    private static ?string $key = null;

    /** Test hook: use this key (32 bytes), or null to resolve it again. */
    public static function useKey(?string $key): void { self::$key = $key; }

    private static function key(): string
    {
        if (self::$key !== null) return self::$key;
        $app = (string) (Env::get('APP_KEY') ?? '');
        if ($app !== '') {
            return self::$key = hash_hkdf('sha256', $app, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, self::CONTEXT);
        }
        $dir = dirname(__DIR__, 2) . '/var/data';
        $file = $dir . '/.dm-key';
        $raw = is_file($file) ? (string) @file_get_contents($file) : '';
        if (strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            // Written once, exclusively: two first requests racing must not each mint a key
            // and leave half the first messages unreadable.
            $fh = @fopen($file, 'x');
            if ($fh !== false) {
                fwrite($fh, $raw);
                fclose($fh);
                @chmod($file, 0600);
            } else {
                $again = (string) @file_get_contents($file);
                if (strlen($again) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) $raw = $again;
            }
        }
        return self::$key = $raw;
    }

    private static function keyId(string $key): string
    {
        return substr(hash('sha256', 'kid:' . $key), 0, 8);
    }

    public static function seal(string $plain): string
    {
        $key = self::key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($plain, $nonce, $key);
        return self::PREFIX . ':' . self::keyId($key) . ':' . sodium_bin2base64($nonce . $box, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public static function isSealed(string $stored): bool
    {
        return str_starts_with($stored, self::PREFIX . ':');
    }

    /**
     * The plain text, or null when it cannot be read (another key, or tampered).
     * A value that was never sealed — written before this shipped — is returned as it is.
     */
    public static function open(string $stored): ?string
    {
        if (!self::isSealed($stored)) return $stored;
        $parts = explode(':', $stored, 3);
        if (count($parts) !== 3) return null;
        $key = self::key();
        if (!hash_equals(self::keyId($key), $parts[1])) return null;
        try {
            $raw = sodium_base642bin($parts[2], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\Throwable) {
            return null;
        }
        if (strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return null;
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key
        );
        return $plain === false ? null : $plain;
    }
}
