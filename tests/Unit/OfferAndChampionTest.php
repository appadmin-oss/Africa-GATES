<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\DailyChampion;
use AfricaGates\Services\OfferLink;
use AfricaGates\Services\SpotlightMail;
use AfricaGates\Services\SupporterSpotlight;
use AfricaGates\Services\VoteService;
use AfricaGates\Support\AwardCampaign;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use Tests\Support\ChromeRender;
use Tests\TestCase;

/**
 * THE OFFER PAGE AND THE CHAMPION OF THE DAY, ANNOUNCED (owner, 17 Nov 2026: "create an our
 * offer page … they get the gift if they become champion of the day. The champion is announced
 * at the end of the day and is shareable. Once they vote, a link is sent with all the possible
 * benefits"; decided: most votes wins, the gift is claimed by contacting us, and the page shows
 * only what the award's settings say).
 *
 * What these try to break: a champion announced before the day's payments have settled, or
 * rewritten afterwards; a tie given to whoever came last; the gift given twice to one person in
 * a campaign; a claim code that can be made up; somebody else's claim code shown to a stranger;
 * a personal link whose signature is not checked; a section of promises drawn when the host
 * wrote nothing; a link in the settings that runs script; the sandbox announced.
 *
 * Ids below 255 (TINYINT clamp on MySQL); one ballot row per vote.
 */
final class OfferAndChampionTest extends TestCase
{
    private const P = 96, Y = 9601, C = 9611, A = 9621, B = 9622;

    protected function setUp(): void
    {
        parent::setUp();
        SupporterSpotlight::$ttl = 0;
        DB::table('gates_award_programmes')->insertOrIgnore(['id' => self::P, 'slug' => 'offer-award', 'title' => 'Offer Award', 'is_active' => 1]);
        DB::table('gates_award_cycles')->insertOrIgnore(['id' => self::Y, 'programme_id' => self::P, 'year' => 2026, 'status' => 'voting',
            'voting_open' => '2026-11-01 00:00:00', 'voting_close' => '2026-12-20 00:00:00']);
        DB::table('gates_award_categories')->insertOrIgnore(['id' => self::C, 'cycle_id' => self::Y, 'slug' => 'teachers', 'title' => 'Best Teacher']);
        DB::table('gates_nominees')->insert(['id' => self::A, 'name' => 'Chiamaka Eze', 'category_id' => self::C, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
        DB::table('gates_nominees')->insert(['id' => self::B, 'name' => 'Ibrahim Musa', 'category_id' => self::C, 'status' => 'approved', 'vote_count' => 0, 'organic_vote_count' => 0]);
    }

    protected function tearDown(): void
    {
        SupporterSpotlight::$ttl = 60;
        Carbon::setTestNow();
        unset($_SESSION['vote_cast'], $_SESSION['vote_key']);
        parent::tearDown();
    }

    /** A time in Lagos, in the app's zone. */
    private function lagos(string $at): Carbon
    {
        return Carbon::parse($at, 'Africa/Lagos')->setTimezone(\AfricaGates\Support\Clock::timezone());
    }

    private function order(string $email, int $votes, int $nominee, string $lagosAt, string $name = ''): int
    {
        $at = $this->lagos($lagosAt)->toDateTimeString();
        $id = (int) DB::table('gates_donations')->insertGetId(['donor_name' => 'Supporter', 'donor_email' => $email, 'amount_naira' => $votes * 200,
            'status' => 'confirmed', 'payment_ref' => 'oc-' . bin2hex(random_bytes(5)), 'tier' => 'paid-vote', 'created_at' => $at]);
        for ($i = 0; $i < $votes; $i++) {
            DB::table('gates_votes')->insert(['nominee_id' => $nominee, 'category_id' => self::C, 'vote_type' => 'paid', 'weight' => 1,
                'voter_email_hash' => 'paidvote:' . $id . ':' . bin2hex(random_bytes(5)), 'donation_id' => $id, 'voter_name' => $name, 'show_name' => $name !== '' ? 1 : 0,
                'voted_at' => $at]);
        }
        return $id;
    }

    private function campaign(array $doc): void
    {
        DB::table('gates_award_programmes')->where('id', self::P)->update(['campaign_json' => json_encode($doc)]);
    }

    // ── the announcement ────────────────────────────────────────────────────────

    public function test_the_day_is_announced_the_morning_after_and_never_rewritten(): void
    {
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        $this->order('bola@example.test', 3, self::B, '2026-11-16 22:00:00', 'Bola Ade');

        // Both halves of the rule, each on its own: which days are due, and the seal's own check.
        $this->assertSame(['2026-11-12', '2026-11-13', '2026-11-14'], DailyChampion::due($this->lagos('2026-11-16 08:59:00')));
        $this->assertSame(['2026-11-13', '2026-11-14', '2026-11-15'], DailyChampion::due($this->lagos('2026-11-16 09:00:00')));
        $this->assertNull(DailyChampion::seal(self::P, self::Y, '2026-11-16', $this->lagos('2026-11-17 08:59:00')), 'sealed before the payments had the night to settle');
        $this->assertSame(0, DailyChampion::sweep($this->lagos('2026-11-16 23:30:00')), 'announced while the day was still running');
        $this->assertSame(0, DailyChampion::sweep($this->lagos('2026-11-17 08:59:00')), 'announced before the payments had the night to settle');
        $this->assertSame(1, DailyChampion::sweep($this->lagos('2026-11-17 09:01:00')));
        $d = DailyChampion::day(self::Y, '2026-11-16');
        $this->assertSame('Ada Obi', $d->display);
        $this->assertSame(5, (int) $d->votes);
        $this->assertSame('Chiamaka Eze', $d->backing);

        // A refund afterwards does not quietly hand the announced day to somebody else.
        DB::table('gates_donations')->where('donor_email', 'ada@example.test')->update(['refunded_at' => date('Y-m-d H:i:s')]);
        $this->assertSame(0, DailyChampion::sweep($this->lagos('2026-11-17 12:00:00')));
        $this->assertSame('Ada Obi', DailyChampion::day(self::Y, '2026-11-16')->display, 'an announced day rewritten');
    }

    public function test_a_tie_goes_to_whoever_got_there_first_and_the_gift_is_given_once(): void
    {
        $this->order('late@example.test', 4, self::A, '2026-11-15 20:00:00', 'Late Lade');
        $this->order('early@example.test', 4, self::B, '2026-11-15 08:00:00', 'Early Ebi');
        $this->order('early@example.test', 6, self::B, '2026-11-16 09:30:00', 'Early Ebi');
        DailyChampion::sweep($this->lagos('2026-11-17 10:00:00'));

        $d15 = DailyChampion::day(self::Y, '2026-11-15');
        $d16 = DailyChampion::day(self::Y, '2026-11-16');
        $this->assertSame('Early Ebi', $d15->display, 'a tie given to whoever came last');
        $this->assertSame(1, (int) $d15->gift);
        $this->assertSame('Early Ebi', $d16->display);
        $this->assertSame(0, (int) $d16->gift, 'the gift given twice to one person in a campaign');
    }

    public function test_the_sandbox_is_never_announced(): void
    {
        DB::table('gates_award_programmes')->where('id', self::P)->update(['is_active' => 0]);
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        $this->assertSame(0, DailyChampion::sweep($this->lagos('2026-11-17 10:00:00')));
    }

    public function test_somebody_who_asked_off_the_spotlight_is_unnamed_on_past_days_too(): void
    {
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        DailyChampion::sweep($this->lagos('2026-11-17 10:00:00'));
        DB::table('gates_spotlight_hidden')->insert(['person_key' => VoteService::voterHash('ada@example.test'), 'created_at' => date('Y-m-d H:i:s')]);
        $this->assertNull(DailyChampion::day(self::Y, '2026-11-16')->display);
        $html = ChromeRender::html('/vote/offer-award/champion/2026-11-16');
        $this->assertStringNotContainsString('Ada Obi', $html);
        $this->assertStringContainsString('A proud supporter', $html);
    }

    // ── the claim ───────────────────────────────────────────────────────────────

    public function test_a_claim_code_checks_out_and_cannot_be_made_up(): void
    {
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        DailyChampion::sweep($this->lagos('2026-11-17 10:00:00'));
        $d = DailyChampion::day(self::Y, '2026-11-16');
        $code = DailyChampion::code($d);
        $this->assertNotNull(DailyChampion::byCode($code));
        $this->assertNotNull(DailyChampion::byCode(strtolower($code)), 'a code typed in lower case refused');
        $this->assertNull(DailyChampion::byCode('CD' . $d->id . '-0000000000'));

        $ok = ChromeRender::page('/champions/' . $code);
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertStringContainsString('This claim is genuine', (string) $ok->getBody());
        $this->assertStringContainsString('carries the champion’s gift', (string) $ok->getBody());
        $this->assertSame(404, ChromeRender::page('/champions/CD' . $d->id . '-0000000000')->getStatusCode());
    }

    public function test_only_the_champion_is_shown_the_code_and_how_to_claim(): void
    {
        $this->campaign(['claim_contact' => '0803 123 4567', 'champion_gifts' => ['Seven-day CACENTRE guest membership']]);
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        DailyChampion::sweep($this->lagos('2026-11-17 10:00:00'));
        $code = DailyChampion::code(DailyChampion::day(self::Y, '2026-11-16'));

        $public = ChromeRender::html('/vote/offer-award/champion/2026-11-16');
        $this->assertStringContainsString('Ada Obi, Champion of the Day', $public);
        $this->assertStringNotContainsString($code, $public, 'a stranger shown the claim code');
        $this->assertStringContainsString('/vote/offer-award/champion/2026-11-16.png', $public, 'no card for the link preview');

        $mine = ChromeRender::html(OfferLink::path('offer-award', VoteService::voterHash('ada@example.test')) === '' ? '' : '/vote/offer-award/champion/2026-11-16?' . parse_url(OfferLink::path('offer-award', VoteService::voterHash('ada@example.test')), PHP_URL_QUERY));
        $this->assertStringContainsString($code, $mine);
        $this->assertStringContainsString('https://wa.me/2348031234567', $mine, 'a local number not turned into the form WhatsApp needs');
        $this->assertStringContainsString('Seven-day CACENTRE guest membership', $mine);

        // A forged signature is somebody else's link: nothing personal.
        $forged = ChromeRender::html('/vote/offer-award/champion/2026-11-16?k=' . VoteService::voterHash('ada@example.test') . '&s=0000000000000000');
        $this->assertStringNotContainsString($code, $forged);

        $png = ChromeRender::page('/vote/offer-award/champion/2026-11-16.png');
        $this->assertSame(200, $png->getStatusCode());
        $this->assertSame('image/png', $png->getHeaderLine('Content-Type'));
    }

    public function test_the_champion_email_carries_the_announcement_and_the_code(): void
    {
        $this->campaign(['claim_contact' => 'claims@example.test', 'champion_gifts' => ['A training opportunity']]);
        $this->order('ada@example.test', 5, self::A, '2026-11-16 10:00:00', 'Ada Obi');
        DailyChampion::sweep($this->lagos('2026-11-17 10:00:00'));
        $row = DailyChampion::day(self::Y, '2026-11-16');
        $prog = DB::table('gates_award_programmes')->where('id', self::P)->first();
        [, , $plain] = SpotlightMail::compose('champion', ['key' => $row->person_key, 'name' => 'Ada Obi', 'votes' => 5, 'for' => 'Chiamaka Eze', 'row' => $row],
            $prog, AwardCampaign::of($prog), 'https://ag.test');
        $this->assertStringContainsString('https://ag.test/vote/offer-award/champion/2026-11-16', $plain);
        $this->assertStringContainsString(DailyChampion::code($row), $plain);
        $this->assertStringContainsString('claims@example.test', $plain);
        $this->assertStringContainsString('A training opportunity', $plain);
    }

    // ── the offer page ──────────────────────────────────────────────────────────

    public function test_the_page_promises_only_what_the_award_wrote(): void
    {
        $bare = ChromeRender::html('/vote/offer-award/offer');
        $this->assertStringContainsString('What you get for voting', $bare);
        foreach (['Where your vote goes', 'The more you vote, the more you get', 'The Champion’s gift', 'Community Opportunity Award', 'Give to the project', 'How we keep track of the money'] as $s) {
            $this->assertStringNotContainsString($s, $bare, '"' . $s . '" drawn with nothing written');
        }

        $this->campaign(['beneficiary' => 'CACENTRE', 'share_pct' => 30, 'champion_gifts' => ['Seven-day CACENTRE guest membership'],
            'mobiliser_gifts' => ['A training opportunity'], 'ladder' => [['votes' => 5, 'benefit' => 'A learning resource']],
            'opportunity' => 'Judged by a panel.', 'capital_title' => 'Ogidi Omo', 'capital_note' => 'Targets, not commitments.', 'capital_url' => '/giving',
            'accountability' => 'Reported monthly.']);
        $full = ChromeRender::html('/vote/offer-award/offer');
        foreach (['The more you vote, the more you get', 'A learning resource', 'Seven-day CACENTRE guest membership', 'A training opportunity', 'Community Opportunity Award',
                  'Ogidi Omo', 'href="/giving"', 'Reported monthly.'] as $s) {
            $this->assertStringContainsString($s, $full, $s . ' missing');
        }
    }

    public function test_the_personal_link_shows_their_own_standing_and_only_when_signed(): void
    {
        $this->campaign(['ladder' => [['votes' => 3, 'benefit' => 'A learning resource'], ['votes' => 10, 'benefit' => 'A guest pass']]]);
        $this->order('ada@example.test', 4, self::A, '2026-11-16 10:00:00');
        $link = OfferLink::path('offer-award', VoteService::voterHash('ada@example.test'));
        $html = ChromeRender::html($link);
        $this->assertStringContainsString('You’ve given 4 votes in Offer Award', $html);
        $this->assertStringContainsString('6 more votes unlock A guest pass', $html);
        $this->assertMatchesRegularExpression('#is-got.*?A learning resource.*?Unlocked#s', $html);
        $forged = ChromeRender::html('/vote/offer-award/offer?k=' . VoteService::voterHash('ada@example.test') . '&s=0000000000000000');
        $this->assertStringNotContainsString('You’ve given', $forged, 'an unsigned key read somebody\'s standing');
    }

    public function test_the_ballot_hands_a_free_voter_their_own_link(): void
    {
        // This page asks the real clock whether voting is open; the fixture's own close is a fixed date.
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['voting_close' => date('Y-m-d H:i:s', time() + 7 * 86400)]);
        $_SESSION['vote_cast'][self::A] = time();
        $_SESSION['vote_key'] = VoteService::voterHash('voter@example.test');
        DB::table('gates_votes')->insert(['nominee_id' => self::A, 'category_id' => self::C, 'vote_type' => 'standard', 'weight' => 1,
            'voter_email_hash' => VoteService::voterHash('voter@example.test'), 'voter_name' => 'V', 'show_name' => 0, 'voted_at' => date('Y-m-d H:i:s')]);
        $html = ChromeRender::html('/vote/offer-award/' . self::A . '-chiamaka-eze', ['vote_cast' => [self::A => time()], 'vote_key' => VoteService::voterHash('voter@example.test')]);
        $this->assertStringContainsString(htmlspecialchars(OfferLink::path('offer-award', VoteService::voterHash('voter@example.test'))), $html);
    }

    public function test_a_link_in_the_settings_cannot_run_script(): void
    {
        $this->assertSame('/gift/ogidi-omo', AwardCampaign::safeUrl('/gift/ogidi-omo'));
        $this->assertSame('https://example.org/give', AwardCampaign::safeUrl('https://example.org/give'));
        foreach (['javascript:alert(1)', '//evil.example/x', 'http://plain.example', 'data:text/html,x'] as $bad) {
            $this->assertSame('', AwardCampaign::safeUrl($bad), $bad . ' accepted');
        }
        $this->assertNotNull(AwardCampaign::save(self::P, ['capital_url' => 'javascript:alert(1)']), 'a script link saved');
        $this->assertNull(AwardCampaign::claimLink(['claim_contact' => 'javascript:alert(1)']));
        $this->assertSame('mailto:claims@example.test', AwardCampaign::claimLink(['claim_contact' => 'claims@example.test'])['href']);

        $this->assertNull(AwardCampaign::save(self::P, ['champion_gifts' => "One\n\nTwo\n", 'mobiliser_gifts' => '']));
        $this->assertSame(['One', 'Two'], AwardCampaign::forProgramme(self::P)['champion_gifts']);
    }

    // ── the week and the award (owner, 17 Nov 2026: "champion donor of the day, week and
    //    award"; prizes tied to the champions, a ranking and never a draw) ─────────────────

    public function test_the_week_is_announced_on_monday_morning_and_its_prize_is_its_own(): void
    {
        // Week 46 of 2026: Monday 9 to Sunday 15 November, West Africa Time.
        $this->order('ada@example.test', 3, self::A, '2026-11-09 10:00:00', 'Ada Obi');
        $this->order('bola@example.test', 5, self::B, '2026-11-11 12:00:00', 'Bola Ade');
        $this->order('ada@example.test', 4, self::A, '2026-11-15 21:00:00', 'Ada Obi');
        $this->order('bola@example.test', 9, self::B, '2026-11-16 07:00:00', 'Bola Ade'); // the NEXT week

        $this->assertSame(['2026-W44', '2026-W45'], DailyChampion::dueWeeks($this->lagos('2026-11-16 08:59:00')));
        $this->assertSame(['2026-W45', '2026-W46'], DailyChampion::dueWeeks($this->lagos('2026-11-16 09:00:00')));
        $this->assertNull(DailyChampion::seal(self::P, self::Y, '2026-W46', $this->lagos('2026-11-16 08:59:00')), 'the week announced before Monday morning');
        DailyChampion::sweep($this->lagos('2026-11-16 09:01:00'));

        $w = DailyChampion::day(self::Y, '2026-W46');
        $this->assertNotNull($w, 'no Champion of the Week');
        $this->assertSame('week', $w->kind);
        $this->assertSame('Ada Obi', $w->display, 'a vote cast after Sunday midnight counted in the week');
        $this->assertSame(7, (int) $w->votes);
        $this->assertSame('Champion of the Week', $w->title);
        $this->assertSame('the week of 9 November 2026', $w->date_words);
        // Ada was also Champion of the Day on the 15th: each kind's gift is its own.
        $d = DailyChampion::day(self::Y, '2026-11-15');
        $this->assertSame('Ada Obi', $d->display);
        $this->assertSame(1, (int) $d->gift);
        $this->assertSame(1, (int) $w->gift, 'the day\'s gift used up the week\'s prize');

        $this->campaign(['week_gifts' => ['A scholarship to study tech, business, music or media at CACENTRE']]);
        $html = ChromeRender::html('/vote/offer-award/champion/2026-W46');
        $this->assertStringContainsString('Ada Obi, Champion of the Week', $html);
        $this->assertStringContainsString('The week of 9 November 2026', $html);
        $this->assertSame(200, ChromeRender::page('/vote/offer-award/champion/2026-W46.png')->getStatusCode());
        $this->assertSame(404, ChromeRender::page('/vote/offer-award/champion/2026-W47')->getStatusCode(), 'an unannounced week drawn');
        $check = (string) ChromeRender::page('/champions/' . DailyChampion::code($w))->getBody();
        $this->assertStringContainsString('Ada Obi was Champion of the Week in Offer Award for the week of 9 November 2026', $check);
    }

    public function test_the_award_is_announced_the_morning_after_voting_closes(): void
    {
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['voting_close' => $this->lagos('2026-11-20 17:00:00')->toDateTimeString()]);
        $this->order('ada@example.test', 5, self::A, '2026-11-18 10:00:00', 'Ada Obi');
        $this->order('bola@example.test', 8, self::B, '2026-11-19 10:00:00', 'Bola Ade');
        $this->order('ada@example.test', 6, self::A, '2026-11-20 18:00:00', 'Ada Obi'); // after the close

        $this->assertNull(DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2026-11-20 23:00:00')), 'announced the night voting closed');
        $this->assertNull(DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2026-11-21 08:59:00')), 'announced before nine in the morning');
        $a = DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2026-11-21 09:00:00'));
        $this->assertNotNull($a);
        $this->assertSame('Bola Ade', $a->display, 'a vote cast after the close decided the award');
        $this->assertSame(8, (int) $a->votes);
        $this->assertSame('Champion of the Award', $a->title);
        $this->assertNull(DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2026-11-22 09:00:00')), 'the award sealed twice');

        $this->campaign(['award_gifts' => ['A ₦1.5m scholarship for your child'], 'claim_contact' => 'claims@example.test']);
        $html = ChromeRender::html('/vote/offer-award/champion/award');
        $this->assertStringContainsString('Bola Ade, Champion of the Award', $html);
        $prog = DB::table('gates_award_programmes')->where('id', self::P)->first();
        [$subject, , $plain] = SpotlightMail::compose('champion', ['key' => $a->person_key, 'name' => 'Bola Ade', 'votes' => 8, 'for' => 'Ibrahim Musa', 'row' => $a],
            $prog, AwardCampaign::of($prog), 'https://ag.test');
        $this->assertSame('You are Offer Award’s Champion of the Award', $subject);
        $this->assertStringContainsString('Your prize as Champion of the Award:', $plain);
        $this->assertStringContainsString('A ₦1.5m scholarship for your child', $plain);
        $this->assertStringContainsString('https://ag.test/vote/offer-award/champion/award', $plain);
        $this->assertStringContainsString(DailyChampion::code($a), $plain);
    }

    public function test_an_award_with_no_close_is_never_announced(): void
    {
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['voting_close' => null]);
        $this->order('ada@example.test', 5, self::A, '2026-11-18 10:00:00', 'Ada Obi');
        $this->assertNull(DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2027-06-01 10:00:00')));
    }

    public function test_the_prizes_are_shown_against_the_champion_who_wins_them(): void
    {
        $bare = ChromeRender::html('/vote/offer-award/offer');
        $this->assertStringNotContainsString('What you can win', $bare, 'a prize list drawn with nothing written');
        $this->assertStringContainsString('Champion of the Week', $bare, 'the week\'s rule missing');
        $this->assertStringContainsString('Champion of the Award', $bare, 'the award\'s rule missing');

        $this->assertNull(AwardCampaign::save(self::P, ['champion_gifts' => "Africa GATES souvenirs\nA funfair ticket",
            'week_gifts' => 'A scholarship to study tech, business, music or media at CACENTRE', 'award_gifts' => 'A ₦1.5m scholarship for your child']));
        $html = ChromeRender::html('/vote/offer-award/offer');
        $this->assertStringContainsString('What you can win', $html);
        $this->assertMatchesRegularExpression('#Champion of the Day</span></h3>\s*<ul class="of-prize__g"><li>Africa GATES souvenirs</li><li>A funfair ticket#', $html);
        $this->assertMatchesRegularExpression('#Champion of the Week</span></h3>\s*<ul class="of-prize__g"><li>A scholarship to study tech#', $html);
        $this->assertMatchesRegularExpression('#Champion of the Award</span></h3>\s*<ul class="of-prize__g"><li>A ₦1.5m scholarship for your child#', $html);
        $this->assertStringNotContainsString('draw', strtolower(strip_tags($html)), 'a prize described as drawn by chance');
    }

    public function test_the_suggested_prizes_are_offered_but_never_published_until_saved(): void
    {
        $this->assertSame(['Africa GATES souvenirs', 'A funfair ticket'], AwardCampaign::SUGGESTED['champion_gifts']);
        $this->assertSame([], array_diff(array_keys(AwardCampaign::SUGGESTED), array_keys(AwardCampaign::LISTS)), 'a suggestion for a list the form does not have');
        // A suggestion is not a promise: the offer page shows nothing until a host saves it.
        $this->assertStringNotContainsString('A funfair ticket', ChromeRender::html('/vote/offer-award/offer'));
        $form = ChromeRender::source('templates/admin/programmes/form.twig');
        $this->assertStringContainsString('data-ag-do="fill-suggested"', $form);
        $this->assertStringContainsString('data-suggest=', $form);
        $js = ChromeRender::code('public/assets/js/admin.js');
        $this->assertMatchesRegularExpression("~fill-suggested.*?if \\(t\\.value\\.trim\\(\\) === ''\\)~s", $js, 'the fill overwrites prizes a host already wrote');
    }

    // ── the host's own words (owner, 23 Dec 2026) ───────────────────────────────

    private function awardChampion(): object
    {
        $this->order('bola@example.test', 8, self::B, '2026-11-18 10:00:00', 'Bola <b>Ade');
        DB::table('gates_award_cycles')->where('id', self::Y)->update(['voting_close' => $this->lagos('2026-11-20 18:00:00')->toDateTimeString()]);
        $row = DailyChampion::seal(self::P, self::Y, 'award', $this->lagos('2026-11-21 10:00:00'));
        $this->assertNotNull($row);
        return $row;
    }

    public function test_the_champions_words_are_the_hosts_own_everywhere_they_appear(): void
    {
        $a = $this->awardChampion();
        $this->assertNull(AwardCampaign::save(self::P, ['award_name' => 'Carol Champion', 'champion_intro' => 'Win for your street.',
            'champion_message' => 'Well done {name}, {title} with {votes}.', 'claim_note' => "Come to Egbeda.\r\nBring your code.", 'award_gifts' => 'A surprise',
            'email_subject' => 'Congratulations, {name}!', 'email_message' => "You won {title} of {award}.\r\n\r\nPlease visit us."]));

        $page = ChromeRender::html('/vote/offer-award/champion/award');
        $this->assertStringContainsString('Carol Champion', $page);
        $this->assertStringNotContainsString('Champion of the Award', $page, 'the standard title beside the host\'s own');
        $this->assertStringContainsString('with 8 votes.', $page);
        $this->assertStringNotContainsString('Bring your code.', $page, 'collection details shown to somebody who is not the champion');
        $offer = ChromeRender::html('/vote/offer-award/offer');
        $this->assertStringContainsString('Win for your street.', $offer);
        $this->assertStringContainsString('Carol Champion', $offer);
        $this->assertStringContainsString('Champion of the Week', $offer, 'a blank title did not keep the standard one');
        $this->assertStringContainsString('Carol Champion', ChromeRender::html('/champions/' . DailyChampion::code($a)));
        $this->assertSame('Carol Champion', \AfricaGates\Admin\Services\AwardChampions::forCycle(self::Y)['champions'][0]['title']);

        $prog = DB::table('gates_award_programmes')->where('id', self::P)->first();
        [$subject, $html, $plain] = SpotlightMail::compose('champion', ['key' => $a->person_key, 'name' => '<i>{votes}</i>', 'votes' => 8, 'for' => '', 'row' => $a],
            $prog, AwardCampaign::of($prog), 'https://ag.test');
        $this->assertStringContainsString('Congratulations, ', $subject);
        $this->assertStringContainsString('{votes}', $subject, 'a supporter\'s name was itself filled in');
        $this->assertStringNotContainsString('<i>', $html, 'a supporter\'s name reached the email as markup');
        $this->assertStringContainsString('You won Carol Champion of Offer Award.</p><p', $html, 'an empty line did not start a paragraph');
        $this->assertStringContainsString('Bring your code.', $plain);
        $this->assertStringNotContainsString('get in touch about your gift', $plain, 'told to wait and to come, in one email');
        $this->assertStringContainsString(DailyChampion::code($a), $plain, 'the host\'s message lost the claim code');
        $this->assertStringContainsString('/spotlight/hide?', $html, 'the host\'s message lost the way off');
    }

    public function test_a_misspelled_placeholder_is_refused_and_nothing_is_changed(): void
    {
        $this->assertNull(AwardCampaign::save(self::P, ['email_subject' => 'Hello {name}']));
        $this->assertStringContainsString('{nmae}', (string) AwardCampaign::save(self::P, ['email_subject' => 'Hello {nmae}']));
        $this->assertNotNull(AwardCampaign::save(self::P, ['claim_note' => 'Dear {name}']), 'a box that is never filled in took a placeholder');
        $this->assertSame('Hello {name}', AwardCampaign::forProgramme(self::P)['email_subject']);
        // The browser counts a line break once; it is posted as two characters.
        $this->assertNull(AwardCampaign::save(self::P, ['claim_note' => str_repeat("a\r\n", 199) . 'a']));
        $typed = AwardCampaign::typed(AwardCampaign::of(null), ['email_subject' => 'Hello {nmae}', 'champion_email_off' => '1', 'award_gifts' => "A\nB"]);
        $this->assertSame(['Hello {nmae}', false, ['A', 'B']], [$typed['email_subject'], $typed['champion_email'], $typed['award_gifts']]);
    }

    public function test_the_champion_email_is_optional_and_nobody_is_marked_as_told(): void
    {
        $this->awardChampion();
        $mailer = new class extends \AfricaGates\Services\OtpService {
            public array $to = [];
            public function __construct() {}
            public function sendBranded(string $to, string $subject, string $htmlBody, string $plainBody = '', string $category = '', string $hero = '', string $unsubscribeUrl = '', array $attachments = [], string $preheader = '', int $heroHeight = 0, string $why = ''): array
            { $this->to[] = $subject; return ['success' => true]; }
        };
        $at = $this->lagos('2026-11-21 10:00:00');
        $champ = static fn (): int => DB::table('gates_spotlight_notices')->where('kind', 'champion')->where('cycle_id', self::Y)->count();

        $this->assertNull(AwardCampaign::save(self::P, ['community' => 'Alimosho', 'champion_email_off' => '1']));
        SpotlightMail::sweep($mailer, $at, 'https://ag.test');
        $this->assertSame(0, $champ(), 'a champion was written to with the email switched off');
        $this->assertNotNull(DailyChampion::day(self::Y, 'award'), 'switching the email off withdrew the announcement');

        $this->assertNull(AwardCampaign::save(self::P, ['community' => 'Alimosho', 'email_subject' => 'Well done, {name}']));
        SpotlightMail::sweep($mailer, $at, 'https://ag.test');
        $this->assertSame(1, $champ());
        $this->assertContains('Well done, Bola', $mailer->to);
        $n = count($mailer->to);
        SpotlightMail::sweep($mailer, $at, 'https://ag.test');
        $this->assertCount($n, $mailer->to, 'a champion was told twice');
    }

    /** 23 Dec 2026: the title was drawn on top of the name. The gap between them is measured now. */
    public function test_the_card_never_sets_the_title_on_the_name(): void
    {
        if (!function_exists('imagecreatetruecolor')) $this->markTestSkipped('no GD');
        $f = ['photo' => '', 'title' => 'Champion of the Award', 'kicker' => '', 'line' => 'Backing Chiamaka Eze', 'seal' => '124 votes', 'foot' => 'Offer Award'];
        foreach (['Folake Adeyemi', 'Oluwadamilola Ogunbanjo-Adebayo', 'Ada', null] as $name) {
            $im = imagecreatefromstring((string) (new \AfricaGates\Services\ChampionCard())->png(['name' => $name] + $f));
            $this->assertSame([1200, 630], [imagesx($im), imagesy($im)]);
            // Gold ink is the title, white ink the name: rows holding each, left of the medallion.
            $gold = $white = [];
            for ($y = 100; $y < 500; $y++) for ($x = 76; $x < 680; $x += 2) {
                $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
                if ($c['red'] > 180 && $c['blue'] < 70) $gold[$y] = true;
                if ($c['red'] > 250 && $c['blue'] > 250) $white[$y] = true;
            }
            $this->assertNotEmpty($gold); $this->assertNotEmpty($white);
            $this->assertGreaterThan(6, min(array_keys($white)) - max(array_keys($gold)), 'the title touches the name: ' . ($name ?? 'unnamed'));
        }
    }

    /** A closed vote does not ask for votes. */
    public function test_the_pages_ask_for_votes_only_while_voting_is_open(): void
    {
        DB::table('gates_award_cycles')->update(['voting_open' => Carbon::now()->subDays(9)->toDateTimeString(), 'voting_close' => Carbon::now()->addDay()->toDateTimeString()]);
        $this->assertMatchesRegularExpression('#of-head__go"[^>]*>Vote now#', ChromeRender::html('/vote/offer-award/offer'));
        DB::table('gates_award_cycles')->update(['voting_close' => Carbon::now()->subHour()->toDateTimeString()]);
        $this->assertMatchesRegularExpression('#of-head__go"[^>]*>See the award#', ChromeRender::html('/vote/offer-award/offer'));
    }
}
