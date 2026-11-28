<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\DemoSeeder;
use AfricaGates\Support\NationsLive;
use AfricaGates\Support\Phone;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * A NOMINEE'S BUSINESS, ON THE PAGES PEOPLE ARE ALREADY BEING SENT TO.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * WHY THIS EXISTS
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * The owner (26 Nov 2026): the awards should be "a mad opportunity for people to skyrocket
 * their businesses". A nominee's vote page is the most-shared page on the platform — every
 * supporter is asked to send it on — and it said who the person is and nothing about what
 * they sell. Everybody who arrived to vote left without knowing there was a bakery, a studio
 * or a clinic behind the name. This puts the business on that page and on the registry
 * profile: a name, a line, a description, a sector, a place, the nominee's own links, and up
 * to six things they offer.
 *
 * It is not promotion the platform sells. Nothing here is paid for, ordered by money or
 * boosted, and every nominee gets the same block (D15 — no paid promotion of a nomination
 * while its award is open; D32 — every nominee equipped identically).
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * WHERE IT IS KEPT — ONE DOCUMENT, AND THE PERSON RATHER THAN THE EDITION HOLDS IT
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * One JSON document, the OrgBrand pattern: everything in it is read once for one page, and a
 * new field needs no migration. A nominee row is one EDITION of a person; the registry profile
 * is the person. So a nominee linked to an approved profile keeps the document on the PROFILE
 * ({@see holder()}), and next year's nomination shows it without being typed again. A nominee
 * who stands as no profile — most of them; profiles are self-registered — keeps it on the
 * nominee row. The nominee column is still READ under a linked profile while the profile has
 * none, so a document written before staff linked the two is not lost by the link.
 *
 * `business_sector` / `business_country` are written beside it by the same {@see save()},
 * from the same validated document, because the directory has to filter and page in SQL.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * VALIDATED ON THE WAY IN, AND AGAIN ON THE WAY OUT
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * {@see clean()} is the only reader and it runs the same rules as the writer: a document
 * survives the code that wrote it (an import, a restore, a hand edit), and an `href` built
 * from storage on the grounds that "it was checked when it was saved" trusts a past version
 * of this file. A URL is https, PARSED for its host — `str_contains($u, 'instagram.com')` is
 * true of `instagram.com.attacker.example` — and a handle is a handle, never a URL we pass on.
 */
final class Showcase
{
    /**
     * The sectors, fixed. A free-text sector is a directory with "Fashion", "fashion",
     * "Fashion & style" and "clothes" as four filters with one business in each.
     */
    public const SECTORS = [
        'agriculture'   => 'Agriculture and food production',
        'beauty'        => 'Beauty and personal care',
        'construction'  => 'Building and construction',
        'creative'      => 'Arts, design and creative work',
        'education'     => 'Education and training',
        'energy'        => 'Energy and environment',
        'events'        => 'Events and entertainment',
        'fashion'       => 'Fashion and textiles',
        'finance'       => 'Finance and insurance',
        'food'          => 'Food and drink',
        'health'        => 'Health and wellbeing',
        'hospitality'   => 'Hospitality and travel',
        'logistics'     => 'Logistics and delivery',
        'manufacturing' => 'Manufacturing and crafts',
        'media'         => 'Media and communications',
        'nonprofit'     => 'Charity and community work',
        'professional'  => 'Professional services',
        'property'      => 'Property and real estate',
        'retail'        => 'Shops and retail',
        'technology'    => 'Technology and software',
        'transport'     => 'Transport',
        'other'         => 'Something else',
    ];

    public const MAX_NAME          = 120;
    public const MAX_TAGLINE       = 140;
    public const MAX_DESCRIPTION   = 2000;
    public const MAX_CITY          = 80;
    public const MAX_PRODUCTS      = 6;
    public const MAX_PRODUCT_TITLE = 80;
    public const MAX_PRODUCT_TEXT  = 240;
    public const MAX_URL           = 300;
    /** A billion naira: a price, not a typo with nine zeros on it. */
    public const MAX_PRICE         = 1_000_000_000;

    /**
     * `business_json` is TEXT: 65,535 BYTES on MySQL, while every cap above counts characters.
     * Refused above this rather than left to the database, which throws in strict mode and,
     * on a host that overrides sql_mode, TRUNCATES — and a truncated document does not parse,
     * so the whole block silently disappears. ShowcaseTest fills every field to its cap with
     * four-byte characters and requires the result to fit, so the refusal is a backstop.
     */
    public const MAX_JSON_BYTES = 56000;

    /** Hosts a social handle may be pasted from, per platform. Compared exactly, never by substring. */
    private const SOCIAL_HOSTS = [
        'instagram' => ['instagram.com', 'www.instagram.com', 'm.instagram.com'],
        'x'         => ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'mobile.twitter.com'],
        'tiktok'    => ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'],
    ];

    /** What a handle may look like on each platform, by that platform's own rules. */
    private const HANDLE = [
        'instagram' => '/^[A-Za-z0-9._]{1,30}$/',
        'x'         => '/^[A-Za-z0-9_]{1,15}$/',
        'tiktok'    => '/^[A-Za-z0-9._]{2,24}$/',
    ];

    /** Is the feature's storage there? A deployment mid-migration shows no block, never a 500. */
    public static function ready(): bool
    {
        return SchemaHas::column('gates_nominees', 'business_json') && SchemaHas::column('gates_profiles', 'business_json');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // WHERE A NOMINEE'S DOCUMENT LIVES
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * The row that holds a nominee's business: their approved profile when they stand as
     * one, their own nominee row otherwise. The one answer for the reader and the writer.
     *
     * @return array{type:string, id:int}|null
     */
    public static function holder(int $nomineeId): ?array
    {
        if ($nomineeId < 1 || !self::ready()) return null;
        try {
            $n = DB::table('gates_nominees')->where('id', $nomineeId)->first(['id', 'profile_id']);
            if (!$n) return null;
            if (!empty($n->profile_id)
                && DB::table('gates_profiles')->where('id', (int) $n->profile_id)->where('status', 'approved')->exists()) {
                return ['type' => 'profile', 'id' => (int) $n->profile_id];
            }
            return ['type' => 'nominee', 'id' => (int) $n->id];
        } catch (\Throwable) {
            return null;
        }
    }

    /** The cleaned document shown for a nominee, or null when they have none. */
    public static function forNominee(int $nomineeId): ?array
    {
        $h = self::holder($nomineeId);
        if ($h === null) return null;
        try {
            if ($h['type'] === 'profile') {
                $doc = self::clean(DB::table('gates_profiles')->where('id', $h['id'])->value('business_json'));
                if ($doc !== null) return $doc;
            }
            // The nominee's own document: theirs outright, or written before a profile was linked.
            return self::clean(DB::table('gates_nominees')->where('id', $nomineeId)->value('business_json'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** The cleaned document shown on a profile, falling back to one its nominee rows hold. */
    public static function forProfile(int $profileId): ?array
    {
        if ($profileId < 1 || !self::ready()) return null;
        try {
            $doc = self::clean(DB::table('gates_profiles')->where('id', $profileId)->value('business_json'));
            if ($doc !== null) return $doc;
            // Contained: a sandbox nominee standing as a real profile must not dress it.
            $q = DB::table('gates_nominees')->where('profile_id', $profileId)->whereNotNull('business_json');
            DemoSeeder::liveAwardOnly($q, 'gates_nominees.id');
            return self::clean($q->orderByDesc('id')->value('business_json'));
        } catch (\Throwable) {
            return null;
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // WRITING
    // ═══════════════════════════════════════════════════════════════════════

    /** @return array{ok:bool, error?:string, field?:string, cleared?:bool} */
    public static function saveForNominee(int $nomineeId, array $in): array
    {
        $h = self::holder($nomineeId);
        if ($h === null) return ['ok' => false, 'error' => 'That nomination could not be found.'];
        return self::save($h['type'], $h['id'], $in);
    }

    /** @return array{ok:bool, error?:string, field?:string, cleared?:bool} */
    public static function saveForProfile(int $profileId, array $in): array
    {
        if ($profileId < 1 || !self::ready()) return ['ok' => false, 'error' => 'That profile could not be found.'];
        return self::save('profile', $profileId, $in);
    }

    /**
     * Validate what was typed and write it, or refuse and write nothing.
     *
     * An empty business name takes the block down: that is the one field without which there
     * is nothing to show, and "leave the name empty to remove it" is a rule a person can see.
     *
     * @return array{ok:bool, error?:string, field?:string, cleared?:bool}
     */
    private static function save(string $type, int $id, array $in): array
    {
        $table = $type === 'profile' ? 'gates_profiles' : 'gates_nominees';
        $v = self::validate($in);
        if (!$v['ok']) return ['ok' => false, 'error' => (string) $v['error'], 'field' => (string) ($v['field'] ?? '')];

        $doc = $v['doc'];
        if ($doc === null) {
            $set = ['business_json' => null, 'business_sector' => null, 'business_country' => null];
        } else {
            $json = self::encode($doc);
            if (strlen($json) > self::MAX_JSON_BYTES) {
                return ['ok' => false, 'error' => 'There is more here than we can store — about ' . number_format(strlen($json) / 1024, 1)
                    . 'KB against a limit of ' . number_format(self::MAX_JSON_BYTES / 1024) . 'KB. Shorten the description or a product. Nothing was saved.'];
            }
            $set = ['business_json' => $json, 'business_sector' => $doc['sector'], 'business_country' => $doc['country'] !== '' ? $doc['country'] : null];
        }
        try {
            DB::table($table)->where('id', $id)->update($set);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'That could not be saved just now. Please try again.'];
        }
        return ['ok' => true, 'cleared' => $doc === null];
    }

    /**
     * The form, checked. `doc` is null when the business name is empty (take it down).
     *
     * @return array{ok:bool, doc?:?array, error?:string, field?:string}
     */
    public static function validate(array $in): array
    {
        $name = self::text((string) ($in['biz_name'] ?? ''), self::MAX_NAME);
        if ($name === '') return ['ok' => true, 'doc' => null];

        $sector = trim((string) ($in['biz_sector'] ?? ''));
        if (!isset(self::SECTORS[$sector])) {
            return ['ok' => false, 'field' => 'biz_sector', 'error' => 'Choose the sector closest to what you do. It is how people find you in the business directory.'];
        }

        $country = strtoupper(trim((string) ($in['biz_country'] ?? '')));
        if ($country !== '' && !self::knownCountry($country)) {
            return ['ok' => false, 'field' => 'biz_country', 'error' => 'Choose your country from the list.'];
        }

        $website = '';
        $raw = trim((string) ($in['biz_website'] ?? ''));
        if ($raw !== '') {
            $website = self::url($raw);
            if ($website === '') {
                return ['ok' => false, 'field' => 'biz_website', 'error' => 'Your website address did not look right. It has to be a full https:// address, like https://example.com.'];
            }
        }

        $handles = [];
        foreach (['instagram' => 'Instagram', 'x' => 'X', 'tiktok' => 'TikTok'] as $key => $label) {
            $raw = trim((string) ($in['biz_' . $key] ?? ''));
            $handles[$key] = '';
            if ($raw === '') continue;
            $h = self::handle($raw, $key);
            if ($h === '') {
                return ['ok' => false, 'field' => 'biz_' . $key, 'error' => 'That is not a ' . $label . ' handle we can link to. Type the name after the @, or paste your ' . $label . ' profile address.'];
            }
            $handles[$key] = $h;
        }

        $whatsapp = '';
        $raw = trim((string) ($in['biz_whatsapp'] ?? ''));
        if ($raw !== '') {
            $whatsapp = self::whatsapp($raw, $country !== '' ? $country : 'NG');
            if ($whatsapp === '') {
                return ['ok' => false, 'field' => 'biz_whatsapp', 'error' => 'That WhatsApp number could not be read. Type it with the country code, like +234 803 000 0000.'];
            }
        }

        $products = [];
        $titles = (array) ($in['product_title'] ?? []);
        $count = max(count($titles), count((array) ($in['product_text'] ?? [])), count((array) ($in['product_price'] ?? [])), count((array) ($in['product_url'] ?? [])));
        for ($i = 0; $i < $count; $i++) {
            $t = self::text((string) ($titles[$i] ?? ''), self::MAX_PRODUCT_TITLE);
            $x = self::text((string) (((array) ($in['product_text'] ?? []))[$i] ?? ''), self::MAX_PRODUCT_TEXT);
            $p = trim((string) (((array) ($in['product_price'] ?? []))[$i] ?? ''));
            $u = trim((string) (((array) ($in['product_url'] ?? []))[$i] ?? ''));
            if ($t === '' && $x === '' && $p === '' && $u === '') continue;   // an untouched row
            if ($t === '') {
                return ['ok' => false, 'field' => 'product_title', 'error' => 'Every product or service needs a name. Remove the row or give it one.'];
            }
            $price = null;
            if ($p !== '') {
                $price = self::price($p);
                if ($price === null) {
                    return ['ok' => false, 'field' => 'product_price', 'error' => 'The price for “' . $t . '” should be a whole number of naira, like 25000. Leave it empty to show no price.'];
                }
            }
            $url = '';
            if ($u !== '') {
                $url = self::url($u);
                if ($url === '') {
                    return ['ok' => false, 'field' => 'product_url', 'error' => 'The link for “' . $t . '” has to be a full https:// address.'];
                }
            }
            $products[] = ['title' => $t, 'text' => $x, 'price' => $price, 'url' => $url];
        }
        if (count($products) > self::MAX_PRODUCTS) {
            return ['ok' => false, 'field' => 'product_title', 'error' => 'Up to ' . self::MAX_PRODUCTS . ' products or services. Keep the ones that bring work in.'];
        }

        return ['ok' => true, 'doc' => [
            'name'        => $name,
            'tagline'     => self::text((string) ($in['biz_tagline'] ?? ''), self::MAX_TAGLINE),
            'description' => self::paragraphs((string) ($in['biz_description'] ?? ''), self::MAX_DESCRIPTION),
            'sector'      => $sector,
            'city'        => self::text((string) ($in['biz_city'] ?? ''), self::MAX_CITY),
            'country'     => $country,
            'website'     => $website,
            'instagram'   => $handles['instagram'],
            'x'           => $handles['x'],
            'tiktok'      => $handles['tiktok'],
            'whatsapp'    => $whatsapp,
            'products'    => $products,
        ]];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // READING — THE SAME RULES AGAIN
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * A stored document, re-validated field by field. A field that fails is DROPPED rather
     * than failing the whole block: one bad link from an old import must not take a
     * nominee's business off their page. Null when there is no business name.
     */
    public static function clean(mixed $raw): ?array
    {
        if (!is_string($raw) || trim($raw) === '') return null;
        $d = json_decode($raw, true);
        if (!is_array($d)) return null;

        $name = self::text((string) ($d['name'] ?? ''), self::MAX_NAME);
        if ($name === '') return null;
        $sector = (string) ($d['sector'] ?? '');
        $country = strtoupper(trim((string) ($d['country'] ?? '')));

        $products = [];
        foreach (array_slice(is_array($d['products'] ?? null) ? $d['products'] : [], 0, self::MAX_PRODUCTS) as $p) {
            if (!is_array($p)) continue;
            $t = self::text((string) ($p['title'] ?? ''), self::MAX_PRODUCT_TITLE);
            if ($t === '') continue;
            $price = $p['price'] ?? null;
            $price = is_int($price) && $price >= 1 && $price <= self::MAX_PRICE ? $price : null;
            $products[] = ['title' => $t, 'text' => self::text((string) ($p['text'] ?? ''), self::MAX_PRODUCT_TEXT),
                           'price' => $price, 'url' => self::url((string) ($p['url'] ?? ''))];
        }

        $out = [
            'name'        => $name,
            'tagline'     => self::text((string) ($d['tagline'] ?? ''), self::MAX_TAGLINE),
            'description' => self::paragraphs((string) ($d['description'] ?? ''), self::MAX_DESCRIPTION),
            'sector'      => isset(self::SECTORS[$sector]) ? $sector : 'other',
            'city'        => self::text((string) ($d['city'] ?? ''), self::MAX_CITY),
            'country'     => self::knownCountry($country) ? $country : '',
            'website'     => self::url((string) ($d['website'] ?? '')),
            'instagram'   => self::handle((string) ($d['instagram'] ?? ''), 'instagram'),
            'x'           => self::handle((string) ($d['x'] ?? ''), 'x'),
            'tiktok'      => self::handle((string) ($d['tiktok'] ?? ''), 'tiktok'),
            'whatsapp'    => preg_match('/^[1-9][0-9]{7,14}$/', (string) ($d['whatsapp'] ?? '')) ? (string) $d['whatsapp'] : '',
            'products'    => $products,
        ];
        $out['sector_label'] = self::SECTORS[$out['sector']];
        $out['place'] = implode(', ', array_filter([$out['city'], $out['country'] !== '' ? NationsLive::name($out['country']) : '']));
        $out['paragraphs'] = array_values(array_filter(array_map('trim', preg_split('~\n{2,}~u', $out['description']) ?: []), static fn ($p) => $p !== ''));
        $out['links'] = self::links($out);
        return $out;
    }

    /**
     * Every outbound link a document carries, BUILT here from validated parts — never a
     * stored href. WhatsApp is a click-to-chat link: the number is the business's public one,
     * chosen by its owner for exactly this; the nominee's private contact is never used.
     *
     * @return list<array{key:string, label:string, href:string, shown:string}>
     */
    public static function links(array $doc): array
    {
        $out = [];
        if (($doc['website'] ?? '') !== '') {
            $out[] = ['key' => 'website', 'label' => 'Website', 'href' => $doc['website'], 'shown' => (string) parse_url($doc['website'], PHP_URL_HOST)];
        }
        if (($doc['whatsapp'] ?? '') !== '') {
            $out[] = ['key' => 'whatsapp', 'label' => 'WhatsApp', 'href' => 'https://wa.me/' . $doc['whatsapp'], 'shown' => 'Chat on WhatsApp'];
        }
        if (($doc['instagram'] ?? '') !== '') {
            $out[] = ['key' => 'instagram', 'label' => 'Instagram', 'href' => 'https://www.instagram.com/' . $doc['instagram'] . '/', 'shown' => '@' . $doc['instagram']];
        }
        if (($doc['x'] ?? '') !== '') {
            $out[] = ['key' => 'x', 'label' => 'X', 'href' => 'https://x.com/' . $doc['x'], 'shown' => '@' . $doc['x']];
        }
        if (($doc['tiktok'] ?? '') !== '') {
            $out[] = ['key' => 'tiktok', 'label' => 'TikTok', 'href' => 'https://www.tiktok.com/@' . $doc['tiktok'], 'shown' => '@' . $doc['tiktok']];
        }
        return $out;
    }

    /** The form's values for an existing document (the editor's prefill). */
    public static function formValues(?array $doc): array
    {
        $doc ??= [];
        $products = $doc['products'] ?? [];
        while (count($products) < self::MAX_PRODUCTS) $products[] = ['title' => '', 'text' => '', 'price' => null, 'url' => ''];
        return [
            'name' => $doc['name'] ?? '', 'tagline' => $doc['tagline'] ?? '', 'description' => $doc['description'] ?? '',
            'sector' => $doc['sector'] ?? '', 'city' => $doc['city'] ?? '', 'country' => $doc['country'] ?? '',
            'website' => $doc['website'] ?? '', 'instagram' => $doc['instagram'] ?? '', 'x' => $doc['x'] ?? '',
            'tiktok' => $doc['tiktok'] ?? '', 'whatsapp' => ($doc['whatsapp'] ?? '') !== '' ? '+' . $doc['whatsapp'] : '',
            'products' => $products,
        ];
    }

    /**
     * The form's values from what was just posted, so a refusal hands back everything typed —
     * six products' worth of typing lost to one bad link is how a form gets abandoned.
     * Strings only, clipped to their caps; nothing here is stored or trusted.
     */
    public static function formValuesFromInput(array $in): array
    {
        $s = static fn (string $k, int $max): string => mb_substr(is_string($in[$k] ?? null) ? (string) $in[$k] : '', 0, $max);
        $col = static fn (string $k): array => array_values(array_map(static fn ($v) => is_string($v) ? mb_substr($v, 0, self::MAX_URL) : '', (array) ($in[$k] ?? [])));
        [$t, $x, $p, $u] = [$col('product_title'), $col('product_text'), $col('product_price'), $col('product_url')];
        $products = [];
        for ($i = 0; $i < self::MAX_PRODUCTS; $i++) {
            $products[] = ['title' => $t[$i] ?? '', 'text' => $x[$i] ?? '', 'price' => $p[$i] ?? '', 'url' => $u[$i] ?? ''];
        }
        return [
            'name' => $s('biz_name', self::MAX_NAME), 'tagline' => $s('biz_tagline', self::MAX_TAGLINE),
            'description' => $s('biz_description', self::MAX_DESCRIPTION), 'sector' => $s('biz_sector', 40),
            'city' => $s('biz_city', self::MAX_CITY), 'country' => $s('biz_country', 2), 'website' => $s('biz_website', self::MAX_URL),
            'instagram' => $s('biz_instagram', 120), 'x' => $s('biz_x', 120), 'tiktok' => $s('biz_tiktok', 120),
            'whatsapp' => $s('biz_whatsapp', 40), 'products' => $products,
        ];
    }

    /** The countries offered in the form: every name this platform knows, alphabetically. */
    public static function countries(): array
    {
        $out = [];
        foreach (NationsLive::NAMES as $cc => $name) $out[] = ['code' => $cc, 'name' => $name];
        usort($out, static fn ($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    public static function encode(array $doc): string
    {
        $store = array_intersect_key($doc, array_flip(['name', 'tagline', 'description', 'sector', 'city', 'country',
                                                        'website', 'instagram', 'x', 'tiktok', 'whatsapp', 'products']));
        return (string) json_encode($store, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // THE RULES, ONE COPY EACH
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * An https address with a real host, or ''. A bare `example.com` is given its https://,
     * because that is how people type their own site; `http://` is refused, not upgraded —
     * a site that only answers on http would be a broken link we put a nominee's name on.
     */
    public static function url(string $raw): string
    {
        $v = trim($raw);
        if ($v === '' || strlen($v) > self::MAX_URL || preg_match('/\s/', $v)) return '';
        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $v)) {
            if (str_contains($v, ':')) return '';   // javascript:, mailto:, data: …
            $v = 'https://' . $v;
        }
        $p = parse_url($v);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') return '';
        if (isset($p['user']) || isset($p['pass']) || isset($p['port'])) return '';
        $host = strtolower((string) ($p['host'] ?? ''));
        if (!preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $host)) return '';
        return filter_var($v, FILTER_VALIDATE_URL) !== false ? $v : '';
    }

    /**
     * A handle on one platform: typed bare, with an @, or pasted as the profile address. A
     * pasted address is parsed and its host compared EXACTLY against the platform's own.
     */
    public static function handle(string $raw, string $platform): string
    {
        $v = trim($raw);
        if ($v === '' || !isset(self::HANDLE[$platform])) return '';
        // An address, not a handle: it has a path, or it starts with a host. "shop.co" is a
        // perfectly good Instagram handle, so a dot alone does not make it an address.
        if (str_contains($v, '/') || preg_match('~^(www\.|m\.|mobile\.)?(instagram|x|twitter|tiktok)\.com\b~i', $v)) {
            $u = preg_match('~^https?://~i', $v) ? $v : 'https://' . ltrim($v, '/');
            $p = parse_url($u);
            $host = strtolower((string) ($p['host'] ?? ''));
            if (!in_array($host, self::SOCIAL_HOSTS[$platform], true)) return '';
            $seg = explode('/', trim((string) ($p['path'] ?? ''), '/'))[0] ?? '';
            $v = $seg;
        }
        $v = ltrim($v, '@');
        return preg_match(self::HANDLE[$platform], $v) ? $v : '';
    }

    /** A WhatsApp number as wa.me wants it: international digits, no plus. '' when unreadable. */
    public static function whatsapp(string $raw, string $country = 'NG'): string
    {
        $e164 = Phone::normalize($raw, $country);
        return $e164 !== null ? ltrim($e164, '+') : '';
    }

    /** Whole naira from "₦25,000", "25000" or "25 000". Null when it is not one. */
    public static function price(string $raw): ?int
    {
        $v = preg_replace('/[\s,₦]|NGN|naira/iu', '', trim($raw)) ?? '';
        if ($v === '' || !ctype_digit($v) || strlen($v) > 10) return null;
        $n = (int) $v;
        return $n >= 1 && $n <= self::MAX_PRICE ? $n : null;
    }

    public static function knownCountry(string $cc): bool
    {
        return $cc !== '' && isset(NationsLive::NAMES[$cc]);
    }

    private static function text(string $raw, int $max): string
    {
        $v = trim(preg_replace('~\s+~u', ' ', strip_tags($raw)) ?? '');
        return mb_substr($v, 0, $max);
    }

    /** Plain text that keeps its paragraph breaks (OrgBrand::clipText's rule). */
    private static function paragraphs(string $raw, int $max): string
    {
        $v = str_replace(["\r\n", "\r"], "\n", strip_tags($raw));
        $v = preg_replace('~[ \t]+~u', ' ', $v) ?? $v;
        $v = preg_replace('~ ?\n ?~u', "\n", $v) ?? $v;
        $v = preg_replace('~\n{3,}~u', "\n\n", $v) ?? $v;
        return mb_substr(trim($v), 0, $max);
    }
}
