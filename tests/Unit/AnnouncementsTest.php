<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Announcements\Announcements;
use AfricaGates\Services\Announcements\PersonalMoments;
use AfricaGates\Services\Announcements\Picker;
use AfricaGates\Services\SiteNotice;
use AfricaGates\Services\VoteService;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\ChromeRender;
use Tests\TestCase;

/**
 * ANNOUNCEMENTS THAT FEEL GOOD (owner, 27 Nov 2026), built on THE pop-up SiteNotice already drew.
 *
 * What these try to break: a second card in one visit; a card on a sign-in, payment or ballot
 * page; a card closed and shown again, on the account or in the session; "once" shown twice,
 * "daily" twice in a day; an overall cap overrun; a card for the wrong audience; a page fetched
 * ahead spending a card; a personal moment saying a number nobody recorded, calling an
 * unannounced result, or mentioning money; counts recorded for a card this session never drew,
 * twice for one showing, or without consent; the old settings pop-up lost; the dialog without
 * its labels, its hidden-until-script state, or its shell script.
 *
 * Programme ids below 255 (TINYINT clamp on MySQL).
 */
final class AnnouncementsTest extends TestCase
{
    /** A visitor who has answered the cookie notice ("essential only"), so it is not asking. */
    private const ANSWERED = ['ag_consent' => '{"v":1,"preferences":false,"analytics":false,"marketing":false}'];

    private const P = 92, Y = 9201, C = 9211, N = 9221;

    protected function setUp(): void
    {
        parent::setUp();
        \AfricaGates\Services\SupporterSpotlight::$ttl = 0;
        // The welcome card in the time-of-day voice: these tests find it by "Good …", and the
        // casual lines (Support\Greeting) are picked by date — so the suite would pass or fail
        // by the day it ran. GreetingTest owns the casual lines.
        DB::table('gates_settings')->insert(['key_name' => \AfricaGates\Support\Greeting::SETTING, 'value' => '0']);
        \AfricaGates\Support\Greeting::reset();
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::P, 'slug' => 'joy-award', 'title' => 'Joy Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::Y, 'programme_id' => self::P, 'year' => (int) date('Y'), 'status' => 'voting',
            'voting_open' => date('Y-m-d H:i:s', strtotime('-10 days')), 'voting_close' => date('Y-m-d H:i:s', strtotime('+5 days'))]);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::C, 'cycle_id' => self::Y, 'slug' => 'makers', 'title' => 'Best Maker']);
        DB::table('gates_nominees')->insert(['id' => self::N, 'name' => 'Ada Obi', 'category_id' => self::C, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        \AfricaGates\Services\SupporterSpotlight::$ttl = 60;
        parent::tearDown();
    }

    private function staff(array $over = []): int
    {
        $r = Announcements::save($over + ['title' => 'Voting closes Friday', 'line' => 'Two days left.', 'action_label' => 'Vote now',
                                          'action_url' => '/vote', 'audience' => 'everyone', 'frequency' => 'once'], null, 1);
        $this->assertTrue($r['ok'], (string) ($r['error'] ?? ''));
        Announcements::setStatus($r['id'], 'live');
        return $r['id'];
    }

    private function member(string $name = 'Bisi Ade', string $email = 'bisi@example.com'): int
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => $name, 'email' => $email, 'status' => 'active', 'email_verified' => 1, 'points' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $_SESSION['user_id'] = $uid;
        return $uid;
    }

    private function vote(string $email, int $nominee = self::N): void
    {
        DB::table('gates_votes')->insert(['nominee_id' => $nominee, 'category_id' => self::C, 'vote_type' => 'standard', 'weight' => 1, 'fraud_flag' => 0,
            'voter_email_hash' => VoteService::voterHash($email), 'voter_name' => '', 'show_name' => 0, 'voted_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
    }

    /** A new visit: thirty-one idle minutes later. */
    private function later(Carbon $t, int $minutes = 31): Carbon
    {
        return $t->copy()->addMinutes($minutes);
    }

    // ── delivery ─────────────────────────────────────────────────────────────────

    public function test_one_card_a_visit_and_never_where_somebody_is_doing_something(): void
    {
        $a = $this->staff(['title' => 'First']);
        $b = $this->staff(['title' => 'Second']);
        $t = Carbon::now();
        $first = Picker::pick('/awards', false, null, $t);
        $this->assertSame('First', $first['title']);
        $this->assertSame('First', Picker::pick('/discover', false, null, $t->copy()->addMinute())['title'] ?? null,
            'never a SECOND card in one visit — only the first again, while it has not been seen');
        Picker::shown($first['id']);
        $this->assertNull(Picker::pick('/discover', false, null, $t->copy()->addMinutes(2)), 'a second card in one visit');
        $this->assertSame('Second', Picker::pick('/discover', false, null, $this->later($t, 40))['title'], 'the next visit did not get the next card');

        $_SESSION = [];
        foreach (['/account/login', '/giving/an-appeal', '/pay/success', '/vote/verify', '/checkout', '/shop/checkout/x', '/nominate/joy-award'] as $p) {
            $this->assertNull(Picker::pick($p, false), "a card on $p");
        }
        $this->assertNull(Picker::pick('/vote/joy-award/1-x', true), 'a card over a ballot');
        $this->assertNotNull(Picker::pick('/awards', false), 'refusing those spent the visit');
        unset($a, $b);
    }

    public function test_a_page_fetched_ahead_spends_nothing(): void
    {
        $this->staff();
        $_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
        try {
            $this->assertNotNull(Picker::pick('/awards', false));
            $this->assertNotNull(Picker::pick('/awards', false));
        } finally {
            unset($_SERVER['HTTP_SEC_PURPOSE']);
        }
        $this->assertNotNull(Picker::pick('/awards', false), 'a hovered link spent the card');
    }

    public function test_frequencies_closing_and_the_overall_cap(): void
    {
        $t = Carbon::parse('2026-12-01 09:00:00');
        $daily = $this->staff(['title' => 'Daily', 'frequency' => 'daily']);
        $this->assertSame('Daily', Picker::pick('/awards', false, null, $t)['title']);
        $this->assertNull(Picker::pick('/awards', false, null, $this->later($t)), '"daily" shown twice in a day');
        $this->assertSame('Daily', Picker::pick('/awards', false, null, $t->copy()->addDay())['title']);

        $_SESSION = [];
        DB::table('gates_announcements')->update(['status' => 'paused']);
        $visit = $this->staff(['title' => 'Visit', 'frequency' => 'visit', 'person_cap' => 2]);
        $this->assertNotNull(Picker::pick('/awards', false, null, $t));
        $this->assertNotNull(Picker::pick('/awards', false, null, $this->later($t)));
        $this->assertNull(Picker::pick('/awards', false, null, $this->later($t, 90)), 'the per-person cap did not hold');

        // Closed: never again, though "visit" would allow it.
        $_SESSION = [];
        $c = Picker::pick('/awards', false, null, $t);
        Picker::closed($c['id']);
        $this->assertNull(Picker::pick('/awards', false, null, $this->later($t)), 'a closed card came back');

        // The overall cap: one drawing, for everybody.
        DB::table('gates_announcements')->update(['status' => 'paused']);
        $capped = $this->staff(['title' => 'Capped', 'max_shows' => '1']);
        $_SESSION = [];
        $this->assertSame('Capped', Picker::pick('/awards', false, null, $t)['title']);
        $_SESSION = [];
        $this->assertNull(Picker::pick('/awards', false, null, $t), 'the overall cap was overrun');
        $this->assertSame(1, (int) DB::table('gates_announcements')->where('id', $capped)->value('drawn'));
        unset($daily, $visit);
    }

    public function test_the_overall_cap_holds_when_another_visitor_spends_it_mid_choice(): void
    {
        $id = $this->staff(['title' => 'Last one', 'max_shows' => '1']);
        // Another visitor's request takes the last drawing between this one's list and its spend.
        Picker::$beforeSpend = static function (int $row): void {
            DB::table('gates_announcements')->where('id', $row)->update(['drawn' => 1]);
        };
        try {
            $this->assertNull(Picker::pick('/awards', false), 'a card drawn past its cap by a race');
        } finally {
            Picker::$beforeSpend = null;
        }
        $this->assertSame(1, (int) DB::table('gates_announcements')->where('id', $id)->value('drawn'));
    }

    public function test_a_member_closed_card_stays_closed_on_another_device(): void
    {
        $uid = $this->member();
        $this->staff(['title' => 'Hello', 'frequency' => 'daily']);
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'judging']);   // nothing personal but the welcome
        $t = Carbon::now();
        // The weekly welcome comes before a card for everybody; then the staff one.
        $this->assertStringStartsWith('Good ', Picker::pick('/awards', false, null, $t)['title']);
        $c = Picker::pick('/awards', false, null, $this->later($t));
        $this->assertSame('Hello', $c['title']);
        Picker::closed($c['id']);
        $_SESSION = ['user_id' => $uid];   // a new browser, the same account
        // Two days on: never the card that was closed.
        $later = $t->copy()->addDays(2);
        for ($i = 0; $i < 3; $i++) {
            $again = Picker::pick('/awards', false, null, $later->addMinutes(40));
            $this->assertNotSame('Hello', $again['title'] ?? null, 'closed on one device, shown on another');
        }
    }

    public function test_audiences(): void
    {
        $this->staff(['title' => 'For returning', 'audience' => 'returning', 'frequency' => 'visit', 'person_cap' => 9]);
        $this->staff(['title' => 'For this award', 'audience' => 'programme', 'programme_id' => (string) self::P, 'frequency' => 'visit', 'person_cap' => 9, 'priority' => '5']);
        $t = Carbon::now();
        $this->assertNull(Picker::pick('/awards', false, null, $t), 'a returning-visitor card on a first visit');
        $this->assertSame('For returning', Picker::pick('/awards', false, null, $this->later($t))['title']);
        $this->assertSame('For this award', Picker::pick('/vote/joy-award', false, null, $this->later($t, 62))['title'], 'the award page did not get its own card first');
        $this->assertSame('For returning', Picker::pick('/vote/other-award', false, null, $this->later($t, 93))['title'] ?? null, 'an award\'s card on another award\'s page');
    }

    private function holiday(string $slug, string $country = ''): void
    {
        DB::table('gates_holidays')->insert(['slug' => $slug, 'starts_on' => date('Y-m-d', strtotime('-1 day')), 'ends_on' => date('Y-m-d', strtotime('+1 day')),
            'country_code' => $country !== '' ? $country : null, 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        \AfricaGates\Services\HolidayTheme::forget();
    }

    public function test_welcome_back_is_the_lowest_personal_card_and_at_most_once_a_week(): void
    {
        $uid = $this->member();
        $this->vote('bisi@example.com');
        for ($i = 0; $i < 11; $i++) $this->vote("w$i@example.com");          // a real moment: her vote helped reach 10
        $this->staff(['title' => 'For members', 'audience' => 'members', 'frequency' => 'once']);
        $this->staff(['title' => 'For everyone', 'frequency' => 'visit', 'person_cap' => 9]);
        $t = Carbon::parse('2026-11-27 07:30:00');
        $order = [];
        for ($k = 0; $k < 4; $k++) $order[] = Picker::pick('/awards', false, null, $t->copy()->addMinutes(40 * $k))['title'] ?? null;
        $this->assertSame(['Your vote helped Ada Obi reach 10 supporters', 'For members', 'Good morning, Bisi', 'For everyone'], $order,
            'welcome back took the slot from a real moment or a card aimed at her');

        // Seven days by default: not again on day six, again on day seven.
        $seen = static fn (Carbon $at) => array_filter([Picker::pick('/awards', false, null, $at)['title'] ?? null], fn ($x) => str_starts_with((string) $x, 'Good '));
        $this->assertSame([], $seen($t->copy()->addDays(6)), 'welcome back within the week');
        $this->assertCount(1, $seen($t->copy()->addDays(7)));

        // The setting decides, with a floor.
        DB::table('gates_settings')->insert(['key_name' => PersonalMoments::SETTING_WELCOME_DAYS, 'value' => '0']);
        $this->assertSame(1, PersonalMoments::welcomeDays(), 'a 0 in settings');
        DB::table('gates_settings')->where('key_name', PersonalMoments::SETTING_WELCOME_DAYS)->update(['value' => '30']);
        $this->assertSame(30, PersonalMoments::welcomeDays());
        unset($uid);
    }

    public function test_the_season_reaches_visitors_who_are_not_signed_in_without_a_name_below_aimed_cards(): void
    {
        $this->holiday('christmas');
        $this->holiday('independence-ng', 'NG');                             // country-scoped: unknown for a visitor
        $this->staff(['title' => 'For first-timers', 'audience' => 'first', 'frequency' => 'once']);
        $this->staff(['title' => 'For everyone', 'frequency' => 'visit', 'person_cap' => 9]);
        $t = Carbon::now();
        $this->assertSame('For first-timers', Picker::pick('/awards', false, null, $t)['title'], 'the season above a card aimed at them');
        $second = Picker::pick('/awards', false, null, $this->later($t, 40));
        $this->assertSame('Merry Christmas', $second['title'], 'the season did not reach a visitor, or carried a name');
        $this->assertStringContainsString('xmas-tree', (string) $second['art']);
        $this->assertSame('For everyone', Picker::pick('/awards', false, null, $this->later($t, 80))['title'], 'the greeting twice to one visitor');
        $_SESSION = [];
        $this->assertNull(Picker::pick('/account/login', false), 'a greeting on a sign-in page');

        // Signed in: by name, the member's own greeting.
        $_SESSION = [];
        $this->member('Bisi Ade', 'bisi2@example.com');
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'judging']);
        // A first visit for them too, so the card aimed at first-timers still comes first; the season follows, by name.
        $this->assertSame('For first-timers', Picker::pick('/awards', false, null, $t)['title'] ?? null);
        $this->assertSame('Merry Christmas, Bisi', Picker::pick('/awards', false, null, $this->later($t, 40))['title'] ?? null);
    }

    // ── personal moments ─────────────────────────────────────────────────────────

    public function test_personal_moments_are_facts_and_never_about_money(): void
    {
        $uid = $this->member('Bisi Ade', 'bisi@example.com');
        $this->vote('bisi@example.com');
        for ($i = 0; $i < 11; $i++) $this->vote("p$i@example.com");
        // Bisi brought three people through her own link.
        $rid = (int) DB::table('gates_vote_recruits')->insertGetId(['code' => 'joyjoy12', 'email_hash' => VoteService::voterHash('bisi@example.com'), 'nominee_id' => self::N, 'created_at' => date('Y-m-d H:i:s')]);
        foreach (['p0', 'p1', 'p2'] as $p) DB::table('gates_vote_recruit_credits')->insert(['recruit_id' => $rid, 'voter_hash' => VoteService::voterHash("$p@example.com"), 'vote_ref' => 'x', 'created_at' => date('Y-m-d H:i:s')]);

        $at = Carbon::parse('2026-11-27 07:30:00');   // 08:30 in Lagos
        $m = PersonalMoments::forUser($uid, $at);
        $titles = array_column($m, 'title');
        $this->assertContains('You brought 3 people to vote', $titles);
        $this->assertContains('Your vote helped Ada Obi reach 10 supporters', $titles, 'not the threshold the public count passed');
        $m[] = PersonalMoments::welcome($uid, $at);
        $this->assertSame('Good morning, Bisi', end($m)['title'], 'not by Lagos time and name');
        foreach ($m as $c) {
            $this->assertDoesNotMatchRegularExpression('/₦|naira|pay|paid|buy|bought|donat|money|points/i', $c['title'] . ' ' . implode(' ', $c['paras']) . ' ' . $c['cta'],
                'a feel-good card about money: ' . $c['title']);
        }

        // A result only once it is announced.
        $iss = (int) DB::table('gates_recognition_issuers')->insertGetId(['issuer_type' => 'organisation', 'name' => 'Joy', 'programme_id' => self::P,
            'verified_at' => date('Y-m-d H:i:s'), 'verified_basis' => 'platform_count', 'created_at' => date('Y-m-d H:i:s')]);
        DB::table('gates_recognitions')->insert(['issuer_id' => $iss, 'recipient_nominee_id' => self::N, 'recipient_name' => 'Ada Obi', 'kind' => 'award', 'standing' => 'winner',
            'title' => 'Winner', 'citation' => 'x', 'issued_at' => date('Y-m-d H:i:s'), 'reference' => 'AGR-j-1', 'visibility' => 'public', 'cycle_id' => self::Y,
            'category_id' => self::C, 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertNotContains('Ada Obi won Best Maker', array_column(PersonalMoments::forUser($uid), 'title'), 'an unannounced result');
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['status' => 'results']);
        $first = PersonalMoments::forUser($uid)[0];
        $this->assertSame('Ada Obi won Best Maker', $first['title'], 'an announced result is not the first thing said');

        // Each moment once.
        $t = Carbon::now();
        $this->assertSame('Ada Obi won Best Maker', Picker::pick('/awards', false, null, $t)['title']);
        $this->assertNotSame('Ada Obi won Best Maker', Picker::pick('/awards', false, null, $this->later($t))['title'] ?? '', 'a moment shown twice');
    }

    // ── counts ───────────────────────────────────────────────────────────────────

    public function test_counts_are_for_drawn_cards_once_each_and_only_with_consent(): void
    {
        $id = $this->staff();
        $c = Picker::pick('/awards', false);
        $this->assertFalse(Picker::event('m000000000000', 'shown'), 'counted a card this session never drew');
        $this->assertTrue(Picker::event($c['id'], 'shown'));
        $this->assertFalse(Picker::event($c['id'], 'shown'), 'one showing counted twice');
        $this->assertTrue(Picker::event($c['id'], 'pressed'));
        $this->assertSame(['shown' => 1, 'pressed' => 1, 'closed' => 0], Announcements::results(Announcements::key($id))['totals']);

        $send = function (array $headers) use ($c) {
            $_SESSION['csrf_token'] = 'tok';
            $req = (new ServerRequestFactory())->createServerRequest('POST', 'https://ag.test/notice/event', ['REMOTE_ADDR' => '10.4.4.4'])
                ->withParsedBody(['_token' => 'tok', 'id' => $c['id'], 'event' => 'closed']);
            foreach ($headers as $h => $v) $req = $req->withHeader($h, $v);
            return \Tests\Support\TestApp::build()->handle($req);
        };
        $this->assertSame(204, $send(['Sec-GPC' => '1'])->getStatusCode());
        $this->assertSame(0, Announcements::results(Announcements::key($id))['totals']['closed'], 'counted somebody who said no');
        $send([]);
        $this->assertSame(1, Announcements::results(Announcements::key($id))['totals']['closed']);
        $this->assertSame(0, DB::table('gates_announcement_stats')->whereNotIn('ann_key', [Announcements::key($id)])->count());
    }

    // ── staff ────────────────────────────────────────────────────────────────────

    public function test_staff_input_is_checked_and_times_are_lagos(): void
    {
        $this->assertStringContainsString('path on this site', Announcements::validate(['title' => 'x', 'action_label' => 'Go', 'action_url' => 'javascript:alert(1)'])['error']);
        $this->assertStringContainsString('both', Announcements::validate(['title' => 'x', 'action_label' => 'Go'])['error']);
        $this->assertStringContainsString('cannot see', Announcements::validate(['title' => 'x', 'image' => '/uploads/a.jpg'])['error']);
        $this->assertStringContainsString('award', Announcements::validate(['title' => 'x', 'audience' => 'programme'])['error']);
        $v = Announcements::validate(['title' => '<b>Hi</b>', 'starts_at' => '2026-12-24T09:00', 'ends_at' => '2026-12-26T09:00']);
        $this->assertSame('Hi', $v['row']['title']);
        $this->assertSame('2026-12-24 08:00:00', $v['row']['starts_at'], 'a Lagos time stored as if it were UTC');
        $this->assertStringContainsString('after it starts', Announcements::validate(['title' => 'x', 'starts_at' => '2026-12-24T09:00', 'ends_at' => '2026-12-24T08:00'])['error']);
    }

    public function test_the_admin_pages_render_and_the_preview_is_the_public_card(): void
    {
        $id = $this->staff(['title' => 'Merry Christmas', 'art' => 'xmas-tree']);
        $adm = (int) DB::table('gates_admins')->insertGetId(['email' => 'annc@render.test', 'name' => 'A', 'role' => 'admin', 'is_active' => 1]);
        $s = ['admin_id' => $adm, 'admin_role' => 'admin', 'admin_name' => 'A'];
        $this->assertStringContainsString('Merry Christmas', ChromeRender::html('/admin/announcements', $s));
        $this->assertStringContainsString('src="/admin/announcements/' . $id . '/preview"', ChromeRender::html('/admin/announcements/' . $id, $s));
        $p = ChromeRender::html('/admin/announcements/' . $id . '/preview', $s);
        $this->assertStringContainsString('class="ag-popup ag-popup--card', $p);
        $this->assertStringContainsString('xmas-tree', $p, 'the illustration staff chose is theirs, not replaced by the 3D set');
        $this->assertStringContainsString('data-annc-preview open', $p, 'the preview is drawn open, in the frame');
        $this->assertStringNotContainsString('data-annc-id', $p, 'the preview would be bound and spend memory');
        $this->assertTrue(\AfricaGates\Admin\Support\Permissions::canOpen('editor', '/admin/announcements'));
        $this->assertFalse(\AfricaGates\Admin\Support\Permissions::canOpen('moderator', '/admin/announcements'), 'a gate wider than content');
    }

    // ── the dialog ───────────────────────────────────────────────────────────────

    public function test_no_card_while_the_cookie_notice_is_asking_and_the_visits_card_is_not_spent_there(): void
    {
        // It happened: the card opened OVER the notice on a visitor's first page, two overlays
        // at once — and, drawn behind it, it spent the visit's one card where nobody read it.
        $this->staff(['title' => 'Hello there']);
        $first = ChromeRender::html('/awards');
        $this->assertStringContainsString('ag-consent', $first, 'the notice is asking on this page');
        $this->assertStringNotContainsString('data-annc-id', $first, 'a card stacked on the cookie notice');
        $this->assertStringContainsString('Hello there', ChromeRender::html('/privacy', [], self::ANSWERED),
            'once they have answered, the next page still gets the card: none was spent behind the notice');
    }

    public function test_a_card_left_before_it_opened_is_still_owed_and_seen_means_shown(): void
    {
        $this->staff(['title' => 'Hello there']);
        $first = \AfricaGates\Services\Announcements\Picker::pick('/awards', false);
        $this->assertNotNull($first);
        $again = \AfricaGates\Services\Announcements\Picker::pick('/privacy', false);
        $this->assertSame($first['id'], $again['id'] ?? null, 'left before its delay, it was never seen: the next page owes it');
        $this->assertSame(\AfricaGates\Services\Announcements\Picker::DELAY, $again['delay']);
        $this->assertSame(1, (int) DB::table('gates_announcements')->value('drawn'), 'owed is not drawn again against the cap');

        \AfricaGates\Services\Announcements\Picker::shown($first['id']);   // announce.js opened it
        $this->assertNull(\AfricaGates\Services\Announcements\Picker::pick('/about', false), 'shown: the visit has had its card');

        // Owed only while it is still a card they would be given: staff pausing it ends that.
        $_SESSION = [];
        $id = (int) DB::table('gates_announcements')->value('id');
        DB::table('gates_announcements')->update(['drawn' => 0]);
        $this->assertNotNull(\AfricaGates\Services\Announcements\Picker::pick('/awards', false));
        \AfricaGates\Services\Announcements\Announcements::setStatus($id, 'paused');
        $this->assertNull(\AfricaGates\Services\Announcements\Picker::pick('/privacy', false), 'a paused card was still owed');
    }

    public function test_the_card_is_a_labelled_dialog_hidden_until_its_shell_script_shows_it(): void
    {
        $this->staff(['title' => 'Hello there', 'later_label' => 'Not now']);
        $html = ChromeRender::html('/awards', [], self::ANSWERED);
        // A real <dialog>, drawn CLOSED (no `open`): announce.js opens it with showModal(), which
        // makes the page inert — the old div only looked modal (docs/handoff/PHASE-POPUP-CARDS.md).
        $this->assertMatchesRegularExpression('~<dialog class="ag-popup ag-popup--card ag-popup--green ag-popup--k-staff"\s+aria-labelledby="ag-popup-h"[^>]*data-annc data-annc-id="m[a-f0-9]{12}" data-annc-delay="\d+" closedby="any">~', $html);
        $this->assertDoesNotMatchRegularExpression('~<dialog[^>]*data-annc [^>]*\bopen\b~', $html, 'drawn open, it would show before its delay and with no script');
        $this->assertStringContainsString('<h2 class="ag-popup__h" id="ag-popup-h" tabindex="-1">Hello there</h2>', $html, 'focus lands on the headline, so it is read first');
        $this->assertStringContainsString('/assets/img/popup/megaphone.webp', $html, 'no picture chosen: the owner\'s megaphone');
        $this->assertStringContainsString('aria-label="Close the announcement"', $html);
        $this->assertStringContainsString('data-annc-later>Not now</button>', $html);
        $this->assertMatchesRegularExpression('~announce\.js[^"]*" data-nav="shell"~', $html);
        $js = ChromeRender::source('public/assets/js/announce.js');
        $this->assertStringContainsString("document.addEventListener('ag:load'", $js);
        $this->assertStringContainsString("document.addEventListener('ag:unload'", $js);
        $this->assertStringContainsString('dlg.showModal()', $js);
        $this->assertStringContainsString("addEventListener('cancel'", $js, 'Esc must animate the close, not vanish');
        $this->assertStringContainsString("'ag-annc-closed'", $js);
        $this->assertContains('ag-annc-closed', array_column(\AfricaGates\Support\CookieRegistry::storage(), 'key'), 'a storage key nobody declared');
    }
}
