<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\LoveExchange;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * Love Exchange: each promise the page makes is a rule, held here.
 *
 *   Names stay private      the public list and page carry no name, phone, email or detail.
 *   Every need is checked   nothing is public before a coordinator checks it; a LARGER need
 *                           needs a second check by a different person.
 *   Safe hand-overs         a gift is accepted, then handed over AT THE STATION.
 *   Closed only by them     only the private link closes a need; nothing staff do does.
 */
final class LoveExchangeTest extends TestCase
{
    private function station(): int
    {
        return (int) DB::table('gates_lx_stations')->where('slug', 'ayobo')->value('id');
    }

    /** @return array{ok:true, ref:string, token:string} */
    private function asked(array $over = []): array
    {
        $r = LoveExchange::ask($over + [
            'station_id' => $this->station(), 'kind' => 'item', 'summary' => 'School uniform for a 9-year-old',
            'detail' => 'Size 9–10, the local primary school colours', 'name' => 'Adaeze Okafor',
            'phone' => '0803 123 4567', 'email' => '', 'agree' => '1',
        ]);
        $this->assertTrue($r['ok'], json_encode($r));
        return $r;
    }

    private function needId(string $ref): int
    {
        return (int) DB::table('gates_lx_needs')->where('ref', $ref)->value('id');
    }

    public function test_the_seven_pilot_stations_are_seeded_in_order(): void
    {
        $this->assertSame(['Ayobo', 'Ijaiye', 'Egbeda', 'Mosan', 'Idimu', 'Igando', 'Ikotun'],
            array_map(static fn ($s) => $s->name, LoveExchange::stations()));
    }

    public function test_asking_validates_every_field_and_says_how_to_fix_it(): void
    {
        $r = LoveExchange::ask(['station_id' => 0, 'kind' => 'gold', 'summary' => 'Hi', 'name' => '', 'phone' => '12', 'email' => 'nope']);
        $this->assertFalse($r['ok']);
        $this->assertSame(['station_id', 'kind', 'summary', 'name', 'phone', 'email', 'agree'], array_keys($r['errors']));
        $this->assertSame(0, DB::table('gates_lx_needs')->count(), 'a refused request must not be stored');
    }

    public function test_the_public_summary_may_not_carry_the_persons_own_name_or_number(): void
    {
        $r = LoveExchange::ask(['station_id' => $this->station(), 'kind' => 'item', 'summary' => 'Uniform for Adaeze please',
            'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1']);
        $this->assertArrayHasKey('summary', $r['errors']);
        $r = LoveExchange::ask(['station_id' => $this->station(), 'kind' => 'item', 'summary' => 'Uniform, call 08031234567',
            'name' => 'Adaeze Okafor', 'phone' => '0803 123 4567', 'agree' => '1']);
        $this->assertArrayHasKey('summary', $r['errors']);
    }

    public function test_only_the_hash_of_the_private_link_is_stored(): void
    {
        $r = $this->asked();
        $row = DB::table('gates_lx_needs')->where('ref', $r['ref'])->first();
        $this->assertSame(hash('sha256', $r['token']), $row->owner_token_hash);
        $this->assertStringNotContainsString($r['token'], json_encode($row));
        $this->assertSame($r['ref'], LoveExchange::mine($r['token'])?->ref);
        $this->assertNull(LoveExchange::mine(str_repeat('a', 48)));
        $this->assertNull(LoveExchange::mine('not-a-token'));
    }

    public function test_nothing_is_public_before_it_is_checked_and_nothing_public_names_anybody(): void
    {
        $r = $this->asked();
        $this->assertSame([], LoveExchange::openNeeds());
        $this->assertNull(LoveExchange::publicNeed($r['ref']));

        [$ok] = LoveExchange::check($this->needId($r['ref']), 7);
        $this->assertTrue($ok);
        $open = LoveExchange::openNeeds();
        $this->assertCount(1, $open);
        $public = json_encode([$open, LoveExchange::publicNeed($r['ref'])]);
        foreach (['Adaeze', 'Okafor', '0803', '1234567', 'primary school', 'owner_token'] as $private) {
            $this->assertStringNotContainsString($private, (string) $public, "the public sees \"$private\"");
        }
        $this->assertCount(1, LoveExchange::openNeeds('ayobo'));
        $this->assertCount(0, LoveExchange::openNeeds('ikotun'));
        $this->assertCount(0, LoveExchange::openNeeds(null, 'money'));
    }

    public function test_a_larger_need_takes_two_different_coordinators(): void
    {
        $r = $this->asked(['kind' => 'money', 'summary' => 'Help with a hospital bill']);
        $id = $this->needId($r['ref']);
        $this->assertTrue(LoveExchange::check($id, 7)[0]);
        $this->assertSame(LoveExchange::ST_FIRST, DB::table('gates_lx_needs')->where('id', $id)->value('status'));
        $this->assertNull(LoveExchange::publicNeed($r['ref']), 'one check is not enough for a larger need');

        [$ok, $msg] = LoveExchange::check($id, 7);
        $this->assertFalse($ok, 'the same coordinator pressing twice is not a second check');
        $this->assertStringContainsString('second coordinator', $msg);

        $this->assertTrue(LoveExchange::check($id, 9)[0]);
        $this->assertNotNull(LoveExchange::publicNeed($r['ref']));
        $row = DB::table('gates_lx_needs')->where('id', $id)->first();
        $this->assertSame([7, 9], [(int) $row->first_check_by, (int) $row->second_check_by]);
    }

    public function test_a_coordinator_can_mark_any_need_larger(): void
    {
        $r = $this->asked();
        LoveExchange::check($this->needId($r['ref']), 7, true);
        $this->assertSame(LoveExchange::ST_FIRST, DB::table('gates_lx_needs')->where('ref', $r['ref'])->value('status'));
    }

    public function test_the_whole_loop_and_only_the_person_who_asked_closes_it(): void
    {
        $r = $this->asked();
        $id = $this->needId($r['ref']);
        $this->assertSame([false, 'Nothing has been handed over yet — your station will call you first.'], LoveExchange::thank($r['token']));
        LoveExchange::check($id, 7);

        $o = LoveExchange::offer($r['ref'], ['name' => 'Tunde', 'phone' => '+234 802 000 1111', 'what' => 'Two uniforms, size 9–10', 'agree' => '1']);
        $this->assertTrue($o['ok']);
        $o2 = LoveExchange::offer($r['ref'], ['name' => 'Bisi', 'phone' => '0805 000 2222', 'what' => 'One uniform', 'agree' => '1']);
        $offerId = (int) DB::table('gates_lx_offers')->where('ref', $o['ref'])->value('id');
        $other = (int) DB::table('gates_lx_offers')->where('ref', $o2['ref'])->value('id');

        $this->assertTrue(LoveExchange::accept($offerId, 7)[0]);
        $this->assertFalse(LoveExchange::accept($other, 7)[0], 'a need takes one gift');
        $this->assertFalse(LoveExchange::offer($r['ref'], ['name' => 'Late', 'phone' => '0805 000 3333', 'what' => 'Anything', 'agree' => '1'])['ok'],
            'a matched need stops taking offers');
        $this->assertSame([], LoveExchange::openNeeds());

        $this->assertTrue(LoveExchange::handOver($id)[0]);
        $this->assertSame('handed_over', DB::table('gates_lx_offers')->where('id', $offerId)->value('status'));
        $this->assertSame(LoveExchange::ST_HANDED, DB::table('gates_lx_needs')->where('id', $id)->value('status'),
            'a hand-over does not close the need');

        $this->assertFalse(LoveExchange::thank(bin2hex(random_bytes(24)))[0], 'another link closes nothing');
        [$ok] = LoveExchange::thank($r['token'], 'Thank you, Tunde. She wore it on Monday.');
        $this->assertTrue($ok);
        $closed = LoveExchange::publicNeed($r['ref']);
        $this->assertSame('closed', $closed?->status);
        $this->assertSame('Thank you, Tunde. She wore it on Monday.', $closed?->thank_note);
        $this->assertFalse(LoveExchange::thank($r['token'])[0], 'closing twice changes nothing');
    }

    public function test_an_offer_that_falls_through_reopens_the_need(): void
    {
        $r = $this->asked();
        LoveExchange::check($this->needId($r['ref']), 7);
        $o = LoveExchange::offer($r['ref'], ['name' => 'Tunde', 'phone' => '0802 000 1111', 'what' => 'Two uniforms', 'agree' => '1']);
        $offerId = (int) DB::table('gates_lx_offers')->where('ref', $o['ref'])->value('id');
        LoveExchange::accept($offerId, 7);
        $this->assertTrue(LoveExchange::release($offerId, 7)[0]);
        $this->assertCount(1, LoveExchange::openNeeds());
        $this->assertSame('released', DB::table('gates_lx_offers')->where('id', $offerId)->value('status'));
    }

    public function test_offers_are_validated_and_promise_the_station_hand_over(): void
    {
        $r = $this->asked();
        LoveExchange::check($this->needId($r['ref']), 7);
        $bad = LoveExchange::offer($r['ref'], ['name' => '', 'phone' => 'x', 'email' => 'no', 'what' => '']);
        $this->assertSame(['name', 'phone', 'email', 'what', 'agree'], array_keys($bad['errors']));
        $this->assertStringContainsString('Love Station', $bad['errors']['agree']);
    }

    public function test_declining_needs_a_reason_the_person_reads_and_withdrawing_is_theirs(): void
    {
        $r = $this->asked();
        $id = $this->needId($r['ref']);
        $this->assertFalse(LoveExchange::decline($id, '')[0]);
        $this->assertTrue(LoveExchange::decline($id, 'We could not reach you on that number.')[0]);
        $this->assertSame('We could not reach you on that number.', LoveExchange::mine($r['token'])?->decline_reason);

        $r2 = $this->asked(['summary' => 'Help carrying shopping on Saturdays', 'kind' => 'time']);
        $this->assertTrue(LoveExchange::withdraw($r2['token'])[0]);
        $this->assertFalse(LoveExchange::check($this->needId($r2['ref']), 7)[0], 'a withdrawn need cannot be published');
    }
}
