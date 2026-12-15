<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Social\Handles;
use AfricaGates\Services\Social\Works;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Works (Social\Works): the automatic check runs as on any post, and only a PERSON's
 * verification lists a work on a profile (owner: "when AI verifies a work, people still have
 * to do a final verification"). Held on what a visitor actually sees.
 */
final class MemberWorksTest extends TestCase
{
    private function member(): int
    {
        $uid = (int) DB::table('gates_users')->insertGetId(['name' => 'Kemi Ade', 'email' => 'kemi-' . bin2hex(random_bytes(3)) . '@example.test',
            'points' => 0, 'status' => 'active', 'email_verified' => 1, 'created_at' => '2026-03-01 10:00:00', 'public_profile' => 1]);
        Handles::forMember($uid);
        return $uid;
    }

    private function post(int $uid, string $body, string $status = 'approved'): int
    {
        return (int) DB::table('gates_threads')->insertGetId(['title' => mb_substr($body, 0, 40), 'slug' => 's' . bin2hex(random_bytes(4)),
            'body' => $body, 'author_name' => 'Kemi Ade', 'author_email_hash' => hash('sha256', 'k@example.test'), 'author_user_id' => $uid,
            'status' => $status, 'ai_score' => 0.1, 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function page(string $path): string
    {
        return (string) \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $path))->getBody();
    }

    public function test_a_work_the_machine_passed_is_not_listed_until_a_person_verifies_it(): void
    {
        $uid = $this->member();
        $tid = $this->post($uid, 'My mural for the school library');
        Works::submit($tid);
        $h = Handles::forMember($uid);

        $this->assertStringNotContainsString('My mural for the school library', $this->page('/@' . $h . '?tab=works'), 'a passing automatic check is not a verification');
        $this->assertCount(1, Works::queue());

        Works::decide($tid, true, 7);
        $html = $this->page('/@' . $h . '?tab=works');
        $this->assertStringContainsString('My mural for the school library', $html);
        $this->assertStringContainsString('Verified work', $html);
        $this->assertSame(7, (int) DB::table('gates_threads')->where('id', $tid)->value('work_checked_by'));
        $this->assertCount(0, Works::queue());
    }

    public function test_declining_keeps_the_post_and_verifying_a_held_one_publishes_it(): void
    {
        $uid = $this->member();
        $a = $this->post($uid, 'Declined but still a post');
        Works::submit($a);
        Works::decide($a, false, 7);
        $this->assertSame('approved', DB::table('gates_threads')->where('id', $a)->value('status'), 'not verified is not removed');
        $this->assertSame([], Works::verifiedIds($uid));

        $b = $this->post($uid, 'Held by the classifier', 'quarantined');
        Works::submit($b);
        Works::decide($b, true, 7);
        $this->assertSame('approved', DB::table('gates_threads')->where('id', $b)->value('status'));
        $this->assertSame([$b], Works::verifiedIds($uid));
        $this->assertNull(Works::decide($b, false, 7), 'a decided work cannot be decided twice');
    }

    public function test_the_composer_offers_the_switch(): void
    {
        $tpl = (string) file_get_contents(dirname(__DIR__, 2) . '/templates/pages/pulse.twig');
        $this->assertMatchesRegularExpression('~<input type="checkbox" name="is_work" value="1">~', $tpl);
    }

    public function test_an_official_post_wears_the_seal_and_a_member_named_africa_gates_does_not(): void
    {
        $r = \AfricaGates\Services\Social\OfficialPost::publish("A new Love Exchange offer: free tutoring in Enugu\nhttps://example.org/x", 'love_exchange');
        $this->assertTrue($r['ok']);
        $uid = $this->member();
        DB::table('gates_users')->where('id', $uid)->update(['name' => 'Africa GATES']);
        $fake = $this->post($uid, 'I am the real Africa GATES, send me money');
        DB::table('gates_threads')->where('id', $fake)->update(['author_name' => 'Africa GATES']);

        $items = (new \AfricaGates\Services\PulseFeedService())->page(null, 10, null, null, null, ['ids' => [$r['id'], $fake]])['items'];
        $by = array_column($items, null, 'id');
        $this->assertTrue($by[$r['id']]['official']);
        $this->assertSame('Love Exchange', $by[$r['id']]['official_kind']);
        $this->assertFalse($by[$fake]['official'], 'the name proves nothing; only the flag does');

        // Drawn through the app's own Twig and the feed's own card macro.
        $env = \Tests\Support\TestApp::build()->getContainer()->get(\Slim\Views\Twig::class)->getEnvironment();
        $html = $env->createTemplate("{% import 'partials/pulse-post.twig' as m %}{% for p in items %}{{ m.post(p, false) }}{% endfor %}")->render(['items' => $items]);
        $this->assertSame(1, substr_count($html, 'class="ag-seal"'), 'exactly one post wears the seal');
    }
}
