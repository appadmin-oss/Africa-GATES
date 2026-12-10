<?php
declare(strict_types=1);

namespace Tests\Unit;

use Tests\TestCase;
use AfricaGates\Services\PartnerOrg;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The admin onboarding screens actually render, and the decisions behind them are gated.
 *
 * A controller and a template that have never been rendered together are two files that
 * happen to be in the same repository. Everything else about partner onboarding is unit
 * tested; this is the test that catches a Twig variable nobody passed.
 */
class PartnerAdminSmokeTest extends TestCase
{
    private function ctrl(): \AfricaGates\Admin\Controllers\PartnerOrgsController
    {
        $b = new \DI\ContainerBuilder();
        $b->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        return $b->build()->get(\AfricaGates\Admin\Controllers\PartnerOrgsController::class);
    }

    private function asAdmin(string $role = 'superadmin'): void
    {
        $_SESSION['admin_id']   = 1;
        $_SESSION['admin_role'] = $role;
    }

    /**
     * A slug unique to each call — see the note in PartnerDonationTest. The MySQL parity run
     * isolates by transaction rollback, and any DDL anywhere in the suite implicitly COMMITs,
     * so a fixture that cannot collide is the only one that stays reliable.
     */
    private function seed(array $over = []): int
    {
        return (int) DB::table('gates_partner_orgs')->insertGetId($over + [
            'slug' => 'bright-futures-' . bin2hex(random_bytes(4)),
            'name' => 'Bright Futures Initiative',
            'legal_name' => 'Bright Futures Initiative',
            'cac_number' => 'IT/1234567', 'scuml_number' => 'SC-9988',
            'status' => PartnerOrg::STATUS_PENDING,
            'subaccount_code' => 'ACCT_x', 'account_last4' => '6789',
            'settlement_bank' => '058', 'account_name_resolved' => 'BRIGHT FUTURES INITIATIVE',
            'platform_fee_bps' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        unset($_SESSION['admin_id'], $_SESSION['admin_role'], $_SESSION['flash_ok'], $_SESSION['flash_error']);
        parent::tearDown();
    }

    public function test_the_list_renders_with_the_partners_public_path(): void
    {
        $this->asAdmin();
        $this->seed();

        $req  = (new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs');
        $html = (string) $this->ctrl()->index($req, new Response())->getBody();

        $this->assertStringContainsString('Bright Futures Initiative', $html);
        $this->assertStringContainsString('/donate/bright-futures', $html);
    }

    /** Every section a reviewer needs must be on the one page, or the record is not a record. */
    public function test_the_detail_page_carries_the_whole_vetting_record(): void
    {
        $this->asAdmin();
        $id = $this->seed();

        $req  = (new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs/' . $id);
        $html = (string) $this->ctrl()->show($req, new Response(), ['id' => $id])->getBody();

        foreach ([
            'Settlement account', 'Registry checks', 'Certificates', 'Dashboard logins', 'Decision',
            'IT/1234567',                       // the number itself
            'search.cac.gov.ng',                // the one-click manual check
            'BRIGHT FUTURES INITIATIVE',        // what the BANK said the account name is
        ] as $needle) {
            $this->assertStringContainsString($needle, $html, "missing from the vetting record: $needle");
        }
    }

    /**
     * The name comparison is the anti-impersonation signal, so it has to be legible on the
     * page rather than buried. A weak match says so in words, not only in a colour.
     */
    public function test_a_weak_name_match_is_called_out_on_the_page(): void
    {
        $this->asAdmin();
        $id = $this->seed(['account_name_resolved' => 'ADEBAYO JOHN OLUWASEUN']);

        $req  = (new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs/' . $id);
        $html = (string) $this->ctrl()->show($req, new Response(), ['id' => $id])->getBody();

        $this->assertStringContainsString('Weak', $html);
        $this->assertStringContainsString('personal account', $html,
            'The page should say what a weak match might mean, not just score it.');
    }

    /** With no verifier configured the page must say so rather than offering a button that lies. */
    public function test_the_page_admits_when_nothing_is_automatically_verified(): void
    {
        $this->asAdmin();
        $id = $this->seed();

        $req  = (new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs/' . $id);
        $html = (string) $this->ctrl()->show($req, new Response(), ['id' => $id])->getBody();

        // The distinction the record exists to keep: a reviewer's confirmation is not the
        // same thing as a machine's verification, and the page has to say which it has.
        $this->assertStringContainsString('confirmed by you', $html);
        $this->assertStringNotContainsString('Verify via API', $html,
            'No verifier configured means no API button.');
    }

    /**
     * The register is searched from this page, not in somebody else's tab.
     *
     * The one-click link out was the weak point: a reviewer left the record, searched, came
     * back and pressed "I checked this" from memory, so a careful check and a distracted one
     * left the same trace.
     */
    public function test_the_register_can_be_searched_from_the_vetting_record(): void
    {
        $this->asAdmin();
        $id = $this->seed();

        $req  = (new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs/' . $id);
        $html = (string) $this->ctrl()->show($req, new Response(), ['id' => $id])->getBody();

        $this->assertStringContainsString('Search the CAC register', $html);
        // Prefilled with what is already on file, because the retype is where the typo comes
        // from.
        $this->assertStringContainsString('IT/1234567', $html);
        // And the portal is still offered, for the case where this server cannot reach it.
        $this->assertStringContainsString('search.cac.gov.ng', $html);
    }

    /**
     * Adopting a result stores the REGISTER'S spelling, against the reviewer's name.
     *
     * Recorded as `confirmed` and not `verified`: a person chose it from a list, which is a
     * judgement. `verified` is reserved for a verifier that answered on its own, and a record
     * that cannot tell those apart is worthless in the argument it exists for.
     */
    public function test_adopting_a_result_records_the_registers_own_name(): void
    {
        $this->asAdmin();
        $id = $this->seed(['cac_registered_name' => null]);

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/x')->withParsedBody([
            'reg_name'  => 'BRIGHT FUTURE INITIATIVE',
            'rc_number' => 'IT/7654321',
        ]);
        $this->ctrl()->adoptRegistry($req, new Response(), ['id' => $id]);

        $org = PartnerOrg::find($id);
        $this->assertSame('BRIGHT FUTURE INITIATIVE', $org->cac_registered_name);
        $this->assertSame('IT/7654321', $org->cac_number);
        $this->assertSame(\AfricaGates\Services\RegistryCheck::CONFIRMED, $org->cac_check);
        $this->assertSame(1, (int) $org->checked_by);
    }

    /** A result with no name is refused rather than blanking what is on file. */
    public function test_an_empty_result_cannot_erase_the_registered_name(): void
    {
        $this->asAdmin();
        $id = $this->seed(['cac_registered_name' => 'BRIGHT FUTURES INITIATIVE']);

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['reg_name' => '  ', 'rc_number' => '']);
        $this->ctrl()->adoptRegistry($req, new Response(), ['id' => $id]);

        $this->assertSame('BRIGHT FUTURES INITIATIVE', PartnerOrg::find($id)->cac_registered_name);
    }

    public function test_a_moderator_cannot_adopt_a_registry_result(): void
    {
        $this->asAdmin('moderator');
        $id = $this->seed(['cac_registered_name' => null]);

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['reg_name' => 'ANYTHING AT ALL']);
        $this->ctrl()->adoptRegistry($req, new Response(), ['id' => $id]);

        $this->assertNull(PartnerOrg::find($id)->cac_registered_name);
    }

    // ─────────────────────────────── the gate ───────────────────────────────

    /**
     * Attaching a settlement account decides where donations land and approving decides
     * whether an organisation may collect at all. Both are integrity decisions, behind the
     * same gate as deleting a nominee — and checked in the CONTROLLER, because a button the
     * template merely hid is not a control.
     */
    public function test_a_non_integrity_admin_cannot_approve_or_attach_an_account(): void
    {
        $this->asAdmin('editor');
        $id = $this->seed();

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['bank_code' => '058', 'account_number' => '0123456789']);

        $this->ctrl()->attachAccount($req, new Response(), ['id' => $id]);
        $this->assertStringContainsString('Only an admin', (string) ($_SESSION['flash_error'] ?? ''));

        $this->ctrl()->approve(
            $req->withParsedBody(['note' => 'looks fine']), new Response(), ['id' => $id]
        );
        $this->assertSame(PartnerOrg::STATUS_PENDING, PartnerOrg::find($id)->status,
            'An editor must not be able to put a partner live.');
    }

    /** And an integrity admin recording a check writes their id against it. */
    public function test_recording_a_registry_check_stamps_who_did_it(): void
    {
        $this->asAdmin();
        $id = $this->seed();

        $req = (new ServerRequestFactory())->createServerRequest('POST', '/x')
            ->withParsedBody(['which' => 'cac', 'verdict' => 'confirmed']);
        $this->ctrl()->check($req, new Response(), ['id' => $id]);

        $org = PartnerOrg::find($id);
        $this->assertSame('confirmed', $org->cac_check);
        $this->assertSame(1, (int) $org->checked_by);
        $this->assertNotNull($org->checked_at);
    }

    /**
     * The gift shop is switched on, featured and taken off from the appeal's row, and the
     * page draws each state. Installing twice never resets a catalogue somebody corrected.
     */
    public function test_an_appeal_gets_a_gift_shop_and_is_featured_from_the_console(): void
    {
        $this->asAdmin();
        $orgId = $this->seed(['status' => PartnerOrg::STATUS_APPROVED]);
        $slug  = (string) DB::table('gates_partner_orgs')->where('id', $orgId)->value('slug');
        $cid   = (int) DB::table('gates_org_campaigns')->insertGetId([
            'org_id' => $orgId, 'slug' => 'christmas', 'title' => 'Christmas', 'target_naira' => 1000000,
            'shortfall_policy' => 'same_purpose', 'status' => 'live', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $post = function (string $do) use ($cid) {
            $req = (new ServerRequestFactory())->createServerRequest('POST', '/admin/partner-orgs/appeal/' . $cid . '/shop')
                ->withParsedBody(['do' => $do]);
            return $this->ctrl()->giftShop($req, new Response(), ['id' => $cid]);
        };
        $show = fn () => (string) $this->ctrl()->show((new ServerRequestFactory())->createServerRequest('GET', '/admin/partner-orgs/' . $orgId), new Response(), ['id' => $orgId])->getBody();

        $this->assertStringContainsString('Add gift shop', $show());
        $post('install');
        $this->assertNotNull(\AfricaGates\Services\GiftShop::of(\AfricaGates\Services\OrgCampaign::find($cid)));

        // A corrected price survives a second install.
        $doc = json_decode((string) DB::table('gates_org_campaigns')->where('id', $cid)->value('gift_shop_json'), true);
        $doc['handling_pct'] = 12;
        DB::table('gates_org_campaigns')->where('id', $cid)->update(['gift_shop_json' => json_encode($doc)]);
        $post('install');
        $this->assertStringContainsString('already has a gift shop', (string) ($_SESSION['flash_error'] ?? ''));
        $this->assertSame(12, \AfricaGates\Services\GiftShop::of(\AfricaGates\Services\OrgCampaign::find($cid))['handling_pct']);

        $post('feature');
        $this->assertSame('/giving/' . $slug . '/christmas', \AfricaGates\Services\GiftShop::featuredUrl());
        $this->assertStringContainsString('Gift shop · featured', $show());

        $post('remove');
        $this->assertNull(\AfricaGates\Services\GiftShop::featuredUrl(), 'a shop taken off is no longer where the flyer lands');

        $this->asAdmin('editor');
        $post('install');
        $this->assertNull(DB::table('gates_org_campaigns')->where('id', $cid)->value('gift_shop_json'), 'only an admin decides what an appeal sells');
    }

    /**
     * The editor draws the shop's prices and a suggestion beside them; a ticked suggestion
     * is taken at the figure the SERVER proposed, never one posted beside the tick; and an
     * untaken suggestion changes nothing.
     */
    public function test_a_ticked_price_suggestion_is_taken_at_the_servers_figure(): void
    {
        $this->asAdmin();
        $orgId = $this->seed(['status' => PartnerOrg::STATUS_APPROVED]);
        $shop  = \AfricaGates\Services\GiftShop::normalise(\AfricaGates\Services\GiftShop::loveExchangeChristmas())['shop'];
        $cid   = (int) DB::table('gates_org_campaigns')->insertGetId([
            'org_id' => $orgId, 'slug' => 'christmas', 'title' => 'Christmas', 'target_naira' => 1000000,
            'shortfall_policy' => 'same_purpose', 'status' => 'live', 'created_at' => date('Y-m-d H:i:s'),
            'gift_shop_json' => json_encode($shop),
        ]);
        $_SESSION['gift_shop_suggest_' . $cid] = \AfricaGates\Services\GiftShop::suggestions($shop, ['prices' => [
            ['key' => 'rice', 'price' => 1600, 'source' => 'Rice 50kg 80,000'],
            ['key' => 'beans', 'price' => 2400],
        ]]);

        $html = (string) $this->ctrl()->giftShopEdit((new ServerRequestFactory())->createServerRequest('GET', '/'), new Response(), ['id' => $cid])->getBody();
        $this->assertStringContainsString('name="price[rice]" value="1500"', $html);
        $this->assertStringContainsString('name="take[rice]"', $html);
        $this->assertStringContainsString('Rice 50kg 80,000', $html);

        $prices = [];
        foreach ($shop['items'] as $k => $it) $prices[$k] = (string) $it['price'];
        $prices['rice'] = '1';                       // a figure posted beside the tick
        $req = (new ServerRequestFactory())->createServerRequest('POST', '/')->withParsedBody([
            'do' => 'save', 'price' => $prices, 'take' => ['rice' => '1'],
            'handling_pct' => '10', 'places' => "Alimosho\nIlorin South", 'on' => '1',
        ]);
        $this->ctrl()->giftShop($req, new Response(), ['id' => $cid]);

        $saved = \AfricaGates\Services\GiftShop::of(\AfricaGates\Services\OrgCampaign::find($cid));
        $this->assertSame(1600, $saved['items']['rice']['price'], 'the server took its own suggestion');
        $this->assertSame(2000, $saved['items']['beans']['price'], 'an untaken suggestion changes nothing');
        $this->assertArrayNotHasKey('gift_shop_suggest_' . $cid, $_SESSION, 'a used set of suggestions is spent');

        $this->asAdmin('editor');
        $prices['rice'] = '9000';
        $this->ctrl()->giftShop((new ServerRequestFactory())->createServerRequest('POST', '/')->withParsedBody([
            'do' => 'save', 'price' => $prices, 'handling_pct' => '10', 'places' => 'Alimosho', 'on' => '1']), new Response(), ['id' => $cid]);
        $this->assertSame(1600, \AfricaGates\Services\GiftShop::of(\AfricaGates\Services\OrgCampaign::find($cid))['items']['rice']['price'], 'only an admin changes a price');
    }
}
