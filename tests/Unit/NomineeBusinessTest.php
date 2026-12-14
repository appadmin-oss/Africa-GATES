<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Business\Directory;
use AfricaGates\Services\Business\Enquiries;
use AfricaGates\Services\Business\Insights;
use AfricaGates\Services\Business\PressKit;
use AfricaGates\Services\Business\Showcase;
use AfricaGates\Services\RateLimitService;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * A NOMINEE'S BUSINESS (owner, 26 Nov 2026: "a mad opportunity for people to skyrocket their
 * businesses") — Services\Business: the showcase, "work with me", the reach screen, the badge
 * and press kit, and the directory.
 *
 * What these try to break: a link that is not https or whose host only CONTAINS the platform's
 * name; a stored document trusted on the way out; a document MySQL's TEXT column would truncate;
 * a nominee linked to a profile losing what they wrote before the link; an enquiry that exposes
 * the nominee's private address, that is lost when the mail fails, that a script can repeat
 * without limit, or that one nominee can mark read on another's behalf; insights that count
 * somebody else's page or need a query per visit; a badge that says "Winner" from anything but
 * the sealed, announced record; a press release with a figure nobody recorded; the sandbox's
 * nominees reaching a badge, a press page, an enquiry or the directory.
 *
 * Programme ids below 255 (TINYINT clamp on MySQL).
 */
final class NomineeBusinessTest extends TestCase
{
    private const P = 96, Y = 9601, C = 9611, A = 9621, B = 9622, L = 9623;
    private const SP = 97, SY = 9701, SC = 9711, S = 9721;
    private const PROFILE = 9631;

    protected function setUp(): void
    {
        parent::setUp();
        $now = date('Y-m-d H:i:s');
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::P, 'slug' => 'biz-award', 'title' => 'Biz Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::Y, 'programme_id' => self::P, 'year' => (int) date('Y'), 'status' => 'voting',
            'voting_open' => date('Y-m-d H:i:s', strtotime('-10 days')), 'voting_close' => date('Y-m-d H:i:s', strtotime('+5 days'))]);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::C, 'cycle_id' => self::Y, 'slug' => 'makers', 'title' => 'Best Maker']);
        foreach ([self::A => 'Ada Obi', self::B => 'Bola Ade', self::L => 'Linked Person'] as $id => $name) {
            DB::table('gates_nominees')->insert(['id' => $id, 'name' => $name, 'category_id' => self::C, 'status' => 'approved',
                'country_code' => 'NG', 'vote_count' => 0, 'organic_vote_count' => 0]);
        }
        // The sandbox's shape: an INACTIVE programme with an approved nominee in a voting cycle.
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::SP, 'slug' => 'sandbox-biz', 'title' => 'Sandbox', 'is_active' => 0]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::SY, 'programme_id' => self::SP, 'year' => (int) date('Y'), 'status' => 'voting']);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::SC, 'cycle_id' => self::SY, 'slug' => 'demo', 'title' => 'Demo']);
        DB::table('gates_nominees')->insert(['id' => self::S, 'name' => 'Sandy Box', 'category_id' => self::SC, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);

        DB::table('gates_profiles')->insert(['id' => self::PROFILE, 'slug' => 'linked-person', 'display_name' => 'Linked Person', 'email' => 'linked@example.com',
            'status' => 'approved', 'country_code' => 'NG', 'registered_at' => $now, 'updated_at' => $now]);
        DB::table('gates_nominees')->where('id', self::L)->update(['profile_id' => self::PROFILE]);

        DB::table('gates_nominee_details')->insert(['nominee_id' => self::A, 'emails' => json_encode(['ada.private@example.com']),
            'phones' => json_encode(['+2348030000001']), 'created_at' => $now, 'updated_at' => $now]);
        $_SESSION = [];
    }

    /** @return array<string,mixed> a complete, valid showcase form */
    private function form(array $over = []): array
    {
        return $over + [
            'biz_name' => 'Ada’s Leather', 'biz_tagline' => 'Hand-made shoes, delivered across Lagos', 'biz_description' => "We make shoes.\n\n\n\nBy hand.",
            'biz_sector' => 'fashion', 'biz_city' => 'Lagos', 'biz_country' => 'NG',
            'biz_website' => 'adaleather.example.com', 'biz_instagram' => 'https://www.instagram.com/ada.leather/?hl=en',
            'biz_x' => '@ada_leather', 'biz_tiktok' => 'tiktok.com/@ada.leather', 'biz_whatsapp' => '0803 000 0002',
            'product_title' => ['Loafers', '', 'Sandals'], 'product_text' => ['Brown leather', '', ''],
            'product_price' => ['₦25,000', '', ''], 'product_url' => ['https://adaleather.example.com/loafers', '', ''],
        ];
    }

    /** @param array<string,string> $body */
    private function hit(string $method, string $uri, array $body = [], string $ip = '10.2.2.2'): \Psr\Http\Message\ResponseInterface
    {
        $_SESSION['csrf_token'] = 'tok';
        $req = (new ServerRequestFactory())->createServerRequest($method, 'https://ag.test' . $uri, ['REMOTE_ADDR' => $ip, 'HTTP_ACCEPT' => 'text/html']);
        if ($method === 'POST') $req = $req->withParsedBody($body + ['_token' => 'tok']);
        return \Tests\Support\TestApp::build()->handle($req);
    }

    // ── the showcase ─────────────────────────────────────────────────────────────

    public function test_a_showcase_is_normalised_and_kept_on_the_nominee_who_stands_as_no_profile(): void
    {
        $r = Showcase::saveForNominee(self::A, $this->form());
        $this->assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        $row = DB::table('gates_nominees')->where('id', self::A)->first();
        $this->assertSame('fashion', $row->business_sector);
        $this->assertSame('NG', $row->business_country);

        $d = Showcase::forNominee(self::A);
        $this->assertSame('https://adaleather.example.com', $d['website'], 'a bare domain is given its https://');
        $this->assertSame('ada.leather', $d['instagram'], 'a pasted profile address is reduced to the handle');
        $this->assertSame('ada_leather', $d['x']);
        $this->assertSame('ada.leather', $d['tiktok']);
        $this->assertSame('2348030000002', $d['whatsapp'], 'a national number becomes the international digits wa.me wants');
        $this->assertSame([['title' => 'Loafers', 'text' => 'Brown leather', 'price' => 25000, 'url' => 'https://adaleather.example.com/loafers'],
                           ['title' => 'Sandals', 'text' => '', 'price' => null, 'url' => '']], $d['products'], 'blank rows dropped, a price read from naira');
        $this->assertSame(['We make shoes.', 'By hand.'], $d['paragraphs']);
        $hrefs = array_column($d['links'], 'href', 'key');
        $this->assertSame('https://wa.me/2348030000002', $hrefs['whatsapp']);
        $this->assertSame('https://www.instagram.com/ada.leather/', $hrefs['instagram']);
        $this->assertNull(DB::table('gates_profiles')->where('id', self::PROFILE)->value('business_json'), 'written to somebody else');
    }

    public function test_a_linked_nominee_keeps_it_on_the_profile_and_an_earlier_document_survives_the_link(): void
    {
        // Written before staff linked the two: held on the nominee row.
        DB::table('gates_nominees')->where('id', self::L)->update(['profile_id' => null]);
        $this->assertTrue(Showcase::saveForNominee(self::L, $this->form(['biz_name' => 'Before the link']))['ok']);
        DB::table('gates_nominees')->where('id', self::L)->update(['profile_id' => self::PROFILE]);

        $this->assertSame(['type' => 'profile', 'id' => self::PROFILE], Showcase::holder(self::L));
        $this->assertSame('Before the link', Showcase::forNominee(self::L)['name'], 'the link lost what the nominee wrote');
        $this->assertSame('Before the link', Showcase::forProfile(self::PROFILE)['name'], 'the profile does not show its nominee\'s business');

        $this->assertTrue(Showcase::saveForNominee(self::L, $this->form(['biz_name' => 'After the link']))['ok']);
        $this->assertSame('After the link', Showcase::clean(DB::table('gates_profiles')->where('id', self::PROFILE)->value('business_json'))['name'],
            'a linked nominee writes to the person, not to one edition of them');
        $this->assertSame('After the link', Showcase::forNominee(self::L)['name']);
    }

    /** @return iterable<string,array{0:array<string,mixed>,1:string}> */
    public static function refusals(): iterable
    {
        yield 'http website'            => [['biz_website' => 'http://adaleather.example.com'], 'biz_website'];
        yield 'javascript website'      => [['biz_website' => 'javascript:alert(1)'], 'biz_website'];
        yield 'credentials in the url'  => [['biz_website' => 'https://user:pw@example.com'], 'biz_website'];
        yield 'a host that CONTAINS it' => [['biz_instagram' => 'https://instagram.com.attacker.example/ada'], 'biz_instagram'];
        yield 'not a handle'            => [['biz_x' => 'ada leather!!'], 'biz_x'];
        yield 'unknown sector'          => [['biz_sector' => 'crypto-moonshots'], 'biz_sector'];
        yield 'unknown country'         => [['biz_country' => 'ZZ'], 'biz_country'];
        yield 'unreadable whatsapp'     => [['biz_whatsapp' => 'call me'], 'biz_whatsapp'];
        yield 'a price that is words'   => [['product_price' => ['about 5k', '', '']], 'product_price'];
        yield 'a product with no name'  => [['product_title' => ['', '', ''], 'product_text' => ['Nice', '', '']], 'product_title'];
        yield 'an http product link'    => [['product_url' => ['http://x.example.com', '', '']], 'product_url'];
        yield 'seven products'          => [['product_title' => array_fill(0, 7, 'Thing'), 'product_text' => [], 'product_price' => [], 'product_url' => []], 'product_title'];
    }

    /** @dataProvider refusals */
    public function test_a_bad_field_is_refused_by_name_and_nothing_is_written(array $over, string $field): void
    {
        $r = Showcase::saveForNominee(self::A, $this->form($over));
        $this->assertFalse($r['ok']);
        $this->assertSame($field, $r['field']);
        $this->assertNull(DB::table('gates_nominees')->where('id', self::A)->value('business_json'));
    }

    public function test_a_stored_document_is_validated_again_on_the_way_out(): void
    {
        DB::table('gates_nominees')->where('id', self::A)->update(['business_sector' => 'other', 'business_json' => json_encode([
            'name' => '<b>Ada</b>', 'sector' => 'nonsense', 'country' => 'ZZ', 'website' => 'javascript:alert(1)',
            'instagram' => 'instagram.com.attacker.example', 'x' => '"><script>', 'whatsapp' => '+234 not digits',
            'products' => [['title' => 'Ok', 'price' => -5, 'url' => 'http://insecure.example.com'], ['title' => '', 'text' => 'no name'], 'not an array'],
        ])]);
        $d = Showcase::forNominee(self::A);
        $this->assertSame('Ada', $d['name'], 'markup survived the read');
        $this->assertSame('other', $d['sector']);
        $this->assertSame('', $d['country']);
        $this->assertSame([], $d['links'], 'a link that would be refused on the way in was built on the way out');
        $this->assertSame([['title' => 'Ok', 'text' => '', 'price' => null, 'url' => '']], $d['products']);
        $this->assertStringNotContainsString('<script', json_encode($d, JSON_UNESCAPED_SLASHES));
    }

    public function test_the_fullest_possible_document_fits_the_mysql_text_column(): void
    {
        // Every cap, filled with four-byte characters: what a non-Latin script costs.
        $c = static fn (int $n): string => str_repeat('𝐀', $n);
        $in = ['biz_name' => $c(Showcase::MAX_NAME), 'biz_tagline' => $c(Showcase::MAX_TAGLINE), 'biz_description' => $c(Showcase::MAX_DESCRIPTION),
               'biz_sector' => 'other', 'biz_city' => $c(Showcase::MAX_CITY), 'biz_country' => 'NG',
               // As long as an address may be (MAX_URL), with a host as long as DNS allows.
               'biz_website' => $url = 'https://' . str_repeat('abcdefghi.', 24) . 'example.com/' . str_repeat('p', 40),
               'product_title' => array_fill(0, Showcase::MAX_PRODUCTS, $c(Showcase::MAX_PRODUCT_TITLE)),
               'product_text' => array_fill(0, Showcase::MAX_PRODUCTS, $c(Showcase::MAX_PRODUCT_TEXT)),
               'product_price' => array_fill(0, Showcase::MAX_PRODUCTS, (string) Showcase::MAX_PRICE),
               'product_url' => array_fill(0, Showcase::MAX_PRODUCTS, $url)];
        $this->assertSame(Showcase::MAX_URL, strlen($url));
        $v = Showcase::validate($in);
        $this->assertTrue($v['ok']);
        $bytes = strlen(Showcase::encode($v['doc']));
        $this->assertLessThan(Showcase::MAX_JSON_BYTES, $bytes, 'the caps allow a document save() would refuse');
        $this->assertLessThan(65535, Showcase::MAX_JSON_BYTES, 'the ceiling is above what MySQL TEXT holds');
        $this->assertTrue(Showcase::saveForNominee(self::A, $in)['ok']);
    }

    public function test_an_empty_name_takes_the_business_down(): void
    {
        Showcase::saveForNominee(self::A, $this->form());
        $r = Showcase::saveForNominee(self::A, ['biz_name' => '   ']);
        $this->assertTrue($r['ok'] && $r['cleared']);
        $this->assertNull(Showcase::forNominee(self::A));
        $this->assertNull(DB::table('gates_nominees')->where('id', self::A)->value('business_sector'), 'the directory would still list it');
    }

    public function test_the_vote_page_shows_the_business_and_its_json_ld_names_the_founder(): void
    {
        Showcase::saveForNominee(self::A, $this->form());
        $html = (string) $this->hit('GET', '/vote/biz-award/' . self::A . '-ada-obi')->getBody();
        $this->assertStringContainsString('Ada’s Leather', $html);
        $this->assertStringContainsString('href="https://wa.me/2348030000002"', $html);
        $this->assertStringContainsString('₦25,000', $html);
        $this->assertStringContainsString('"@type":"LocalBusiness"', $html);
        $this->assertStringContainsString('"founder":{"@type":"Person","name":"Ada Obi"', $html);
        $this->assertStringNotContainsString('ada.private@example.com', $html, 'the nominee\'s private address is on their public page');
        $this->assertStringNotContainsString('2348030000001', $html, 'the nominee\'s private phone is on their public page');
        $this->assertStringContainsString('action="/vote/biz-award/' . self::A . '-ada-obi/enquire"', $html);
        $this->assertStringContainsString('/vote/biz-award/' . self::A . '-ada-obi/press', $html, 'the press kit is linked from nowhere');
    }

    // ── "work with me" ───────────────────────────────────────────────────────────

    /** @return array{0:callable, 1:\ArrayObject} */
    private function outbox(bool $ok = true): array
    {
        $box = new \ArrayObject();
        return [static function (string $to, string $s, string $h, string $p) use ($box, $ok): bool { $box[] = ['to' => $to, 'subject' => $s, 'plain' => $p]; return $ok; }, $box];
    }

    private function enquiry(array $over = []): array
    {
        return $over + ['name' => 'Chidi Buyer', 'email' => 'chidi@example.com', 'message' => 'We would like 40 pairs for our staff. Can you quote?'];
    }

    public function test_an_enquiry_reaches_the_private_address_and_waits_on_their_page(): void
    {
        [$send, $box] = $this->outbox();
        $r = Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.1', new RateLimitService(), null, $send);
        $this->assertTrue($r['ok']);
        $this->assertCount(1, $box);
        $this->assertSame('ada.private@example.com', $box[0]['to']);
        $this->assertStringContainsString('chidi@example.com', $box[0]['plain'], 'the nominee cannot answer');
        $rows = Enquiries::forNominee(self::A);
        $this->assertCount(1, $rows);
        $this->assertNotNull($rows[0]->mailed_at);
        $this->assertSame(1, Enquiries::unread(self::A));
    }

    public function test_a_failed_send_still_keeps_the_lead(): void
    {
        [$send] = $this->outbox(false);
        $this->assertTrue(Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.1', new RateLimitService(), null, $send)['ok']);
        $rows = Enquiries::forNominee(self::A);
        $this->assertCount(1, $rows, 'a mail outage lost a customer');
        $this->assertNull($rows[0]->mailed_at, 'recorded as emailed when it was not');
    }

    public function test_the_honeypot_is_thanked_and_nothing_happens(): void
    {
        [$send, $box] = $this->outbox();
        $r = Enquiries::submit('nominee', self::A, $this->enquiry([Enquiries::HONEYPOT => 'https://spam.example']), '10.0.0.1', new RateLimitService(), null, $send);
        $this->assertTrue($r['ok']);
        $this->assertCount(0, $box);
        $this->assertSame(0, DB::table('gates_nominee_enquiries')->count());
    }

    public function test_an_enquiry_needs_a_way_to_answer_and_a_real_message(): void
    {
        $rl = new RateLimitService();
        $this->assertSame('email', Enquiries::submit('nominee', self::A, $this->enquiry(['email' => '']), '10.0.0.1', $rl)['field']);
        $this->assertSame('email', Enquiries::submit('nominee', self::A, $this->enquiry(['email' => 'not-an-address']), '10.0.0.1', $rl)['field']);
        $this->assertSame('message', Enquiries::submit('nominee', self::A, $this->enquiry(['message' => 'hi']), '10.0.0.1', $rl)['field']);
        $this->assertTrue(Enquiries::submit('nominee', self::A, $this->enquiry(['email' => '', 'phone' => '0803 111 2222']), '10.0.0.1', $rl)['ok'], 'a phone alone is an answer');
        $this->assertSame('+2348031112222', DB::table('gates_nominee_enquiries')->value('phone'));
    }

    public function test_both_limits_hold_and_are_read_from_settings_with_a_floor(): void
    {
        DB::table('gates_settings')->insert(['key_name' => Enquiries::SETTING_PER_IP, 'value' => '2']);
        DB::table('gates_settings')->insert(['key_name' => Enquiries::SETTING_PER_NOMINEE, 'value' => '0']);
        $this->assertSame(['per_ip_hour' => 2, 'per_nominee_day' => 1], Enquiries::limits(), 'a 0 typed in settings switched the form off');
        $rl = new RateLimitService();
        $this->assertTrue(Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.1', $rl)['ok']);
        $this->assertFalse(Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.2', $rl)['ok'], 'the per-nominee cap did not hold');
        $this->assertTrue(Enquiries::submit('nominee', self::B, $this->enquiry(), '10.0.0.1', $rl)['ok']);
        $this->assertFalse(Enquiries::submit('nominee', self::B, $this->enquiry(), '10.0.0.1', $rl)['ok'], 'the per-connection cap did not hold');
        $this->assertSame(2, DB::table('gates_nominee_enquiries')->count());
    }

    public function test_a_nominee_marks_read_only_their_own(): void
    {
        $rl = new RateLimitService();
        Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.1', $rl);
        Enquiries::submit('nominee', self::B, $this->enquiry(), '10.0.0.3', $rl);
        $theirs = (int) DB::table('gates_nominee_enquiries')->where('nominee_id', self::B)->value('id');
        $this->assertFalse(Enquiries::markRead(self::A, $theirs), 'one nominee marked another\'s enquiry read');
        $this->assertSame(1, Enquiries::unread(self::B));
        $mine = (int) DB::table('gates_nominee_enquiries')->where('nominee_id', self::A)->value('id');
        $this->assertTrue(Enquiries::markRead(self::A, $mine));
        $this->assertSame(0, Enquiries::unread(self::A));
    }

    public function test_a_linked_nominee_sees_enquiries_sent_to_their_profile_too(): void
    {
        $rl = new RateLimitService();
        Enquiries::submit('profile', self::PROFILE, $this->enquiry(), '10.0.0.1', $rl);
        Enquiries::submit('nominee', self::L, $this->enquiry(), '10.0.0.4', $rl);
        $this->assertCount(2, Enquiries::forNominee(self::L));
        $this->assertSame('linked@example.com', Enquiries::recipient('profile', self::PROFILE));
    }

    public function test_the_enquiry_route_posts_and_comes_back_to_the_form_with_its_outcome(): void
    {
        $res = $this->hit('POST', '/vote/biz-award/' . self::A . '-ada-obi/enquire', $this->enquiry());
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('/vote/biz-award/' . self::A . '-ada-obi#enquire', $res->getHeaderLine('Location'));
        $this->assertSame(['ok' => true], $_SESSION['enquiry_state']['nominee:' . self::A] ?? null);
        $this->assertSame(1, DB::table('gates_nominee_enquiries')->where('nominee_id', self::A)->count());
    }

    // ── the sandbox ──────────────────────────────────────────────────────────────

    public function test_the_sandbox_has_no_badge_no_press_page_no_enquiries_and_no_listing(): void
    {
        DB::table('gates_nominees')->where('id', self::S)->update(['business_json' => Showcase::encode(Showcase::validate($this->form())['doc']),
                                                                  'business_sector' => 'fashion', 'business_country' => 'NG']);
        $this->assertNull(PressKit::nominee(self::S));
        $this->assertSame(404, $this->hit('GET', '/vote/sandbox-biz/' . self::S . '-sandy-box/badge.svg')->getStatusCode());
        $this->assertSame(404, $this->hit('GET', '/vote/sandbox-biz/' . self::S . '-sandy-box/press')->getStatusCode());
        $this->assertSame(404, $this->hit('POST', '/vote/sandbox-biz/' . self::S . '-sandy-box/enquire', $this->enquiry())->getStatusCode());
        $this->assertFalse(Enquiries::submit('nominee', self::S, $this->enquiry(), '10.0.0.1', new RateLimitService())['ok']);
        $this->assertSame(0, DB::table('gates_nominee_enquiries')->count());
        $this->assertSame([], Directory::page()['items'], 'the sandbox is in the public directory');
    }

    // ── the badge and the press kit ──────────────────────────────────────────────

    public function test_the_badge_says_winner_only_from_the_sealed_announced_record(): void
    {
        // The live column says winner and the cycle is still being judged: nothing announced.
        DB::table('gates_nominees')->where('id', self::A)->update(['status' => 'winner']);
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'judging']);
        $this->assertSame('Nominated', PressKit::standing(self::A)['word'], 'a badge read the live status column');

        $iss = (int) DB::table('gates_recognition_issuers')->insertGetId(['issuer_type' => 'organisation', 'name' => 'Biz Award', 'programme_id' => self::P,
            'verified_at' => date('Y-m-d H:i:s'), 'verified_basis' => 'platform_count', 'created_at' => date('Y-m-d H:i:s')]);
        $rec = (int) DB::table('gates_recognitions')->insertGetId(['issuer_id' => $iss, 'recipient_nominee_id' => self::A, 'recipient_name' => 'Ada Obi',
            'kind' => 'award', 'standing' => 'winner', 'title' => 'Winner · Best Maker', 'citation' => 'Sealed.', 'issued_at' => date('Y-m-d H:i:s'),
            'reference' => 'AGR-' . self::Y . '-' . self::A, 'visibility' => 'public', 'cycle_id' => self::Y, 'category_id' => self::C, 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertSame('Nominated', PressKit::standing(self::A)['word'], 'a recognition in an unreleased cycle was shown');

        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'results']);
        $this->assertSame('Winner', PressKit::standing(self::A)['word']);
        $svg = PressKit::badgeSvg(PressKit::nominee(self::A));
        $this->assertStringContainsString('>Winner<', $svg);
        $this->assertStringNotContainsString('<script', $svg);

        DB::table('gates_recognitions')->where('id', $rec)->update(['withdrawn_at' => date('Y-m-d H:i:s'), 'withdrawn_reason' => 'Test']);
        $this->assertSame('Nominated', PressKit::standing(self::A)['word'], 'a withdrawn result stayed on the badge');
    }

    public function test_the_badge_is_an_inert_image_and_its_snippet_links_to_the_vote_page(): void
    {
        DB::table('gates_award_categories')->where('id', self::C)->update(['title' => 'Best <script>alert(1)</script> & Maker']);
        $res = $this->hit('GET', '/vote/biz-award/' . self::A . '/badge.svg');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringStartsWith('image/svg+xml', $res->getHeaderLine('Content-Type'));
        $this->assertStringContainsString('sandbox', $res->getHeaderLine('Content-Security-Policy'));
        $body = (string) $res->getBody();
        $this->assertStringNotContainsString('<script>', $body);
        $this->assertStringContainsString('&lt;script&gt;', $body);
        $this->assertNotFalse(simplexml_load_string($body), 'the badge is not well-formed SVG');

        $html = PressKit::embedHtml(PressKit::nominee(self::A), 'https://ag.test');
        $this->assertStringContainsString('href="https://ag.test/vote/biz-award/' . self::A . '-ada-obi?utm_source=badge&amp;utm_medium=embed"', $html);
        $this->assertStringContainsString('src="https://ag.test/vote/biz-award/' . self::A . '-ada-obi/badge.svg"', $html);
    }

    public function test_the_press_release_invents_no_number_and_the_press_page_renders(): void
    {
        Showcase::saveForNominee(self::A, $this->form());
        $n = PressKit::nominee(self::A);
        $facts = PressKit::facts($n, Showcase::forNominee(self::A), 'https://ag.test');
        $labels = array_column($facts, 'label');
        $this->assertContains('Voting closes', $labels);
        $this->assertNotContains('Votes', $labels, 'a live tally in a press release goes stale in print');
        $rel = PressKit::release($n, Showcase::forNominee(self::A), $facts);
        $this->assertSame([], PressKit::numbersNotInFacts($rel['text'], $facts), 'the release states a figure the facts do not hold');
        $this->assertStringContainsString('nominated for Best Maker', $rel['headline']);

        // The guard itself: a figure nobody recorded is named.
        $this->assertSame(['5,000'], PressKit::numbersNotInFacts($rel['text'] . ' She has 5,000 customers.', $facts));
        $this->assertSame(['26'], PressKit::numbersNotInFacts('Founded in 26.', [['label' => 'Year', 'value' => '2026']]), '2026 vouched for 26');

        $res = $this->hit('GET', '/vote/biz-award/' . self::A . '-ada-obi/press');
        $this->assertSame(200, $res->getStatusCode());
        $page = (string) $res->getBody();
        $this->assertStringContainsString('Ada’s Leather', $page);
        // The snippet, escaped once more for the textarea: it copies out as valid HTML.
        $this->assertStringContainsString('/vote/biz-award/' . self::A . '-ada-obi?utm_source=badge&amp;amp;utm_medium=embed&quot;&gt;&lt;img src=&quot;', $page, 'the embed code is not on the page, escaped');
        $this->assertSame(301, $this->hit('GET', '/vote/other-slug/' . self::A . '/press')->getStatusCode(), 'a stale programme segment is not sent to the canonical');
    }

    // ── insights ─────────────────────────────────────────────────────────────────

    private function visit(string $path, string $source, string $ago, ?string $medium = null): void
    {
        DB::table('gates_visits')->insert(['visit_key' => bin2hex(random_bytes(16)), 'source' => $source, 'medium' => $medium, 'landing_path' => $path,
            'device' => 'mobile', 'created_at' => date('Y-m-d H:i:s', strtotime($ago))]);
    }

    public function test_insights_count_only_this_nominees_landings_by_channel_in_one_query(): void
    {
        $mine = '/vote/biz-award/' . self::A . '-ada-obi';
        $this->visit($mine, 'whatsapp', '-1 day');
        $this->visit($mine, 'whatsapp', '-20 days');
        $this->visit('/vote/biz-award/' . self::A, 'instagram', '-2 days', Insights::SHARE_MEDIUM);
        $this->visit($mine . '/flier', 'facebook', '-3 days');
        $this->visit($mine, 'google', '-4 days');
        $this->visit($mine, 'newsletter-x', '-4 days');
        $this->visit($mine, 'whatsapp', '-40 days');                                 // outside the window
        $this->visit('/vote/biz-award/' . self::A . '1-someone-else', 'whatsapp', '-1 day'); // nominee 96211, a prefix of ours
        $this->visit('/vote/biz-award/' . self::B . '-bola-ade', 'whatsapp', '-1 day');
        $this->visit('/registry/linked-person', 'x', '-1 day');

        DB::table('gates_votes')->insert(['nominee_id' => self::A, 'category_id' => self::C, 'vote_type' => 'standard', 'weight' => 1,
            'voter_email_hash' => hash('sha256', 'v1'), 'voter_name' => '', 'show_name' => 0, 'voted_at' => date('Y-m-d H:i:s', strtotime('-2 days'))]);

        // Counted from the query log (the test connection has no event dispatcher, so a
        // listener counts nothing and passes whatever the code does). The promise is that the
        // count does not GROW with the visits: twenty more must cost no more queries.
        $count = static function (): int {
            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();
            Insights::forNominee(self::A, 'https://ag.test');
            $n = count(DB::connection()->getQueryLog());
            DB::connection()->disableQueryLog();
            return $n;
        };
        $count();              // the first call also asks the schema, which is memoised after
        $before = $count();
        $this->assertGreaterThan(0, $before, 'the count saw no queries at all');
        $i = Insights::forNominee(self::A, 'https://ag.test');

        $by = array_column($i['sources'], null, 'key');
        $this->assertSame(['d7' => 1, 'd30' => 2], ['d7' => $by['whatsapp']['d7'], 'd30' => $by['whatsapp']['d30']], 'another nominee\'s visits were counted');
        $this->assertSame(1, $by['instagram']['d30']);
        $this->assertSame(1, $by['facebook']['d30'], 'a share page under the vote page is theirs');
        $this->assertSame(1, $by['search']['d30']);
        $this->assertSame(1, $by['other']['d30']);
        $this->assertSame(['d7' => 5, 'd30' => 6], $i['visits']);
        $this->assertSame(['d7' => 1, 'd30' => 1], $i['shared'], 'their own tagged links are not told apart');
        $this->assertSame(['d7' => 1, 'd30' => 1], $i['votes']);
        $this->assertStringContainsString('utm_medium=' . Insights::SHARE_MEDIUM, $i['links'][0]['href']);

        // Twenty more, across channels it had not seen (so a per-row loop would show).
        foreach (range(0, 19) as $k) $this->visit($mine, ['x', 'tiktok', 'yahoo', 'campaign-' . $k][$k % 4], '-' . ($k + 1) . ' hours');
        $this->assertSame($before, $count(), 'insights are a query per visit');

        // A linked nominee's profile landings count, on their own line.
        $l = Insights::forNominee(self::L);
        $this->assertSame(1, $l['pages']['profile']['d30']);
    }

    // ── the nominee's own page, and the profile owner's ─────────────────────────

    public function test_the_nominee_edits_it_reads_enquiries_and_sees_their_reach_on_their_own_page(): void
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Ada Obi', 'email' => 'ada@example.test', 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        DB::table('gates_nominee_details')->where('nominee_id', self::A)->update(['user_id' => $uid]);
        Enquiries::submit('nominee', self::A, $this->enquiry(), '10.0.0.1', new RateLimitService());

        $html = \Tests\Support\ChromeRender::html('/account/nomination/' . self::A, ['user_id' => $uid]);
        foreach (['id="nm-business"', 'name="do" value="business"', 'name="biz_name"', 'id="nm-enquiries"', 'Chidi Buyer', 'name="do" value="enquiry_read"',
                  'id="nm-reach"', 'utm_medium=nominee-share', 'id="nm-press"', '/badge.svg'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle . ' missing from the nominee\'s page');
        }
        $this->assertSame(1, substr_count($html, 'name="biz_name"'));

        $res = \Tests\Support\ChromeRender::page('/account/nomination/' . self::A, ['user_id' => $uid, 'csrf_token' => 'tok'], [], 'POST',
            ['_token' => 'tok', 'do' => 'business'] + $this->form(['biz_website' => 'http://insecure.example.com']));
        $this->assertSame(303, $res->getStatusCode());
        $this->assertNull(Showcase::forNominee(self::A), 'a refused save wrote something');

        $res = \Tests\Support\ChromeRender::page('/account/nomination/' . self::A, ['user_id' => $uid, 'csrf_token' => 'tok'], [], 'POST',
            ['_token' => 'tok', 'do' => 'business'] + $this->form());
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('Ada’s Leather', Showcase::forNominee(self::A)['name']);

        $eid = (int) DB::table('gates_nominee_enquiries')->value('id');
        \Tests\Support\ChromeRender::page('/account/nomination/' . self::A, ['user_id' => $uid, 'csrf_token' => 'tok'], [], 'POST',
            ['_token' => 'tok', 'do' => 'enquiry_read', 'enquiry' => (string) $eid]);
        $this->assertSame(0, Enquiries::unread(self::A));
    }

    public function test_a_profile_owner_edits_it_and_a_visitor_sees_it_with_the_form(): void
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Linked Person', 'email' => 'linked@example.com', 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $edit = \Tests\Support\ChromeRender::html('/registry/linked-person?edit=1', ['user_id' => $uid]);
        $this->assertStringContainsString('action="/registry/linked-person/business"', $edit);
        $this->assertStringNotContainsString('id="enquire"', $edit, 'the owner is offered a form to write to themselves');

        $stranger = (int) DB::table('gates_users')->insertGetId(['name' => 'Other', 'email' => 'other@example.com', 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        \Tests\Support\ChromeRender::page('/registry/linked-person/business', ['user_id' => $stranger, 'csrf_token' => 'tok'], [], 'POST', ['_token' => 'tok'] + $this->form());
        $this->assertNull(Showcase::forProfile(self::PROFILE), 'somebody else wrote this profile\'s business');

        $res = \Tests\Support\ChromeRender::page('/registry/linked-person/business', ['user_id' => $uid, 'csrf_token' => 'tok'], [], 'POST', ['_token' => 'tok'] + $this->form());
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame('Ada’s Leather', Showcase::forProfile(self::PROFILE)['name']);

        $to = \Tests\Support\ChromeRender::page('/registry/linked-person')->getHeaderLine('Location');
        $this->assertStringStartsWith('/@', $to, 'the profile lives at its handle');
        $page = \Tests\Support\ChromeRender::html($to . '?tab=business');
        $this->assertStringContainsString('Ada’s Leather', $page);
        $this->assertStringContainsString('action="/registry/linked-person/enquire"', $page);
        $this->assertStringContainsString('"@type":"ProfilePage"', $page);
    }

    // ── the directory ────────────────────────────────────────────────────────────

    public function test_the_directory_filters_in_sql_lists_a_linked_person_once_and_is_noindex_while_empty(): void
    {
        $this->assertStringContainsString('noindex', (string) $this->hit('GET', '/businesses')->getBody(), 'an empty directory is indexed');

        Showcase::saveForNominee(self::A, $this->form());
        Showcase::saveForNominee(self::B, $this->form(['biz_name' => 'Bola Foods', 'biz_sector' => 'food', 'biz_country' => 'GH']));
        Showcase::saveForNominee(self::L, $this->form(['biz_name' => 'Linked Studio', 'biz_sector' => 'creative']));
        // And an older document on the linked nominee row: the profile's stands for the person.
        DB::table('gates_nominees')->where('id', self::L)->update(['business_sector' => 'creative', 'business_json' => Showcase::encode(Showcase::validate($this->form(['biz_name' => 'Old']))['doc'])]);

        $all = Directory::page();
        $this->assertSame(3, $all['total']);
        $this->assertSame(['Ada Obi', 'Bola Ade', 'Linked Person'], array_column($all['items'], 'person'), 'not alphabetical, or a person twice');
        $this->assertSame('/registry/linked-person', $all['items'][2]['url']);
        $this->assertSame(['Bola Foods'], array_map(fn ($x) => $x['business']['name'], Directory::page('food')['items']));
        $this->assertSame(['Bola Foods'], array_map(fn ($x) => $x['business']['name'], Directory::page('', 'gh')['items']));
        $this->assertSame(3, Directory::page('not-a-sector')['total'], 'a stale filter is the whole list, not an error');

        $html = (string) $this->hit('GET', '/businesses')->getBody();
        $this->assertStringContainsString('index, follow', $html);
        $this->assertStringContainsString('Bola Foods', $html);
        $this->assertStringContainsString('noindex', (string) $this->hit('GET', '/businesses?sector=food')->getBody(), 'a filtered view is indexed');
    }
}
