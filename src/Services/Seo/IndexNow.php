<?php
declare(strict_types=1);

namespace AfricaGates\Services\Seo;

use AfricaGates\Services\Social\Handles;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * IndexNow: telling Bing, Yandex, Seznam, Naver and the other engines that share it that a
 * page is new, the moment it is — rather than waiting for a crawler to come back (owner,
 * 14 Dec 2026: "not just Google — Bing and the top search engines").
 *
 * Google reads the sitemap and the structured data and does not take IndexNow; the engines
 * that do share every submission with each other, so one POST reaches all of them.
 *
 * ── WHAT IS SUBMITTED ──────────────────────────────────────────────────────────
 *
 * New profile addresses (`/@handle`), in the order they were issued, from where the last run
 * stopped — so every profile is announced once, and a failed submission is simply retried by
 * the next run because the bookmark only moves on success. Each is re-checked through
 * Handles::resolve(): an address that has since forwarded somewhere, or is no longer public,
 * is never submitted.
 *
 * ── THE KEY ────────────────────────────────────────────────────────────────────
 *
 * The protocol proves the site owns the submission by serving a key at a URL on the same
 * host. It is generated on first use and stored in `gates_settings` — there is no shell on
 * production to write a key file with — and served at `/indexnow/{key}.txt`.
 *
 * Switched off on the settings screen (`indexnow_enabled`), never under the test harness,
 * and never for a host that is not public (localhost, `.test`, `.invalid` …): a submission
 * from a development copy would announce URLs that do not exist.
 */
final class IndexNow
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';
    public const KEY = 'indexnow_key';
    public const ENABLED = 'indexnow_enabled';
    public const BOOKMARK = 'indexnow_last_handle_id';
    /** The protocol's ceiling per POST is 10,000; a tick sends far fewer. */
    public const BATCH = 500;

    public static function enabled(): bool
    {
        return self::setting(self::ENABLED) !== '0';
    }

    /** The key, minted on first ask. 32 hex characters — within the protocol's 8–128. */
    public static function key(): string
    {
        $k = (string) self::setting(self::KEY);
        if (preg_match('/^[a-f0-9]{32}$/', $k)) return $k;
        $k = bin2hex(random_bytes(16));
        self::put(self::KEY, $k);
        return $k;
    }

    /** A host worth announcing: public, with a dot, not a reserved or local name. */
    public static function publicHost(string $base): bool
    {
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));
        if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)) return false;
        foreach (['.test', '.invalid', '.local', '.localhost', '.example', '.internal'] as $tld) {
            if (str_ends_with($host, $tld)) return false;
        }
        return strtolower((string) parse_url($base, PHP_URL_SCHEME)) === 'https';
    }

    /**
     * The profile addresses issued since the last successful submission.
     *
     * @return array{0:list<string>,1:int} paths, and the id to move the bookmark to
     */
    public static function pending(int $limit = self::BATCH): array
    {
        if (!Handles::ready()) return [[], 0];
        $from = (int) self::setting(self::BOOKMARK);
        $paths = [];
        $last = $from;
        foreach (DB::table('gates_handles')->where('id', '>', $from)->orderBy('id')->limit($limit)->get(['id', 'handle']) as $r) {
            $last = (int) $r->id;
            $who = Handles::resolve((string) $r->handle);
            if ($who !== null && $who['handle'] === (string) $r->handle) $paths[] = '/@' . $r->handle;
        }
        return [$paths, $last];
    }

    /**
     * One maintenance run: submit what is pending. Returns how many URLs went, 0 when there
     * was nothing (or it is switched off), -1 when the engines refused.
     *
     * @param ?callable(string,string):int $post for a test: (url, json body) => HTTP status
     */
    public static function run(string $base, ?callable $post = null): int
    {
        if (!self::enabled()) return 0;
        if ($post === null && (defined('PHPUNIT_COMPOSER_INSTALL') || !self::publicHost($base))) return 0;
        [$paths, $last] = self::pending();
        if ($paths === []) {
            if ($last > (int) self::setting(self::BOOKMARK)) self::put(self::BOOKMARK, (string) $last);
            return 0;
        }
        $base = rtrim($base, '/');
        $key = self::key();
        $body = (string) json_encode([
            'host'        => (string) parse_url($base, PHP_URL_HOST),
            'key'         => $key,
            'keyLocation' => $base . '/indexnow/' . $key . '.txt',
            'urlList'     => array_map(static fn (string $p) => $base . $p, $paths),
        ], JSON_UNESCAPED_SLASHES);
        $status = ($post ?? [self::class, 'send'])(self::ENDPOINT, $body);
        // 200 and 202 are both "received"; anything else leaves the bookmark where it was so
        // the next run tries the same addresses again.
        if ($status !== 200 && $status !== 202) return -1;
        self::put(self::BOOKMARK, (string) $last);
        return count($paths);
    }

    private static function send(string $url, string $json): int
    {
        if (!function_exists('curl_init')) return 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 8,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }

    private static function setting(string $k): ?string
    {
        if (!SchemaHas::table('gates_settings')) return null;
        $v = DB::table('gates_settings')->where('key_name', $k)->value('value');
        return $v !== null ? (string) $v : null;
    }

    private static function put(string $k, string $v): void
    {
        if (!SchemaHas::table('gates_settings')) return;
        if (DB::table('gates_settings')->where('key_name', $k)->exists()) {
            DB::table('gates_settings')->where('key_name', $k)->update(['value' => $v]);
        } else {
            DB::table('gates_settings')->insertOrIgnore(['key_name' => $k, 'value' => $v]);
        }
    }
}
