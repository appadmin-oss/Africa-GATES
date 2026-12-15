<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Social\Handles;
use AfricaGates\Services\UserAccountService;
use AfricaGates\Support\ReservedNames;
use Tests\TestCase;

/**
 * Nobody may register, rename themselves or take a handle as the platform (owner: "block
 * some names like Africa GATES, afg, Afrovanguard"). Sampled across the evasions people try
 * first, AND across real names that merely share letters — a list that refuses a real
 * person's surname fails in the direction nobody reports.
 */
final class ReservedNamesTest extends TestCase
{
    public function test_the_platform_names_are_refused_however_they_are_spelt(): void
    {
        foreach (['Africa GATES', 'africa-gates', 'AfricaGates Support', 'Afr1ca Gat3s', 'A.F.G', 'AFG Team',
                  'Afrovanguard', '@frovanguard', 'The Afrovanguard Initiative', 'Ąfrovanguard', 'Admin', 'Moderator',
                  'Official Support', 'Gates Awards'] as $n) {
            $this->assertTrue(ReservedNames::isReserved($n), "\"$n\" should be reserved");
        }
    }

    public function test_real_names_that_share_letters_are_not(): void
    {
        foreach (['Maria Gates', 'Bill Gates', 'Adminah Musa', 'Afolabi Gbenga', 'Chidi Okafor', 'Ngozi Afam',
                  'Staff Sergeant Bello', 'Helpmate Obi', 'Africanus Eze'] as $n) {
            $this->assertFalse(ReservedNames::isReserved($n), "\"$n\" is somebody's real name");
        }
    }

    public function test_registration_and_handles_refuse_it(): void
    {
        $r = (new UserAccountService())->register('Africa Gates', 'x-' . bin2hex(random_bytes(3)) . '@example.org', '08031234567', 'password123');
        $this->assertFalse($r['ok']);
        $this->assertSame(ReservedNames::MESSAGE, $r['error']);
        $this->assertSame('nominee', Handles::base('Afrovanguard'));
    }
}
