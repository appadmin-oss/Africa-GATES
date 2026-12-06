<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\Slug;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Where a place is, and what it is called (owner, 6 Dec 2026: "make the location feature smarter
 * and scalable").
 *
 * Places matched people to stations from two typed constants: Nigeria's state capitals and
 * Lagos's twenty Local Governments. Every other Local Government in the country was measured
 * from its state capital, and the only way to do better was a deploy. Love Exchange growing
 * past Lagos (Network) made that the bottleneck: each new location needed somebody to edit PHP.
 * This class is the ONE answer to "where is this place", and it asks four sources in order,
 * best first:
 *
 *   1. staff        a centre set on the Locations and branches tab (lx_place_centres). Settable
 *                   without a deploy, because there is no shell on production;
 *   2. built-in     Places::LGAS, the centres this file shipped with;
 *   3. branches     the average of the map pins of branches in that Local Government. A pin is
 *                   a real position somebody typed, so a Local Government with pinned branches
 *                   has a centre the moment its first branch is pinned, with nobody asked;
 *   4. state        the state capital — the fallback, and SAID to be one (precision 'state'),
 *                   so the page never quotes a capital-to-branch distance as if it were exact.
 *
 * Names are compared by KEY, not by spelling. "Ifako Ijaiye", "Ifako-Ijaiye" and "ifako ijaiye
 * LGA" are one Local Government; comparing what was typed sent a person whose Local Government
 * HAS a branch to the "none here, the nearest is…" branch because of a hyphen.
 *
 * Nothing here invents a coordinate. A place this class cannot locate from the four sources is
 * located at its state capital and labelled so; the fix is a centre on the admin tab, not a
 * number typed into this file from memory.
 */
final class Gazetteer
{
    public const P_STAFF = 'staff';
    public const P_BUILTIN = 'builtin';
    public const P_BRANCHES = 'branches';
    public const P_STATE = 'state';

    /** Precisions good enough to call a Local Government's centre (a capital is not). */
    public const LOCAL = [self::P_STAFF, self::P_BUILTIN, self::P_BRANCHES];

    /** Nigeria, generously: a centre or pin outside this box is a typing mistake. */
    public const BOUNDS = ['NG' => ['lat' => [4.0, 14.0], 'lng' => [2.5, 15.0]]];

    /**
     * The comparison key for a Local Government: accents folded, case and punctuation dropped,
     * and a trailing "LGA" / "Local Government (Area)" removed, since people type it.
     */
    public static function key(string $name): string
    {
        $s = trim($name);
        $s = (string) preg_replace('/\b(local\s+government(\s+area)?|l\.?\s*g\.?\s*a\.?)\s*$/iu', '', $s);
        return str_replace('-', '', Slug::make($s, 0));
    }

    /**
     * The canonical spelling of a Local Government: the built-in name or a staff centre's name
     * when the key matches, otherwise what was typed, tidied. Stored on a branch so that one
     * place has one spelling everywhere it is shown.
     */
    public static function canonical(string $state, string $lga): string
    {
        $k = self::key($lga);
        if ($k === '') return trim($lga);
        foreach (self::builtin($state) as $name => $_) if (self::key($name) === $k) return $name;
        foreach (self::staffRows('NG', $state) as $r) if ((string) $r->lga_key === $k) return (string) $r->lga;
        return (string) preg_replace('/\s+/', ' ', trim($lga));
    }

    /**
     * A place's centre, best source first.
     *
     * @return array{0:float,1:float,2:string}|null [lat, lng, precision]
     */
    public static function centre(string $country, string $state, string $lga): ?array
    {
        $country = $country === '' ? 'NG' : strtoupper($country);
        $k = self::key($lga);
        if ($k !== '') {
            foreach (self::staffRows($country, $state) as $r) {
                if ((string) $r->lga_key === $k) return [(float) $r->lat, (float) $r->lng, self::P_STAFF];
            }
            foreach (self::builtin($state) as $name => $p) {
                if (self::key($name) === $k) return [$p[0], $p[1], self::P_BUILTIN];
            }
            $pins = self::branchPins($country, $state, $k);
            if ($pins !== []) {
                $lat = array_sum(array_column($pins, 0)) / count($pins);
                $lng = array_sum(array_column($pins, 1)) / count($pins);
                return [round($lat, 5), round($lng, 5), self::P_BRANCHES];
            }
        }
        $cap = Places::STATES[$state] ?? null;
        return $cap === null ? null : [$cap[0], $cap[1], self::P_STATE];
    }

    /**
     * Local Governments to suggest for a state: built-in, staff centres and every branch's —
     * one entry per key, in the canonical spelling. Grows as the network does.
     *
     * @return list<string>
     */
    public static function lgas(string $state): array
    {
        if ($state === '') return [];
        $out = [];
        foreach (array_keys(self::builtin($state)) as $n) $out[self::key($n)] ??= $n;
        foreach (self::staffRows('NG', $state) as $r) $out[(string) $r->lga_key] ??= (string) $r->lga;
        if (SchemaHas::table(Tables::STATIONS) && SchemaHas::column(Tables::STATIONS, 'lga')) {
            $names = DB::table(Tables::STATIONS)->where('state', $state)->whereNotNull('lga')->distinct()->pluck('lga')->all();
            foreach ($names as $n) if (($k = self::key((string) $n)) !== '') $out[$k] ??= (string) $n;
        }
        unset($out['']);
        $names = array_values($out);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        return $names;
    }

    /**
     * Branches measured from their state capital — no pin, and no centre for their Local
     * Government from any source. The admin tab lists these as the work that makes "nearest"
     * honest. @return list<array{state:string, lga:string, branches:int}>
     */
    public static function gaps(): array
    {
        if (!SchemaHas::table(Tables::STATIONS) || !SchemaHas::column(Tables::STATIONS, 'lga')) return [];
        $pinned = SchemaHas::column(Tables::STATIONS, 'lat');
        $out = [];
        foreach (DB::table(Tables::STATIONS)->get() as $s) {
            if ($pinned && $s->lat !== null && $s->lat !== '') continue;
            $state = (string) ($s->state ?? '');
            $lga = (string) ($s->lga ?? '');
            $c = self::centre((string) ($s->country ?? 'NG'), $state, $lga);
            if ($c !== null && $c[2] !== self::P_STATE) continue;
            $k = $state . '|' . self::key($lga);
            $out[$k] ??= ['state' => $state, 'lga' => $lga, 'branches' => 0];
            $out[$k]['branches']++;
        }
        return array_values($out);
    }

    /** Centres staff have set, for the admin tab. @return list<object> */
    public static function staffCentres(): array
    {
        if (!SchemaHas::table(Tables::PLACE_CENTRES)) return [];
        return DB::table(Tables::PLACE_CENTRES)->orderBy('state')->orderBy('lga')->get()->all();
    }

    /**
     * Set, move or clear a Local Government's centre. Both coordinates empty clears it (the place
     * falls back to the next source). "6.60, 3.35" pasted whole into the latitude field — the
     * way a map app copies a point — is read as both.
     *
     * @return array{0:bool,1:string}
     */
    public static function save(array $in, string $actor): array
    {
        if (!SchemaHas::table(Tables::PLACE_CENTRES)) return [false, 'Run the latest setup step first: place centres are not set up yet.'];
        $country = strtoupper(Needs::line($in['country'] ?? 'NG')) ?: 'NG';
        $state = Needs::line($in['state'] ?? '');
        if (!isset(Places::COUNTRIES[$country])) return [false, 'Choose a country from the list.'];
        if (!isset(Places::STATES[$state])) return [false, 'Choose the state.'];
        $lga = mb_substr(self::canonical($state, Needs::line($in['lga'] ?? '')), 0, 80);
        $key = self::key($lga);
        if (mb_strlen($lga) < 2 || $key === '') return [false, 'Enter the Local Government.'];
        $pin = self::pin((string) ($in['lat'] ?? ''), (string) ($in['lng'] ?? ''), $country);
        if (is_string($pin)) return [false, $pin];
        $where = ['country' => $country, 'state' => $state, 'lga_key' => $key];
        $old = DB::table(Tables::PLACE_CENTRES)->where($where)->first();
        if ($pin === null) {
            if (!$old) return [false, 'Enter the centre’s latitude and longitude.'];
            DB::table(Tables::PLACE_CENTRES)->where('id', $old->id)->delete();
            Events::record('place', $state . '/' . $lga, 'place.cleared', $old->lat . ',' . $old->lng, null, $actor);
            return [true, $lga . '’s centre cleared. It is measured from ' . self::nextSourceWords($country, $state, $lga) . ' now.'];
        }
        $row = $where + ['lga' => $lga, 'lat' => $pin[0], 'lng' => $pin[1], 'updated_by' => $actor,
                         'updated_at' => Carbon::now('UTC')->toDateTimeString()];
        if ($old) DB::table(Tables::PLACE_CENTRES)->where('id', $old->id)->update($row);
        else DB::table(Tables::PLACE_CENTRES)->insert($row);
        Events::record('place', $state . '/' . $lga, 'place.centred', $old ? $old->lat . ',' . $old->lng : null, $pin[0] . ',' . $pin[1], $actor);
        return [true, $lga . ', ' . $state . ' now has its own centre. Distances to and from it are measured from there.'];
    }

    /**
     * A typed map point, checked. '' for both → null (no pin). A whole "lat, lng" in the first
     * field is split. Outside the country's box → what to fix, naming the likely cause.
     *
     * @return array{0:float,1:float}|string|null
     */
    public static function pin(string $lat, string $lng, string $country = 'NG'): array|string|null
    {
        [$lat, $lng] = [trim($lat), trim($lng)];
        if ($lng === '' && preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/', $lat, $m)) {
            [$lat, $lng] = [$m[1], $m[2]];
        }
        if ($lat === '' && $lng === '') return null;
        if ($lat === '' || $lng === '') return 'A map pin needs both latitude and longitude — or neither.';
        if (!is_numeric($lat) || !is_numeric($lng)) return 'Latitude and longitude are numbers, like 6.6018 and 3.3515.';
        [$la, $lo] = [round((float) $lat, 5), round((float) $lng, 5)];
        $box = self::BOUNDS[$country] ?? null;
        if ($box !== null && !self::inBox($la, $lo, $box)) {
            return self::inBox($lo, $la, $box)
                ? 'Those look swapped — latitude comes first (about 6.6 for Lagos), then longitude (about 3.3).'
                : 'That point is outside ' . (Places::COUNTRIES[$country] ?? $country) . '. Check the numbers.';
        }
        return [$la, $lo];
    }

    // ── internals ────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0:float,1:float}> */
    private static function builtin(string $state): array
    {
        return Places::LGAS[$state] ?? [];
    }

    /** @return list<object> */
    private static function staffRows(string $country, string $state): array
    {
        if ($state === '' || !SchemaHas::table(Tables::PLACE_CENTRES)) return [];
        return DB::table(Tables::PLACE_CENTRES)->where('country', $country)->where('state', $state)->get()->all();
    }

    /** Pins of branches (on or off: a switched-off branch is still where it is) in one Local Government. @return list<array{0:float,1:float}> */
    private static function branchPins(string $country, string $state, string $key): array
    {
        if (!SchemaHas::table(Tables::STATIONS) || !SchemaHas::column(Tables::STATIONS, 'lat')) return [];
        $rows = DB::table(Tables::STATIONS)->where('state', $state)->whereNotNull('lat')->whereNotNull('lng')
            ->get(['country', 'lga', 'lat', 'lng'])->all();
        $out = [];
        foreach ($rows as $r) {
            if (strtoupper((string) ($r->country ?: 'NG')) !== $country || self::key((string) $r->lga) !== $key) continue;
            if ($r->lat === '' || $r->lng === '') continue;
            $out[] = [(float) $r->lat, (float) $r->lng];
        }
        return $out;
    }

    private static function nextSourceWords(string $country, string $state, string $lga): string
    {
        $c = self::centre($country, $state, $lga);
        return match ($c[2] ?? null) {
            self::P_BUILTIN => 'its built-in centre',
            self::P_BRANCHES => 'its branches’ map pins',
            default => 'the ' . $state . ' state capital',
        };
    }

    /** @param array{lat:array{0:float,1:float},lng:array{0:float,1:float}} $box */
    private static function inBox(float $lat, float $lng, array $box): bool
    {
        return $lat >= $box['lat'][0] && $lat <= $box['lat'][1] && $lng >= $box['lng'][0] && $lng <= $box['lng'][1];
    }
}
