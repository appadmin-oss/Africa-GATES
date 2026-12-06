<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Where a person is, and which Love Station serves them (owner, 1 Dec 2026).
 *
 * The ask form asks Country → State → Local Government, and the station follows from those. The
 * rule, decided by the owner:
 *   · stations in the person's own Local Government — they choose theirs (chosen for them when
 *     there is only one);
 *   · none there — the NEAREST station is chosen, the page says which and roughly how far, and the
 *     person can change it. Nobody asking for help is sent off to open a station.
 *
 * This class is the ONE matcher: the page asks it through /love-exchange/ask/match as the fields
 * change, and the server asks it again when the form arrives (a browser without script, or a
 * person who never touched the station field). Two matchers would be two answers to "which station
 * is mine".
 *
 * "Nearest" is measured between PLACES, not addresses. A station is where its map pin is; a
 * person's place, and an unpinned station's, is wherever Gazetteer::centre says — a centre staff
 * set, the built-in Local Government table below, the average of that Local Government's branch
 * pins, or failing all of those the state capital, which the page then calls a rough guide. The
 * distance is said rounded ("about 20 km") so it never claims more precision than it has, and the
 * next-nearest stations are named beside it so the person has a real choice.
 */
final class Places
{
    public const COUNTRIES = ['NG' => 'Nigeria'];

    /** Nigeria's states and the FCT, with their capitals' approximate coordinates. */
    public const STATES = [
        'Abia' => [5.52, 7.49], 'Adamawa' => [9.21, 12.48], 'Akwa Ibom' => [5.04, 7.91], 'Anambra' => [6.21, 7.07],
        'Bauchi' => [10.31, 9.84], 'Bayelsa' => [4.92, 6.26], 'Benue' => [7.73, 8.52], 'Borno' => [11.83, 13.15],
        'Cross River' => [4.95, 8.32], 'Delta' => [6.20, 6.73], 'Ebonyi' => [6.32, 8.11], 'Edo' => [6.34, 5.63],
        'Ekiti' => [7.62, 5.22], 'Enugu' => [6.44, 7.50], 'FCT Abuja' => [9.06, 7.49], 'Gombe' => [10.29, 11.17],
        'Imo' => [5.48, 7.03], 'Jigawa' => [11.76, 9.34], 'Kaduna' => [10.52, 7.44], 'Kano' => [12.00, 8.52],
        'Katsina' => [12.99, 7.60], 'Kebbi' => [12.45, 4.20], 'Kogi' => [7.80, 6.74], 'Kwara' => [8.50, 4.55],
        'Lagos' => [6.60, 3.35], 'Nasarawa' => [8.49, 8.52], 'Niger' => [9.61, 6.56], 'Ogun' => [7.15, 3.35],
        'Ondo' => [7.25, 5.20], 'Osun' => [7.77, 4.56], 'Oyo' => [7.38, 3.94], 'Plateau' => [9.90, 8.86],
        'Rivers' => [4.82, 7.03], 'Sokoto' => [13.06, 5.24], 'Taraba' => [8.89, 11.36], 'Yobe' => [11.75, 11.96],
        'Zamfara' => [12.16, 6.66],
    ];

    /**
     * Local Governments known by name, with rough centres. Lagos's twenty, where the pilot runs; a
     * state not listed here takes its Local Government as typed and is measured from its capital.
     */
    public const LGAS = [
        'Lagos' => [
            'Agege' => [6.615, 3.320], 'Ajeromi-Ifelodun' => [6.455, 3.335], 'Alimosho' => [6.584, 3.257],
            'Amuwo-Odofin' => [6.470, 3.290], 'Apapa' => [6.449, 3.359], 'Badagry' => [6.432, 2.885],
            'Epe' => [6.584, 3.983], 'Eti-Osa' => [6.459, 3.601], 'Ibeju-Lekki' => [6.480, 3.880],
            'Ifako-Ijaiye' => [6.659, 3.300], 'Ikeja' => [6.601, 3.351], 'Ikorodu' => [6.620, 3.508],
            'Kosofe' => [6.590, 3.420], 'Lagos Island' => [6.454, 3.394], 'Lagos Mainland' => [6.495, 3.380],
            'Mushin' => [6.530, 3.350], 'Ojo' => [6.460, 3.180], 'Oshodi-Isolo' => [6.550, 3.330],
            'Shomolu' => [6.540, 3.385], 'Surulere' => [6.500, 3.354],
        ],
    ];

    /** Local Governments to suggest for a state — the gazetteer's, which grows with the network. @return list<string> */
    public static function lgas(string $state): array
    {
        return Gazetteer::lgas($state);
    }

    /** A place's approximate centre, best source first (Gazetteer::centre). @return array{0:float,1:float}|null */
    public static function point(string $state, string $lga): ?array
    {
        $c = Gazetteer::centre('NG', $state, $lga);
        return $c === null ? null : [$c[0], $c[1]];
    }

    /** How many other stations are offered beside the chosen nearest one. */
    public const ALTERNATIVES = 2;

    /**
     * Which station serves this place.
     *
     * @return array{state:string, stations:list<object>, chosen:?object, km:?int, why:string,
     *               nearby:list<array{station:object, km:int}>, precision:?string}
     *   state: 'local' (stations in their Local Government), 'nearest' (none there; the closest
     *   chosen), 'none' (no place given yet, or nowhere to measure from).
     *   nearby: for 'nearest', the closest stations in order (the chosen one first), so the page
     *   can offer the next ones by name rather than a list of every station in the country.
     *   precision: where the person's place was measured from (Gazetteer::P_*). A distance from a
     *   state capital is rounder and is said to be rough.
     */
    public static function match(string $country, string $state, string $lga): array
    {
        $all = self::stations();
        $lga = trim($lga);
        $none = ['state' => 'none', 'stations' => $all, 'chosen' => null, 'km' => null, 'why' => '', 'nearby' => [], 'precision' => null];
        if ($country === '' || $state === '' || $lga === '' || $all === []) return $none;
        // Compared by KEY: "Ifako Ijaiye" and "Ifako-Ijaiye" are one place (Gazetteer::key).
        $key = Gazetteer::key($lga);
        $local = array_values(array_filter($all, static fn (object $s) => (string) $s->country === $country
            && strcasecmp((string) $s->state, $state) === 0 && Gazetteer::key((string) $s->lga) === $key));
        $name = Gazetteer::canonical($state, $lga);
        if ($local !== []) {
            return ['state' => 'local', 'stations' => $local, 'chosen' => count($local) === 1 ? $local[0] : null, 'km' => null,
                'why' => count($local) === 1
                    ? sprintf('The %s Love Station serves %s.', self::name($local[0]), $name)
                    : sprintf('%d Love Stations serve %s. Choose the one nearest you.', count($local), $name),
                'nearby' => [], 'precision' => null];
        }
        $from = Gazetteer::centre($country, $state, $lga);
        if ($from === null) return $none;
        $ranked = self::rank([$from[0], $from[1]], $all);
        if ($ranked === []) return $none;
        $rough = $from[2] === Gazetteer::P_STATE;
        $nearby = array_map(static fn (array $r) => ['station' => $r[0], 'km' => self::roundKm($r[1], $rough)],
            array_slice($ranked, 0, 1 + self::ALTERNATIVES));
        $best = $nearby[0];
        $why = sprintf('There is no Love Station in %s yet. The nearest is %s, in %s — about %d km away%s. You can choose another.',
            $name, self::name($best['station']), (string) $best['station']->lga, $best['km'],
            $rough ? sprintf(' (measured from %s’s capital, so a rough guide)', $state) : '');
        return ['state' => 'nearest', 'stations' => $all, 'chosen' => $best['station'], 'km' => $best['km'], 'why' => $why,
            'nearby' => $nearby, 'precision' => $from[2]];
    }

    /**
     * Stations ordered by distance from a point, nearest first; ties go to the lower sort order
     * (the order staff set), never to whichever row the database returned first.
     *
     * @param list<object> $stations @return list<array{0:object,1:float}>
     */
    public static function rank(array $from, array $stations): array
    {
        $out = [];
        foreach ($stations as $i => $s) {
            $to = self::stationPoint($s);
            if ($to !== null) $out[] = [$s, self::km($from, $to), $i];
        }
        usort($out, static fn (array $a, array $b) => [$a[1], $a[2]] <=> [$b[1], $b[2]]);
        return array_map(static fn (array $r) => [$r[0], $r[1]], $out);
    }

    /** Active stations with their place. @return list<object> */
    public static function stations(): array
    {
        if (!SchemaHas::table(Tables::STATIONS)) return [];
        $cols = ['id', 'slug', 'name', 'display_name', 'area', 'code'];
        foreach (['country', 'state', 'lga', 'lat', 'lng'] as $c) if (SchemaHas::column(Tables::STATIONS, $c)) $cols[] = $c;
        $rows = DB::table(Tables::STATIONS)->where('active', 1)->orderBy('sort_order')->orderBy('name')->get($cols)->all();
        foreach ($rows as $r) { $r->country ??= 'NG'; $r->state ??= ''; $r->lga ??= ''; $r->lat ??= null; $r->lng ??= null; }
        return $rows;
    }

    /**
     * Where a station is: its own map pin when staff set one (Network), else its place's centre.
     * A pin makes "nearest" honest for branches outside the Local Governments this file knows.
     */
    public static function stationPoint(object $s): ?array
    {
        if (isset($s->lat, $s->lng) && $s->lat !== null && $s->lng !== null && $s->lat !== '' && $s->lng !== '') {
            return [(float) $s->lat, (float) $s->lng];
        }
        $c = Gazetteer::centre((string) ($s->country ?? 'NG'), (string) $s->state, (string) $s->lga);
        return $c === null ? null : [$c[0], $c[1]];
    }

    public static function name(object $s): string
    {
        return (string) (($s->display_name ?? '') ?: $s->name);
    }

    /** Great-circle distance in km between two [lat, lng] points. */
    public static function km(array $a, array $b): float
    {
        [$la1, $lo1] = [deg2rad($a[0]), deg2rad($a[1])];
        [$la2, $lo2] = [deg2rad($b[0]), deg2rad($b[1])];
        $h = sin(($la2 - $la1) / 2) ** 2 + cos($la1) * cos($la2) * sin(($lo2 - $lo1) / 2) ** 2;
        return 6371 * 2 * asin(min(1, sqrt($h)));
    }

    /**
     * Rounded to what the coordinates can honestly say: 5 km steps near, 10 km steps far — and
     * from a state capital, 10 km steps always, since the person may be anywhere in the state.
     */
    private static function roundKm(float $km, bool $rough = false): int
    {
        if ($rough) return max(10, (int) (round($km / 10) * 10));
        if ($km < 5) return 5;
        return $km < 50 ? (int) (round($km / 5) * 5) : (int) (round($km / 10) * 10);
    }
}
