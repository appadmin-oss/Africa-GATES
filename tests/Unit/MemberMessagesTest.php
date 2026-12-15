<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\LegalDocument;
use AfricaGates\Services\Social\Handles;
use AfricaGates\Services\Social\Messages;
use AfricaGates\Services\Social\WhatsApp;
use AfricaGates\Support\MessageCipher;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Private messages, the WhatsApp button and what the legal pages say about both.
 *
 * Each case is a promise somebody is given in words — the privacy notice, a request's "they
 * will not know you have read it", a block that hides itself — held against what the code
 * actually does. The encryption is held on the STORED value, because "encrypted" that is
 * only true of a variable is the §19 shape this repo keeps paying for.
 */
final class MemberMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MessageCipher::useKey(str_repeat("\x07", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    protected function tearDown(): void
    {
        MessageCipher::useKey(null);
        parent::tearDown();
    }

    private function member(string $name, array $over = []): int
    {
        $uid = (int) DB::table('gates_users')->insertGetId($over + [
            'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)) . '-' . bin2hex(random_bytes(3)) . '@example.test',
            'points' => 0, 'status' => 'active', 'email_verified' => 1, 'created_at' => '2026-03-01 10:00:00']);
        return $uid;
    }

    /** A member with a public page, so a stranger can find (and write to) them. */
    private function publicMember(string $name, array $over = []): int
    {
        $uid = $this->member($name, $over + ['public_profile' => 1]);
        Handles::forMember($uid);
        return $uid;
    }

    public function test_a_message_is_stored_sealed_and_read_back_plain(): void
    {
        $a = $this->member('Ada Obi');
        $b = $this->publicMember('Bayo Ade');
        $r = Messages::send($a, $b, 'Congratulations on the nomination!');
        $this->assertTrue($r['ok']);

        $stored = (string) DB::table('gates_dm_messages')->value('body');
        $this->assertStringNotContainsString('Congratulations', $stored, 'the database holds ciphertext');
        $this->assertTrue(MessageCipher::isSealed($stored));

        $t = Messages::threadFor($r['thread_id'], $b);
        $this->assertSame('Congratulations on the nomination!', Messages::messages($t, $b)[0]['body']);
    }

    public function test_a_tampered_or_foreign_key_message_says_so_rather_than_reading_blank(): void
    {
        $sealed = MessageCipher::seal('hello');
        $tampered = substr($sealed, 0, -3) . (substr($sealed, -3, 1) === 'A' ? 'B' : 'A') . substr($sealed, -2);
        $this->assertNull(MessageCipher::open($tampered));
        $this->assertSame('This message cannot be read.', Messages::readable($tampered));

        MessageCipher::useKey(str_repeat("\x09", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $this->assertNull(MessageCipher::open($sealed), 'another key is reported, not mis-decrypted');
    }

    public function test_a_first_message_is_one_request_and_is_not_marked_read_for_the_sender(): void
    {
        $a = $this->member('Ada Obi');
        $b = $this->publicMember('Bayo Ade');
        $tid = Messages::send($a, $b, 'Hello')['thread_id'];

        $again = Messages::send($a, $b, 'Hello again?');
        $this->assertFalse($again['ok'], 'a request is one message until it is answered');

        $t = Messages::threadFor($tid, $b);
        $this->assertTrue(Messages::isRequestFor($t, $b));
        Messages::markRead($t, $b);
        $this->assertNull(DB::table('gates_dm_messages')->value('read_at'), 'opening a request tells the sender nothing');
        $this->assertCount(1, Messages::inbox($b, 'requests'));
        $this->assertCount(0, Messages::inbox($b, 'chats'));

        // Replying IS accepting.
        $this->assertTrue(Messages::send($b, $a, 'Thank you!')['ok']);
        $this->assertTrue(Messages::send($a, $b, 'You deserve it.')['ok']);
        $this->assertCount(1, Messages::inbox($b, 'chats'));
    }

    public function test_nobody_can_be_written_to_who_has_no_page_or_closed_their_inbox(): void
    {
        $a = $this->member('Ada Obi');
        $hidden = $this->member('Private Person');
        $this->assertSame(Messages::CANNOT, Messages::refusal($a, $hidden));

        $closed = $this->publicMember('Closed Inbox', ['dm_open' => 0]);
        $this->assertSame(Messages::CANNOT, Messages::refusal($a, $closed));
        $this->assertSame(Messages::CANNOT, Messages::refusal($a, $a), 'no messages to yourself');
    }

    public function test_a_block_refuses_both_ways_in_the_same_words_as_a_closed_inbox(): void
    {
        $a = $this->publicMember('Ada Obi');
        $b = $this->publicMember('Bayo Ade');
        Messages::block($b, $a);
        $this->assertSame(Messages::CANNOT, Messages::refusal($a, $b), 'the blocked person cannot tell they were blocked');
        $this->assertSame(Messages::CANNOT, Messages::refusal($b, $a));
        Messages::unblock($b, $a);
        $this->assertNull(Messages::refusal($a, $b));
    }

    public function test_the_scam_check_refuses_the_obvious_and_only_flags_the_rest(): void
    {
        $a = $this->member('Ada Obi');
        $b = $this->publicMember('Bayo Ade');

        $r = Messages::send($a, $b, 'crypto giveaway! click https://x.example/claim');
        $this->assertFalse($r['ok']);
        $this->assertSame(0, DB::table('gates_dm_messages')->count(), 'a refused message is not stored');

        $r = Messages::send($a, $b, 'Please send money to my bank account for the fee');
        $this->assertTrue($r['ok'], 'a flag never stops a message');
        $flag = DB::table('gates_dm_reports')->first();
        $this->assertSame(Messages::SCREEN, (int) $flag->reporter_id);
        $this->assertFalse(Messages::hasBlocked($b, $a), 'a flag blocks nobody');
    }

    public function test_a_report_blocks_shows_the_moderator_the_words_and_a_suspension_stops_sending(): void
    {
        $a = $this->publicMember('Ada Obi');
        $b = $this->publicMember('Bayo Ade');
        $tid = Messages::send($a, $b, 'Something unpleasant')['thread_id'];
        Messages::report(Messages::threadFor($tid, $b), $b, 'Harassment');
        $this->assertTrue(Messages::hasBlocked($b, $a));

        $open = Messages::openReports();
        $this->assertCount(1, $open);
        $this->assertSame('Something unpleasant', $open[0]['messages'][0]['body'], 'the moderator reads it decrypted');

        Messages::resolve($open[0]['id'], true);
        $c = $this->publicMember('Chi Eze');
        $this->assertStringContainsString('cannot send messages', (string) Messages::refusal($a, $c));
        $this->assertCount(0, Messages::openReports());
    }

    public function test_the_whatsapp_button_needs_the_switch_and_carries_the_greeting(): void
    {
        $u = (object) ['name' => 'Ngozi Adichie', 'whatsapp' => '+2348031234567', 'public_whatsapp' => 0, 'whatsapp_greeting' => null];
        $this->assertNull(WhatsApp::button($u), 'a number is private until the button is switched on');

        $u->public_whatsapp = 1;
        $btn = WhatsApp::button($u);
        $this->assertStringStartsWith('https://wa.me/2348031234567?text=', $btn['href']);
        $this->assertStringContainsString(rawurlencode('Hello Ngozi'), $btn['href'], "the site's default greeting, with their first name");

        $u->whatsapp_greeting = 'Hi! Thanks for finding my work.';
        $this->assertStringContainsString(rawurlencode('Thanks for finding my work'), WhatsApp::button($u)['href']);
    }

    public function test_the_profile_offers_message_and_whatsapp_to_a_visitor(): void
    {
        $uid = $this->publicMember('Bayo Ade', ['whatsapp' => '+2348031234567', 'public_whatsapp' => 1]);
        $h = Handles::forMember($uid);
        $res = \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test/@' . $h));
        $html = (string) $res->getBody();
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('href="/account/messages/to/' . $h . '"', $html);
        $this->assertStringContainsString('https://wa.me/2348031234567', $html);
        $this->assertStringNotContainsString('+2348031234567', $html, 'the number is in the link, never printed');
    }

    public function test_the_legal_pages_say_what_the_code_does(): void
    {
        $p = LegalDocument::bodyHtml(['slug' => 'privacy', 'body_html' => '<p>x</p>']);
        $this->assertStringContainsString('id="messages"', $p);
        $this->assertStringContainsString('not end-to-end encryption', $p, 'encryption at rest must not read as end to end');
        $this->assertStringContainsString(MessageCipher::ALGORITHM, $p);
        $this->assertStringContainsString('up to ' . Messages::NEW_PER_DAY . ' new conversations', $p);
        $this->assertStringContainsString('up to ' . Messages::PER_HOUR . ' messages an hour', $p);
        $this->assertStringContainsString(number_format(Messages::MAX_LEN) . ' characters', $p);
        $this->assertStringContainsString('id="whatsapp"', $p);

        $t = LegalDocument::bodyHtml(['slug' => 'terms', 'body_html' => '<p>x</p>']);
        $this->assertStringContainsString('How messages are moderated', $t);
        $this->assertStringContainsString('/privacy#messages', $t);
    }

    private function signedIn(int $uid): void
    {
        $_SESSION['user_id'] = $_SESSION['member_id'] = $_SESSION['account_id'] = $uid;
    }

    public function test_the_inbox_and_a_conversation_render_for_their_member_only(): void
    {
        $a = $this->publicMember('Ada Obi');
        $b = $this->publicMember('Bayo Ade');
        $tid = Messages::send($a, $b, 'Hello there')['thread_id'];
        $app = \Tests\Support\TestApp::build();
        $get = fn (string $p): ResponseInterface => $app->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $p));

        $this->signedIn($b);
        $res = $get('/account/messages?box=requests');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('Ada Obi', (string) $res->getBody());
        $res = $get('/account/messages/' . $tid);
        $this->assertStringContainsString('Hello there', (string) $res->getBody());
        $this->assertStringContainsString('/account/messages/' . $tid . '/accept', (string) $res->getBody());

        $c = $this->publicMember('Chi Eze');
        $this->signedIn($c);
        $res = $get('/account/messages/' . $tid);
        $this->assertSame(302, $res->getStatusCode(), "somebody else's conversation is not served");
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id']);
    }
}
