<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\CommunityService;
use AfricaGates\Services\SpamService;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/** Where a message or a thread may land, and whose name is mistaken for spam. */
final class CommunityPostingTest extends TestCase
{
    private function svc(): CommunityService
    {
        return new CommunityService(new SpamService());
    }

    public function test_a_short_name_is_a_name_and_a_short_message_is_still_suspect(): void
    {
        $spam = new SpamService();
        foreach (['Ade', 'Ola', 'Bo'] as $name) {
            $said = $spam->evaluate($name, ['author' => true]);
            $this->assertStringNotContainsString('too short', $said['reason'], $name);
        }
        $this->assertStringContainsString('too short', $spam->evaluate('ok')['reason']);
    }

    public function test_nothing_is_posted_or_counted_on_a_page_nobody_can_see(): void
    {
        $hidden = (int) DB::table('gates_profiles')->insertGetId(['slug' => 'h', 'display_name' => 'Hidden', 'email' => 'h@people.test', 'status' => 'pending']);
        $live   = (int) DB::table('gates_profiles')->insertGetId(['slug' => 'l', 'display_name' => 'Live', 'email' => 'l@people.test', 'status' => 'approved']);
        $msg = ['author_name' => 'Ade', 'body' => 'Your work with the reading club changed our street.'];
        foreach ([$hidden, 999999] as $id) {
            $this->assertFalse($this->svc()->postComment('profile', $id, $msg, 'ip', 'fp')['ok']);
            $this->assertSame(0, $this->svc()->toggleCheer('profile', $id, 'fp')['count']);
        }
        $this->assertSame(0, DB::table('gates_comments')->count());
        $this->assertTrue($this->svc()->postComment('profile', $live, $msg, 'ip', 'fp')['ok']);
        $this->assertSame(1, $this->svc()->toggleCheer('profile', $live, 'fp')['count']);
    }

    public function test_a_thread_lands_in_a_channel_that_exists_with_an_address_that_works(): void
    {
        DB::table('gates_award_programmes')->insert([['id' => 72, 'slug' => 'open', 'title' => 'Open', 'is_active' => 1, 'scope' => 'continental'],
            ['id' => 73, 'slug' => 'shut', 'title' => 'Shut', 'is_active' => 0, 'scope' => 'continental']]);
        $post = fn (string $title, mixed $prog) => $this->svc()->postThread(['title' => $title, 'body' => 'A question about how the award works this year.',
            'author_name' => 'Ade', 'author_email' => 'ade@people.test', 'programme_id' => $prog], 'ip');
        foreach ([['How do nominations work', ''], ['How do results work', '73'], ['How do judges work', '4040'], ['How do votes work', '72']] as [$t, $p]) $post($t, $p);
        $this->assertSame([null, null, null, 72], DB::table('gates_threads')->orderBy('id')->pluck('programme_id')->map(fn ($v) => $v === null ? null : (int) $v)->all());
        $post('ጥያቄ ስለ ሽልማት አሰጣጥ', '');
        $post(str_repeat('very long title ', 14), '');
        foreach (DB::table('gates_threads')->pluck('slug') as $slug) $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]{0,89}$/', (string) $slug);
    }
}
