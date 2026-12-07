<?php

declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Announcements\PersonalMoments;
use AfricaGates\Support\Greeting;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Support\Greeting: "Good morning, Bisi" some days, "How far, Bisi?" others (owner, 7 Dec 2026).
 */
final class GreetingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Greeting::reset();
    }

    /** @return list<string> every line one person is greeted with across sixty days */
    private function month(bool $casual, string $name = 'Bisi'): array
    {
        $out = [];
        for ($d = 0; $d < 60; $d++) {
            $out[] = Greeting::line($name, 9, 'u7', date('Y-m-d', strtotime("2026-12-01 +$d day")), $casual);
        }
        return $out;
    }

    public function test_casual_days_speak_pidgin_and_the_rest_say_the_time_of_day(): void
    {
        $lines = $this->month(true);
        $this->assertContains('Good morning, Bisi', $lines);
        $casual = array_values(array_filter($lines, static fn ($l) => !str_starts_with($l, 'Good ')));
        $this->assertNotEmpty($casual, 'sixty days and never a casual greeting');
        foreach ($casual as $l) {
            $this->assertContains($l, array_map(static fn ($c) => sprintf($c[0], 'Bisi'), Greeting::CASUAL));
        }
        // Over sixty days every line gets a turn, Pidgin and "What's good?" alike.
        $this->assertContains('How far, Bisi?', $lines);
        $this->assertContains("What's good, Bisi?", $lines);
    }

    public function test_the_same_person_hears_the_same_line_all_day(): void
    {
        $a = Greeting::line('Bisi', 8, 'u7', '2026-12-09', true);
        $b = Greeting::line('Bisi', 8, 'u7', '2026-12-09', true);
        $this->assertSame($a, $b);
    }

    public function test_off_means_the_time_of_day_and_a_line_never_doubles_its_name(): void
    {
        $this->assertSame(['Good morning, Bisi'], array_values(array_unique($this->month(false))));
        $this->assertSame('Good evening', Greeting::line('', 19, 'u7', '2026-12-09', false));
        foreach ($this->month(true) as $l) $this->assertSame(1, substr_count($l, 'Bisi'), $l);
        foreach ($this->month(true, '') as $l) {
            $this->assertStringNotContainsString(',', str_replace(['Good morning', 'Good afternoon', 'Good evening'], '', $l), $l);
        }
    }

    public function test_the_setting_is_on_until_an_operator_writes_a_nought(): void
    {
        $this->assertTrue(Greeting::enabled(), 'a missing row must mean on — the owner asked for it');
        Greeting::reset();
        DB::table('gates_settings')->insert(['key_name' => Greeting::SETTING, 'value' => '0']);
        $this->assertFalse(Greeting::enabled());
    }

    public function test_the_welcome_card_uses_it(): void
    {
        DB::table('gates_settings')->insert(['key_name' => Greeting::SETTING, 'value' => '0']);
        $uid = (int) DB::table('gates_users')->insertGetId([
            'email' => 'bisi@example.com', 'name' => 'Bisi Ade', 'status' => 'active',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $card = PersonalMoments::welcome($uid, Carbon::parse('2026-12-09 07:30:00', 'Africa/Lagos'));
        $this->assertSame('Good morning, Bisi', $card['title'] ?? null);

        Greeting::reset();
        DB::table('gates_settings')->where('key_name', Greeting::SETTING)->update(['value' => '1']);
        $seen = [];
        for ($d = 0; $d < 30; $d++) {
            $seen[] = PersonalMoments::welcome($uid, Carbon::parse('2026-12-01 07:30:00', 'Africa/Lagos')->addDays($d))['title'] ?? '';
        }
        $this->assertNotEmpty(array_filter($seen, static fn ($t) => !str_starts_with($t, 'Good ')), 'the card never spoke casually');
    }
}
