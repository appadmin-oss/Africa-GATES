<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\ExchangeLaunch;
use AfricaGates\Services\OtpService;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * Love Exchange's "I exchange" door: the opening is a SETTING an operator types in the display
 * zone, the countdown says it the way a person would, the waiting list holds only addresses
 * somebody proved (a confirmation link, or a signed-in member's verified account), and the one
 * launch mail goes once per person however many maintenance ticks run.
 */
final class ExchangeLaunchTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Opening typed as an operator types it: Lagos time, from a datetime-local field. */
    private function opens(string $typed): void
    {
        [$ok] = ExchangeLaunch::setOpensAt($typed, 1);
        $this->assertTrue($ok, $typed);
    }

    private function phraseAt(string $nowUtc): ?string
    {
        return ExchangeLaunch::countdown(Carbon::parse($nowUtc, 'UTC'))['phrase'];
    }

    /** @return OtpService&object{sent: list<array<string,string>>} */
    private function mailer(): OtpService
    {
        return new class(['username' => 'u', 'password' => 'p']) extends OtpService {
            /** @var list<array<string,string>> */
            public array $sent = [];
            public function sendBranded(string $to, string $subject, string $htmlBody, string $plainBody = '',
                                        string $category = '', string $hero = '', string $unsubscribeUrl = '',
                                        array $attachments = [], string $preheader = '', int $heroHeight = 0, string $why = ''): array
            {
                $this->sent[] = compact('to', 'subject', 'plainBody', 'unsubscribeUrl');
                return ['success' => true];
            }
        };
    }

    public function test_with_no_setting_the_door_says_the_date_is_not_announced(): void
    {
        $c = ExchangeLaunch::countdown();
        $this->assertSame('unscheduled', $c['state']);
        $this->assertNull($c['phrase']);
        $this->assertNull(ExchangeLaunch::ics('https://example.org'));
    }

    public function test_the_opening_is_stored_in_utc_and_shown_back_in_lagos_time(): void
    {
        $this->opens('2026-12-01T00:00');
        $this->assertSame('2026-11-30 23:00:00', DB::table('gates_settings')->where('key_name', ExchangeLaunch::SETTING)->value('value'));
        $c = ExchangeLaunch::countdown(Carbon::parse('2026-11-01 09:00', 'UTC'));
        $this->assertSame('Tuesday 1 December 2026 WAT', $c['opens_words'], 'midnight is a date, not "00:00"');
        $this->assertSame('2026-11-30T23:00:00Z', $c['opens_iso']);

        [$ok] = ExchangeLaunch::setOpensAt('', 1);
        $this->assertTrue($ok);
        $this->assertSame('unscheduled', ExchangeLaunch::countdown()['state'], 'an empty field takes the date down');
        [$ok] = ExchangeLaunch::setOpensAt('next tuesday-ish', 1);
        $this->assertFalse($ok);
    }

    public function test_the_countdown_reads_the_way_a_person_would_say_it(): void
    {
        $this->opens('2026-12-01T00:00');                    // = 2026-11-30 23:00 UTC
        $this->assertSame('in 30 days', $this->phraseAt('2026-10-31 23:00'));
        // Midnight names the day it OPENS: "Monday at midnight" is read as Sunday night as often as not.
        $this->assertSame('on Tuesday', $this->phraseAt('2026-11-27 12:00'));
        $this->assertSame('on Tuesday', $this->phraseAt('2026-11-29 10:00'), 'never "tomorrow at midnight"');
        $this->assertSame('tonight at midnight', $this->phraseAt('2026-11-30 19:00'));
        $this->assertSame('in 42 minutes', $this->phraseAt('2026-11-30 22:18'));
        $this->assertSame('in 1 minute', $this->phraseAt('2026-11-30 22:59:30'));

        $c = ExchangeLaunch::countdown(Carbon::parse('2026-11-27 12:00', 'UTC'));
        $this->assertSame([3, 11, 0], [$c['days'], $c['hours'], $c['minutes']]);
        $this->assertSame('open', ExchangeLaunch::countdown(Carbon::parse('2026-11-30 23:00', 'UTC'))['state']);

        $this->opens('2026-12-01T09:30');                    // = 08:30 UTC
        $this->assertSame('tomorrow at 09:30', $this->phraseAt('2026-11-30 10:00'));
        $this->assertSame('today at 09:30', $this->phraseAt('2026-12-01 05:00'));
        // "Tomorrow" is the READER'S tomorrow: 23:30 UTC on the 30th is already the 1st in Lagos.
        $this->assertSame('today at 09:30', $this->phraseAt('2026-11-30 23:30'));
    }

    public function test_a_stranger_cannot_put_an_address_on_the_list(): void
    {
        $m = $this->mailer();
        $r = ExchangeLaunch::want('Ada@Example.org', null, 'https://example.org', [$m, 'sendBranded']);
        $this->assertTrue($r['ok']);
        $this->assertSame(0, ExchangeLaunch::waiting(), 'not on the list until the link is pressed');
        $this->assertCount(1, $m->sent);
        $this->assertMatchesRegularExpression('#/love-exchange/exchange/([a-f0-9]{32})/confirm#', $m->sent[0]['plainBody']);
        preg_match('#/exchange/([a-f0-9]{32})/confirm#', $m->sent[0]['plainBody'], $t);

        // Asking again inside a day sends nothing more, and the answer is the same sentence.
        $again = ExchangeLaunch::want('ada@example.org', null, 'https://example.org', [$m, 'sendBranded']);
        $this->assertSame($r['message'], $again['message']);
        $this->assertCount(1, $m->sent);
        $this->assertSame(1, DB::table('gates_lx_waitlist')->count());

        ExchangeLaunch::confirm($t[1]);
        $this->assertSame(1, ExchangeLaunch::waiting());
        $this->assertSame($r['message'], ExchangeLaunch::want('ada@example.org', null, 'https://example.org', [$m, 'sendBranded'])['message'],
            'a confirmed address gets the same answer, so the form is not a lookup');

        ExchangeLaunch::stop($t[1]);
        $this->assertSame(0, ExchangeLaunch::waiting());
        $this->assertFalse(ExchangeLaunch::want('not an email', null, 'https://example.org', null)['ok']);
    }

    public function test_a_verified_member_is_on_the_list_at_once_and_no_mail_is_sent(): void
    {
        $r = ExchangeLaunch::wantVerified('Member@Example.org', null);
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('member@example.org', $r['message']);
        $this->assertSame(1, ExchangeLaunch::waiting());
        ExchangeLaunch::wantVerified('member@example.org', null);
        $this->assertSame(1, DB::table('gates_lx_waitlist')->count());

        // A member who stopped and presses again is back on.
        ExchangeLaunch::stop((string) ExchangeLaunch::forEmail('member@example.org')->token);
        $this->assertSame(0, ExchangeLaunch::waiting());
        ExchangeLaunch::wantVerified('member@example.org', null);
        $this->assertSame(1, ExchangeLaunch::waiting());
    }

    public function test_the_launch_mail_goes_once_to_the_confirmed_and_only_after_the_opening(): void
    {
        $this->opens('2026-12-01T00:00');
        ExchangeLaunch::wantVerified('one@example.org', null);
        ExchangeLaunch::wantVerified('two@example.org', null);
        ExchangeLaunch::want('unconfirmed@example.org', null, 'https://example.org', null);
        ExchangeLaunch::wantVerified('stopped@example.org', null);
        ExchangeLaunch::stop((string) ExchangeLaunch::forEmail('stopped@example.org')->token);

        $m = $this->mailer();
        Carbon::setTestNow(Carbon::parse('2026-11-30 22:59', 'UTC'));
        $this->assertSame(0, ExchangeLaunch::sweep($m, 'https://example.org'), 'nothing before the opening');

        Carbon::setTestNow(Carbon::parse('2026-11-30 23:05', 'UTC'));
        $this->assertSame(2, ExchangeLaunch::sweep($m, 'https://example.org'));
        $this->assertSame(['one@example.org', 'two@example.org'], array_column($m->sent, 'to'));
        foreach ($m->sent as $mail) {
            $this->assertStringContainsString('/love-exchange/exchange/', $mail['plainBody']);
            $this->assertMatchesRegularExpression('#/exchange/[a-f0-9]{32}/stop#', $mail['plainBody'], 'every launch mail carries its stop link');
            $this->assertNotSame('', $mail['unsubscribeUrl']);
        }
        $this->assertSame(0, ExchangeLaunch::sweep($m, 'https://example.org'), 'a second tick sends nobody anything');
        $this->assertCount(2, $m->sent);
    }

    public function test_no_launch_date_is_typed_into_the_code(): void
    {
        $root = dirname(__DIR__, 2);
        $files = ['src/Services/ExchangeLaunch.php', 'src/Controllers/LoveExchangeController.php',
                  'src/Admin/Controllers/LoveExchangeController.php', 'templates/pages/love-exchange.twig',
                  'templates/pages/love-exchange/exchange.twig', 'templates/pages/love-exchange/exchange-answer.twig',
                  'templates/admin/love-exchange.twig', 'database/migrations/2027_06_10_love_exchange.php'];
        foreach ($files as $f) {
            $body = (string) file_get_contents($root . '/' . $f);
            $this->assertDoesNotMatchRegularExpression('/\b20\d\d-\d\d-\d\d\b|\b\d{1,2}\s+(Dec|December)\b|\bDec(ember)?\s+\d{1,2}\b/i', $body,
                "$f types a date; the opening is the setting " . ExchangeLaunch::SETTING);
        }
    }
}
