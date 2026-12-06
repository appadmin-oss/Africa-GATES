<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use AfricaGates\Support\Slug;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Growing Love Exchange beyond Alimosho (owner, 5 Dec 2026): LOCATIONS and their BRANCHES.
 *
 * A location is a row in lx_regions ("Alimosho, Lagos"); a branch is a Love Station under it
 * ("Egbeda", "Ayobo"). Until now both came only from migrations, so a new place needed a deploy.
 * This class is the ONE writer staff use from /admin/love-exchange?tab=network:
 *
 *   · addLocation()    a new location, with the country / state / Local Government its branches
 *                      default to;
 *   · addBranch()      a station under a location — name, code, Local Government, optional map pin;
 *   · updateBranch()   rename, move, re-pin, re-order;
 *   · setActive()      switch a branch off or on (never deleted: needs and records point at it);
 *   · fromApplication() turn an "open a station" application into a branch, switched OFF until the
 *                      call, the visit and the training are done, and mark the application.
 *
 * Every change is written to the module's event log (Events), so the record says who opened
 * which branch, when. Places::match() reads the stations this class writes; nothing else does.
 */
final class Network
{
    /** A branch's map pin, when typed, must sit inside this box (Africa, generously). */
    private const LAT = [-36.0, 38.0];
    private const LNG = [-26.0, 64.0];

    /** Locations with their branches, for the admin tab. @return list<object> */
    public static function tree(): array
    {
        if (!SchemaHas::table(Tables::REGIONS) || !SchemaHas::table(Tables::STATIONS)) return [];
        $regions = DB::table(Tables::REGIONS)->orderBy('id')->get()->all();
        $stations = DB::table(Tables::STATIONS)->orderBy('sort_order')->orderBy('name')->get()->all();
        foreach ($regions as $r) {
            $r->branches = array_values(array_filter($stations, static fn ($s) => (int) $s->region_id === (int) $r->id));
            $r->live = count(array_filter($r->branches, static fn ($s) => (int) $s->active === 1));
        }
        return $regions;
    }

    /**
     * Locations that have at least one branch switched on, for public copy
     * ("Live in Alimosho, Lagos and Ikorodu, Lagos"). @return list<string>
     */
    public static function liveLocations(): array
    {
        if (!SchemaHas::table(Tables::REGIONS) || !SchemaHas::table(Tables::STATIONS)) return [];
        return DB::table(Tables::REGIONS . ' as r')->join(Tables::STATIONS . ' as s', 's.region_id', '=', 'r.id')
            ->where('s.active', 1)->groupBy('r.id', 'r.name')->orderBy('r.id')->pluck('r.name')->map(fn ($n) => (string) $n)->all();
    }

    /** @return array{0:bool,1:string,2?:int} */
    public static function addLocation(array $in, string $actor): array
    {
        $name = mb_substr(Needs::line($in['name'] ?? ''), 0, 120);
        $state = mb_substr(Needs::line($in['state'] ?? ''), 0, 60);
        $lga = mb_substr(Needs::line($in['lga'] ?? ''), 0, 80);
        $country = strtoupper(Needs::line($in['country'] ?? 'NG')) ?: 'NG';
        if (mb_strlen($name) < 3) return [false, 'Name the location, like “Ikorodu, Lagos” or “Abuja (FCT)”.'];
        if (!isset(Places::COUNTRIES[$country])) return [false, 'Choose a country from the list.'];
        if ($state !== '' && !isset(Places::STATES[$state])) return [false, 'Choose the state from the list.'];
        $programmeId = (int) DB::table(Tables::PROGRAMMES)->where('slug', 'love-exchange')->value('id');
        if ($programmeId < 1) return [false, 'Run the latest setup step first: the Love Exchange programme is missing.'];
        $slug = self::slug($name);
        if ($slug === '') return [false, 'Use letters in the location’s name.'];
        if (DB::table(Tables::REGIONS)->where('programme_id', $programmeId)->where('slug', $slug)->exists()) {
            return [false, 'There is already a location called that.'];
        }
        $row = ['programme_id' => $programmeId, 'slug' => $slug, 'name' => $name, 'currency' => 'NGN',
                'created_at' => Carbon::now('UTC')->toDateTimeString()];
        foreach (['country' => $country, 'state' => $state ?: null, 'lga' => $lga ?: null] as $c => $v) {
            if (SchemaHas::column(Tables::REGIONS, $c)) $row[$c] = $v;
        }
        $id = (int) DB::table(Tables::REGIONS)->insertGetId($row);
        Events::record('region', $slug, 'region.added', null, $name, $actor);
        return [true, $name . ' added. Now add its branches.', $id];
    }

    /** @return array{0:bool,1:string,2?:int} */
    public static function addBranch(array $in, string $actor): array
    {
        $v = self::branchValues($in);
        if (is_string($v)) return [false, $v];
        if (DB::table(Tables::STATIONS)->where('code', $v['code'])->exists()) return [false, 'Code ' . $v['code'] . ' is taken. Choose another.'];
        $slug = self::uniqueSlug($v['name']);
        $row = $v + ['slug' => $slug, 'area' => mb_substr($v['lga'] . ', ' . $v['state'], 0, 80), 'level' => 0,
                     'created_at' => Carbon::now('UTC')->toDateTimeString()];
        // A new branch starts OFF unless staff say otherwise: a station is real once it has a venue,
        // two trained coordinators and hours — not when somebody types its name.
        $row['active'] = !empty($in['active']) ? 1 : 0;
        $id = (int) DB::table(Tables::STATIONS)->insertGetId(self::onlyColumns($row));
        Events::record('station', $v['code'], 'station.added', null, $v['name'], $actor, '', ['region_id' => (string) $v['region_id']]);
        return [true, $v['display_name'] . ' added' . ($row['active'] ? ' and switched on.' : '. It stays hidden until you switch it on.'), $id];
    }

    /** @return array{0:bool,1:string} */
    public static function updateBranch(int $id, array $in, string $actor): array
    {
        $st = DB::table(Tables::STATIONS)->where('id', $id)->first();
        if (!$st) return [false, 'That branch no longer exists.'];
        $v = self::branchValues($in + ['code' => (string) $st->code]);
        if (is_string($v)) return [false, $v];
        if (DB::table(Tables::STATIONS)->where('code', $v['code'])->where('id', '!=', $id)->exists()) {
            return [false, 'Code ' . $v['code'] . ' is taken. Choose another.'];
        }
        $v['area'] = mb_substr($v['lga'] . ', ' . $v['state'], 0, 80);
        DB::table(Tables::STATIONS)->where('id', $id)->update(self::onlyColumns($v));
        Events::record('station', $v['code'], 'station.updated', (string) $st->name, $v['name'], $actor);
        return [true, $v['display_name'] . ' saved.'];
    }

    /** @return array{0:bool,1:string} */
    public static function setActive(int $id, bool $on, string $actor, string $reason = ''): array
    {
        $st = DB::table(Tables::STATIONS)->where('id', $id)->first();
        if (!$st) return [false, 'That branch no longer exists.'];
        if (!$on && trim($reason) === '') return [false, 'Say why the branch is being switched off — it goes in the record.'];
        if ($on && (string) ($st->code ?? '') === '') return [false, 'Give the branch a code before switching it on.'];
        DB::table(Tables::STATIONS)->where('id', $id)->update(['active' => $on ? 1 : 0]);
        Events::record('station', (string) ($st->code ?: $id), $on ? 'station.opened' : 'station.closed',
            (string) (int) $st->active, $on ? '1' : '0', $actor, trim($reason));
        $name = Places::name($st);
        return [true, $on ? $name . ' is open. People nearby are matched to it now.' : $name . ' is switched off. Nobody new is sent there.'];
    }

    /**
     * An application becomes a branch: its place, venue and hours copied across, switched OFF, and
     * the application marked 'approved' with the branch it became. Coordinators' roles are still
     * given by hand on the Roles tab — an address on a form is not proof of who somebody is.
     *
     * @return array{0:bool,1:string,2?:int}
     */
    public static function fromApplication(int $appId, int $regionId, string $code, string $actor): array
    {
        $a = DB::table(Tables::STATION_APPS)->where('id', $appId)->first();
        if (!$a) return [false, 'That application no longer exists.'];
        if ((string) $a->status === 'approved') return [false, 'That application already became a branch.'];
        [$ok, $msg, $id] = self::addBranch([
            'region_id' => $regionId, 'code' => $code, 'name' => (string) $a->community,
            'country' => (string) $a->country, 'state' => (string) $a->state, 'lga' => (string) $a->lga,
            'collection_point' => $a->venue_name . ', ' . $a->venue_address, 'opening_hours' => (string) $a->venue_hours,
        ], $actor) + [2 => 0];
        if (!$ok) return [false, $msg];
        $set = ['status' => 'approved'];
        foreach (['station_id' => $id, 'reviewed_by' => $actor, 'reviewed_at' => Carbon::now('UTC')->toDateTimeString()] as $c => $val) {
            if (SchemaHas::column(Tables::STATION_APPS, $c)) $set[$c] = $val;
        }
        DB::table(Tables::STATION_APPS)->where('id', $appId)->update($set);
        Events::record('station_application', (string) $a->ref, 'application.approved', 'received', 'approved', $actor);
        return [true, $msg . ' Give the two coordinators their roles on the Roles tab, then switch it on.', $id];
    }

    /** @return array{0:bool,1:string} */
    public static function declineApplication(int $appId, string $reason, string $actor): array
    {
        $a = DB::table(Tables::STATION_APPS)->where('id', $appId)->first();
        if (!$a) return [false, 'That application no longer exists.'];
        if (trim($reason) === '') return [false, 'Say why — the applicant may ask.'];
        DB::table(Tables::STATION_APPS)->where('id', $appId)->update(['status' => 'declined']);
        Events::record('station_application', (string) $a->ref, 'application.declined', (string) $a->status, 'declined', $actor, trim($reason));
        return [true, 'Application ' . $a->ref . ' declined.'];
    }

    // ── internals ────────────────────────────────────────────────────────────────────

    /** @return array<string,mixed>|string the clean row, or what to fix */
    private static function branchValues(array $in): array|string
    {
        $regionId = (int) ($in['region_id'] ?? 0);
        if ($regionId < 1 || !DB::table(Tables::REGIONS)->where('id', $regionId)->exists()) return 'Choose the location this branch belongs to.';
        $region = DB::table(Tables::REGIONS)->where('id', $regionId)->first();
        $name = mb_substr(Needs::line($in['name'] ?? ''), 0, 80);
        if (mb_strlen($name) < 2) return 'Name the branch, like “Egbeda” or “Ikorodu Town”.';
        $code = strtoupper(Needs::line($in['code'] ?? ''));
        if (!preg_match('/^[A-Z]{3,5}$/', $code)) return 'The code is 3 to 5 letters, like EGB. It is the branch’s console address.';
        $country = strtoupper(Needs::line($in['country'] ?? '')) ?: (string) ($region->country ?? 'NG') ?: 'NG';
        $state = Needs::line($in['state'] ?? '') ?: (string) ($region->state ?? '');
        $lga = mb_substr(Needs::line($in['lga'] ?? '') ?: (string) ($region->lga ?? ''), 0, 80);
        if (!isset(Places::COUNTRIES[$country])) return 'Choose a country from the list.';
        if (!isset(Places::STATES[$state])) return 'Choose the branch’s state.';
        if (mb_strlen($lga) < 2) return 'Enter the branch’s Local Government — people are matched to branches by it.';
        [$lat, $lng] = [trim((string) ($in['lat'] ?? '')), trim((string) ($in['lng'] ?? ''))];
        if (($lat === '') !== ($lng === '')) return 'A map pin needs both latitude and longitude — or neither.';
        if ($lat !== '') {
            if (!is_numeric($lat) || !is_numeric($lng)) return 'Latitude and longitude are numbers, like 6.6018 and 3.3515.';
            [$lat, $lng] = [round((float) $lat, 5), round((float) $lng, 5)];
            if ($lat < self::LAT[0] || $lat > self::LAT[1] || $lng < self::LNG[0] || $lng > self::LNG[1]) {
                return 'That pin is not in Africa. Check latitude comes first.';
            }
        }
        $display = mb_substr(Needs::line($in['display_name'] ?? ''), 0, 120) ?: $name;
        $row = ['region_id' => $regionId, 'name' => $name, 'display_name' => $display, 'code' => $code,
                'country' => $country, 'state' => $state, 'lga' => $lga,
                'lat' => $lat === '' ? null : $lat, 'lng' => $lng === '' ? null : $lng,
                'sort_order' => max(0, min(9999, (int) ($in['sort_order'] ?? 0)))];
        foreach (['opening_hours' => 200, 'collection_point' => 300] as $k => $max) {
            if (array_key_exists($k, $in)) $row[$k] = mb_substr(Needs::line($in[$k]), 0, $max) ?: null;
        }
        return $row;
    }

    /** Drop keys this database has no column for yet (an older schema mid-deploy). */
    private static function onlyColumns(array $row): array
    {
        return array_filter($row, static fn ($k) => SchemaHas::column(Tables::STATIONS, (string) $k), ARRAY_FILTER_USE_KEY);
    }

    /** The one slug builder (Support\\Slug): it folds accented letters rather than deleting them. */
    private static function slug(string $s): string
    {
        return Slug::make($s, 40);
    }

    private static function uniqueSlug(string $name): string
    {
        $base = self::slug($name) ?: 'station';
        $slug = $base;
        for ($i = 2; DB::table(Tables::STATIONS)->where('slug', $slug)->exists(); $i++) $slug = substr($base, 0, 36) . '-' . $i;
        return $slug;
    }
}
