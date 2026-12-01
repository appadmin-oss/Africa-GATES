<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\LoveExchange\Events;
use AfricaGates\LoveExchange\Roles;
use AfricaGates\LoveExchange\Tables;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * Roles are given to an address, scoped to a station, a region or the whole programme, and a
 * wider scope covers everything under it. A revoked role is kept, because the event log names
 * people by the role they held at the time.
 */
final class LexRolesTest extends TestCase
{
    private function station(string $slug): int
    {
        return (int) DB::table(Tables::STATIONS)->where('slug', $slug)->value('id');
    }

    private function region(): int
    {
        return (int) DB::table(Tables::REGIONS)->where('slug', 'alimosho')->value('id');
    }

    private function programme(): int
    {
        return (int) DB::table(Tables::PROGRAMMES)->where('slug', 'love-exchange')->value('id');
    }

    public function test_a_station_role_covers_that_station_only(): void
    {
        [$ok] = Roles::grant('Verifier@Example.org', Roles::VERIFIER, 'station', $this->station('ayobo'), 'gates:admin:1');
        $this->assertTrue($ok);
        $this->assertTrue(Roles::can('verifier@example.org', Roles::VERIFIER, $this->station('ayobo')), 'the address is matched however it is cased');
        $this->assertFalse(Roles::can('verifier@example.org', Roles::VERIFIER, $this->station('egbeda')));
        $this->assertFalse(Roles::can('verifier@example.org', Roles::MANAGER, $this->station('ayobo')), 'one role is not another');
        $this->assertSame([$this->station('ayobo')], Roles::stationsFor('verifier@example.org'));
    }

    public function test_a_region_role_covers_every_station_in_it_and_a_programme_role_covers_them_all(): void
    {
        Roles::grant('finance@example.org', Roles::FINANCE, 'region', $this->region(), 'gates:admin:1');
        Roles::grant('director@example.org', Roles::DIRECTOR, 'programme', $this->programme(), 'gates:admin:1');
        $all = DB::table(Tables::STATIONS)->orderBy('id')->pluck('id')->map(static fn ($i) => (int) $i)->all();
        $this->assertNotEmpty($all);
        $this->assertSame($all, Roles::stationsFor('finance@example.org'));
        $this->assertSame($all, Roles::stationsFor('director@example.org'));
        foreach ($all as $s) $this->assertTrue(Roles::can('director@example.org', Roles::DIRECTOR, $s));
    }

    public function test_a_role_is_given_only_at_a_scope_it_may_have(): void
    {
        [$ok, $msg] = Roles::grant('a@example.org', Roles::MANAGER, 'programme', $this->programme(), 'gates:admin:1');
        $this->assertFalse($ok);
        $this->assertStringContainsString('a station', $msg);
        [$ok] = Roles::grant('a@example.org', Roles::VERIFIER, 'station', 999999, 'gates:admin:1');
        $this->assertFalse($ok, 'a scope that does not exist');
        [$ok] = Roles::grant('not-an-address', Roles::VERIFIER, 'station', $this->station('ayobo'), 'gates:admin:1');
        $this->assertFalse($ok);
        $this->assertSame(0, DB::table(Tables::ROLES)->count());
    }

    public function test_revoking_needs_a_reason_and_keeps_the_row(): void
    {
        Roles::grant('v@example.org', Roles::VERIFIER, 'station', $this->station('ayobo'), 'gates:admin:1');
        $id = (int) DB::table(Tables::ROLES)->value('id');
        [$ok] = Roles::revoke($id, 'gates:admin:1', '');
        $this->assertFalse($ok);
        [$ok] = Roles::revoke($id, 'gates:admin:1', 'Moved to another state.');
        $this->assertTrue($ok);
        $this->assertFalse(Roles::can('v@example.org', Roles::VERIFIER, $this->station('ayobo')));
        $row = DB::table(Tables::ROLES)->where('id', $id)->first();
        $this->assertNotNull($row, 'a revoked role is kept');
        $this->assertNotNull($row->revoked_at);
        $this->assertSame('gates:admin:1', $row->revoked_by);
        $this->assertSame(['role.granted', 'role.revoked'], array_map(static fn ($e) => $e->action, Events::of('role', (string) $id)));
        [$ok] = Roles::revoke($id, 'gates:admin:1', 'Again.');
        $this->assertFalse($ok, 'a role is revoked once');
    }
}
