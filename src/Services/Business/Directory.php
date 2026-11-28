<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Support\NationsLive;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\Paginator;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * `/businesses` — every nominee's and profile's business that has a showcase, by sector and
 * country, each linking to the page where the person is.
 *
 * ── ORDER IS ALPHABETICAL, AND THAT IS THE POINT ─────────────────────────────
 *
 * By the person's name, then by id. Never by votes, standing, money or how recently somebody
 * paid attention: a directory on an awards platform that ranks by anything else is a
 * leaderboard wearing a different title, and a paid place in it is the promotion D15 forbids
 * while an award is open. Everybody who filled the showcase is listed identically (D32).
 *
 * ── WHO IS IN IT ─────────────────────────────────────────────────────────────
 *
 *   · a nominee who holds their own document: public status, ACTIVE programme (the sandbox's
 *     is inactive, so it never appears), not merged away — listed once per nomination, linking
 *     to the vote page;
 *   · an approved, unmerged profile with a document — linking to the registry page. A nominee
 *     whose approved profile has one is represented by the profile, not twice.
 *
 * Filters and paging happen in SQL over the `business_sector` / `business_country` columns
 * the showcase writes beside its document — never on the page already drawn.
 */
final class Directory
{
    public const PER_PAGE = 24;

    /**
     * @return array{items:list<array<string,mixed>>, total:int, pages:int, page:int, window:list<int>,
     *               sectors:list<array{key:string,label:string,n:int}>, countries:list<array{code:string,name:string,n:int}>,
     *               any:bool}
     */
    public static function page(string $sector = '', string $country = '', int $page = 1): array
    {
        $sector = isset(Showcase::SECTORS[$sector]) ? $sector : '';
        $country = Showcase::knownCountry(strtoupper($country)) ? strtoupper($country) : '';
        $empty = ['items' => [], 'total' => 0, 'pages' => 1, 'page' => 1, 'window' => [1], 'sectors' => [], 'countries' => [], 'any' => false];
        if (!Showcase::ready()) return $empty;

        try {
            $all = DB::query()->fromSub(self::union('', ''), 'b');
            $sectors = []; $countries = []; $any = 0;
            foreach ((clone $all)->selectRaw('sector, COUNT(*) AS n')->groupBy('sector')->get() as $r) {
                $any += (int) $r->n;
                if (isset(Showcase::SECTORS[(string) $r->sector])) {
                    $sectors[] = ['key' => (string) $r->sector, 'label' => Showcase::SECTORS[(string) $r->sector], 'n' => (int) $r->n];
                }
            }
            foreach ((clone $all)->whereNotNull('country')->selectRaw('country, COUNT(*) AS n')->groupBy('country')->get() as $r) {
                if (Showcase::knownCountry((string) $r->country)) {
                    $countries[] = ['code' => (string) $r->country, 'name' => NationsLive::name((string) $r->country), 'n' => (int) $r->n];
                }
            }
            usort($sectors, static fn ($a, $b) => strcmp($a['label'], $b['label']));
            usort($countries, static fn ($a, $b) => strcmp($a['name'], $b['name']));

            $q = DB::query()->fromSub(self::union($sector, $country), 'b')->orderBy('person')->orderBy('kind')->orderBy('id');
            $p = Paginator::paginate($q, $page, self::PER_PAGE);
        } catch (\Throwable $e) {
            error_log('[business-directory] ' . $e->getMessage());
            return $empty;
        }

        $items = [];
        foreach ($p['rows'] as $r) {
            $doc = Showcase::clean($r->business_json);
            if ($doc === null) continue;
            $items[] = [
                'kind'   => (string) $r->kind,
                'person' => (string) $r->person,
                'photo'  => (string) ($r->photo ?? ''),
                'url'    => $r->kind === 'profile' ? '/registry/' . rawurlencode((string) $r->slug)
                                                  : NomineeUrl::of((string) $r->slug, (int) $r->id, (string) $r->person),
                'business' => $doc,
            ];
        }
        return ['items' => $items, 'total' => $p['total'], 'pages' => $p['pages'], 'page' => $p['page'], 'window' => $p['window'],
                'sectors' => $sectors, 'countries' => $countries, 'any' => $any > 0];
    }

    /** Both halves, filtered BEFORE they are joined, in one shape. */
    private static function union(string $sector, string $country): object
    {
        $nominees = DB::table('gates_nominees as n')
            ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
            ->join('gates_award_cycles as y', 'y.id', '=', 'c.cycle_id')
            ->join('gates_award_programmes as p', 'p.id', '=', 'y.programme_id')
            ->where('p.is_active', 1)
            ->whereIn('n.status', ['approved', 'winner', 'runner_up'])
            ->whereNull('n.merged_into')
            ->whereNotNull('n.business_sector')
            ->whereNotExists(function ($w) {
                $w->selectRaw('1')->from('gates_profiles as bp')
                  ->whereColumn('bp.id', 'n.profile_id')->where('bp.status', 'approved')->whereNotNull('bp.business_sector');
            });
        $profiles = DB::table('gates_profiles as p')
            ->where('p.status', 'approved')
            ->whereNull('p.merged_into')
            ->whereNotNull('p.business_sector');
        if ($sector !== '') {
            $nominees->where('n.business_sector', $sector);
            $profiles->where('p.business_sector', $sector);
        }
        if ($country !== '') {
            $nominees->where('n.business_country', $country);
            $profiles->where('p.business_country', $country);
        }
        $nominees->select([DB::raw("'nominee' AS kind"), 'n.id', 'n.name AS person', 'n.business_json', 'n.business_sector AS sector',
                           'n.business_country AS country', 'n.photo_path AS photo', 'p.slug AS slug']);
        $profiles->select([DB::raw("'profile' AS kind"), 'p.id', 'p.display_name AS person', 'p.business_json', 'p.business_sector AS sector',
                           'p.business_country AS country', 'p.avatar_path AS photo', 'p.slug AS slug']);
        return $nominees->unionAll($profiles);
    }
}
