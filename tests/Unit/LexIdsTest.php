<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Ids;
use AfricaGates\LoveExchange\Receivers;
use AfricaGates\LoveExchange\Tables;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * The framework's identifiers: what receipts, forms and the public see, so their shape is a
 * promise. Claimed from lx_sequences, so they never repeat and never go backwards.
 */
final class LexIdsTest extends TestCase
{
    public function test_each_kind_has_its_shape_and_counts_up(): void
    {
        $this->assertSame('LEX-ND-2026-00001', Ids::next(Ids::NEED, 2026));
        $this->assertSame('LEX-ND-2026-00002', Ids::next(Ids::NEED, 2026));
        $this->assertSame('LEX-DON-2026-00001', Ids::next(Ids::DONATION, 2026));
        $this->assertSame('LEX-RCV-00001', Ids::next(Ids::RECEIVER));
        $this->assertSame('LEX-RCV-00002', Ids::next(Ids::RECEIVER), 'a receiver number is not yearly');
        $this->assertSame('LEX-ST-AYB', Ids::station('ayb'));
    }

    public function test_yearly_kinds_restart_each_year(): void
    {
        Ids::next(Ids::NEED, 2026);
        Ids::next(Ids::NEED, 2026);
        $this->assertSame('LEX-ND-2027-00001', Ids::next(Ids::NEED, 2027));
        $this->assertSame('LEX-ND-2026-00003', Ids::next(Ids::NEED, 2026), 'the old year keeps its own count');
    }

    public function test_public_refs_are_numbered_per_station_per_year(): void
    {
        $this->assertSame('LEX-2026-AYB-001', Ids::publicRef('AYB', 2026));
        $this->assertSame('LEX-2026-AYB-002', Ids::publicRef('ayb', 2026));
        $this->assertSame('LEX-2026-EGB-001', Ids::publicRef('EGB', 2026), 'another station starts its own count');
        $this->assertSame('LEX-2027-AYB-001', Ids::publicRef('AYB', 2027));
    }

    public function test_bad_input_is_refused_not_guessed(): void
    {
        foreach ([fn () => Ids::next('XYZ'), fn () => Ids::publicRef('A1'), fn () => Ids::station('TOOLONG')] as $call) {
            try {
                $call();
                $this->fail('expected a refusal');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_id_fits_the_column_that_holds_it(): void
    {
        // MySQL refuses or truncates past the width; SQLite never says. The widest real id
        // against the narrowest column it goes into (refs widened to 32 by 2027_06_16).
        foreach ([Ids::next(Ids::INCIDENT, 2026), Ids::publicRef('IDMXX', 2026), Ids::next(Ids::RECEIVER)] as $id) {
            $this->assertLessThanOrEqual(32, strlen($id), $id);
        }
    }

    public function test_one_phone_is_one_receiver_however_it_is_typed(): void
    {
        $a = Receivers::phoneKey('0803 123 4567');
        $this->assertSame($a, Receivers::phoneKey('+234 803 123 4567'));
        $this->assertSame($a, Receivers::phoneKey('2348031234567'));
        $this->assertNotSame($a, Receivers::phoneKey('0803 123 4568'));

        $station = (int) DB::table(Tables::STATIONS)->value('id');
        $first = Receivers::findOrCreate($station, 'Ada Obi', '0803 123 4567', '', 'self', null);
        $again = Receivers::findOrCreate($station, 'Mrs Obi', '+2348031234567', 'ada@example.org', 'self', null);
        $this->assertSame($first, $again);
        $r = DB::table(Tables::RECEIVERS)->where('id', $first)->first();
        $this->assertSame('Ada Obi', $r->name, 'the name the station knows is kept');
        $this->assertSame('ada@example.org', $r->email, 'an email is added where there was none');
        $this->assertMatchesRegularExpression('/^LEX-RCV-\d{5}$/', (string) $r->lex_id);
    }
}
