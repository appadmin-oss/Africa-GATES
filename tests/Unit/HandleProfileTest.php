<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Social\Handles;
use AfricaGates\Services\Social\ProfileKind;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * `/@handle` — every public nominee's profile (Social\Handles, Social\SocialProfile,
 * Social\ProfileKind).
 *
 * What is worth holding: a handle is given only to somebody a ballot would show (the sandbox
 * and a pending entry get none), it is never given to two holders, a holder that moves takes
 * its old address with it (301, not 404), the KIND of profile follows what the nomination
 * said and is read from its words — and the rendered page carries it all, structured data
 * included, because a fact present in the service and missing from the page is the shape
 * this repo keeps shipping.
 */
final class HandleProfileTest extends TestCase
{
    private function programme(string $slug = 'gates-awards', int $active = 1, string $cat = 'Teacher of the Year'): int
    {
        $pid = (int) DB::table('gates_award_programmes')->insertGetId([
            'slug' => $slug, 'title' => 'Gates Awards', 'is_active' => $active, 'sort_order' => 1]);
        $cy = (int) DB::table('gates_award_cycles')->insertGetId(['programme_id' => $pid, 'year' => 2026, 'status' => 'voting']);
        return (int) DB::table('gates_award_categories')->insertGetId([
            'cycle_id' => $cy, 'slug' => $slug . '-c', 'title' => $cat, 'sort_order' => 1]);
    }

    private function nominee(int $cat, string $name = 'Amina Bello', array $over = []): int
    {
        return (int) DB::table('gates_nominees')->insertGetId($over + [
            'category_id' => $cat, 'name' => $name, 'status' => 'approved', 'vote_count' => 12,
            'country_code' => 'NG', 'tagline' => 'Rebuilt three village schools']);
    }

    private function profile(string $name, string $type = 'individual', array $over = []): int
    {
        return (int) DB::table('gates_profiles')->insertGetId($over + [
            'slug' => strtolower(str_replace(' ', '-', $name)), 'display_name' => $name, 'profile_type' => $type,
            'email' => strtolower(str_replace(' ', '', $name)) . '@example.org', 'status' => 'approved',
            'country_code' => 'NG', 'bio' => 'We teach.']);
    }

    private function get(string $path): ResponseInterface
    {
        return \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $path));
    }

    public function test_a_handle_is_the_name_without_its_accents_honorifics_or_spaces(): void
    {
        $this->assertSame('chinweokonkwo', Handles::base('Dr. Chinwé Okónkwò'));
        $this->assertSame('nominee', Handles::base('★ ★'), 'a name with nothing to keep is not an empty handle');
        $this->assertSame('nominee', Handles::base('Admin'), 'a reserved word is not a person');
        $this->assertNull(Handles::clean('no spaces'));
        $this->assertSame('ada_o', Handles::clean('@Ada_O'));
    }

    public function test_two_people_with_one_name_get_two_handles_and_asking_again_gives_the_same(): void
    {
        $cat = $this->programme();
        $a = $this->nominee($cat);
        $b = $this->nominee($cat);
        $this->assertSame('aminabello', Handles::forNominee($a));
        $this->assertSame('aminabello2', Handles::forNominee($b));
        $this->assertSame('aminabello', Handles::forNominee($a));
        $this->assertSame(2, (int) DB::table('gates_handles')->count());
    }

    public function test_nobody_a_ballot_would_not_show_is_given_an_address(): void
    {
        $sandbox = $this->programme('sandbox', 0);
        $live = $this->programme('live');
        $this->assertNull(Handles::forNominee($this->nominee($sandbox, 'Demo Person')), 'an inactive programme (the sandbox) is not public');
        $this->assertNull(Handles::forNominee($this->nominee($live, 'Pending Person', ['status' => 'pending'])));
        $this->assertSame(0, (int) DB::table('gates_handles')->count());
        $this->assertSame(404, $this->get('/@demoperson')->getStatusCode());
    }

    public function test_the_family_is_what_the_nomination_said_and_the_kind_is_read_from_its_words(): void
    {
        // An ensemble in an "artist" category is a creative GROUP, never a person; a gospel
        // choir is read as the faith organisation it nearly always is.
        $this->assertSame('creative_group', ProfileKind::infer('organisation', ['category' => 'Band of the Year', 'name' => 'Afro Strings Ensemble']));
        $this->assertSame('faith_org', ProfileKind::infer('organisation', ['category' => 'Best Gospel Artist', 'name' => 'Voices of Zion Choir']));
        $this->assertSame('creative', ProfileKind::infer('person', ['category' => 'Best Gospel Artist']));
        $this->assertSame('school', ProfileKind::infer('organisation', ['name' => 'Greenfield Primary School']));
        $this->assertSame('ngo', ProfileKind::infer('organisation', ['name' => 'Hope Rising Foundation']));
        $this->assertSame('tech_company', ProfileKind::infer('business', ['category' => 'Fintech of the Year']));
        // A word inside another word is not evidence: "art" is not in "partner", "tv" not in "activist".
        $this->assertSame('changemaker', ProfileKind::infer('person', ['category' => 'Partner of the year']));
        $this->assertSame('organisation', ProfileKind::infer('organisation', []), 'nothing to go on is the general kind, not a guess');
        // Staff's correction wins — inside the family only.
        $this->assertSame('athlete', ProfileKind::infer('person', ['category' => 'Teacher of the Year'], 'athlete'));
        $this->assertSame('educator', ProfileKind::infer('person', ['category' => 'Teacher of the Year'], 'school'));
        // The kind decides what leads and what posts are called.
        $this->assertSame(['posts' => 'Work', 'impact' => 'Impact', 'recognition' => 'Recognition', 'about' => 'About'], ProfileKind::tabs('creative', false));
        $this->assertArrayNotHasKey('business', ProfileKind::tabs('company', false), 'no showcase, no empty tab');
        $this->assertSame(['impact', 'posts', 'recognition', 'business', 'about'], array_keys(ProfileKind::tabs('educator', true)), 'a showcase is a tab whatever the kind');
    }

    public function test_the_page_shows_the_person_and_tells_search_engines_who_they_are(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $h = Handles::forNominee($id);

        $res = $this->get('/@' . $h);
        $this->assertSame(200, $res->getStatusCode());
        $html = (string) $res->getBody();
        $this->assertStringContainsString('@aminabello', $html);
        $this->assertStringContainsString('data-tabs="profile"', $html);
        $this->assertStringContainsString('Educator', $html, 'a teacher category reads as an educator');
        $this->assertStringContainsString('Voting is open', $html);
        $this->assertStringContainsString('<meta property="profile:username" content="aminabello">', $html);
        $this->assertMatchesRegularExpression('~<link rel="canonical" href="https://[^"/]+/@aminabello">~', $html, 'one canonical per person, whatever tab');

        preg_match_all('~<script[^>]*application/ld\+json[^>]*>(.*?)</script>~s', $html, $m);
        $ld = null;
        foreach ($m[1] as $blob) { $d = json_decode($blob, true); if (($d['@type'] ?? '') === 'ProfilePage') $ld = $d; }
        $this->assertNotNull($ld, 'no ProfilePage structured data');
        $this->assertSame('Person', $ld['mainEntity']['@type']);
        $this->assertSame('@aminabello', $ld['mainEntity']['alternateName']);
        $this->assertSame('https://schema.org/FollowAction', $ld['mainEntity']['interactionStatistic']['interactionType']);
        $this->assertStringContainsString('Teacher of the Year', (string) $ld['mainEntity']['award']);
    }

    public function test_an_organisation_profile_is_described_as_what_it_is(): void
    {
        $cat = $this->programme('edu', 1, 'Best School');
        $pid = $this->profile('Greenfield Academy', 'organisation');
        $this->nominee($cat, 'Greenfield Academy', ['profile_id' => $pid]);
        $h = Handles::forProfile($pid);
        $html = (string) $this->get('/@' . $h)->getBody();
        $this->assertStringContainsString('"@type":"EducationalOrganization"', $html);
        $this->assertStringContainsString('hp-av--organisation', $html);
    }

    public function test_an_address_that_moved_forwards_and_the_old_registry_page_forwards_too(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $this->assertSame('aminabello', Handles::forNominee($id));

        $res = $this->get('/@AminaBello');
        $this->assertSame(301, $res->getStatusCode());
        $this->assertSame('/@aminabello', $res->getHeaderLine('Location'));

        // Linked to a registry profile later: the nominee's handle goes on working.
        $pid = $this->profile('Amina Bello Okafor');
        DB::table('gates_nominees')->where('id', $id)->update(['profile_id' => $pid]);
        $res = $this->get('/@aminabello?tab=impact');
        $this->assertSame(301, $res->getStatusCode());
        $this->assertSame('/@aminabellookafor?tab=impact', $res->getHeaderLine('Location'));

        $res = $this->get('/registry/amina-bello-okafor');
        $this->assertSame(301, $res->getStatusCode());
        $this->assertSame('/@aminabellookafor', $res->getHeaderLine('Location'));
        $this->assertSame(200, $this->get('/registry/amina-bello-okafor?edit=1')->getStatusCode(), 'the edit screen stays where it is');
    }

    public function test_a_tab_is_a_real_address_and_an_unknown_one_is_the_first(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        DB::table('gates_nominee_evidence')->insert([
            'nominee_id' => $id, 'kind' => 'press', 'title' => 'Teacher rebuilds three schools',
            'source_label' => 'Daily Trust', 'source_url' => 'https://news.example.org/amina',
            'provenance' => 'third_party', 'verified' => 1, 'visible_to_judges' => 1, 'sort_order' => 0]);
        $e = (int) DB::table('gates_nominee_evidence')->max('id');
        $this->assertNull(\AfricaGates\Services\PublicImpact::apply($id, $e, 'show', 1));
        $h = Handles::forNominee($id);

        $html = (string) $this->get('/@' . $h . '?tab=impact')->getBody();
        $this->assertStringContainsString('href="https://news.example.org/amina"', $html);
        $this->assertMatchesRegularExpression('~class="hp-tab is-on"[^>]*aria-current="page">Impact~', $html);

        $html = (string) $this->get('/@' . $h . '?tab=nonsense')->getBody();
        $this->assertMatchesRegularExpression('~class="hp-tab is-on" href="/@aminabello" aria-current="page">~', $html);
    }

    public function test_following_needs_a_member_and_the_count_is_the_owners(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $h = Handles::forNominee($id);
        $_SESSION['csrf_token'] = 'tok';
        $post = fn () => \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())
            ->createServerRequest('POST', 'https://ag.test/@' . $h . '/follow')->withParsedBody(['_token' => 'tok']));

        $res = $post();
        $this->assertSame(303, $res->getStatusCode());
        $this->assertStringStartsWith('/account/login', $res->getHeaderLine('Location'));

        $_SESSION['user_id'] = 77;
        $this->assertSame(303, $post()->getStatusCode());
        $this->assertSame(1, (int) DB::table('gates_follows')->where('target_type', 'nominee')->where('target_id', $id)->count());
        // The follower's own view says so on the button; the COUNT is the owner's number and
        // is not printed to visitors (it competed with votes, the figure the award counts).
        $html = (string) $this->get('/@' . $h)->getBody();
        $this->assertMatchesRegularExpression('~aria-pressed="true">Following<~', $html);
        $this->assertStringNotContainsString('follower', $html);
    }

    public function test_the_ballot_links_to_the_profile(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $html = (string) $this->get('/vote/gates-awards/' . $id . '-amina-bello')->getBody();
        $this->assertStringContainsString('href="/@aminabello"', $html);
    }

    /** Staff correct the kind on the edit page; the page follows, and a kind outside the family is refused. */
    public function test_staff_can_correct_the_kind_and_only_within_the_family(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $adm = (int) DB::table('gates_admins')->insertGetId(['email' => 'kind@render.test', 'name' => 'A', 'role' => 'admin', 'is_active' => 1]);
        $s = ['admin_id' => $adm, 'admin_role' => 'admin', 'admin_name' => 'A'];

        $html = \Tests\Support\ChromeRender::html('/admin/nominees/' . $id . '/edit', $s);
        $this->assertStringContainsString('id="public-profile"', $html);
        $this->assertStringContainsString('action="/admin/nominees/' . $id . '/profile-kind"', $html);
        $this->assertStringContainsString('<option value="athlete"', $html);
        $this->assertStringNotContainsString('<option value="school"', $html, 'a person is offered organisation kinds');

        foreach ($s as $k => $v) $_SESSION[$k] = $v;
        $_SESSION['csrf_token'] = 'tok';
        $post = fn (string $a) => \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())
            ->createServerRequest('POST', 'https://ag.test/admin/nominees/' . $id . '/profile-kind')->withParsedBody(['_token' => 'tok', 'archetype' => $a]));

        $this->assertSame(303, $post('school')->getStatusCode());
        $this->assertNull(DB::table('gates_handles')->value('archetype'), 'a person was made a school');
        $this->assertSame(303, $post('athlete')->getStatusCode());
        $this->assertSame('athlete', DB::table('gates_handles')->value('archetype'));
        foreach (array_keys($s) as $k) unset($_SESSION[$k]);
        $this->assertStringContainsString('Athlete', (string) $this->get('/@aminabello')->getBody());
        foreach ($s as $k => $v) $_SESSION[$k] = $v;
        $this->assertSame(303, $post('')->getStatusCode());
        $this->assertNull(DB::table('gates_handles')->value('archetype'), 'blank goes back to reading it');
    }

    private function product(string $name, array $over = []): int
    {
        return (int) DB::table('gates_products')->insertGetId($over + [
            'slug' => strtolower(str_replace(' ', '-', $name)), 'name' => $name, 'category' => 'Crafts',
            'price_naira' => 15000, 'is_active' => 1, 'sort_order' => 0]);
    }

    public function test_the_business_tab_is_linked_to_the_shop_both_ways(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat, 'Amina Bello', ['tagline' => 'Weaves aso-oke']);
        $h = Handles::forNominee($id);
        $this->product('Aso-oke runner', ['maker_type' => 'nominee', 'maker_id' => $id]);
        $this->product('Gate tee');                                                     // made by nobody
        $this->product('Old runner', ['maker_type' => 'nominee', 'maker_id' => $id, 'is_active' => 0]);

        // The profile: a Business tab exists because of the shop alone (no showcase was written).
        $html = (string) $this->get('/@' . $h . '?tab=business')->getBody();
        $this->assertStringContainsString('In the shop', $html);
        $this->assertStringContainsString('href="/shop/aso-oke-runner"', $html);
        $this->assertStringContainsString('₦15,000', $html);
        $this->assertStringNotContainsString('Gate tee', $html, 'somebody else\'s product on their profile');
        $this->assertStringNotContainsString('Old runner', $html, 'a product off sale is still advertised');

        // Search engines are told what they sell.
        preg_match_all('~<script[^>]*application/ld\+json[^>]*>(.*?)</script>~s', $html, $m);
        $ld = null;
        foreach ($m[1] as $blob) { $d = json_decode($blob, true); if (($d['@type'] ?? '') === 'ProfilePage') $ld = $d; }
        $this->assertSame('Aso-oke runner', $ld['mainEntity']['makesOffer'][0]['itemOffered']['name'] ?? null);
        $this->assertSame('NGN', $ld['mainEntity']['makesOffer'][0]['priceCurrency']);

        // The shop: the product names its maker and links back to the tab.
        $item = (string) $this->get('/shop/aso-oke-runner')->getBody();
        $this->assertStringContainsString('href="/@' . $h . '?tab=business"', $item);
        $this->assertStringContainsString('Made by Amina Bello', $item);
        $this->assertStringNotContainsString('Made by', (string) $this->get('/shop/gate-tee')->getBody());

        // Off the ballot (back to pending): the shop stops naming them, and the product still sells.
        DB::table('gates_nominees')->where('id', $id)->update(['status' => 'pending']);
        $item = $this->get('/shop/aso-oke-runner');
        $this->assertSame(200, $item->getStatusCode());
        $this->assertStringNotContainsString('Made by', (string) $item->getBody(), 'a nominee off the ballot is advertised from the shop');
    }

    public function test_a_product_made_by_a_nominee_row_follows_them_to_their_profile(): void
    {
        $cat = $this->programme();
        $pid = $this->profile('Ngozi Obi');
        $nid = $this->nominee($cat, 'Ngozi Obi', ['profile_id' => $pid]);
        $this->product('Indigo throw', ['maker_type' => 'nominee', 'maker_id' => $nid]);

        $h = Handles::forProfile($pid);
        $html = (string) $this->get('/@' . $h . '?tab=business')->getBody();
        $this->assertStringContainsString('href="/shop/indigo-throw"', $html, 'linking the records lost the product');
        $this->assertStringContainsString('href="/@' . $h . '?tab=business"', (string) $this->get('/shop/indigo-throw')->getBody());
    }

    public function test_staff_set_the_maker_by_handle_and_a_typo_keeps_the_old_one(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $h = Handles::forNominee($id);
        $prod = $this->product('Aso-oke runner');
        $adm = (int) DB::table('gates_admins')->insertGetId(['email' => 'shop@render.test', 'name' => 'A', 'role' => 'admin', 'is_active' => 1]);
        $s = ['admin_id' => $adm, 'admin_role' => 'admin', 'admin_name' => 'A', 'csrf_token' => 'tok'];
        foreach ($s as $k => $v) $_SESSION[$k] = $v;
        $post = fn (string $maker) => \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())
            ->createServerRequest('POST', 'https://ag.test/admin/products/' . $prod)
            ->withParsedBody(['_token' => 'tok', 'name' => 'Aso-oke runner', 'price_naira' => '15000', 'is_active' => '1', 'maker' => $maker]));
        $row = fn () => DB::table('gates_products')->where('id', $prod)->first(['maker_type', 'maker_id']);

        unset($_SESSION['flash_error']);
        $this->assertSame(302, $post('https://ag.test/@' . strtoupper($h))->getStatusCode());
        $this->assertSame(['nominee', $id], [$row()->maker_type, (int) $row()->maker_id], 'a pasted profile address was not understood');
        $this->assertArrayNotHasKey('flash_error', $_SESSION);

        $post('@nobody_by_that_name');
        $this->assertSame(['nominee', $id], [$row()->maker_type, (int) $row()->maker_id], 'a typo detached the product');
        $this->assertStringContainsString('No public profile answers', (string) ($_SESSION['flash_error'] ?? ''));

        unset($_SESSION['flash_error']);
        $post('');
        $this->assertNull($row()->maker_type, 'blank should make it an Africa GATES product again');
        foreach (array_keys($s) as $k) unset($_SESSION[$k]);
        unset($_SESSION['flash_error'], $_SESSION['flash_ok']);
    }

    private function message(int $nominee, int $cat, string $body, array $over = []): void
    {
        static $n = 0;
        $n++;
        DB::table('gates_vote_messages')->insert($over + [
            'nominee_id' => $nominee, 'category_id' => $cat, 'voter_email_hash' => 'h' . $n, 'display_name' => '',
            'show_name' => 0, 'body' => $body, 'source' => 'free', 'status' => 'approved', 'cheers' => 0,
            'share_token' => 'token' . $n . 'abcdefghijklmn', 'created_at' => date('Y-m-d H:i:s', time() - $n * 3600)]);
    }

    /**
     * What supporters said reaches the profile — and only what a moderator let through, with
     * a specific account ahead of a cheered slogan, and a pasted line shown once. Each of
     * those is a way the block stops being evidence and becomes decoration.
     */
    public function test_supporters_words_are_shown_specific_first_and_only_once_approved(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        $this->message($id, $cat, 'Go Amina!!', ['cheers' => 9]);
        $this->message($id, $cat, 'She taught 60 girls in our village to read when the school had no teacher for two years.', ['show_name' => 1, 'display_name' => 'Halima']);
        $this->message($id, $cat, 'Vote Amina, the best teacher in Kano state!');
        $this->message($id, $cat, 'vote amina — the best teacher in Kano state');
        $this->message($id, $cat, 'You are a fraud and everyone knows it', ['status' => 'rejected']);
        $this->message($id, $cat, 'Held for a person to look at', ['status' => 'pending']);

        $html = (string) $this->get('/@' . Handles::forNominee($id))->getBody();
        $this->assertStringContainsString('What supporters say', $html);
        $this->assertStringNotContainsString('fraud', $html);
        $this->assertStringNotContainsString('Held for a person', $html);
        $this->assertLessThan(strpos($html, 'Go Amina!!') ?: PHP_INT_MAX, strpos($html, 'She taught 60 girls'), 'a specific account leads a cheered slogan');
        $this->assertSame(1, substr_count(strtolower($html), 'best teacher in kano state'), 'a pasted line is shown once');
        $this->assertStringContainsString('Halima', $html);
        $this->assertStringContainsString('Verified vote', $html);
        $this->assertStringContainsString('Read all 4 messages', $html);
        // The head's one line: the named supporter by name, everybody else counted — the
        // anonymous are never named, and nobody is invented to fill the faces.
        $this->assertMatchesRegularExpression('~Backed by Halima\s+and 3 others~', $html);
    }

    /**
     * Votes are a tally; the people behind them are the trust figure. It is printed for one
     * nomination (where it cannot double-count) and only when measured.
     */
    public function test_the_head_says_how_many_verified_people_stand_behind_the_votes(): void
    {
        $cat = $this->programme();
        $id = $this->nominee($cat);
        foreach (['a', 'b', 'c'] as $v) DB::table('gates_votes')->insert(['nominee_id' => $id, 'category_id' => $cat, 'voter_email_hash' => hash('sha256', $v)]);
        $html = (string) $this->get('/@' . Handles::forNominee($id))->getBody();
        $this->assertMatchesRegularExpression('~<strong>3</strong> verified supporters~', $html);
        $this->assertStringContainsString('Backed by 3 verified supporters', $html);

        $bare = $this->nominee($cat, 'Bisi Ade');
        $this->assertStringNotContainsString('verified supporter', (string) $this->get('/@' . Handles::forNominee($bare))->getBody(), 'unmeasured is not "nobody"');
    }
}
