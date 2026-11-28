<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\HolidayTheme;
use AfricaGates\Services\PopupCard;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Tests\Support\ChromeRender;
use Tests\TestCase;

/**
 * The announcement pop-up — one card per visit (Services\PopupCard; owner, 27 Nov 2026).
 * docs/handoff/PHASE-POPUP-CARDS.md.
 *
 * Each test is one promise the handoff makes:
 *   · ONE card a visit, chosen in a fixed order (staff → target → moment → season → welcome);
 *   · seen means SHOWN — drawn is not spent, the script's report is;
 *   · never on a flow, a sign-in screen, /status, a prefetch, or the page a search sent you to;
 *   · the first page of a visit waits 7 s, the others 2.5 s;
 *   · a member's cards are remembered on every device, a visitor's in the session;
 *   · "welcome back" returns after seven days, and never to an account younger than that;
 *   · nothing the browser sends but a well-formed key is believed.
 */
final class PopupCardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
        HolidayTheme::forget();
        Carbon::setTestNow(Carbon::parse('2026-12-24 15:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        unset($_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_PURPOSE'], $_SERVER['REQUEST_URI']);
        $_SESSION = [];
        HolidayTheme::forget();
        parent::tearDown();
    }

    private function member(string $name = 'Adaeze Okafor', string $age = '-30 days'): int
    {
        return (int) DB::table('gates_users')->insertGetId([
            'name' => $name, 'email' => 'p-' . bin2hex(random_bytes(4)) . '@example.test', 'points' => 0, 'status' => 'active',
            'email_verified' => 1, 'created_at' => Carbon::now()->modify($age)->toDateTimeString(),
        ]);
    }

    private function christmas(): void
    {
        DB::table('gates_holidays')->insert(['slug' => 'christmas', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27',
            'country_code' => null, 'active' => 1]);
    }

    private function staff(array $extra = []): void
    {
        foreach ($extra + ['announce_text' => 'Voting is extended', 'announce_url' => '/vote', 'announce_cta' => 'Vote now',
                  'announce_popup' => '1', 'announce_title' => 'Voting is extended to Friday', 'announce_body' => 'Three more days.'] as $k => $v) {
            DB::table('gates_settings')->updateOrInsert(['key_name' => $k], ['value' => $v]);
        }
    }

    public function test_a_visitor_gets_the_seasons_greeting_without_a_stand_in_name(): void
    {
        $this->christmas();
        $c = PopupCard::forPage('/');
        $this->assertSame('season', $c['kind']);
        $this->assertSame('schristmas2026', $c['key']);
        $this->assertSame('Merry Christmas', $c['title'], 'a visitor called "friend"');
        $this->assertNull($c['cta'], 'a greeting is not a sales moment');
        $this->assertSame('Thank you', $c['dismiss']);
        $this->assertSame('/assets/img/popup/santa.webp', $c['art'][0]);
    }

    public function test_one_card_a_visit_in_the_fixed_order_and_drawn_is_not_spent(): void
    {
        $this->christmas();
        $this->staff();
        $c = PopupCard::forPage('/');
        $this->assertSame('staff', $c['kind'], 'the staff card comes first');
        $this->assertSame('/assets/img/popup/megaphone.webp', $c['art'][0], 'no operator image: the megaphone');
        $this->assertSame('staff', PopupCard::forPage('/privacy')['kind'] ?? null, 'a card navigated away from before it opened is still owed');
        $this->assertTrue(PopupCard::markSeen($c['key']));
        $this->assertNull(PopupCard::forPage('/'), 'a second card in the same visit');
        $_SESSION['ag_popup']['shown'] = '';                     // a new visit, same browser
        $this->assertSame('season', PopupCard::forPage('/')['kind'] ?? null, 'the next card waits for the next visit');
    }

    public function test_a_visit_ends_after_thirty_idle_minutes_not_when_the_week_long_session_does(): void
    {
        $this->christmas();
        $this->staff();
        $c = PopupCard::forPage('/');
        PopupCard::markSeen($c['key']);
        $_SESSION['ag_popup']['at'] = time() - (PopupCard::VISIT_IDLE - 60);
        $this->assertNull(PopupCard::forPage('/'), 'twenty-nine minutes later is the same visit');

        // Same session, as on this platform where it lives seven days: only the idle gap ends the visit.
        $_SESSION['ag_popup']['at'] = time() - (PopupCard::VISIT_IDLE + 60);
        $next = PopupCard::forPage('/');
        $this->assertSame('season', $next['kind'] ?? null, 'the next visit gets the next card');
        $this->assertSame(PopupCard::DELAY_FIRST, $next['delay'], 'and its first page waits the longer delay');
        $this->assertSame('season', PopupCard::forPage('/')['kind'] ?? null, 'the staff card stays seen across visits');
    }

    public function test_the_first_page_of_a_visit_waits_longer(): void
    {
        $this->christmas();
        $this->assertSame(PopupCard::DELAY_FIRST, PopupCard::forPage('/')['delay']);
        $this->assertSame(PopupCard::DELAY, PopupCard::forPage('/')['delay']);
    }

    public function test_never_over_a_task_a_prefetch_or_the_page_a_search_sent_you_to(): void
    {
        $this->christmas();
        foreach (['/status', '/account/login', '/account/register', '/checkout/x', '/admin'] as $p) {
            $_SESSION = [];
            $this->assertNull(PopupCard::forPage($p), "a card on $p");
        }
        $_SESSION = [];
        $this->assertNull(PopupCard::forPage('/', true), 'a card over a flow');
        $_SESSION = [];
        $_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
        $this->assertNull(PopupCard::forPage('/'), 'a hovered link spent the card');
        unset($_SERVER['HTTP_SEC_PURPOSE']);
        $_SESSION = [];
        $this->assertNull(PopupCard::forPage('/', false, 'https://www.google.com/search?q=africa+gates'),
            'a card over the page somebody searched for (Google: intrusive interstitials)');
        $this->assertNotNull(PopupCard::forPage('/about', false, 'https://www.google.com/'), 'the second page is fair');
        $this->assertTrue(PopupCard::fromSearch('https://duckduckgo.com/?q=x'));
        $this->assertFalse(PopupCard::fromSearch('https://africagates.org/vote'));
    }

    public function test_welcome_back_every_seven_days_never_to_a_new_account_and_on_every_device(): void
    {
        $uid = $this->member();
        $_SESSION['user_id'] = $uid;
        $c = PopupCard::forPage('/');
        $this->assertSame('welcome', $c['kind']);
        $this->assertSame('Good afternoon, Adaeze', $c['title'], 'greeted by the hour in the display zone');
        $this->assertSame('/assets/img/popup/thumbs-up.webp', $c['art'][0]);
        $this->assertTrue(PopupCard::markSeen('welcome'));

        $_SESSION = ['user_id' => $uid];                       // another phone, the same member
        $this->assertNull(PopupCard::forPage('/'), 'welcome back twice in a week');
        Carbon::setTestNow(Carbon::now()->addDays(8));
        $_SESSION = ['user_id' => $uid];
        $this->assertSame('welcome', PopupCard::forPage('/')['kind'] ?? null, 'it never came back');

        $_SESSION = ['user_id' => $this->member('Bola Ade', '-2 days')];
        $this->assertNull(PopupCard::forPage('/'), '"welcome back" to somebody who just arrived');
    }

    public function test_a_members_season_card_is_remembered_across_sessions(): void
    {
        $this->christmas();
        $uid = $this->member('Chioma Obi', '-1 days');
        $_SESSION['user_id'] = $uid;
        $c = PopupCard::forPage('/');
        $this->assertSame('Merry Christmas, Chioma', $c['title']);
        PopupCard::markSeen($c['key']);
        $this->assertSame(1, DB::table('gates_popup_seen')->where(['user_id' => $uid, 'card_key' => 'schristmas2026'])->count());
        $_SESSION = ['user_id' => $uid];
        $this->assertNull(PopupCard::forPage('/'), 'the same greeting twice on a second device');
    }

    public function test_only_a_well_formed_key_is_believed(): void
    {
        foreach (['', 'welcome2', "m'or 1=1", 'x' . str_repeat('a', 50), 'sCHRISTMAS2026', '../etc'] as $bad) {
            $this->assertFalse(PopupCard::markSeen($bad), "accepted $bad");
        }
        foreach (['welcome', 'm0123456789ab', 't12-3', 'n44', 'snew-year2027'] as $ok) {
            $this->assertTrue(PopupCard::markSeen($ok), "refused $ok");
        }
    }

    public function test_the_card_is_a_real_dialog_closed_until_its_script_opens_it(): void
    {
        $this->staff(['announce_body' => 'Tell one person <b>today</b>.']);
        // The layout reads the path from REQUEST_URI (container.php `request_path`); another test may
        // have left a sign-in or admin path there, where the card rightly never shows.
        $_SERVER['REQUEST_URI'] = '/privacy';
        $html = ChromeRender::html('/privacy', [], [\AfricaGates\Services\CookiePrefs::COOKIE => rawurlencode((string) json_encode(['v' => \AfricaGates\Services\CookiePrefs::VERSION, 'preferences' => false, 'analytics' => false, 'marketing' => false]))]); // chosen cookies: the card never stacks on the cookie notice
        $this->assertMatchesRegularExpression('~<dialog class="ag-popup ag-popup--card[^"]*"[^>]*data-ag-popup~', $html);
        $this->assertStringNotContainsString('<dialog class="ag-popup ag-popup--card ag-popup--green ag-popup--k-staff" data-ag-popup open', $html, 'drawn open');
        $this->assertStringContainsString('aria-labelledby="ag-popup-h"', $html);
        $this->assertStringContainsString('id="ag-popup-h" tabindex="-1"', $html, 'initial focus belongs on the headline');
        $this->assertStringContainsString('&lt;b&gt;today&lt;/b&gt;', $html);
        $this->assertStringContainsString('method="dialog"', $html, 'closing needs no script');
        $this->assertMatchesRegularExpression('~action="/popup/seen"~', $html);
        $this->assertStringContainsString('src="/assets/js/popup-card.js', $html);
        $this->assertStringNotContainsString('class="ag-annc"', $html, 'the 17 Nov card drawn as well');
    }
}
