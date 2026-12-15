<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Middleware\FormGuardMiddleware as G;
use AfricaGates\Support\SpamSignals;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Every public form's spam guard (FormGuardMiddleware, SpamSignals). Each layer is asked
 * through the real app against a real form — the newsletter signup — and the assertion is
 * on what was STORED, not only on the status, because a guard that answers 303 and lets the
 * controller run anyway looks identical from the outside.
 */
final class FormGuardTest extends TestCase
{
    private const IP = '203.0.113.9';

    protected function setUp(): void
    {
        parent::setUp();
        G::useKey(str_repeat('k', 32));
        unset($_SESSION['flash_error'], $_SESSION['form_replay'], $_SESSION['user_id']);
        $_SESSION['csrf_token'] = 'tok-ok';
    }

    protected function tearDown(): void
    {
        G::useKey(null);
        parent::tearDown();
    }

    private function send(array $fields, string $ip = self::IP, string $path = '/newsletter'): \Psr\Http\Message\ResponseInterface
    {
        $r = (new ServerRequestFactory())->createServerRequest('POST', 'https://ag.test' . $path, ['REMOTE_ADDR' => $ip])
            ->withParsedBody($fields + ['_token' => 'tok-ok'])
            ->withHeader('Accept', 'text/html')->withHeader('Referer', 'https://ag.test' . $path);
        return \Tests\Support\TestApp::build()->handle($r);
    }

    private function joined(string $email): bool
    {
        return DB::table('gates_newsletter')->where('email', $email)->exists();
    }

    public function test_an_honest_signup_goes_through_untouched(): void
    {
        $res = $this->send(['email' => 'honest@example.org', G::STAMP => G::stamp(time() - 30)]);
        $this->assertSame('/newsletter?sent=1', $res->getHeaderLine('Location'));
        $this->assertTrue($this->joined('honest@example.org'));
    }

    public function test_every_public_form_is_given_the_decoy_and_a_signed_stamp(): void
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test/newsletter');
        $html = (string) \Tests\Support\TestApp::build()->handle($r)->getBody();
        $this->assertGreaterThan(0, substr_count($html, 'name="_token"'));
        $this->assertSame(substr_count($html, 'name="_token"'), substr_count($html, 'name="' . G::HONEYPOT . '"'), 'every form, not some');
        $this->assertMatchesRegularExpression('~<div class="ag-hp" hidden aria-hidden="true">~', $html, 'a person must never see the decoy');
        $this->assertMatchesRegularExpression('~name="' . G::STAMP . '" value="\d+\.[0-9a-f]{20}"~', $html);
    }

    public function test_a_filled_decoy_is_answered_as_success_and_nothing_happens(): void
    {
        $res = $this->send(['email' => 'bot@example.org', G::HONEYPOT => 'http://spam.example']);
        $this->assertSame(303, $res->getStatusCode());
        $this->assertFalse($this->joined('bot@example.org'));
        $this->assertArrayNotHasKey('flash_error', $_SESSION, 'a bot told it was caught learns which field to skip');
    }

    public function test_three_decoys_close_the_forms_to_that_address_for_an_hour_and_nobody_else(): void
    {
        for ($i = 0; $i < G::TRIPS_MAX; $i++) $this->send(['email' => "b$i@example.org", G::HONEYPOT => 'x']);
        $this->send(['email' => 'after@example.org']);
        $this->assertFalse($this->joined('after@example.org'));
        $this->assertSame(G::BLOCKED, $_SESSION['flash_error'] ?? null);
        $this->send(['email' => 'neighbour@example.org'], '198.51.100.7');
        $this->assertTrue($this->joined('neighbour@example.org'));
    }

    public function test_a_form_sent_back_too_fast_returns_with_what_was_typed(): void
    {
        $this->send(['email' => 'quick@example.org', 'note' => 'my words', G::STAMP => G::stamp(time())]);
        $this->assertFalse($this->joined('quick@example.org'));
        $this->assertSame(G::TOO_FAST, $_SESSION['flash_error'] ?? null);
        $this->assertStringContainsString('quick@example.org', json_encode($_SESSION['form_replay'] ?? []), 'nothing typed is lost');
    }

    public function test_a_missing_or_forged_stamp_is_never_a_refusal_on_its_own(): void
    {
        $this->send(['email' => 'nostamp@example.org']);
        $this->send(['email' => 'forged@example.org', G::STAMP => time() . '.' . str_repeat('a', 20)]);
        $this->assertTrue($this->joined('nostamp@example.org'));
        $this->assertTrue($this->joined('forged@example.org'));
        $this->assertNull(G::age(time() . '.' . str_repeat('a', 20)));
        $this->assertSame(30, G::age(G::stamp(1_800_000_000), 1_800_000_030));
    }

    public function test_spam_words_and_acts_are_sent_back_and_honest_prose_is_not(): void
    {
        $this->send(['email' => 'spam@example.org', 'note' => 'Guaranteed profit daily, DM me on telegram https://bit.ly/x']);
        $this->assertFalse($this->joined('spam@example.org'));
        $this->assertSame(G::SPAMMY, $_SESSION['flash_error'] ?? null);

        unset($_SESSION['flash_error']);
        $this->send(['email' => 'coop@example.org', 'note' => 'Amina runs a microfinance loan cooperative and taught crypto basics. Click here: https://news.example.com/a']);
        $this->assertTrue($this->joined('coop@example.org'), 'a word honest people use is not spam');
    }

    public function test_the_signals_see_through_disguises_and_refuse_nothing_honest(): void
    {
        foreach (['v1agra deals', 'c.a.s.i.n.o night', 'S P E L L  C A S T E R', '[url=http://x.example]cheap[/url]',
                  "free\u{200B}money https://x.example https://y.example https://z.example https://w.example"] as $spam) {
            $this->assertTrue(SpamSignals::refuse($spam, false), $spam);
        }
        foreach (['You have wonderful energy and she is a winner of hearts.', 'Our web traffic grew after her training.',
                  'She won a cash prize for her science project.', 'He sends WhatsApp reminders to every parent.',
                  'Ngozi Chimamanda Adichie inspired the reading club, see https://example.org/club'] as $ok) {
            $this->assertFalse(SpamSignals::refuse($ok, false), $ok);
        }
        $this->assertFalse(SpamSignals::refuse('Bitcoin, forex and loan offer talk', true), 'a member is given more room');
    }

    public function test_the_same_text_again_and_again_stops_being_accepted(): void
    {
        for ($i = 0; $i < G::REPEATS; $i++) $this->send(['email' => "r$i@example.org", 'note' => 'Same words every time']);
        $this->assertTrue($this->joined('r' . (G::REPEATS - 1) . '@example.org'));
        $this->send(['email' => 'r9@example.org', 'note' => 'Same words every time']);
        $this->assertFalse($this->joined('r9@example.org'));
    }

    public function test_the_staff_consoles_are_left_alone(): void
    {
        $r = (new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test/x');
        $this->assertStringNotContainsString(G::HONEYPOT, G::inject('<p>none</p>', time()));
        $m = new \ReflectionClassConstant(G::class, 'SKIP');
        $this->assertSame(1, preg_match($m->getValue(), '/admin/settings'));
        $this->assertSame(1, preg_match($m->getValue(), '/judge'));
        $this->assertSame(0, preg_match($m->getValue(), '/administrators-wanted'));
    }
}
