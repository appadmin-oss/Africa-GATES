<?php
declare(strict_types=1);

namespace AfricaGates\Support;

/**
 * schema.org JSON-LD, built in PHP rather than hand-assembled in Twig.
 *
 * ── WHY NOT IN THE TEMPLATE ──────────────────────────────────────────────────
 * A nominee called O'Brien, an event titled `Gala "2026"`, a venue with a newline in
 * it — any of them breaks hand-written JSON in a template, and the failure is silent:
 * Google drops the block and nobody notices for a quarter. Built here, `json_encode`
 * owns the escaping and the structure is checkable by a test.
 *
 * ── AND WHY THESE FOUR TYPES ─────────────────────────────────────────────────
 * Not everything benefits. The four that do, on this platform:
 *
 *   · Event — the only one with a commercial rich result. Date, venue and PRICE show
 *     in the search listing itself, which is the difference between an impression and
 *     a click on a page that sells tickets.
 *   · Person — hundreds of nominee pages. People search NAMES, and a name is the one
 *     query where a small site can outrank a large one, because the large one has no
 *     page for it.
 *   · ItemList — the leaderboard. "Africa GATES winners 2026" spikes hard around
 *     results day and resolves to a ranked list, which is exactly what this markup
 *     describes.
 *   · NGO + DonateAction — every partner appeal page. Added after the fundraising surface
 *     turned out to be in no sitemap section either: these are the pages whose only job is
 *     to be found by somebody searching for a cause, and a search result that shows the
 *     organisation and what it is raising for is the difference between "some website" and
 *     "the borehole appeal I was told about".
 *
 * Organization/WebSite/FAQPage/Article already exist in the templates; this does not
 * duplicate them.
 */
final class Schema
{
    /**
     * An event that may or may not sell tickets.
     *
     * @param array<string,mixed> $e   a gates_site_events row
     * @param list<array{name?:string,price?:int|string,url?:string,available?:bool}> $tiers
     * @return array<string,mixed>
     */
    public static function event(array $e, string $siteUrl, array $tiers = [], string|array $image = ''): array
    {
        $slug = trim((string) ($e['slug'] ?? ''));
        $url  = rtrim($siteUrl, '/') . '/events' . ($slug !== '' ? '/' . rawurlencode($slug) : '');

        $out = [
            '@context'   => 'https://schema.org',
            '@type'      => 'Event',
            'name'       => self::text($e['title'] ?? ''),
            'url'        => $url,
            // Google warns on a missing eventStatus and on a missing attendance mode; both
            // are cheap to state and both change how the result renders.
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        ];

        $start = self::iso($e['event_date'] ?? null);
        if ($start !== null) $out['startDate'] = $start;
        $end = self::iso($e['ends_at'] ?? null);
        if ($end !== null) $out['endDate'] = $end;

        $desc = self::text($e['summary'] ?? $e['description'] ?? '');
        if ($desc !== '') $out['description'] = mb_substr($desc, 0, 500);

        // One uploaded photo, or — with none — the three default-cover ratios Google asks
        // for (16:9, 4:3, 1:1; DEFAULT-GRAPHICS §7). Never empty-string entries.
        $images = array_values(array_filter(array_map('trim', (array) $image), static fn ($i) => $i !== ''));
        if ($images !== []) $out['image'] = array_map(static fn ($i) => self::absolute($i, $siteUrl), $images);

        $venue = self::text($e['venue'] ?? '');
        if ($venue !== '') {
            $out['location'] = [
                '@type'   => 'Place',
                'name'    => $venue,
                'address' => self::text($e['address'] ?? $venue),
            ];
        }

        $out['organizer'] = [
            '@type' => 'Organization',
            'name'  => 'Africa GATES',
            'url'   => rtrim($siteUrl, '/'),
        ];

        // Offers are what produce the price in the listing. Only real, priced tiers —
        // inventing a free offer for an event that has none is a rich result that lies.
        $offers = [];
        foreach ($tiers as $t) {
            $price = (int) ($t['price'] ?? 0);
            if ($price < 1) continue;
            $offers[] = array_filter([
                '@type'         => 'Offer',
                'name'          => self::text($t['name'] ?? ''),
                'price'         => (string) $price,
                'priceCurrency' => 'NGN',
                'url'           => $url,
                'availability'  => ($t['available'] ?? true)
                    ? 'https://schema.org/InStock'
                    : 'https://schema.org/SoldOut',
            ], static fn($v) => $v !== '' && $v !== null);
        }
        if ($offers !== []) $out['offers'] = $offers;

        return $out;
    }

    /**
     * A nominee or a registry profile.
     *
     * @param array<string,mixed> $p
     * @return array<string,mixed>
     */
    public static function person(array $p, string $siteUrl, string $pageUrl, string $image = ''): array
    {
        $out = [
            '@context' => 'https://schema.org',
            '@type'    => 'Person',
            'name'     => self::text($p['name'] ?? $p['display_name'] ?? ''),
            'url'      => $pageUrl,
        ];

        $desc = self::text($p['tagline'] ?? $p['story'] ?? $p['bio'] ?? '');
        if ($desc !== '') $out['description'] = mb_substr($desc, 0, 500);

        if ($image !== '') $out['image'] = self::absolute($image, $siteUrl);

        $org = self::text($p['organisation'] ?? $p['nominee_org'] ?? '');
        if ($org !== '') {
            $out['affiliation'] = ['@type' => 'Organization', 'name' => $org];
        }

        // The country's NAME. A bare "NG" is not a country to a search engine, and
        // profilePage() was corrected for exactly this while the nominee page kept the code.
        $country = trim((string) ($p['country_code'] ?? ''));
        if ($country !== '') {
            $out['nationality'] = ['@type' => 'Country', 'name' => NationsLive::name($country)];
        }

        // The award is the reason the page exists, so it is the thing worth stating — whole:
        // which award, which year, and whether they won. "Africa GATES nominee — Best Choir"
        // reads the same for every edition of every programme, so a search for the person
        // could not tell a 2026 winner from a 2024 nominee.
        $cat = self::text($p['category_title'] ?? '');
        if ($cat !== '') {
            $honour = match ((string) ($p['status'] ?? '')) {
                'winner'    => 'Winner',
                'runner_up' => 'Runner-up',
                default     => 'Nominee',
            };
            $year = (int) ($p['year'] ?? 0);
            $prog = self::text($p['programme_title'] ?? '');
            $out['award'] = 'Africa GATES ' . ($year > 0 ? $year . ' ' : '') . $honour . ' — ' . $cat
                          . ($prog !== '' ? ' (' . $prog . ')' : '');
        }

        // The person's own accounts — what lets a search engine tie this page to the same
        // person elsewhere, the signal a knowledge panel is built from. Only from fields the
        // person filled in on their own approved registry profile, never guessed from a name.
        $same = [];
        if (($w = self::link((string) ($p['website'] ?? ''))) !== '') $same[] = $w;
        foreach (['twitter_handle' => 'https://x.com/', 'instagram_handle' => 'https://www.instagram.com/'] as $col => $root) {
            $h = ltrim(trim((string) ($p[$col] ?? '')), '@');
            if (preg_match('/^[A-Za-z0-9_.]{1,30}$/', $h)) $same[] = $root . $h;
        }
        if ($same !== []) $out['sameAs'] = $same;

        // Independent coverage of them, as staff checked and chose to publish it
        // (Services\PublicImpact). Press and media only: an award listing or a link to their
        // own work is not something written ABOUT them. This is the signal a search engine
        // cannot get from markup about our own page — that somebody else wrote about this person.
        $about = [];
        foreach ((array) ($p['coverage'] ?? []) as $c) {
            if (!in_array($c['kind'] ?? '', ['press', 'media'], true)) continue;
            $u = self::link((string) ($c['url'] ?? ''));
            $t = self::text($c['title'] ?? '');
            if ($u === '' || $t === '') continue;
            $w = ['@type' => ($c['kind'] === 'media') ? 'MediaObject' : 'NewsArticle', 'name' => $t, 'url' => $u];
            $src = self::text($c['source'] ?? '');
            if ($src !== '') $w['publisher'] = ['@type' => 'Organization', 'name' => $src];
            $about[] = $w;
            if (count($about) >= 10) break;
        }
        if ($about !== []) $out['subjectOf'] = $about;

        return $out;
    }

    /**
     * A registry profile page: `ProfilePage` with the person or the organisation as its main
     * entity — the type search engines read a profile by. An organisation's profile used to
     * be described as a Person, and nationality was the bare country code.
     *
     * Everything typed by the profile's owner goes through text(), as everywhere here.
     *
     * @param array<string,mixed> $p a gates_profiles row
     * @return array<string,mixed>
     */
    public static function profilePage(array $p, string $siteUrl, string $pageUrl, string $image = ''): array
    {
        $isOrg = in_array((string) ($p['profile_type'] ?? 'individual'), ['organisation', 'business'], true);
        $who = ['@type' => $isOrg ? 'Organization' : 'Person', 'name' => self::text($p['display_name'] ?? ''), 'url' => $pageUrl];
        $desc = self::text($p['bio'] ?? $p['tagline'] ?? '');
        if ($desc !== '') $who['description'] = mb_substr($desc, 0, 500);
        if ($image !== '') $who[$isOrg ? 'logo' : 'image'] = self::absolute($image, $siteUrl);
        $cat = self::text($p['category'] ?? '');
        if ($cat !== '') $who[$isOrg ? 'knowsAbout' : 'jobTitle'] = $cat;

        $cc = strtoupper(trim((string) ($p['country_code'] ?? '')));
        $country = $cc !== '' ? NationsLive::name($cc) : '';
        $city = self::text($p['location_city'] ?? '');
        if ($country !== '' || $city !== '') {
            $addr = ['@type' => 'PostalAddress'];
            if ($city !== '') $addr['addressLocality'] = $city;
            if ($cc !== '') $addr['addressCountry'] = $cc;
            $who[$isOrg ? 'address' : 'homeLocation'] = $isOrg ? $addr : ['@type' => 'Place', 'address' => $addr];
        }
        if (!$isOrg && $country !== '') $who['nationality'] = ['@type' => 'Country', 'name' => $country];

        $out = ['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'url' => $pageUrl, 'mainEntity' => $who];
        foreach (['registered_at' => 'dateCreated', 'updated_at' => 'dateModified'] as $col => $key) {
            $t = strtotime((string) ($p[$col] ?? ''));
            if ($t) $out[$key] = date('c', $t);
        }
        return $out;
    }

    /**
     * A ranked list — the leaderboard.
     *
     * @param list<array{name?:string,url?:string}> $items already in rank order
     * @return array<string,mixed>
     */
    public static function itemList(string $name, array $items, string $siteUrl, int $limit = 25): array
    {
        $elements = [];
        $pos = 0;
        foreach ($items as $i) {
            if ($pos >= $limit) break;   // a 400-entry list in the head helps nobody
            $label = self::text($i['name'] ?? '');
            if ($label === '') continue;
            $pos++;
            $el = ['@type' => 'ListItem', 'position' => $pos, 'name' => $label];
            $u = trim((string) ($i['url'] ?? ''));
            if ($u !== '') $el['url'] = self::absolute($u, $siteUrl);
            $elements[] = $el;
        }

        return [
            '@context'        => 'https://schema.org',
            '@type'           => 'ItemList',
            'name'            => self::text($name),
            'itemListOrder'   => 'https://schema.org/ItemListOrderDescending',
            'numberOfItems'   => count($elements),
            'itemListElement' => $elements,
        ];
    }

    /**
     * A description sized for a search snippet.
     *
     * Built on {@see text()} rather than repeating its whitespace handling.
     */
    private static function snippet(string $raw, int $max = 300): string
    {
        $v = self::text($raw);
        return mb_strlen($v) <= $max ? $v : rtrim(mb_substr($v, 0, $max - 1)) . '…';
    }

    /** Collapse whitespace and strip markup — schema values are plain text. */
    private static function text(mixed $v): string
    {
        $s = trim(strip_tags((string) $v));

        return (string) preg_replace('/\s+/', ' ', $s);
    }

    /**
     * A stored (UTC) datetime as ISO-8601 WITH the offset.
     *
     * Google reads a bare local datetime as the searcher's own timezone, so an event
     * at 18:00 WAT advertises itself as 18:00 wherever the reader is. The offset is
     * the whole point of emitting this rather than the stored string.
     */
    private static function iso(mixed $v): ?string
    {
        $s = trim((string) $v);
        if ($s === '' || str_starts_with($s, '0000-00-00')) return null;

        try {
            return (new \DateTimeImmutable($s, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone(DisplayTime::zone()))
                ->format('c');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A nominee's or a profile's business (Services\Business\Showcase), as `LocalBusiness`
     * when it names a city — the type a local search reads, and one that needs a place to be
     * valid — and as `Organization` otherwise. Its founder is the person the page is about.
     *
     * Everything the owner typed goes through text(). Links are the showcase's own, already
     * parsed as https with a real host; `sameAs` is what ties the business to its accounts.
     * Prices are the owner's own published prices, in naira, on the item they named — not a
     * measurement that can drift — so they are stated as offers.
     *
     * @param array<string,mixed> $doc a cleaned showcase document
     * @return array<string,mixed>
     */
    public static function business(array $doc, string $siteUrl, string $pageUrl, string $founder = ''): array
    {
        $city = self::text($doc['city'] ?? '');
        $cc   = strtoupper(trim((string) ($doc['country'] ?? '')));
        $out  = [
            '@context' => 'https://schema.org',
            '@type'    => $city !== '' ? 'LocalBusiness' : 'Organization',
            'name'     => self::text($doc['name'] ?? ''),
            'url'      => self::link((string) ($doc['website'] ?? '')) ?: $pageUrl,
        ];
        $desc = self::text(($doc['tagline'] ?? '') !== '' ? $doc['tagline'] : ($doc['description'] ?? ''));
        if ($desc !== '') $out['description'] = mb_substr($desc, 0, 500);
        if ($city !== '' || $cc !== '') {
            $addr = ['@type' => 'PostalAddress'];
            if ($city !== '') $addr['addressLocality'] = $city;
            if ($cc !== '') $addr['addressCountry'] = $cc;
            $out['address'] = $addr;
        }
        $same = [];
        foreach ((array) ($doc['links'] ?? []) as $l) {
            $href = self::link((string) ($l['href'] ?? ''));
            if ($href !== '' && in_array($l['key'] ?? '', ['instagram', 'x', 'tiktok'], true)) $same[] = $href;
        }
        if ($same !== []) $out['sameAs'] = $same;
        $founder = self::text($founder);
        if ($founder !== '') $out['founder'] = ['@type' => 'Person', 'name' => $founder, 'url' => $pageUrl];

        $offers = [];
        foreach ((array) ($doc['products'] ?? []) as $p) {
            $name = self::text($p['title'] ?? '');
            if ($name === '') continue;
            $item = ['@type' => 'Thing', 'name' => $name];
            $t = self::text($p['text'] ?? '');
            if ($t !== '') $item['description'] = $t;
            $offer = ['@type' => 'Offer', 'itemOffered' => $item];
            if (is_int($p['price'] ?? null)) { $offer['price'] = (string) $p['price']; $offer['priceCurrency'] = 'NGN'; }
            if (($u = self::link((string) ($p['url'] ?? ''))) !== '') $offer['url'] = $u;
            $offers[] = $offer;
        }
        if ($offers !== []) $out['makesOffer'] = $offers;
        return $out;
    }

    /**
     * A `/@handle` profile: Google's ProfilePage, with the person or organisation as its main
     * entity under the schema.org type its archetype names (Social\ProfileKind) — a school as
     * an `EducationalOrganization`, a non-profit as an `NGO` — the handle as `alternateName`,
     * and the counts Google's profile result reads: followers (`FollowAction`) and posts
     * (`WriteAction`). Every award they stood in is stated whole, and coverage staff published
     * (press, media) is `subjectOf`.
     *
     * Only counts this platform holds are stated — no likes, no "reach" — and a count of zero
     * is still a statement, so it is included: a new profile with no followers says so.
     *
     * @param array<string,mixed> $sp from Social\SocialProfile::build()
     * @return array<string,mixed>
     */
    public static function socialProfile(array $sp, string $siteUrl, string $pageUrl, string $image = ''): array
    {
        $type = (string) ($sp['schema_type'] ?? 'Person');
        $isPerson = $type === 'Person';
        $who = [
            '@type'         => $type,
            'name'          => self::text($sp['name'] ?? ''),
            'alternateName' => '@' . self::text($sp['handle'] ?? ''),
            'identifier'    => self::text($sp['handle'] ?? ''),
            'url'           => $pageUrl,
        ];
        $desc = self::text($sp['bio'] ?? '');
        if ($desc === '') $desc = self::text($sp['story'] ?? '');
        if ($desc !== '') $who['description'] = mb_substr($desc, 0, 500);
        if ($image !== '') $who[$isPerson ? 'image' : 'logo'] = self::absolute($image, $siteUrl);

        $cc = strtoupper(trim((string) ($sp['country_code'] ?? '')));
        if ($cc !== '') {
            if ($isPerson) $who['nationality'] = ['@type' => 'Country', 'name' => NationsLive::name($cc)];
            else $who['address'] = ['@type' => 'PostalAddress', 'addressCountry' => $cc];
        }
        $org = self::text($sp['org'] ?? '');
        if ($isPerson && $org !== '') $who['affiliation'] = ['@type' => 'Organization', 'name' => $org];

        $awards = [];
        foreach ((array) ($sp['entries'] ?? []) as $e) {
            $honour = match ((string) ($e['status'] ?? '')) { 'winner' => 'Winner', 'runner_up' => 'Runner-up', default => 'Nominee' };
            $awards[] = 'Africa GATES ' . ((int) ($e['year'] ?? 0) > 0 ? (int) $e['year'] . ' ' : '') . $honour . ' — '
                      . self::text($e['category'] ?? '') . ' (' . self::text($e['programme'] ?? '') . ')';
        }
        if ($awards !== []) $who['award'] = count($awards) === 1 ? $awards[0] : $awards;

        $same = [];
        foreach ((array) ($sp['links'] ?? []) as $l) if (($u = self::link((string) ($l['url'] ?? ''))) !== '') $same[] = $u;
        if ($same !== []) $who['sameAs'] = $same;

        $who['interactionStatistic'] = ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/FollowAction',
                                        'userInteractionCount' => (int) ($sp['followers'] ?? 0)];
        $who['agentInteractionStatistic'] = ['@type' => 'InteractionCounter', 'interactionType' => 'https://schema.org/WriteAction',
                                             'userInteractionCount' => (int) ($sp['counts']['posts'] ?? 0)];

        $about = [];
        foreach ((array) ($sp['impact'] ?? []) as $c) {
            if (!in_array($c['kind'] ?? '', ['press', 'media'], true)) continue;
            $u = self::link((string) ($c['url'] ?? ''));
            $t = self::text($c['title'] ?? '');
            if ($u === '' || $t === '') continue;
            $w = ['@type' => $c['kind'] === 'media' ? 'MediaObject' : 'NewsArticle', 'name' => $t, 'url' => $u];
            $src = self::text($c['source'] ?? '');
            if ($src !== '') $w['publisher'] = ['@type' => 'Organization', 'name' => $src];
            $about[] = $w;
            if (count($about) >= 10) break;
        }
        if ($about !== []) $who['subjectOf'] = $about;

        // What they sell in the Africa GATES shop (Social\ShopMakers), as offers a search
        // engine can tie to them. Naira, because the shop charges in Naira whatever the
        // display currency; a sold-out product says so rather than being left out.
        $offers = [];
        foreach ((array) ($sp['shop'] ?? []) as $i) {
            $n = self::text($i['name'] ?? '');
            if ($n === '') continue;
            $prod = ['@type' => 'Product', 'name' => $n, 'url' => self::absolute((string) ($i['url'] ?? ''), $siteUrl)];
            if (($i['cover'] ?? '') !== '') $prod['image'] = self::absolute((string) \AfricaGates\Support\Media::url((string) $i['cover']), $siteUrl);
            $offers[] = ['@type' => 'Offer', 'itemOffered' => $prod, 'price' => (string) (int) ($i['price_naira'] ?? 0),
                         'priceCurrency' => 'NGN', 'url' => $prod['url'],
                         'availability' => !empty($i['sold_out']) ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock'];
        }
        if ($offers !== []) $who['makesOffer'] = $offers;

        $out = ['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'url' => $pageUrl, 'mainEntity' => $who];
        $t = strtotime((string) ($sp['since'] ?? ''));
        if ($t) $out['dateCreated'] = date('c', $t);
        return $out;
    }

    /**
     * Several entities in one JSON-LD block. The layout prints ONE `schema` per page, so a page
     * about a person who runs a business publishes both as an `@graph` rather than choosing.
     *
     * @param array<string,mixed> ...$nodes each a complete node (its own `@context` is dropped)
     * @return array<string,mixed>
     */
    public static function graph(array ...$nodes): array
    {
        $nodes = array_values(array_filter($nodes, static fn (array $n) => $n !== []));
        if (count($nodes) === 1) return $nodes[0];
        return ['@context' => 'https://schema.org',
                '@graph'   => array_map(static function (array $n): array { unset($n['@context']); return $n; }, $nodes)];
    }

    /**
     * An https link with nothing in it that could leave the attribute or the script block —
     * the showcase already parsed it, and this does not take that on trust.
     */
    private static function link(string $url): string
    {
        $u = trim($url);
        return preg_match('~^https://[^\\s<>"\'`]+$~', $u) ? $u : '';
    }

    /** Schema requires absolute URLs; a relative one is silently ignored. */
    private static function absolute(string $url, string $siteUrl): string
    {
        if ($url === '' || str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }

        return rtrim($siteUrl, '/') . '/' . ltrim($url, '/');
    }

    /**
     * A partner organisation's appeal page, and the specific campaign when there is one.
     *
     * ── WHAT IS ASSERTED HERE, AND WHAT IS DELIBERATELY NOT ─────────────────
     *
     * The organisation, what it is raising for, and where to give. NOT the amount raised so
     * far — schema.org has no honest slot for it, and the nearest ones
     * (`AggregateOffer`, `MonetaryAmount`) would put a figure into a search result that is
     * hours or days stale. A fundraising total that drifts from the rows underneath it is
     * the one number nobody forgives, and a cached one in somebody else's index is a number
     * we cannot correct.
     *
     * `target_naira` IS included when set: a target is a fixed, published commitment rather
     * than a moving measurement, so it cannot go stale in the same way.
     *
     * NGO rather than Organization, because that is what these partners are and the
     * narrower type is the one that earns a knowledge panel.
     *
     * @param array<string,mixed>|object      $org  a gates_partner_orgs row
     * @param array<string,mixed>|object|null $camp a gates_org_campaigns row, or null
     * @return array<string,mixed>
     */
    public static function appeal(array|object $org, array|object|null $camp,
                                  string $siteUrl, string $pageUrl,
                                  string $logo = '', string $description = ''): array
    {
        $o = (array) $org;
        $c = $camp === null ? [] : (array) $camp;

        // ── EVERY VALUE GOES THROUGH text(), INCLUDING THE NAMES ────────────
        //
        // Not tidiness. Campaign titles and organisation names are written by PARTNERS from
        // their own dashboard, and the layout renders this block with JSON_UNESCAPED_SLASHES
        // — so a title containing `</script>` would close the script element early and put
        // whatever followed into the document as markup. `text()` runs strip_tags, which is
        // what event() and person() have always done and what this method was missing.
        $name = self::text($o['name'] ?? '');
        if ($name === '') return [];

        $orgNode = array_filter([
            '@type'       => 'NGO',
            'name'        => $name,
            'legalName'   => self::text($o['legal_name'] ?? '') ?: null,
            'url'         => rtrim($siteUrl, '/') . GivingUrl::org((string) ($o['slug'] ?? '')),
            'logo'        => $logo !== '' ? $logo : null,
            'description' => self::snippet($description !== '' ? $description
                                                        : (string) ($o['description'] ?? '')) ?: null,
            // The registration number, which is the single most useful fact a stranger
            // deciding whether to give can check independently of us.
            'identifier'  => self::text($o['cac_number'] ?? '') ?: null,
        ], static fn ($v) => $v !== null && $v !== '');

        $title = self::text($c['title'] ?? '');
        $target = (int) ($c['target_naira'] ?? 0);

        $action = array_filter([
            '@type'       => 'DonateAction',
            'name'        => $title !== '' ? $title : ('Donate to ' . $name),
            'description' => self::snippet((string) ($c['summary'] ?? '')) ?: null,
            'recipient'   => $orgNode,
            'target'      => [
                '@type'       => 'EntryPoint',
                'urlTemplate' => $pageUrl,
                'actionPlatform' => 'https://schema.org/DesktopWebPlatform',
            ],
            // A published commitment, not a moving measurement. See the note above.
            'price'         => $target > 0 ? (string) $target : null,
            'priceCurrency' => $target > 0 ? 'NGN' : null,
        ], static fn ($v) => $v !== null && $v !== '' && $v !== []);

        return [
            '@context' => 'https://schema.org',
            '@graph'   => [$orgNode + ['@id' => $pageUrl . '#organisation'], $action],
        ];
    }

}
