<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\Seo\IndexNow;
use AfricaGates\Services\Social\Handles;
use Illuminate\Database\Capsule\Manager as DB;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * Telling Bing, Yandex, Seznam and Naver about new profile addresses (Seo\IndexNow).
 *
 * The network is never touched: run() refuses to post under the suite unless a poster is
 * handed in, and every case here hands one in and reads what it was given.
 */
final class IndexNowTest extends TestCase
{
    private function live(string $name): string
    {
        $pid = (int) DB::table('gates_award_programmes')->insertGetId(['slug' => 'p' . crc32($name), 'title' => 'P', 'is_active' => 1, 'sort_order' => 1]);
        $cy = (int) DB::table('gates_award_cycles')->insertGetId(['programme_id' => $pid, 'year' => 2026, 'status' => 'voting']);
        $cat = (int) DB::table('gates_award_categories')->insertGetId(['cycle_id' => $cy, 'slug' => 'c' . crc32($name), 'title' => 'Teacher', 'sort_order' => 1]);
        $id = (int) DB::table('gates_nominees')->insertGetId(['category_id' => $cat, 'name' => $name, 'status' => 'approved', 'country_code' => 'NG']);
        return (string) Handles::forNominee($id);
    }

    public function test_new_addresses_are_sent_once_and_only_when_received(): void
    {
        $a = $this->live('Amina Bello');
        $sent = [];
        $status = 500;
        $post = function (string $url, string $json) use (&$sent, &$status): int { $sent[] = [$url, json_decode($json, true)]; return $status; };

        // Refused: nothing is marked sent, so the next run tries the same address again.
        $this->assertSame(-1, IndexNow::run('https://africagates.org', $post));
        $status = 202;
        $this->assertSame(1, IndexNow::run('https://africagates.org', $post));
        $this->assertCount(2, $sent);
        [$url, $body] = $sent[1];
        $this->assertSame(IndexNow::ENDPOINT, $url);
        $this->assertSame('africagates.org', $body['host']);
        $this->assertSame(['https://africagates.org/@' . $a], $body['urlList']);
        $this->assertSame('https://africagates.org/indexnow/' . $body['key'] . '.txt', $body['keyLocation']);

        // Received: not sent again; a new address is, alone.
        $this->assertSame(0, IndexNow::run('https://africagates.org', $post));
        $b = $this->live('Chidi Okafor');
        $this->assertSame(1, IndexNow::run('https://africagates.org', $post));
        $this->assertSame(['https://africagates.org/@' . $b], end($sent)[1]['urlList']);
    }

    public function test_switched_off_or_not_a_public_host_sends_nothing(): void
    {
        $this->live('Amina Bello');
        $calls = 0;
        $post = function () use (&$calls): int { $calls++; return 200; };

        DB::table('gates_settings')->insert(['key_name' => IndexNow::ENABLED, 'value' => '0']);
        $this->assertSame(0, IndexNow::run('https://africagates.org', $post));
        $this->assertSame(0, $calls);

        foreach (['http://africagates.org', 'https://localhost', 'https://127.0.0.1', 'https://ag.test', 'https://x.invalid'] as $h) {
            $this->assertFalse(IndexNow::publicHost($h), $h . ' counted as public');
        }
        $this->assertTrue(IndexNow::publicHost('https://africagates.org'));
        // Under the suite, without a poster, it never reaches the network at all.
        DB::table('gates_settings')->where('key_name', IndexNow::ENABLED)->update(['value' => '1']);
        $this->assertSame(0, IndexNow::run('https://africagates.org'));
    }

    public function test_the_key_file_serves_only_the_current_key(): void
    {
        $key = IndexNow::key();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $key);
        $this->assertSame($key, IndexNow::key(), 'the key changed between asks');

        $get = fn (string $p) => \Tests\Support\TestApp::build()->handle((new ServerRequestFactory())->createServerRequest('GET', 'https://ag.test' . $p));
        $res = $get('/indexnow/' . $key . '.txt');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame($key, trim((string) $res->getBody()));
        $this->assertSame(404, $get('/indexnow/' . str_repeat('0', 32) . '.txt')->getStatusCode());
    }
}
