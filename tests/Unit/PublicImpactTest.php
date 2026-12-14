<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\PublicImpact;
use AfricaGates\Support\Schema;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * A nominee's documented impact on their public page (Services\PublicImpact).
 *
 * The property worth holding is the one the old ballot sentence promised — "its contents
 * stay with the panel" — narrowed to exactly the rows a person chose to publish, and no
 * others. So most of these tests are about what does NOT reach the page: an unticked row,
 * an unverified one, an interview, a non-https link, and a row un-verified after it was
 * shown. The last is checked against the real rendered ballot, because a scope that is
 * present in the service and not applied by the page is the shape this repo keeps shipping.
 */
final class PublicImpactTest extends TestCase
{
    /** @return array{0:int,1:string} nominee id and their ballot path */
    private function nominee(): array
    {
        $pid = (int) DB::table('gates_award_programmes')->insertGetId([
            'slug' => 'impact-awards', 'title' => 'Impact Awards', 'is_active' => 1, 'sort_order' => 1]);
        $cy = (int) DB::table('gates_award_cycles')->insertGetId([
            'programme_id' => $pid, 'year' => 2026, 'status' => 'voting']);
        $cat = (int) DB::table('gates_award_categories')->insertGetId([
            'cycle_id' => $cy, 'slug' => 'teacher', 'title' => 'Teacher of the Year', 'sort_order' => 1]);
        $id = (int) DB::table('gates_nominees')->insertGetId([
            'category_id' => $cat, 'name' => 'Amina Bello', 'status' => 'approved',
            'vote_count' => 3, 'country_code' => 'NG']);
        return [$id, '/vote/impact-awards/' . $id . '-amina-bello'];
    }

    private function row(int $nominee, array $over = []): int
    {
        return (int) DB::table('gates_nominee_evidence')->insertGetId($over + [
            'nominee_id' => $nominee, 'kind' => 'press', 'title' => 'Teacher rebuilds three schools',
            'source_label' => 'Daily Trust', 'source_url' => 'https://news.example.org/amina',
            'provenance' => 'third_party', 'verified' => 0, 'visible_to_judges' => 1, 'sort_order' => 0,
        ]);
    }

    private function page(string $path): string
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($builder->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        $res = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
        $this->assertSame(200, $res->getStatusCode());
        return (string) $res->getBody();
    }

    public function test_the_migration_left_every_existing_row_private(): void
    {
        $this->assertTrue(PublicImpact::ready());
        [$id] = $this->nominee();
        $this->row($id, ['verified' => 1]);
        $this->assertSame([], PublicImpact::forNominee($id), 'verified is not published');
    }

    public function test_showing_needs_a_checked_public_record_with_an_https_link(): void
    {
        [$id] = $this->nominee();
        $unchecked = $this->row($id);
        $interview = $this->row($id, ['kind' => 'interview', 'verified' => 1]);
        $plainHttp = $this->row($id, ['verified' => 1, 'source_url' => 'http://news.example.org/x']);
        $script    = $this->row($id, ['verified' => 1, 'source_url' => 'javascript:alert(1)']);

        foreach ([$unchecked, $interview, $plainHttp, $script] as $e) {
            $this->assertNotNull(PublicImpact::apply($id, $e, 'show', 1));
        }
        $this->assertSame(0, (int) DB::table('gates_evidence_publication')->count());

        $this->assertNull(PublicImpact::apply($id, $unchecked, 'verify', 1));
        $this->assertNull(PublicImpact::apply($id, $unchecked, 'show', 1));
        $this->assertCount(1, PublicImpact::forNominee($id));
    }

    public function test_a_row_of_another_nominee_cannot_be_touched_through_this_one(): void
    {
        [$id] = $this->nominee();
        $other = (int) DB::table('gates_nominees')->insertGetId([
            'category_id' => 1, 'name' => 'Someone Else', 'status' => 'approved', 'vote_count' => 0]);
        $e = $this->row($other, ['verified' => 1]);
        $this->assertNotNull(PublicImpact::apply($id, $e, 'show', 1));
        $this->assertSame(0, (int) DB::table('gates_evidence_publication')->where('evidence_id', $e)->count());
    }

    /**
     * Hiding takes it off the rendered page and out of the structured data — and leaves the
     * reviewed evidence row byte-for-byte as it was (Phase 6's lock: nothing changes a row a
     * judge scored against). There is no un-verify at all.
     */
    public function test_hiding_takes_it_off_the_rendered_page_and_never_touches_the_evidence(): void
    {
        [$id, $path] = $this->nominee();
        $e = $this->row($id, ['verified' => 1, 'verified_at' => '2026-12-01 10:00:00']);
        $before = (array) DB::table('gates_nominee_evidence')->where('id', $e)->first();
        $this->assertNull(PublicImpact::apply($id, $e, 'show', 1));

        $html = $this->page($path);
        // The visible section itself — by its id and its link, not by words that also appear
        // in the JSON-LD and in the evidence block's sentence.
        $this->assertStringContainsString('id="vn-imp"', $html);
        $this->assertStringContainsString('href="https://news.example.org/amina"', $html);
        $this->assertStringContainsString('"subjectOf"', $html);

        $this->assertNull(PublicImpact::apply($id, $e, 'hide', 1));
        $html = $this->page($path);
        $this->assertStringNotContainsString('id="vn-imp"', $html);
        $this->assertStringNotContainsString('Teacher rebuilds three schools', $html);
        $this->assertStringNotContainsString('"subjectOf"', $html);

        $this->assertSame($before, (array) DB::table('gates_nominee_evidence')->where('id', $e)->first(),
            'showing and hiding wrote to a reviewed evidence row');
        $this->assertNotNull(PublicImpact::apply($id, $e, 'unverify', 1), 'there is no un-verify');
        $this->assertSame(1, (int) DB::table('gates_nominee_evidence')->where('id', $e)->value('verified'));
    }

    public function test_showing_twice_publishes_once(): void
    {
        [$id] = $this->nominee();
        $e = $this->row($id, ['verified' => 1]);
        PublicImpact::apply($id, $e, 'show', 1);
        PublicImpact::apply($id, $e, 'show', 1);
        $this->assertSame(1, (int) DB::table('gates_evidence_publication')->where('evidence_id', $e)->count());
        $this->assertCount(1, PublicImpact::forNominee($id));
    }

    public function test_a_row_tampered_after_it_was_shown_is_rechecked_on_the_way_out(): void
    {
        [$id] = $this->nominee();
        $e = $this->row($id, ['verified' => 1]);
        PublicImpact::apply($id, $e, 'show', 1);
        DB::table('gates_nominee_evidence')->where('id', $e)->update(['source_url' => 'javascript:alert(1)']);
        $this->assertSame([], PublicImpact::forNominee($id));
    }

    public function test_staff_can_add_a_public_record_once(): void
    {
        [$id] = $this->nominee();
        [$new, $why] = PublicImpact::add($id, ['kind' => 'award', 'title' => 'State teaching prize 2025',
            'source_label' => 'Kano SUBEB', 'source_url' => 'https://subeb.example.gov.ng/prize', 'show' => '1'], 7);
        $this->assertNull($why);
        $r = DB::table('gates_nominee_evidence')->where('id', $new)->first();
        $this->assertSame('third_party', $r->provenance);
        $this->assertSame(1, (int) $r->verified);
        $this->assertSame(7, (int) $r->verified_by);
        $this->assertCount(1, PublicImpact::forNominee($id));

        [, $dup] = PublicImpact::add($id, ['kind' => 'award', 'title' => 'Again',
            'source_url' => 'https://subeb.example.gov.ng/prize'], 7);
        $this->assertNotNull($dup);
        [, $kind] = PublicImpact::add($id, ['kind' => 'interview', 'title' => 'An interview',
            'source_url' => 'https://x.example.org/i'], 7);
        $this->assertNotNull($kind, 'an interview is not something staff publish by hand');
    }

    public function test_only_press_and_media_become_subject_of_and_hostile_titles_stay_text(): void
    {
        $out = Schema::person(['name' => 'Amina', 'coverage' => [
            ['kind' => 'press', 'title' => 'Head</script><img src=x onerror=alert(1)>', 'url' => 'https://a.example/1', 'source' => 'Paper'],
            ['kind' => 'media', 'title' => 'Video', 'url' => 'https://a.example/2', 'source' => ''],
            ['kind' => 'award', 'title' => 'Prize', 'url' => 'https://a.example/3', 'source' => 'Board'],
            ['kind' => 'press', 'title' => 'Bad link', 'url' => 'javascript:alert(1)', 'source' => 'X'],
        ]], 'https://afg.test', 'https://afg.test/v');

        $this->assertCount(2, $out['subjectOf']);
        $this->assertSame('NewsArticle', $out['subjectOf'][0]['@type']);
        $this->assertSame('Paper', $out['subjectOf'][0]['publisher']['name']);
        $this->assertSame('MediaObject', $out['subjectOf'][1]['@type']);
        $json = (string) json_encode($out, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsStringIgnoringCase('</script', $json);
        $this->assertStringNotContainsString('onerror', $json);
    }

    /**
     * The console card renders on the real edit page with the right buttons, and its forms post
     * through the real routes, guard and CSRF to the same service.
     */
    public function test_the_console_card_renders_and_its_forms_post_through_the_real_routes(): void
    {
        [$id] = $this->nominee();
        $unchecked = $this->row($id);
        $checked   = $this->row($id, ['verified' => 1, 'source_url' => 'https://news.example.org/b', 'title' => 'Second story']);
        $note      = $this->row($id, ['kind' => 'interview', 'verified' => 1, 'title' => 'Panel interview']);
        $adm = (int) DB::table('gates_admins')->insertGetId(['email' => 'impact@render.test', 'name' => 'A', 'role' => 'admin', 'is_active' => 1]);
        $s = ['admin_id' => $adm, 'admin_role' => 'admin', 'admin_name' => 'A'];

        $html = \Tests\Support\ChromeRender::html('/admin/nominees/' . $id . '/edit', $s);
        $this->assertStringContainsString('id="impact"', $html);
        $this->assertStringContainsString('action="/admin/nominees/' . $id . '/impact/' . $unchecked . '/verify"', $html);
        $this->assertStringContainsString('action="/admin/nominees/' . $id . '/impact/' . $checked . '/show"', $html);
        $this->assertStringNotContainsString('/impact/' . $note . '/show"', $html, 'an interview is offered for publication');
        $this->assertStringNotContainsString('/impact/' . $checked . '/verify"', $html, 'a checked row offered checking again');
        $this->assertStringNotContainsString('unverify', $html);

        foreach ($s as $k => $v) $_SESSION[$k] = $v;
        $_SESSION['csrf_token'] = 'tok';
        $res = \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())
            ->createServerRequest('POST', 'https://ag.test/admin/nominees/' . $id . '/impact/' . $checked . '/show')
            ->withParsedBody(['_token' => 'tok']));
        $this->assertSame(303, $res->getStatusCode());
        $this->assertSame(1, (int) DB::table('gates_evidence_publication')->where('evidence_id', $checked)->count());
    }
}
