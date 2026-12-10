<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Controllers\DonationController;
use AfricaGates\Services\{GiftShop, OrgCampaign, PartnerOrg, PaymentService};
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use Tests\TestCase;

/**
 * A gift shop on an appeal, end to end through the real controller and template: the page
 * draws GiftShop's figures, and the checkout charges GiftShop's total whatever the form
 * says, and records the basket on the donation row. The gateway is a stand-in that records
 * what it was asked to charge, so no test reaches the network.
 */
final class GiftShopPageTest extends TestCase
{
    /** @var array<int,array<string,mixed>> */
    private array $charged = [];

    private function controller(): DonationController
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        $c = $b->build();
        $test = $this;
        $gw = new class ($test) extends PaymentService {
            public function __construct(private GiftShopPageTest $t) { parent::__construct(); }
            public function isEnabled(string $p): bool { return $p === 'paystack'; }
            public function enabledProviders(): array { return [['id' => 'paystack', 'label' => 'Paystack']]; }
            public function initialize(string $provider, int $amountNaira, string $email, string $reference,
                                       string $callbackUrl, array $meta = [], string $planCode = ''): array
            {
                $this->t->charge(['amount' => $amountNaira, 'ref' => $reference]);
                return ['ok' => true, 'checkout_url' => 'https://checkout.paystack.test/x', 'message' => ''];
            }
        };
        return new DonationController($gw, $c->get(Twig::class));
    }

    public function charge(array $c): void { $this->charged[] = $c; }

    /** @return array{0:object,1:object} */
    private function appeal(array $shop): array
    {
        $slug = 'love-exchange-' . bin2hex(random_bytes(3));
        $orgId = (int) DB::table('gates_partner_orgs')->insertGetId([
            'slug' => $slug, 'name' => 'Love Exchange', 'cac_number' => 'IT/7654321', 'scuml_number' => 'SC-1',
            'status' => PartnerOrg::STATUS_APPROVED, 'subaccount_code' => 'ACCT_lx', 'platform_fee_bps' => 0,
        ]);
        $cid = (int) DB::table('gates_org_campaigns')->insertGetId([
            'org_id' => $orgId, 'slug' => 'christmas', 'title' => 'Love Exchange Christmas',
            'target_naira' => 2000000, 'shortfall_policy' => 'same_purpose',
            'status' => OrgCampaign::STATUS_LIVE, 'created_at' => date('Y-m-d H:i:s'),
            'gift_shop_json' => json_encode($shop),
        ]);
        return [PartnerOrg::find($orgId), OrgCampaign::find($cid)];
    }

    private function render(object $org, object $c, string $query = ''): string
    {
        $req = (new ServerRequestFactory())->createServerRequest('GET', '/giving/' . $org->slug . '/' . $c->slug . ($query ? '?' . $query : ''));
        parse_str($query, $q);
        $res = $this->controller()->page($req->withQueryParams($q), new Response(), ['slug' => $org->slug, 'campaign' => $c->slug]);
        $this->assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function test_an_appeal_with_a_shop_draws_the_shop_with_its_own_figures(): void
    {
        [$org, $c] = $this->appeal(GiftShop::loveExchangeChristmas());
        $html = $this->render($org, $c);

        $this->assertStringContainsString('Give a family a Christmas', $html);
        $this->assertStringContainsString('Christmas special', $html);
        // The card's price is the sum of its items, and its delivery share is beside it.
        $this->assertMatchesRegularExpression('~Christmas Joy</h3>.*?<b>₦16,000</b> <span>\+ ₦1,600 delivery</span>~s', $html);
        $this->assertStringContainsString('name="b[p][christmas-joy]"', $html);
        // The place is asked for, never defaulted.
        $this->assertMatchesRegularExpression('~<input type="radio" name="b\[place\]" value="Alimosho" required data-gs-place>~', $html);
        $this->assertDoesNotMatchRegularExpression('~name="b\[place\]"[^>]*checked~', $html);
        // The form carries no total of its own for the server to trust.
        $this->assertDoesNotMatchRegularExpression('~name="(amount|total)"~', $html);
        // Unchecked prices say so.
        $this->assertStringContainsString('Prices are estimates and are being checked', $html);
        $this->assertStringNotContainsString('₦0 raised', $html);
    }

    /** An appeal without a shop is the ordinary giving page: the shop is opt-in per appeal. */
    public function test_an_appeal_without_a_shop_is_unchanged(): void
    {
        [$org, $c] = $this->appeal(['on' => false] + GiftShop::loveExchangeChristmas());
        $html = $this->render($org, $c);
        $this->assertStringNotContainsString('data-gs', $html);
    }

    public function test_the_checkout_charges_the_basket_and_records_it(): void
    {
        [$org, $c] = $this->appeal(GiftShop::loveExchangeChristmas());
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/giving')->withParsedBody([
            'org' => $org->slug, 'campaign' => $c->slug, 'provider' => 'paystack', 'email' => 'giver@example.org',
            'amount' => '200', 'amount_other' => '300',
            'b' => ['place' => 'Ilorin South', 'p' => ['christmas-joy' => '1'], 'z' => ['rice' => '5'], 'n' => ['rice' => '1'], 'cash_pick' => '1000'],
        ]);
        $res = $this->controller()->start($req, new Response());
        $this->assertNotSame('', $res->getHeaderLine('Location'));

        $goods = 16000 + 7500;
        $total = $goods + (int) ceil($goods / 10) + 1000;
        $this->assertSame($total, $this->charged[0]['amount'] ?? null, 'the gateway is asked for the basket, not the posted amount');

        $row = DB::table('gates_donations')->where('payment_ref', $this->charged[0]['ref'])->first();
        $this->assertSame($total, (int) $row->amount_naira);
        $this->assertSame((int) $c->id, (int) $row->campaign_id);
        $list = GiftShop::recorded($row);
        $this->assertSame('Ilorin South', $list['place']);
        $this->assertSame(['Christmas Joy', 'Rice', 'Seed of Love'], array_column($list['lines'], 'name'));
    }

    public function test_a_basket_with_no_place_is_refused_before_the_gateway(): void
    {
        [$org, $c] = $this->appeal(GiftShop::loveExchangeChristmas());
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/giving')->withParsedBody([
            'org' => $org->slug, 'campaign' => $c->slug, 'provider' => 'paystack', 'email' => 'giver@example.org',
            'b' => ['p' => ['little-smile' => '1']],
        ]);
        $res = $this->controller()->start($req, new Response());
        $this->assertStringContainsString('give=basket_place', $res->getHeaderLine('Location'));
        $this->assertSame([], $this->charged);
        $this->assertStringContainsString('Choose the community', $this->render($org, $c, 'give=basket_place'));
    }

    /**
     * The flyer's short link goes to the appeal staff named, and only while that appeal can
     * take a basket. Each refusal is a different way the old target stops being right.
     */
    public function test_the_short_link_follows_the_named_appeal_and_only_while_it_is_open(): void
    {
        $this->assertNull(GiftShop::featuredUrl(), 'nothing named: no target');

        [$org, $c] = $this->appeal(GiftShop::loveExchangeChristmas());
        $set = static fn (string $v) => DB::table('gates_settings')->updateOrInsert(['key_name' => GiftShop::FEATURED], ['value' => $v]);

        $set($org->slug . '/christmas');
        $this->assertSame('/giving/' . $org->slug . '/christmas', GiftShop::featuredUrl());

        $set('../admin');
        $this->assertNull(GiftShop::featuredUrl(), 'a malformed value is not a path');

        $set($org->slug . '/christmas');
        DB::table('gates_org_campaigns')->where('id', $c->id)->update(['gift_shop_json' => json_encode(['on' => false] + GiftShop::loveExchangeChristmas())]);
        $this->assertNull(GiftShop::featuredUrl(), 'a shop switched off is not a destination');

        DB::table('gates_org_campaigns')->where('id', $c->id)->update(['gift_shop_json' => json_encode(GiftShop::loveExchangeChristmas()), 'status' => 'closed']);
        $this->assertNull(GiftShop::featuredUrl(), 'a closed appeal is not a destination');
    }
}
