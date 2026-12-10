<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Support\Env;
use AfricaGates\Support\GivingUrl;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Illuminate\Support\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Views\Twig;
use AfricaGates\Services\{PaymentService, RateLimitService, OtpService};

/**
 * Donations — free-amount philanthropic giving that funds child leadership
 * programmes. Same security model as {@see ShopCheckoutController}:
 *   1. The amount is donor-CHOSEN but server-clamped to a sane naira range and
 *      cast to an integer; an optional processing-fee cover is applied
 *      server-side (a client-sent total is never trusted).
 *   2. A PENDING gates_donations row is written before leaving for the gateway.
 *   3. Confirmation requires verify()=success AND at least the row's amount, in
 *      naira, via PaymentController::confirmByReference() — the one idempotent
 *      pending→confirmed transition the webhook uses too.
 *
 * Donations grant NO votes (bonus_votes = 0): money never touches the CPI — it
 * funds programmes. The page's figures are drawn from real confirmed rows, never
 * invented.
 */
final class DonationController
{
    private const MIN_NAIRA = 200;
    private const MAX_NAIRA = 5_000_000;

    public function __construct(
        private readonly PaymentService    $payments,
        private readonly Twig              $view,
        private readonly ?RateLimitService $rateLimit = null,
        // Unread since the gift receipt moved to CheckoutMailer, which uses the transport
        // the container hands it. Kept only so config/container.php's positional wiring
        // (the logger is the next argument) does not shift; drop it with that line.
        private readonly ?OtpService       $mailer = null,
        private readonly ?LoggerInterface  $log = null,
    ) {}

    /**
     * Absolute site base. Via SiteUrl, which falls back to the REQUEST when APP_URL is
     * unset — this used to return '' and every gateway callback URL built from it was
     * relative, which a payment provider cannot redirect a browser to. See SiteUrl.
     */
    private function base(?Request $req = null): string
    {
        return \AfricaGates\Support\SiteUrl::base($req);
    }
    private function redirect(Response $res, string $url): Response { return $res->withHeader('Location', $url)->withStatus(302); }

    /**
     * Human-readable reason a donation attempt bounced back to /donate.
     *
     * The template has always had `{% if error %}<div class="dn-err" role="alert">`
     * waiting for one, and `page()` never passed anything — so all seven refusals
     * this controller emits as `?give=` landed a donor on an unchanged page with no
     * message and their amount reset. Same silent-bounce defect as the paid-vote
     * path, in the flow that funds the programmes.
     */
    private const GIVE_REASONS = [
        'rate'        => 'Checkout is busy right now — please try that again in a moment.',
        'unavailable' => 'That payment method is unavailable right now. Please try another.',
        'email'       => 'Please enter a valid email address for your receipt.',
        'low'         => 'That amount is below the minimum we can process.',
        'high'        => 'That amount is above what this form can process — contact us and we will arrange it.',
        'start'       => 'We could not start the checkout. No payment was taken — please try again.',
        'error'       => 'Something went wrong starting the checkout. No payment was taken.',
        'failed'      => 'That payment did not complete, so nothing was charged.',
        // The gateway has no payment yet — the checkout was left, or a transfer is still on its
        // way. Not a failure: worded as one, ordinary drop-off reads as the site being broken.
        'unpaid'      => 'You did not finish paying, so nothing has been taken. If you did pay, '
                       . 'it will show here within a few minutes — there is no need to pay again.',
        // A partner that stopped being able to receive money between the page rendering and
        // the form posting — suspended, or its settlement account detached. Said plainly,
        // because the alternative is a donor whose money silently went somewhere else.
        'closed'      => 'That appeal has closed and is no longer accepting donations. Nothing was charged.',
        // A specific appeal that closed while somebody had its page open. Distinct from
        // `closed` so the message can say the organisation is still collecting.
        // A gift shop's basket (GiftShop::quote): nothing in it, or no place chosen. The
        // place is where the gift is delivered, so it is asked for rather than guessed.
        'basket_empty'  => 'Your basket is empty. Add a package, an item or a cash gift. Nothing was charged.',
        'basket_place'  => 'Choose the community your gift should go to. Nothing was charged.',
        'appeal_closed' => 'That appeal closed before your gift went through, so nothing was '
                         . 'charged. This organisation is still accepting donations.',
    ];

    /** GET /donate — the giving page. */
    public function page(Request $req, Response $res, array $args = []): Response
    {
        // ── GIVING TO A PARTNER, OR TO US ────────────────────────────────────
        //
        // One template, two recipients. A slug that does not resolve to a partner currently
        // able to receive money is a 404 rather than a silent fall-through to the Africa
        // GATES page: somebody following a link to a suspended charity must be told the
        // appeal is closed, not quietly redirected into giving to a different organisation.
        $slug     = trim((string) ($args['slug'] ?? ''));
        $campSlug = trim((string) ($args['campaign'] ?? ''));
        $org      = null;
        $campaign = null;

        if ($slug !== '') {
            $org = \AfricaGates\Services\PartnerOrg::bySlug($slug);

            // A campaign only exists inside an organisation, so it is resolved second and
            // only if the organisation itself is live. A closed appeal 404s for the same
            // reason a suspended partner does: quietly redirecting somebody who followed a
            // link to a specific cause into giving to a general fund is not a fallback, it
            // is spending their intention on something they did not choose.
            if ($campSlug !== '' && $org) {
                $campaign = \AfricaGates\Services\OrgCampaign::bySlug((int) $org->id, $campSlug);
                if (!\AfricaGates\Services\OrgCampaign::isOpen($campaign)) {
                    return $this->view->render($res->withStatus(404), 'pages/donate.twig', [
                        'error'      => $campaign
                            ? 'That appeal has closed. Thank you to everyone who gave.'
                            : 'That appeal could not be found.',
                        'page_title' => 'Appeal closed — Africa GATES',
                        'gates_page' => 'donate', 'providers'  => [], 'stats' => $this->stats(), 'givers' => [],
                    'org_totals' => \AfricaGates\Services\PartnerOrg::platformTotals(),
                        'org' => null, 'campaign' => null, 'org_closed' => true,
                        'brand' => null, 'brand_css' => null, 'story_paragraphs' => [],
                        'gates_credit' => \AfricaGates\Services\OrgBrand::GATES_CREDIT,
                    'fund_goal' => null, 'recurring' => false,
                        'fund_goal' => null, 'recurring' => false,
                        'min_naira' => self::MIN_NAIRA, 'max_naira' => self::MAX_NAIRA,
                        'fee' => self::feeView(),
                        // What we tell a donor their money is for — and NOTHING on a
                        // partner's appeal, where the money settles into their account and
                        // our allocation would be a false statement about it.
                        'allocation' => \AfricaGates\Services\FundAllocation::forOrg($org ?? null),
                        // The voluntary gift to Africa GATES. Offered only on somebody
                        // ELSE's appeal — on our own page it is a second field for the
                        // same thing. Passed on every render path, because a page that
                        // silently drops it is a revenue line that exists in one branch.
                        'platform_tip' => [
                            'offered' => \AfricaGates\Services\PlatformTip::offeredFor($org ?? null),
                            'options' => \AfricaGates\Services\PlatformTip::options(),
                            'default' => \AfricaGates\Services\PlatformTip::DEFAULT_PCT,
                        ],
                    ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
                }
            }

            if (!\AfricaGates\Services\PartnerOrg::canReceive($org)) {
                return $this->view->render($res->withStatus(404), 'pages/donate.twig', [
                    'error'      => 'That appeal is not open for gifts.',
                    'page_title' => 'Appeal closed — Africa GATES',
                    'gates_page' => 'donate', 'providers'  => [], 'stats' => $this->stats(), 'givers' => [],
                    'org_totals' => \AfricaGates\Services\PartnerOrg::platformTotals(),
                    'org' => null, 'campaign' => null, 'org_closed' => true,
                        'brand' => null, 'brand_css' => null, 'story_paragraphs' => [],
                        'gates_credit' => \AfricaGates\Services\OrgBrand::GATES_CREDIT,
                    'min_naira' => self::MIN_NAIRA, 'max_naira' => self::MAX_NAIRA,
                    'fee' => self::feeView(),
                        // What we tell a donor their money is for — and NOTHING on a
                        // partner's appeal, where the money settles into their account and
                        // our allocation would be a false statement about it.
                        'allocation' => \AfricaGates\Services\FundAllocation::forOrg($org ?? null),
                        // The voluntary gift to Africa GATES. Offered only on somebody
                        // ELSE's appeal — on our own page it is a second field for the
                        // same thing. Passed on every render path, because a page that
                        // silently drops it is a revenue line that exists in one branch.
                        'platform_tip' => [
                            'offered' => \AfricaGates\Services\PlatformTip::offeredFor($org ?? null),
                            'options' => \AfricaGates\Services\PlatformTip::options(),
                            'default' => \AfricaGates\Services\PlatformTip::DEFAULT_PCT,
                        ],
                ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
            }
        }

        // Once. `stats()` is a sum and a count over the same table, and the goal panel needs
        // the same figure the masthead prints — two reads could not disagree by much, but
        // they would be two reads of the number this page exists to be trusted about.
        $stats = $campaign
            ? (function () use ($campaign): array {
                $p = \AfricaGates\Services\OrgCampaign::progress((int) $campaign->id);
                return ['raised_naira' => $p['raised'], 'gifts' => $p['count']];
            })()
            : ($org ? $this->orgStats((int) $org->id) : $this->stats());

        // Once, beside the stats and for the same reason. `of()` decodes a JSON document and
        // re-validates every URL and video id in it; two calls would be two documents that
        // could differ if a write landed between them, on the page a gift is made from.
        $brand = $org ? \AfricaGates\Services\OrgBrand::of($org) : null;

        // ── AN APPEAL WITH A GIFT SHOP IS ONE PAGE: PICK, THEN PAY ───────────
        //
        // GiftShop, Love Exchange's Christmas first (10 Dec 2026). The basket and the
        // checkout share one form, because the basket IS the gift: there is no amount to
        // carry from a first screen to a second. Every figure on it comes from GiftShop and
        // the checkout prices the basket again on what is posted.
        $shop = $campaign ? \AfricaGates\Services\GiftShop::of($campaign) : null;
        if ($shop !== null) {
            $q = $req->getQueryParams();
            return $this->view->render($res, 'pages/giving/shop.twig', [
                'error'            => self::GIVE_REASONS[trim((string) ($q['give'] ?? ''))] ?? null,
                'page_title'       => $campaign->title . ' — ' . $org->name,
                'meta_description' => trim((string) ($campaign->summary ?? '')) !== ''
                    ? (string) $campaign->summary
                    : ('Give a package, an item or a cash gift through ' . $org->name . '.'),
                'gates_page'       => 'donate',
                'providers'        => $this->payments->enabledProviders(),
                'org'              => $org,
                'campaign'         => $campaign,
                'shop'             => \AfricaGates\Services\GiftShop::view($shop),
                'progress'         => \AfricaGates\Services\OrgCampaign::progress((int) $campaign->id),
                'days_left'        => \AfricaGates\Services\OrgCampaign::daysLeft($campaign),
                'shortfall_text'   => \AfricaGates\Services\OrgCampaign::SHORTFALL[$campaign->shortfall_policy] ?? '',
                'min_naira'        => self::MIN_NAIRA,
                'max_naira'        => self::MAX_NAIRA,
                'fee'              => self::feeView(),
                'org_fee_bps'      => (int) ($org->platform_fee_bps ?? 0),
                'platform_tip'     => [
                    'offered' => \AfricaGates\Services\PlatformTip::offeredFor($org),
                    'options' => \AfricaGates\Services\PlatformTip::options(),
                    'default' => \AfricaGates\Services\PlatformTip::DEFAULT_PCT,
                ],
            ]);
        }

        // ── WHICH VIEW: THE CASE, OR THE CHECKOUT ────────────────────────────
        //
        // GivingPage.dc.html is two screens — the campaign, then the checkout — and here
        // each is an ADDRESS (`?step=give`), so the checkout survives Back and a reload,
        // works with no script, and a "Give now" link in a message lands on the form. A
        // refused checkout comes back to the checkout, where the reason and the fields are.
        // `freq=monthly` is the donor having pressed "Give monthly"; nothing else selects
        // it, because a standing order must never be the default.
        $q     = $req->getQueryParams();
        $error = self::GIVE_REASONS[trim((string) ($q['give'] ?? ''))] ?? null;

        return $this->view->render($res, 'pages/donate.twig', [
            'error'            => $error,
            'step'             => (($q['step'] ?? '') === 'give' || $error !== null) ? 'give' : 'campaign',
            'pick_monthly'     => ($q['freq'] ?? '') === 'monthly',
            'page_title'       => $campaign
                ? ($campaign->title . ' — ' . $org->name)
                // "Donations" is the noun on this surface — it is what the navigation, the
                // footer and the page itself say, and a title that says something else is
                // the line a search result and a browser tab show.
                : ($org ? ('Donate to ' . $org->name . ' — Africa GATES') : 'Donations — Africa GATES'),
            'meta_description' => $org
                ? ('Donate to ' . $org->name . ' through Africa GATES. Your donation settles directly to the organisation.')
                : 'Fund child leadership programmes across the continent — mentorship, scholarships and grassroots education. Every donation is receipted and independently audited.',
            'gates_page'       => 'donate',
            'providers'        => $this->payments->enabledProviders(),
            'stats'            => $stats,
            'givers'           => $org ? [] : $this->recentGivers(),
            // Only for the Africa GATES fund. A partner's appeal already has a campaign
            // goal of its own, and a second target beside it would be this platform's
            // ambition printed over somebody else's ask.
            'fund_goal'        => $org ? null : $this->fundGoal($stats),
            // Whether a monthly gift can actually be honoured here. False hides the control
            // entirely — an option that quietly falls back to a single gift is worse than no
            // option, because the donor leaves believing they set something up. Never on a
            // partner appeal: that money settles into somebody else's subaccount, and a
            // standing order against another organisation's account is not this platform's
            // to create on their behalf.
            'recurring'        => !$org && \AfricaGates\Services\RecurringGiving::available($this->payments),
            'org'              => $org,
            // ── THE ORGANISATION'S OWN PAGE, WHICH NOTHING USED TO READ ─────
            //
            // `OrgBrand` shipped complete on every side except this one: a validated
            // writer, an accent refused for failing contrast against white with the ratio
            // in the message, an uploader, a route, and `css()` to turn the whole thing
            // into custom properties. `css()` had NO CALLER, this controller never
            // mentioned the service, and `pages/org/dashboard.twig` — which was handed
            // `brand` and `brand_sections` — contained the word "brand" zero times. So
            // there was no form to fill it in and no page that drew it, while the
            // migration's own docblock described it as shipped: "what the page LOOKS like
            // belongs to whoever is doing the asking."
            //
            // That is §17's shape in its most expensive variant — prose promising a
            // behaviour with a schema behind it and no reader. This is half the fix; the
            // editor on the organisation's dashboard is the other half, and neither is
            // worth anything on its own.
            //
            // NULL for the Africa GATES fund rather than `of(null)`. `of()` returns a
            // complete default document for a missing organisation, which is right for a
            // template rendering SOME organisation and wrong here: the house page would
            // then be drawn through the partner-branding path and pick up an accent and a
            // set of empty blocks belonging to nobody.
            'brand'            => $brand,
            'brand_css'        => $brand ? \AfricaGates\Services\OrgBrand::css($brand) : null,
            // Split in the service, not with a Twig filter, so one definition of "a
            // paragraph" serves this page and any later surface that prints the same
            // organisation's own words.
            'story_paragraphs' => $brand
                ? \AfricaGates\Services\OrgBrand::paragraphs((string) $brand['story']) : [],
            'gates_credit'     => \AfricaGates\Services\OrgBrand::GATES_CREDIT,
            'campaign'         => $campaign,
            // Summed from confirmed rows on every read, never cached. A fundraising figure
            // that drifts from the rows underneath it is the one number nobody forgives.
            'progress'         => $campaign
                ? \AfricaGates\Services\OrgCampaign::progress((int) $campaign->id) : null,
            'days_left'        => $campaign
                ? \AfricaGates\Services\OrgCampaign::daysLeft($campaign) : null,
            // GivingPage V2 (16 Oct 2026): the rail's gift rows and momentum line, the related
            // appeals and the "Created" line — each behind LOW-DATA-RULES' threshold.
            'gift_rows'        => $this->giftRows($org, $campaign),
            'related'          => \AfricaGates\Services\HomeFront::openCampaigns(4, $campaign ? (int) $campaign->id : null),
            'created_on'       => $campaign && !empty($campaign->created_at) ? (string) $campaign->created_at : '',
            'shortfall_text'   => $campaign
                ? (\AfricaGates\Services\OrgCampaign::SHORTFALL[$campaign->shortfall_policy] ?? '') : '',
            'appeals'          => $org && !$campaign
                ? \AfricaGates\Services\OrgCampaign::openFor((int) $org->id) : [],
            // The platform's share, in the only unit a donor can act on. A percentage in a
            // footnote is not a disclosure; the template shows this in naira beside the
            // amount, because a fee discovered after payment is the fastest way to lose a
            // donor permanently.
            // ── SO A SEARCH RESULT SHOWS THE CAUSE, NOT "some website" ───────
            //
            // NGO + DonateAction on a partner's own appeal page. These are the pages whose
            // whole job is to be FOUND by somebody searching for a cause — and until the
            // sitemap work above, they were in no section at all, so nothing had ever been
            // told they exist.
            //
            // Deliberately carries the TARGET and never the amount raised: schema.org has
            // no honest slot for a running total, and a figure cached in somebody else's
            // index is a figure we cannot correct. A target is a published commitment and
            // cannot go stale the same way. See Support\Schema::appeal().
            'schema'           => $org
                ? \AfricaGates\Support\Schema::appeal(
                    $org, $campaign,
                    \AfricaGates\Support\SiteUrl::base($req),
                    \AfricaGates\Support\SiteUrl::base($req) . GivingUrl::org((string) $org->slug)
                        . ($campaign ? '/' . rawurlencode((string) $campaign->slug) : ''),
                    '',
                    // The ORGANISATION's own description. Passing the campaign summary here
                    // would make the NGO node describe one appeal — so a charity running a
                    // borehole fund would be described to a search engine as "two boreholes
                    // for four schools" and nothing else. The campaign's own words go on the
                    // DonateAction, which is where Schema::appeal() already puts them.
                    (string) ($org->description ?? '')
                  )
                : null,
            'org_fee_bps'      => $org ? (int) ($org->platform_fee_bps ?? 0) : 0,
            'partners'         => $org ? [] : \AfricaGates\Services\PartnerOrg::listReceivable(),
            // What the platform has done FOR organisations, for the other kind of reader on
            // this page. Only meaningful on the Africa GATES page — on a partner's own appeal
            // the block that uses it is suppressed, because an advert for the platform in the
            // middle of somebody else's ask competes with the reason the visitor came.
            'org_totals'       => \AfricaGates\Services\PartnerOrg::platformTotals(),
            'min_naira'        => self::MIN_NAIRA,
            'max_naira'        => self::MAX_NAIRA,
            'fee' => self::feeView(),
                        // What we tell a donor their money is for — and NOTHING on a
                        // partner's appeal, where the money settles into their account and
                        // our allocation would be a false statement about it.
                        'allocation' => \AfricaGates\Services\FundAllocation::forOrg($org ?? null),
                        // The voluntary gift to Africa GATES. Offered only on somebody
                        // ELSE's appeal — on our own page it is a second field for the
                        // same thing. Passed on every render path, because a page that
                        // silently drops it is a revenue line that exists in one branch.
                        'platform_tip' => [
                            'offered' => \AfricaGates\Services\PlatformTip::offeredFor($org ?? null),
                            'options' => \AfricaGates\Services\PlatformTip::options(),
                            'default' => \AfricaGates\Services\PlatformTip::DEFAULT_PCT,
                        ],
        ]);
    }

    /** Confirmed totals for one partner. Same doctrine as stats(): never fabricated. */
    private function orgStats(int $orgId): array
    {
        // `raised`, not `gross`: gross includes every donor's voluntary tip to the
        // platform, which is ours and was being printed as theirs. See PartnerOrg::tipSumSql().
        $t = \AfricaGates\Services\PartnerOrg::totals($orgId);
        return ['raised_naira' => $t['raised'], 'gifts' => $t['count']];
    }

    /** The gift amounts the page offers. One list: the tiles and their fee covers read it. */
    public const PRESETS = [1000, 2000, 5000, 10000];

    /**
     * What the page needs to state the processing fee: the gateway's schedule (so giving.js
     * computes the same cover the server will charge), the exact cover for each preset (so
     * the first paint is right with no script), and who bears the fee on a partner gift.
     *
     * It used to be one percentage — `processing_fee_pct`, which was itself once ignored by
     * start() and missing from the page. A percentage was the wrong shape as well as the
     * wrong number: see GatewayFee.
     *
     * @return array{schedule:array<string,int|float>, covers:array<int,int>, org_bears:bool}
     */
    private static function feeView(): array
    {
        $covers = [];
        foreach (self::PRESETS as $a) $covers[$a] = \AfricaGates\Services\GatewayFee::cover($a);
        return ['schedule' => \AfricaGates\Services\GatewayFee::schedule(), 'covers' => $covers,
                'org_bears' => \AfricaGates\Services\GatewayFee::organisationBears()];
    }

    /**
     * Real, public-safe aggregates for the Africa GATES fund (never fabricated).
     *
     * Off {@see \AfricaGates\Services\PartnerOrg::countableFundDonations()}. This summed
     * every confirmed row in `gates_donations` — paid votes, vote packs, partner gifts that
     * settled into other organisations' accounts, refunded money — under a heading that says
     * what people have given this fund. The goal bar is measured from it too.
     */
    private function stats(): array
    {
        try {
            $raised = (int) \AfricaGates\Services\PartnerOrg::countableFundDonations()->sum('amount_naira');
            $gifts  = (int) \AfricaGates\Services\PartnerOrg::countableFundDonations()->count();
        } catch (\Throwable $e) { $raised = 0; $gifts = 0; }
        return ['raised_naira' => $raised, 'gifts' => $gifts];
    }

    /**
     * The fund's own goal and how far along it is — the thing this page did not have.
     *
     * ══════════════════════════════════════════════════════════════════════════
     * WHY A TARGET AND NOT JUST A TOTAL
     * ══════════════════════════════════════════════════════════════════════════
     *
     * A partner's appeal has had a goal and a progress bar since it shipped; the Africa
     * GATES fund, on the same template, had a raised figure and nothing to measure it
     * against. "₦2,400,000 raised" is a fact with no shape — a stranger cannot tell whether
     * that is nearly done or barely started, and a number that cannot be read as progress
     * does not read as an ask.
     *
     * ── AND WHY IT IS NULL UNTIL SOMEBODY SETS ONE ───────────────────────────
     *
     * An invented target is worse than none. `donation_goal_naira` is unset by default and
     * this returns null, which leaves the page exactly as it was — the operator decides what
     * this fund is raising for, on the settings screen, because there is no shell on
     * production and a target that can only be edited in a template cannot be moved.
     *
     * Summed from CONFIRMED rows on every read, never cached, for the same reason the
     * campaign progress is: a fundraising figure that drifts from the rows underneath it is
     * the one number nobody forgives.
     *
     * @return array{goal:int, raised:int, pct:int, remaining:int, met:bool}|null
     */
    private function fundGoal(array $stats): ?array
    {
        try {
            $goal = (int) (DB::table('gates_settings')
                ->where('key_name', 'donation_goal_naira')->value('value') ?? 0);
        } catch (\Throwable) {
            return null;
        }

        if ($goal < 1) return null;

        $raised = max(0, (int) ($stats['raised_naira'] ?? 0));

        return [
            'goal'   => $goal,
            'raised' => $raised,
            // Capped for the BAR only. `raised` above is the true figure and the page prints
            // it — a bar that runs past its own track reads as a rendering fault rather than
            // as good news, and passing the target is good news.
            'pct'    => (int) min(100, (int) round($raised / $goal * 100)),
            'remaining' => max(0, $goal - $raised),
            'met'    => $raised >= $goal,
        ];
    }

    /** Recent confirmed gifts, lightly anonymised (first name + last initial). */
    private function recentGivers(): array
    {
        try {
            // BY TIME, then by id. It ordered by id alone, which is insertion order and
            // only coincides with chronology while nothing is ever written late — a
            // reconciled gift, a webhook that arrived after a retry, a backfill. The
            // mismatch was invisible while the ledger printed no dates; the moment it
            // started printing them, "Recent donations" was showing an April gift above a
            // two-minute-old one. `id` stays as the tiebreak so two gifts in the same
            // second still order deterministically.
            //
            // And off the FUND's scope, for the same reason as stats(): "Recent donations"
            // on this page was listing paid votes, refunded gifts and gifts to other
            // organisations as gifts to the fund.
            $rows = \AfricaGates\Services\PartnerOrg::countableFundDonations()
                ->orderByDesc('created_at')->orderByDesc('id')
                ->limit(5)->get(['donor_name', 'amount_naira', 'created_at']);
        } catch (\Throwable $e) { return []; }
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'name'   => $this->anon((string)($r->donor_name ?? '')),
                'amount' => (int)$r->amount_naira,
                'when'   => (string)($r->created_at ?? ''),
                // ── THE COLUMN THAT WAS COLLECTED AND NEVER RENDERED ─────────
                //
                // `when` has been selected, carried and handed to the template since this
                // ledger shipped, and the template printed a name and an amount. So a page
                // whose whole job is to show that other people are giving could not say
                // whether the last gift arrived this morning or last year — which is the
                // difference between a live appeal and an archive.
                'ago'    => self::ago((string)($r->created_at ?? '')),
            ];
        }
        return $out;
    }

    /**
     * A timestamp as a person would say it: "just now", "3 hours ago", "4 Sep".
     *
     * Private and small on purpose. A site-wide relative-time helper with one caller is the
     * declaration-with-no-reader this codebase keeps paying for; when a second surface wants
     * this, it moves to Support and gets its own tests.
     *
     * Falls to the DATE past a day rather than counting on — "47 days ago" is arithmetic a
     * reader has to undo, and by then the useful fact is when, not how long.
     */
    private static function ago(string $stamp): string
    {
        $stamp = trim($stamp);
        if ($stamp === '') return '';

        try {
            $then = new \DateTimeImmutable($stamp, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return '';
        }

        $secs = time() - $then->getTimestamp();
        // A clock ahead of the row is a deployment detail, not a gift from the future.
        if ($secs < 60) return 'just now';

        if ($secs < 3600) {
            $m = (int) floor($secs / 60);
            return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
        }
        if ($secs < 86400) {
            $h = (int) floor($secs / 3600);
            return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
        }

        // In the platform's own display zone, like every other date a visitor reads here.
        return \AfricaGates\Support\DisplayTime::show($stamp, 'j M');
    }

    /** "Amara Okonkwo" → "Amara O."; blank/default → "A supporter". */
    /**
     * Recent, top and first gift, de-duplicated (LOW-DATA-RULES: one gift that is both the
     * newest and the largest is shown once, as the top gift), plus this week's count. Scoped
     * exactly as the page's own total is, so a row can never name a gift the total excludes.
     *
     * @return array{rows:list<array{kind:string,name:string,amount:int,when:string}>, week:int}
     */
    private function giftRows(?object $org, ?object $campaign): array
    {
        $scope = static function () use ($org, $campaign) {
            $q = $org ? \AfricaGates\Services\PartnerOrg::countableDonations((int) $org->id)
                      : \AfricaGates\Services\PartnerOrg::countableFundDonations();
            if ($campaign) $q->where('campaign_id', (int) $campaign->id);
            return $q;
        };
        try {
            $cols   = ['id', 'donor_name', 'amount_naira', 'created_at'];
            $recent = $scope()->orderByDesc('created_at')->orderByDesc('id')->first($cols);
            $top    = $scope()->orderByDesc('amount_naira')->orderBy('id')->first($cols);
            $first  = $scope()->orderBy('created_at')->orderBy('id')->first($cols);
            $week   = (int) $scope()->where('created_at', '>=', date('Y-m-d H:i:s', time() - 7 * 86400))->count();
        } catch (\Throwable) {
            return ['rows' => [], 'week' => 0];
        }
        $rows = []; $seen = [];
        foreach (['top' => $top, 'recent' => $recent, 'first' => $first] as $kind => $g) {
            if (!$g || isset($seen[(int) $g->id])) continue;
            $seen[(int) $g->id] = true;
            $rows[] = ['kind' => $kind, 'name' => $this->anon((string) ($g->donor_name ?? '')),
                       'amount' => (int) $g->amount_naira, 'when' => (string) ($g->created_at ?? '')];
        }
        // The DC's order: recent, top, first.
        usort($rows, static fn ($a, $b) => array_search($a['kind'], ['recent', 'top', 'first']) <=> array_search($b['kind'], ['recent', 'top', 'first']));
        return ['rows' => $rows, 'week' => $week];
    }

    private function anon(string $name): string
    {
        $name = trim($name);
        if ($name === '' || strcasecmp($name, 'Supporter') === 0) return 'A supporter';
        $parts = preg_split('/\s+/', $name) ?: [$name];
        $first = $parts[0];
        $last  = count($parts) > 1 ? mb_substr((string)end($parts), 0, 1) . '.' : '';
        return trim($first . ' ' . $last);
    }

    /** POST /donate — first-party, CSRF-protected. Starts hosted checkout. */
    public function start(Request $req, Response $res): Response
    {
        $b        = (array)$req->getParsedBody();
        $provider = strtolower(trim((string)($b['provider'] ?? '')));
        $email    = strtolower(trim((string)($b['email'] ?? '')));
        // Title-cased on the way in — see PaidVoteController. A donor's name is
        // published on the supporters wall and printed on their receipt.
        $name     = \AfricaGates\Support\Name::title((string)($b['name'] ?? ''));
        // "Other amount" is its own field, so the form needs no script: the preset radios
        // post `amount`, and a typed figure — when there is one — is the donor's answer.
        $typed    = trim((string) ($b['amount_other'] ?? ''));
        $baseAmt  = (int) preg_replace('/[^0-9]/', '', $typed !== '' ? $typed : (string)($b['amount'] ?? '0'));
        $cover    = !empty($b['cover_fees']);
        $orgSlug  = trim((string)($b['org'] ?? ''));

        // ── WHO IS BEING GIVEN TO ────────────────────────────────────────────
        //
        // Resolved SERVER-SIDE from the slug and re-checked against canReceive(), never
        // trusted from the form. The posted slug is a request, not an instruction: a
        // suspended partner whose page somebody still has open in a tab must not be able to
        // take another naira, and the page is a cache of that decision while this is the
        // decision.
        $org      = null;
        $campaign = null;
        if ($orgSlug !== '') {
            $org = \AfricaGates\Services\PartnerOrg::bySlug($orgSlug);
            if (!\AfricaGates\Services\PartnerOrg::canReceive($org)) {
                return $this->redirect($res, $this->base($req) . GivingUrl::refused('closed'));
            }

            // The appeal is re-resolved and re-checked HERE, not trusted from the form. A
            // campaign that closed between the page rendering and the form posting must not
            // take another naira — and a campaign slug belonging to a DIFFERENT organisation
            // must not attach, which is why it is looked up by (org, slug) together rather
            // than by slug alone.
            $campSlug = trim((string) ($b['campaign'] ?? ''));
            if ($campSlug !== '') {
                $campaign = \AfricaGates\Services\OrgCampaign::bySlug((int) $org->id, $campSlug);
                if (!\AfricaGates\Services\OrgCampaign::isOpen($campaign)) {
                    return $this->redirect($res, $this->base($req)
                        . GivingUrl::org($orgSlug) . '?give=appeal_closed');
                }
            }
        }

        $back = $org
            ? GivingUrl::org($orgSlug, $campaign ? (string) $campaign->slug : null)
            : GivingUrl::page();
        $bail = fn(string $why) => $this->redirect($res, $this->base($req) . $back . '?give=' . urlencode($why));

        // ── A GIFT SHOP PRICES THE BASKET, NOT THE FORM ──────────────────────
        //
        // On an appeal with a shop the gift IS the basket, priced here by GiftShop::quote()
        // from the appeal's own catalogue. Any `amount` the form also carried is discarded:
        // the page's running total is a display of this same arithmetic, never an input to it.
        $shop = $campaign ? \AfricaGates\Services\GiftShop::of($campaign) : null;
        $gift = null;
        if ($shop !== null) {
            $gift = \AfricaGates\Services\GiftShop::quote($shop, (array) ($b['b'] ?? []));
            if (!$gift['ok']) return $bail('basket_' . $gift['error']);
            $baseAmt = $gift['total'];
        }

        if (!$this->payments->isEnabled($provider))                          return $bail('unavailable');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL))     return $bail('email');
        if ($baseAmt < self::MIN_NAIRA)                                      return $bail('low');
        if ($baseAmt > self::MAX_NAIRA)                                      return $bail('high');

        // Throttled here, not first: the same defect as the paid-vote path. Ten per
        // hour keyed on REMOTE_ADDR is one bucket for the whole internet behind
        // Cloudflare, and it was charged for rejected attempts too — so a donor who
        // mistyped an amount spent quota that a real donor then found exhausted.
        // See CheckoutThrottle.
        if (!(new \AfricaGates\Services\CheckoutThrottle($this->rateLimit))->allow($req, 'donate')['ok']) {
            return $bail('rate');
        }

        // The gift itself. The fee cover is worked out AFTER the tip, below, because the
        // gateway charges its fee on the whole transaction (GatewayFee::cover()).
        $amount = min(self::MAX_NAIRA, max(self::MIN_NAIRA, $baseAmt));

        // ── AND A VOLUNTARY GIFT TO THE PLATFORM, ON TOP ─────────────────────
        //
        // Computed from the posted PERCENTAGE rather than taken as a total, for the same
        // reason the fee cover is: a naira figure from the browser is a number the donor's
        // bank will be shown that the donor's browser chose. Offered only on somebody
        // else's appeal — see PlatformTip.
        //
        // ADDED to the charge, never taken out of it. `$amount` is what the organisation is
        // being given and does not move; the tip rides beside it, so the promise on the
        // form ("this does not come out of their gift") is true in the arithmetic and not
        // only in the copy.
        $tip = \AfricaGates\Services\PlatformTip::naira($amount, $b['platform_tip'] ?? 0, $org);
        // ── THE DONOR MAY COVER THE GATEWAY'S FEE, EXACTLY ──────────────────
        // Opt-in (the box is never pre-ticked: an added charge the donor did not choose is
        // the pattern consumer law forbids), computed SERVER-SIDE as the amount that leaves
        // the recipient with the gift to the naira — the fee is charged on the whole
        // transaction, tip and cover included, so it is a fixed point, not a percentage.
        $coverN = $cover ? \AfricaGates\Services\GatewayFee::cover($amount, $tip) : 0;
        $charge = min(self::MAX_NAIRA, $amount + $tip + $coverN);
        // Clamping the total could otherwise silently eat the tip at the ceiling, which
        // would take the donor's money for the organisation and give them nothing for us —
        // the one outcome worse than not offering it. The cover goes first.
        $coverN = max(0, min($coverN, $charge - $amount));
        $tip = max(0, $charge - $amount - $coverN);

        $reference = 'AFG-GIVE-' . bin2hex(random_bytes(6));

        $row = [
            'donor_name'     => $name !== '' ? mb_substr($name, 0, 120) : 'Supporter',
            'donor_email'    => $email,
            'donor_phone'    => null,
            'donor_location' => null,
            'amount_naira'   => $charge,
            'tier'           => 'donation',
            'bonus_votes'    => 0,
            'votes_used'     => 0,
            'payment_ref'    => $reference,
            'status'         => 'pending',
            'created_at'     => Carbon::now()->toDateTimeString(),
        ];

        // The recipient is written onto the row BEFORE the gateway is called, because that
        // row is what PaymentDestination reads back from the reference to decide which
        // subaccount this settles into. Writing it afterwards would route the money to the
        // platform and only then record that it belonged to somebody else.
        //
        // The platform's own share is stored in naira at the moment of the gift rather than
        // recomputed later from a rate: a fee percentage that changes next quarter must not
        // retroactively restate what a partner earned last quarter. Same doctrine as money
        // columns being written once.
        if ($org) {
            $feeBps = (int) ($org->platform_fee_bps ?? 0);
            $row['recipient_org_id']   = (int) $org->id;
            // The agreed cut is taken on the GIFT, never on the charge: a donor's tip to
            // us must not also be charged a percentage to us, and an organisation's rate
            // has to mean what they were told it means.
            //
            // The tip is then added to the same column because `amount_naira -
            // platform_fee_naira` is what the organisation is owed and is read in five
            // places; leaving the tip out of it would hand them the donor's gift to us.
            // `platform_tip_naira` records how much of that was voluntary, so a partner's
            // dashboard can say "fees" and "a donor's gift to the platform" separately
            // rather than calling the second one a fee they paid.
            $row['platform_fee_naira'] = (int) floor($amount * $feeBps / 10000) + $tip;
            $row['platform_tip_naira'] = $tip;
            // The gateway's fee comes out of the organisation's share where they bear it
            // (the standard; GatewayFee::organisationBears()), so it is recorded beside the
            // platform's fee and taken off what they are owed — never called OUR fee.
            $row['gateway_fee_naira']  = \AfricaGates\Services\GatewayFee::organisationBears()
                ? \AfricaGates\Services\GatewayFee::fee($charge) : 0;
            // NULL means the organisation's general fund. A campaign id means the donor gave
            // for the thing that appeal describes, and the money is restricted to it.
            $row['campaign_id']        = $campaign ? (int) $campaign->id : null;
        }

        try {
            // `platform_tip_naira` arrives with a migration, and migrations here are applied
            // by an operator opening a URL. A column the database has not got yet must cost
            // the disclosure line, never the payment: {@see \AfricaGates\Support\OptionalColumn}
            // and the paid-vote outage that rule was written after.
            DB::table('gates_donations')->insert(
                \AfricaGates\Support\OptionalColumn::filter(
                    'gates_donations', $row + ['fee_cover_naira' => $coverN]
                        // The basket as priced at this moment: the receipt and the station's
                        // buying list read it, and a later price change cannot restate it.
                        + ($gift !== null ? ['gift_list_json' => \AfricaGates\Services\GiftShop::record($shop, $gift)] : []),
                    ['platform_tip_naira', 'fee_cover_naira', 'gateway_fee_naira', 'gift_list_json']));
        } catch (\Throwable $e) {
            $this->log?->error('[donate] could not persist pending donation', ['err' => $e->getMessage()]);
            return $bail('error');
        }
        // A gift STARTED, credited to the announcement that brought them, if one did
        // (Mail\MailTraction). Started, not paid: the payment settles later at the gateway,
        // with no session to credit — the report says "gifts started" for that reason.
        \AfricaGates\Services\Mail\MailTraction::converted('give', $reference, $charge * 100);

        // ── A MONTHLY GIFT IS A PLAN AT THE GATEWAY ──────────────────────────
        //
        // Asked for on the form, honoured only where it can actually be honoured. The plan
        // is resolved (created once per amount, then remembered) BEFORE the checkout starts,
        // so a gateway that refuses to make one leaves the donor giving once rather than
        // believing they have set up something that does not exist.
        //
        // Not offered on a partner appeal. Those settle into somebody else's subaccount and
        // a standing order against another organisation's account is an arrangement this
        // platform has no business creating on their behalf without them asking for it.
        $monthly = !$org
                   && in_array(strtolower(trim((string) ($b['monthly'] ?? ''))), ['1', 'on', 'true', 'yes'], true)
                   && \AfricaGates\Services\RecurringGiving::available($this->payments);

        $planCode = '';
        if ($monthly) {
            // Monthly gifts are only to the fund (no tip), so the plan is the gift with its
            // cover: each month's charge then leaves the gift whole, as the first one did.
            $amount += $coverN;
            $plan = \AfricaGates\Services\RecurringGiving::planFor($amount, $this->payments);
            if ($plan['ok']) {
                $planCode = $plan['code'];
                // Recorded BEFORE the donor leaves, for the same reason the donation row is:
                // somebody who pays inside a wallet app and never comes back must not leave a
                // subscription that exists at Paystack and nowhere here.
                \AfricaGates\Services\RecurringGiving::start(
                    $email, (string) ($row['donor_name'] ?? ''), $amount, $planCode, $reference);
            } else {
                // Falls back to a one-off rather than refusing the gift. The donor came to
                // give; losing the payment because a plan could not be created would be the
                // more expensive answer, and the receipt tells them what they actually did.
                $this->log?->error('[donate] could not create a recurring plan — giving once instead', [
                    'ref' => $reference, 'amount' => $amount, 'reason' => (string) ($plan['message'] ?? ''),
                ]);
                $monthly = false;
            }
        }

        $callbackUrl = $this->base($req) . GivingUrl::callback($provider, $reference);
        // `$charge`, not `$amount`: the gift plus the donor's voluntary tip is what leaves
        // their bank, and a gateway asked for the gift alone would collect the tip from
        // nobody while the row said it had been given.
        $init = $this->payments->initialize($provider, $charge, $email, $reference, $callbackUrl, [
            'reference' => $reference, 'purpose' => 'donation',
            // Onto the gateway's own record, so `subscription.create` — which does not carry
            // our reference anywhere else — can be tied back to the intention we wrote above.
            'recurring' => $monthly ? 'monthly' : 'once',
        ], $planCode);
        if (!$init['ok'] || empty($init['checkout_url'])) {
            // The provider's OWN message. It was discarded, leaving an operator with a
            // generic chip and no way to know the gateway said "Invalid key".
            $this->log?->error('[donate] gateway would not start a transaction', [
                'ref' => $reference, 'provider' => $provider, 'reason' => (string) ($init['message'] ?? ''),
            ]);
            DB::table('gates_donations')->where('payment_ref', $reference)->where('status', 'pending')->update(['status' => 'failed']);
            return $bail('start');
        }
        // NOT a 302 straight to the gateway: that redirect is part of a form
        // submission, so `form-action` governs it and a policy without the gateway
        // hosts blocks the POST in the browser before any PHP runs. See GatewayHandoff.
        return $this->redirect($res, \AfricaGates\Services\GatewayHandoff::remember(
            $reference, (string) $init['checkout_url'], $this->base($req) . GivingUrl::redirect(), $provider
        ));
    }

    /** GET /donate/callback — browser return; re-verified server-to-server. */
    /**
     * GET /donate/giving/{token} — one standing gift, and the button that stops it.
     *
     * ══════════════════════════════════════════════════════════════════════════
     * WHY A LINK IN THE RECEIPT AND NOT A LOGIN
     * ══════════════════════════════════════════════════════════════════════════
     *
     * Most donors here have no account and never will. Putting a cancellation behind a sign
     * up means the only way to stop giving is to first join something — which is the pattern
     * people take to their bank instead, and a chargeback costs the platform more than the
     * gift was worth. A donor who cannot easily stop is not a supporter, they are a dispute
     * waiting for a quiet month.
     *
     * The link is per GIFT, not per donor: a receipt is for one arrangement, and a link that
     * also listed somebody's other gifts would turn a forwarded email into a disclosure.
     */
    public function giving(Request $req, Response $res, array $args = []): Response
    {
        $sub = \AfricaGates\Services\RecurringGiving::byToken((string) ($args['token'] ?? ''));

        $flash = $_SESSION['flash_ok'] ?? null;
        $err   = $_SESSION['flash_error'] ?? null;
        unset($_SESSION['flash_ok'], $_SESSION['flash_error']);

        return $this->view->render($res->withStatus($sub ? 200 : 404), 'pages/donate-giving.twig', [
            'page_title' => $sub ? 'Your monthly gift — Africa GATES' : 'Link not valid — Africa GATES',
            'gates_page' => 'donate', 'sub'        => $sub,
            'stop_url'   => GivingUrl::stop((string) ($args['token'] ?? '')),
            'flash_ok'   => $flash,
            'flash_err'  => $err,
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * POST /donate/giving/{token}/stop — stop it at the gateway.
     *
     * Our row moves to `cancelling`, never straight to `cancelled`. A subscription this
     * platform believes is stopped while Paystack is still billing reaches a person as "you
     * charged me after I cancelled" — so the webhook is what makes it `cancelled`, which is
     * the gateway's word rather than our hope.
     */
    public function givingStop(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $back  = GivingUrl::manage($token);
        $sub   = \AfricaGates\Services\RecurringGiving::byToken($token);

        if (!$sub) return $this->redirect($res, GivingUrl::page());

        if (in_array((string) $sub['status'], [\AfricaGates\Services\RecurringGiving::ST_CANCELLED,
                                               \AfricaGates\Services\RecurringGiving::ST_CANCELLING], true)) {
            // Already done. Saying so is the answer; asking the gateway again would risk an
            // error message on a page whose whole job is to reassure.
            $_SESSION['flash_ok'] = 'This gift is already stopped. You will not be charged again.';
            return $this->redirect($res, $back);
        }

        $r = $this->payments->cancelSubscription(
            (string) ($sub['subscription_code'] ?? ''), (string) ($sub['email_token'] ?? ''));

        if ($r['ok']) {
            \AfricaGates\Services\RecurringGiving::markCancelling((int) $sub['id']);
            $_SESSION['flash_ok'] = 'Your monthly gift has been stopped. You will not be charged again — '
                                  . 'everything you have already given stays with the programmes.';
        } else {
            // The gateway's OWN words. "Something went wrong" on a page about money leaving
            // somebody's account is not an answer, and the next thing they do is call a bank.
            $_SESSION['flash_error'] = trim((string) $r['message']) !== ''
                ? ('We could not stop it: ' . $r['message'] . ' Email us and we will do it by hand.')
                : 'We could not stop it just now. Email us and we will do it by hand.';
        }

        return $this->redirect($res, $back);
    }

    public function callback(Request $req, Response $res): Response
    {
        $q         = $req->getQueryParams();
        $reference = trim((string)($q['ref'] ?? $q['reference'] ?? $q['tx_ref'] ?? ''));
        $provider  = strtolower(trim((string)($q['provider'] ?? '')));
        if ($reference === '' || !$this->payments->isKnownProvider($provider)) {
            return $this->redirect($res, $this->base($req) . GivingUrl::refused('error'));
        }
        $don = DB::table('gates_donations')->where('payment_ref', $reference)->first();
        if (!$don) return $this->redirect($res, $this->base($req) . GivingUrl::refused('error'));

        // The receipt is not sent here any more. It is queued by the confirmation itself
        // (PaymentController::deliver()), which the webhook and the reconcile sweep reach
        // too — sending it only when THIS call flipped the row meant a donor whose webhook
        // landed first never got one, and a monthly donor never got the link to stop.
        $result = $this->confirm($provider, $reference, $don);
        if ($result === 'confirmed' || $result === 'already') {
            return $this->redirect($res, $this->base($req) . GivingUrl::success($reference));
        }
        return $this->redirect($res, $this->base($req) . GivingUrl::refused($result === 'unpaid' ? 'unpaid' : 'failed'));
    }

    /** GET /donate/success — read-only confirmation. */
    public function success(Request $req, Response $res): Response
    {
        $reference = trim((string)($req->getQueryParams()['ref'] ?? ''));
        $don = $reference !== ''
            ? DB::table('gates_donations')->where('payment_ref', $reference)->where('status', 'confirmed')->first()
            : null;
        return $this->view->render($res, 'pages/donate-success.twig', [
            'page_title'       => 'Thank you — Africa GATES',
            'meta_description' => 'Thank you for funding child leadership programmes across the continent.',
            'gates_page'       => 'donate',
            'confirmed'        => $don !== null,
            'amount_naira'     => $don ? (int)$don->amount_naira : 0,
            'reference'        => $reference,
        ]);
    }

    /**
     * Confirm through THE confirmation path, not a copy of it.
     *
     * This was a private mirror of `PaymentController::confirmByReference()` and had not
     * kept up: it required the verified amount to EQUAL the row (so the gateway's
     * "customer bears the fee" toggle refused every gift while the money left the donor's
     * bank), never checked the currency (₦5,000 and $5,000 are the same integer), never
     * stamped `confirmed_at` and never remembered the gateway's own ids — the numbers on
     * the donor's bank receipt. The webhook already confirmed `AFG-GIVE-` references
     * through the shared path, so one gift could be refused by the browser and confirmed
     * by the gateway a second later. One path now; it also queues the receipt.
     */
    private function confirm(string $provider, string $reference, object $don): string
    {
        return (new PaymentController($this->payments, $this->view, $this->log))
            ->confirmByReference($provider, $reference, $don, 'donate-callback');
    }

    /**
     * GET /donate/redirect — the same-origin hop to the gateway.
     *
     * See {@see \AfricaGates\Services\GatewayHandoff}: a 302 from a form POST straight to
     * a gateway host is governed by `form-action`, and a policy without the gateways blocks
     * the submission in the browser before any PHP runs.
     */
    public function handoff(Request $req, Response $res): Response
    {
        $reference = \AfricaGates\Services\GatewayHandoff::reference($req);
        $url = \AfricaGates\Services\GatewayHandoff::take($reference);
        if ($url === null) {
            return $this->redirect($res, $this->base($req) . GivingUrl::refused('start'));
        }
        return \AfricaGates\Services\GatewayHandoff::page(
            $res, $url, \AfricaGates\Services\GatewayHandoff::providerLabel(), $reference
        );
    }
}
