<?php
declare(strict_types=1);

namespace Tests\Unit;

use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * A POST swapped without a reload (owner, Dec 2026: "NO reloads. FULL SPA, everywhere") must
 * never have its redirect FOLLOWED by the script — a gateway redirect followed by fetch is
 * refused after the POST happened, and the only recovery would be submitting twice. So the
 * script's POSTs get the destination as data; everybody else's are untouched.
 */
final class SiteNavPostTest extends TestCase
{
    private function post(array $headers, string $token = 'tok-ok'): \Psr\Http\Message\ResponseInterface
    {
        $_SESSION['csrf_token'] = 'tok-ok';
        $r = (new ServerRequestFactory())->createServerRequest('POST', 'https://ag.test/account/messages/to/somebody')
            ->withParsedBody(['body' => 'hi', '_token' => $token]);
        foreach ($headers as $k => $v) $r = $r->withHeader($k, $v);
        unset($_SESSION['user_id'], $_SESSION['member_id'], $_SESSION['account_id']);
        return \Tests\Support\TestApp::build()->handle($r);
    }

    public function test_a_stale_token_comes_back_as_the_page_to_go_to_not_a_refusal(): void
    {
        // fetch sends Origin on a same-origin POST, so the token check sends the form back
        // with its fields (FormReplay) and that, too, is swapped rather than reloaded.
        $res = $this->post(['X-Site-Nav-Post' => '1', 'Accept' => 'text/html', 'Origin' => 'https://ag.test'], 'stale');
        $this->assertSame(200, $res->getStatusCode());
        $this->assertNotSame('', $res->getHeaderLine('X-Site-Nav-Location'));
    }

    public function test_the_scripts_post_gets_the_destination_and_not_a_redirect(): void
    {
        $res = $this->post(['X-Site-Nav-Post' => '1', 'Accept' => 'text/html']);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringStartsWith('/account/login', $res->getHeaderLine('X-Site-Nav-Location'));
        $this->assertSame('', $res->getHeaderLine('Location'), 'nothing for fetch to follow');
    }

    public function test_every_other_post_is_untouched(): void
    {
        $res = $this->post(['Accept' => 'text/html']);
        $this->assertGreaterThanOrEqual(300, $res->getStatusCode());
        $this->assertLessThan(400, $res->getStatusCode());
        $this->assertSame('', $res->getHeaderLine('X-Site-Nav-Location'));
    }

    public function test_the_script_never_follows_a_post_redirect_and_never_resubmits_after_sending(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/site-nav.js');
        $this->assertMatchesRegularExpression("~method: 'POST'[^;]*redirect: 'manual'~s", $js);
        $this->assertStringContainsString("'X-Site-Nav-Post': '1'", $js);
        // The only native resubmit is after a 403 with no page (the token check refused it).
        $this->assertSame(1, substr_count($js, 'nativeSubmit(f, b);'));
        $this->assertStringContainsString('if (res.status === 403) { nativeSubmit(f, b); return; }', $js);
    }
}
