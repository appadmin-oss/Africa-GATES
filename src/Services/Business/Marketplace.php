<?php
declare(strict_types=1);

namespace AfricaGates\Services\Business;

use AfricaGates\Services\DemoSeeder;
use AfricaGates\Services\PublicResults;
use AfricaGates\Support\EditionName;
use AfricaGates\Support\NationsLive;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\Paginator;
use AfricaGates\Support\SchemaHas;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * `/winners/businesses` — THE WINNERS' MARKETPLACE: every winner, runner-up and finalist an
 * Africa GATES award has ANNOUNCED, with the business they run, all year round.
 *
 * ── WHO IS IN IT, AND THE ONLY RECORD THAT DECIDES IT ───────────────────────
 *
 * A row of `gates_recognitions` — issued from the SEALED release (Recognitions::syncCycle),
 * public, not withdrawn, in a cycle whose status is released, from an ACTIVE programme, and
 * not the sandbox's (the same contained base Recognitions reads through, spelled out here so
 * the filters and the paging can run in SQL). Never `gates_nominees.status`, never today's
 * arithmetic, never a results date that passed with nothing announced. A withdrawn recognition
 * leaves the marketplace on the next page view.
 *
 * Only people who filled in the business showcase are listed: this is where somebody goes to
 * hire a winner. The business is the one {@see Showcase::holder()} would show — the approved
 * profile's when there is one, else the nominee row's — chosen in SQL with the same rule.
 *
 * Ordered by year (newest first), then standing (winner, runner-up, finalist), then name. Not
 * by money, votes or anything bought (D15).
 */
final class Marketplace
{
    public const PER_PAGE = 24;
    private const ORDER = ['winner' => 0, 'runner_up' => 1, 'finalist' => 2];
    public const WORDS = ['winner' => 'Winner', 'runner_up' => 'Runner-up', 'finalist' => 'Finalist'];

    /** @return array<string,mixed> */
    public static function page(string $programme = '', int $year = 0, string $sector = '', string $country = '', int $page = 1): array
    {
        $sector = isset(Showcase::SECTORS[$sector]) ? $sector : '';
        $country = Showcase::knownCountry(strtoupper($country)) ? strtoupper($country) : '';
        $empty = ['items' => [], 'total' => 0, 'pages' => 1, 'page' => 1, 'window' => [1], 'any' => false,
                  'programmes' => [], 'years' => [], 'sectors' => [], 'countries' => []];
        if (!Showcase::ready() || !SchemaHas::table('gates_recognitions')) return $empty;

        try {
            $all = self::base();
            $facets = (clone $all)->selectRaw("p.slug AS pslug, p.title AS ptitle, cy.year AS yr, COALESCE(bp.business_sector, n.business_sector) AS sector, "
                    . "COALESCE(bp.business_country, n.business_country) AS country")->distinct()->get()->all();
            $q = self::base();
            if ($programme !== '') $q->where('p.slug', $programme);
            if ($year > 0) $q->where('cy.year', $year);
            if ($sector !== '') $q->whereRaw('COALESCE(bp.business_sector, n.business_sector) = ?', [$sector]);
            if ($country !== '') $q->whereRaw('COALESCE(bp.business_country, n.business_country) = ?', [$country]);
            $q->select(['r.id', 'r.standing', 'n.id as nominee_id', 'n.name', 'cy.year', 'cy.id as cycle_id', 'cy.edition_label', 'cy.programme_id',
                        'cat.title as category', 'p.title as programme', 'p.slug as programme_slug',
                        DB::raw('COALESCE(bp.business_json, n.business_json) AS business_json')])
              ->orderByDesc('cy.year')
              ->orderByRaw("CASE r.standing WHEN 'winner' THEN 0 WHEN 'runner_up' THEN 1 ELSE 2 END")
              ->orderBy('n.name')->orderBy('r.id');
            $p = Paginator::paginate($q, $page, self::PER_PAGE);
        } catch (\Throwable $e) {
            error_log('[marketplace] ' . $e->getMessage());
            return $empty;
        }

        $progs = []; $years = []; $sectors = []; $countries = [];
        foreach ($facets as $f) {
            $progs[(string) $f->pslug] = (string) $f->ptitle;
            $years[(int) $f->yr] = true;
            if (isset(Showcase::SECTORS[(string) $f->sector])) $sectors[(string) $f->sector] = Showcase::SECTORS[(string) $f->sector];
            if (Showcase::knownCountry((string) $f->country)) $countries[(string) $f->country] = NationsLive::name((string) $f->country);
        }
        asort($progs); krsort($years); asort($sectors); asort($countries);

        $items = [];
        foreach ($p['rows'] as $r) {
            $doc = Showcase::clean($r->business_json);
            if ($doc === null) continue;
            $url = NomineeUrl::of((string) $r->programme_slug, (int) $r->nominee_id, (string) $r->name);
            $items[] = ['name' => (string) $r->name, 'standing' => self::WORDS[(string) $r->standing] ?? 'Finalist', 'kind' => (string) $r->standing,
                        'category' => (string) $r->category,
                        'award' => trim($r->programme . ' ' . EditionName::full(['id' => $r->cycle_id, 'programme_id' => $r->programme_id, 'year' => $r->year, 'edition_label' => $r->edition_label])),
                        'url' => $url, 'enquire' => $url . '#enquire', 'business' => $doc];
        }
        return ['items' => $items, 'total' => $p['total'], 'pages' => $p['pages'], 'page' => $p['page'], 'window' => $p['window'], 'any' => $facets !== [],
                'programmes' => $progs, 'years' => array_keys($years), 'sectors' => $sectors, 'countries' => $countries];
    }

    /** The contained set: announced, standing, public, live, not the sandbox, with a business. */
    private static function base(): object
    {
        $q = DB::table('gates_recognitions as r')
            ->join('gates_recognition_issuers as i', 'i.id', '=', 'r.issuer_id')
            ->join('gates_nominees as n', 'n.id', '=', 'r.recipient_nominee_id')
            ->join('gates_award_categories as cat', 'cat.id', '=', 'n.category_id')
            ->join('gates_award_cycles as cy', 'cy.id', '=', 'cat.cycle_id')
            ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
            ->leftJoin('gates_profiles as bp', function ($j) {
                $j->on('bp.id', '=', 'n.profile_id')->where('bp.status', '=', 'approved')->whereNotNull('bp.business_sector');
            })
            ->where('r.visibility', 'public')
            ->whereNull('r.withdrawn_at')
            ->whereIn('r.standing', array_keys(self::ORDER))
            ->where('p.is_active', 1)
            ->whereIn('cy.status', PublicResults::RELEASED)
            ->whereNull('n.merged_into')
            ->where(fn ($w) => $w->whereNotNull('bp.business_sector')->orWhereNotNull('n.business_sector'));
        DemoSeeder::liveAwardOnly($q, 'n.id');
        return $q;
    }
}
