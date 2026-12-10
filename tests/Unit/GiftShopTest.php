<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\GiftShop;
use Tests\TestCase;

/**
 * The gift shop's arithmetic (GiftShop). Every figure a donor sees, pays and is receipted for
 * comes out of quote(), so each way it can be wrong is a way somebody is charged the wrong
 * amount for a family's Christmas.
 */
final class GiftShopTest extends TestCase
{
    private function shop(array $over = []): array
    {
        $n = GiftShop::normalise($over + GiftShop::loveExchangeChristmas());
        $this->assertTrue($n['ok'], implode(' ', $n['errors']));
        return $n['shop'];
    }

    /**
     * The defaults ARE the coordinators' price list: every package adds up to the figure the
     * list prints. A package's price is never typed, so this is the test that the contents
     * were read correctly (1L of palm oil is two 500ml units, not one).
     */
    public function test_every_default_package_adds_up_to_the_price_list(): void
    {
        $list = ['little-smile' => 2500, 'christmas-smile' => 7000, 'christmas-joy' => 16000,
                 'family-of-love' => 29500, 'educate-a-child' => 22000,
                 'family-celebration' => 45000, 'empower-a-life' => 160000];
        $shop = $this->shop();
        $this->assertSame(array_keys($list), array_keys($shop['packages']));
        foreach ($list as $k => $naira) {
            $this->assertSame($naira, GiftShop::packageGoods($shop, $shop['packages'][$k]), $k);
        }
        $this->assertSame('1kg rice, 500ml palm oil', GiftShop::contentsLine($shop, $shop['packages']['little-smile']));
        $this->assertSame('2kg rice, 1kg spaghetti, 1 litre palm oil', GiftShop::contentsLine($shop, $shop['packages']['christmas-smile']));
    }

    /** Moving one item's price moves every package that holds it: there is no second figure. */
    public function test_a_package_price_follows_its_items(): void
    {
        $d = GiftShop::loveExchangeChristmas();
        foreach ($d['items'] as &$it) if ($it['key'] === 'rice') $it['price'] = 1800;
        unset($it);
        $shop = $this->shop(['items' => $d['items']]);
        $this->assertSame(2800, GiftShop::packageGoods($shop, $shop['packages']['little-smile']));
    }

    /**
     * The total is the shop's, whatever the form says. A posted `total`, a price on a line,
     * an unknown package and a cash chip the shop does not offer all change nothing.
     */
    public function test_the_quote_prices_the_basket_and_ignores_the_browser(): void
    {
        $shop = $this->shop();
        $q = GiftShop::quote($shop, [
            'p' => ['christmas-joy' => '2', 'not-a-package' => '9'],
            'i' => ['rice' => '5'],
            'c' => ['5000' => '1', '7' => '3'],
            'total' => '100', 'price' => ['rice' => 1],
            'place' => 'Alimosho',
        ]);
        $this->assertTrue($q['ok']);
        $goods = 16000 * 2 + 1500 * 5;
        $this->assertSame($goods, $q['goods']);
        $this->assertSame((int) ceil($goods * 0.10), $q['handling']);
        $this->assertSame(5000, $q['cash']);
        $this->assertSame($goods + $q['handling'] + 5000, $q['total']);
        $this->assertCount(3, $q['lines']);
    }

    /**
     * The shop's own controls post a size and a count. A size the item does not list falls
     * back to its first size rather than being read as units at another size's price.
     */
    public function test_a_size_times_a_count_is_priced_and_an_unlisted_size_is_not_trusted(): void
    {
        $shop = $this->shop();
        $q = GiftShop::quote($shop, ['z' => ['rice' => '5'], 'n' => ['rice' => '2'], 'cash_pick' => '1000', 'place' => 'Alimosho']);
        $this->assertSame(1500 * 10, $q['goods']);
        $this->assertSame('10kg', $q['lines'][0]['detail']);
        $this->assertSame(1000, $q['cash']);
        $q = GiftShop::quote($shop, ['z' => ['rice' => '7'], 'n' => ['rice' => '1'], 'place' => 'Alimosho']);
        $this->assertSame(1500, $q['goods'], 'an unlisted size is the first size, never 7 units');
        $q = GiftShop::quote($shop, ['cash_pick' => '777', 'place' => 'Alimosho']);
        $this->assertSame('empty', $q['error'], 'a chip the shop does not offer is not a gift');
    }

    /** Handling is charged on goods only: a cash gift is not bought or carried. */
    public function test_a_cash_gift_carries_no_delivery_share(): void
    {
        $q = GiftShop::quote($this->shop(), ['c' => ['1000' => '1'], 'cash_other' => '₦2,500', 'place' => 'Ilorin South']);
        $this->assertSame(0, $q['handling']);
        $this->assertSame(3500, $q['total']);
    }

    /** The place is a promise about where the gift goes, so only a place the shop names. */
    public function test_an_unknown_place_or_an_empty_basket_is_refused(): void
    {
        $shop = $this->shop();
        $this->assertSame('place', GiftShop::quote($shop, ['p' => ['little-smile' => 1], 'place' => 'Ikeja'])['error']);
        $this->assertSame('empty', GiftShop::quote($shop, ['place' => 'Alimosho'])['error']);
        $this->assertSame('empty', GiftShop::quote($shop, ['p' => ['little-smile' => '-3'], 'place' => 'Alimosho'])['error']);
    }

    /** Counts are capped, so a mistyped 5000 does not become a ₦80m checkout. */
    public function test_counts_are_capped(): void
    {
        $q = GiftShop::quote($this->shop(), ['p' => ['christmas-joy' => '50000'], 'place' => 'Alimosho']);
        $this->assertSame(0, $q['goods'], 'a count past four digits is not a count');
        $q = GiftShop::quote($this->shop(), ['p' => ['christmas-joy' => '999'], 'place' => 'Alimosho']);
        $this->assertSame(16000 * GiftShop::MAX_COUNT, $q['goods']);
    }

    /** The operator is told what is wrong, by row; a package naming a missing item is refused. */
    public function test_a_broken_catalogue_is_refused_with_reasons(): void
    {
        $d = GiftShop::loveExchangeChristmas();
        $d['packages'][] = ['name' => 'Mystery', 'contents' => [['caviar', 1]]];
        $d['items'][0]['price'] = 0;
        $d['handling_pct'] = 80;
        $n = GiftShop::normalise($d);
        $this->assertFalse($n['ok']);
        $all = implode("\n", $n['errors']);
        $this->assertStringContainsString('Item 1 (Rice)', $all);
        $this->assertStringContainsString('"caviar"', $all);
        $this->assertStringContainsString('30%', $all);
    }

    /** A shop is read back through normalise(): a switched-off or corrupt document is no shop. */
    public function test_a_switched_off_or_corrupt_shop_is_no_shop(): void
    {
        $on = (object) ['gift_shop_json' => json_encode(GiftShop::loveExchangeChristmas())];
        $this->assertNotNull(GiftShop::of($on));
        $off = (object) ['gift_shop_json' => json_encode(['on' => false] + GiftShop::loveExchangeChristmas())];
        $this->assertNull(GiftShop::of($off));
        $this->assertNull(GiftShop::of((object) ['gift_shop_json' => '{"items":']));
        $this->assertNull(GiftShop::of(null));
    }

    /** What is recorded is the basket as priced then, and it reads back. */
    public function test_the_record_reads_back(): void
    {
        $shop = $this->shop();
        $q = GiftShop::quote($shop, ['p' => ['little-smile' => 1], 'place' => 'Alimosho']);
        $back = GiftShop::recorded((object) ['gift_list_json' => GiftShop::record($shop, $q)]);
        $this->assertSame('Alimosho', $back['place']);
        $this->assertSame($q['total'], $back['total']);
        $this->assertNull(GiftShop::recorded((object) ['gift_list_json' => 'nope']));
    }

    /**
     * What is saved is the NORMALISED catalogue, keyed by item, and it must read back as
     * itself. It did not: the row labels did arithmetic on the array key, so the first shop
     * the console installed threw on every page view.
     */
    public function test_a_saved_catalogue_reads_back_as_itself(): void
    {
        $once  = $this->shop();
        $twice = GiftShop::normalise(json_decode((string) json_encode($once), true));
        $this->assertTrue($twice['ok'], implode(' ', $twice['errors']));
        $this->assertSame($once, $twice['shop']);
    }

    /**
     * The model's answer is cut to what the catalogue can hold. Each refusal is a way a
     * model's reply goes wrong in practice: an item that is not ours, a price for the bag
     * rather than the kilogram, a figure that is not a whole number, a repeat.
     */
    public function test_a_price_suggestion_is_only_what_the_catalogue_can_hold(): void
    {
        $shop = $this->shop();
        $out = GiftShop::suggestions($shop, ['prices' => [
            ['key' => 'rice', 'price' => 1600, 'source' => 'Rice 50kg bag 80,000'],
            ['key' => 'rice', 'price' => 9999],                    // a second answer for one item
            ['key' => 'caviar', 'price' => 50000],                 // not in the shop
            ['key' => 'garri', 'price' => 600],                    // unchanged
            ['key' => 'beans', 'price' => 'two thousand'],         // not a number
            ['key' => 'spaghetti', 'price' => 2100.5],             // not whole naira
            ['key' => 'semovita', 'price' => 0],                   // not a price
            ['key' => 'chicken', 'price' => 65000],                // a 10kg carton read as 1kg
        ]]);
        $by = array_column($out, null, 'key');
        $this->assertSame(['rice', 'chicken'], array_keys($by));
        $this->assertSame(1600, $by['rice']['price']);
        $this->assertSame(1500, $by['rice']['was']);
        $this->assertSame(7, $by['rice']['change']);
        $this->assertFalse($by['rice']['flag']);
        $this->assertTrue($by['chicken']['flag'], 'a tenfold jump is flagged for a second look');
    }

    /** No AI provider: the check says so, and nothing about the shop changes. */
    public function test_a_price_check_with_no_provider_changes_nothing_and_says_so(): void
    {
        $ai = new \AfricaGates\Services\AiService(null, null, null, null);
        $r  = GiftShop::priceCheck($ai, $this->shop(), 'Rice 50kg bag 80,000');
        $this->assertFalse($r['ok']);
        $this->assertSame([], $r['suggestions']);
        $this->assertStringContainsString('Prices are unchanged', $r['error']);
        $this->assertFalse(GiftShop::priceCheck($ai, $this->shop(), '  ')['ok']);
    }

    /** The editor cannot save a shop the checkout could not price. */
    public function test_an_edit_goes_back_through_the_same_rules(): void
    {
        $shop = $this->shop();
        $ok = GiftShop::edit($shop, ['price' => ['rice' => '1,600'], 'handling_pct' => '12', 'places' => "Alimosho\nIlorin South\n", 'on' => '1']);
        $this->assertTrue($ok['ok'], implode(' ', $ok['errors']));
        $this->assertSame(1600, $ok['shop']['items']['rice']['price']);
        $this->assertSame(12, $ok['shop']['handling_pct']);
        $this->assertSame(['Rice ₦1,500 → ₦1,600'], $ok['changed']);
        $this->assertSame(5 * 1600 + 6500 + 2 * 1000, GiftShop::packageGoods($ok['shop'], $ok['shop']['packages']['christmas-joy']), 'a package follows its rice');

        $this->assertFalse(GiftShop::edit($shop, ['price' => ['rice' => '0'], 'on' => '1'])['ok'], 'a zero price');
        $this->assertFalse(GiftShop::edit($shop, ['places' => "  \n", 'on' => '1'])['ok'], 'nowhere to deliver');
        $this->assertFalse(GiftShop::edit($shop, ['handling_pct' => '45', 'on' => '1'])['ok'], 'delivery above the ceiling');
        $this->assertFalse(GiftShop::edit($shop, [])['shop']['on'], 'an unticked box switches the shop off');
    }
}
