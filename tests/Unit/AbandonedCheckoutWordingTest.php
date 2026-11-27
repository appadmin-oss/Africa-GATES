<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Controllers\PaymentController;
use AfricaGates\Services\PaymentService;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * LEAVING THE CHECKOUT IS NOT A PAYMENT FAILING.
 *
 * Owner, 13 and 27 Nov 2026: "the site sees abandonment as payment not working" — and, after
 * the status page and console were corrected, "this still happens". It did: every return
 * page asked confirmByReference(), which answered 'failed' whenever the gateway had no
 * payment, so somebody who looked at the price and came back was told "That payment did not
 * complete". Paystack answers `abandoned` (verify() maps it to `pending`) for exactly them.
 *
 * Only the gateway's explicit `failed` is a failure. Everything else is 'unpaid', stays
 * pending so a late payment can still confirm, and is worded as "you did not finish paying".
 */
final class AbandonedCheckoutWordingTest extends TestCase
{
    private function controller(string $status): PaymentController
    {
        $svc = new class ($status) extends PaymentService {
            public function __construct(private string $st) { parent::__construct(); }
            public function isEnabled(string $p): bool { return true; }
            public function isKnownProvider(string $p): bool { return true; }
            public function verify(string $provider, string $reference): array
            {
                return ['ok' => true, 'status' => $this->st, 'amount' => 0, 'currency' => 'NGN', 'meta' => [], 'message' => ''];
            }
        };
        return new PaymentController($svc, new \Slim\Views\Twig(new \Twig\Loader\ArrayLoader([])), null);
    }

    private function row(string $ref): object
    {
        DB::table('gates_donations')->insert([
            'donor_name' => 'Ada', 'donor_email' => 'ada@example.test', 'amount_naira' => 2000,
            'tier' => 'donation', 'payment_ref' => $ref, 'status' => 'pending',
            'created_at' => Carbon::now()->subMinutes(20)->toDateTimeString(),
        ]);
        return DB::table('gates_donations')->where('payment_ref', $ref)->first();
    }

    public function test_a_checkout_the_gateway_has_no_payment_for_is_unpaid_not_failed_and_stays_pending(): void
    {
        $out = $this->controller('pending')->confirmByReference('paystack', 'AFG-LEFT', $this->row('AFG-LEFT'), 'callback');
        $this->assertSame('unpaid', $out);
        $this->assertSame('pending', DB::table('gates_donations')->where('payment_ref', 'AFG-LEFT')->value('status'),
            'a late payment must still be able to confirm it');
    }

    public function test_the_gateway_saying_no_is_still_a_failure(): void
    {
        $out = $this->controller('failed')->confirmByReference('paystack', 'AFG-DECL', $this->row('AFG-DECL'), 'callback');
        $this->assertSame('failed', $out);
        $this->assertSame('failed', DB::table('gates_donations')->where('payment_ref', 'AFG-DECL')->value('status'));
    }

    public function test_every_return_page_words_unpaid_as_not_finished_never_as_failing(): void
    {
        $maps = [
            (new \ReflectionClassConstant(\AfricaGates\Controllers\VoteController::class, 'PAID_REASONS'))->getValue(),
            (new \ReflectionClassConstant(\AfricaGates\Controllers\DonationController::class, 'GIVE_REASONS'))->getValue(),
        ];
        $shop = (new \ReflectionClass(\AfricaGates\Controllers\ShopController::class))->getConstants();
        foreach ($shop as $v) if (is_array($v) && isset($v['unpaid'])) $maps[] = array_map(fn($x) => is_array($x) ? $x[1] : $x, $v);
        $this->assertCount(3, $maps, 'votes, donations and the shop each need an "unpaid" message');
        foreach ($maps as $m) {
            $this->assertArrayHasKey('unpaid', $m);
            $this->assertStringContainsString('did not finish paying', $m['unpaid']);
            $this->assertDoesNotMatchRegularExpression('/fail|did not complete|did not go through/i', $m['unpaid']);
        }
    }

    public function test_every_callback_sends_unpaid_to_its_own_message_not_failed(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../src/Controllers/PaidVoteController.php')
            . file_get_contents(__DIR__ . '/../../src/Controllers/DonationController.php')
            . file_get_contents(__DIR__ . '/../../src/Controllers/ShopCheckoutController.php')
            . file_get_contents(__DIR__ . '/../../src/Controllers/PaymentController.php');
        $this->assertDoesNotMatchRegularExpression("/paid=failed'|refused\\('failed'\\)|checkout=failed'|pay=failed'/", $src,
            'a callback that hard-codes the failed message tells a walk-away their payment failed');
    }
}
