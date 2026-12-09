<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\QuestionnaireIntro;
use AfricaGates\Services\QuestionnaireService as Q;
use DI\ContainerBuilder;
use Illuminate\Database\Capsule\Manager as DB;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\TestCase;

/**
 * /my-work/{token}, the nominee's questionnaire, through the real router.
 *
 * The template was destroyed with the old pages on 3 Oct and not rebuilt, so the link in
 * every questionnaire invitation and reminder answered a 500. Nothing in the suite noticed:
 * the questionnaire's own tests drive the SERVICE, and the one that fetched the page asserted
 * only that a GET changes nothing — which a 500 also satisfies. So this asserts the page.
 *
 * What it holds, because each is a way the page can look fine and fail somebody:
 *   · the brief comes first, and the questions only after the nominee has read it;
 *   · every question is in the DOM at once — the one-at-a-time layer is JavaScript HIDING
 *     fieldsets, so a page without the script still posts every answer;
 *   · the upload is its own form, after the main one (a nested form is silently dropped);
 *   · a dead link is a 404 that says nothing about whether it ever existed;
 *   · the page is noindex, because the token in its URL is the nominee's whole credential.
 */
final class MyWorkPageTest extends TestCase
{
    private const PROG = 97;      // TINYINT-safe: an id above 255 clamps on MySQL
    private const CYCLE = 9700;
    private const CAT = 9700;
    private const NOM = 9701;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('gates_award_programmes')->insertOrIgnore([
            'id' => self::PROG, 'title' => 'Teaching Award', 'slug' => 'prog-9700',
        ]);
        DB::table('gates_award_cycles')->insertOrIgnore([
            'id' => self::CYCLE, 'programme_id' => self::PROG, 'year' => 2026,
            'status' => 'judging', 'results_date' => '2026-11-20 18:00:00',
        ]);
        DB::table('gates_award_categories')->insertOrIgnore([
            'id' => self::CAT, 'cycle_id' => self::CYCLE, 'title' => 'Primary', 'slug' => 'cat-9700',
        ]);
        DB::table('gates_nominees')->insertOrIgnore([
            'id' => self::NOM, 'category_id' => self::CAT, 'name' => 'Bola Adeyemi',
            'organisation' => 'Green Roots', 'country_code' => 'NG', 'status' => 'approved',
        ]);
        DB::table('gates_nominations')->insertOrIgnore([
            'id' => self::NOM, 'cycle_id' => self::CYCLE, 'category_id' => self::CAT,
            'nominee_name' => 'Bola Adeyemi', 'nominee_email' => 'bola@example.org',
            'country_code' => 'NG', 'reason' => 'Planted 12000 trees with 40 schools.',
            'nominator_name' => 'Ade', 'nominator_email' => 'ade@example.org',
            'status' => 'approved', 'reference' => 'AFG-NOM-9701',
        ]);
        foreach ([['impact', 'Impact'], ['originality', 'Originality'],
                  ['reach', 'Reach'], ['integrity', 'Integrity']] as $i => [$slug, $label]) {
            DB::table('gates_judge_criteria')->insertOrIgnore([
                'id' => 9710 + $i, 'programme_id' => null, 'slug' => $slug, 'label' => $label,
                'description' => 'x', 'weight' => 25, 'sort_order' => $i + 1, 'is_active' => 1,
            ]);
        }
            $this->shortlistNominees();   // the questionnaire asks the shortlist only
    }

    public function test_the_brief_comes_before_the_questions(): void
    {
        $token = $this->open();
        $res = $this->get('/my-work/' . $token);
        $html = (string) $res->getBody();

        $this->assertSame(200, $res->getStatusCode(), $this->excerpt($html));
        $this->assertStringContainsString('action="/my-work/' . $token . '/ready"', $html,
            'the brief has no way past it');
        $this->assertStringNotContainsString('data-mw-step', $html,
            'the questions were drawn before the nominee was told what this takes');
    }

    public function test_every_question_is_in_the_page_at_once(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        // The questions THIS submission is asked, which is what the page draws — not the
        // programme's raw list, which an adaptive questionnaire may narrow.
        $qs = Q::formFor($token)['questions'];
        $this->assertNotEmpty($qs);
        foreach ($qs as $q) {
            $this->assertStringContainsString('name="a[' . $q['slug'] . ']"', $html,
                'question "' . $q['slug'] . '" is not in the form, so it cannot be answered');
        }
        $this->assertStringContainsString('value="submit"', $html);
        $this->assertStringContainsString('value="save"', $html);
        $this->assertStringContainsString('name="declared_name"', $html);
        // Nothing hidden by the server: the one-question layer is the script's, and a page
        // without it must still post every answer.
        $this->assertDoesNotMatchRegularExpression('/<fieldset[^>]*data-mw-step[^>]*\bhidden\b/', $html);
        $this->assertStringContainsString('/assets/js/my-work.js', $html);
        $this->assertStringNotContainsString('data-ag-share', $html, 'the page offers to share a link that IS the nominee\'s login');
    }

    /**
     * The upload posts the ANSWERS with the file (reported 7 Dec 2026: "we keep uploading,
     * but it keeps going back, and all the details are not there"). It used to be a second
     * form that carried only the file, so every answer typed since the last save was lost.
     */
    public function test_the_upload_button_posts_the_answers_with_the_file(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        $main  = strpos($html, 'action="/my-work/' . $token . '"');
        $close = strpos($html, '</form>', (int) $main);
        $btn   = strpos($html, 'formaction="/my-work/' . $token . '/upload"');
        $this->assertNotFalse($btn, 'there is no way to attach a file');
        $this->assertGreaterThan($main, $btn);
        $this->assertLessThan($close, $btn, 'the upload is outside the form that holds the answers');
        $this->assertStringContainsString('formenctype="multipart/form-data"', $html);
        $this->assertStringNotContainsString(' action="/my-work/' . $token . '/upload"', $html,
            'a separate upload form posts the file without the answers');
        $this->assertSame(1, substr_count($html, 'data-mw-form'), 'one questionnaire form only');
    }

    public function test_an_upload_without_a_file_still_saves_every_answer(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $res = $this->post('/my-work/' . $token . '/upload', [
            'a' => ['summary' => 'Health outreach for widows in Festac.', 'setback' => 'Turnout beyond projections.'],
            'w' => [['uid' => 'w1', 'title' => 'Guardian coverage', 'link' => 'https://guardian.ng/x']],
            'uid' => 'w1',
        ]);

        $this->assertSame(302, $res->getStatusCode());
        $this->assertStringEndsWith('#mw-works', $res->getHeaderLine('Location'));
        $form = Q::formFor($token);
        $this->assertSame('Turnout beyond projections.', $form['answers']['setback'] ?? null);
        $this->assertSame('Guardian coverage', $form['works'][0]['title'] ?? null);
    }

    public function test_a_save_returns_to_the_step_it_was_made_on(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $res = $this->post('/my-work/' . $token, ['a' => ['setback' => 'x'], 'action' => 'save', 'at' => 'q-setback']);
        $this->assertStringEndsWith('#q-setback', $res->getHeaderLine('Location'));

        $res = $this->post('/my-work/' . $token, ['a' => ['setback' => 'x'], 'action' => 'save',
                                                  'at' => "q-x\r\nSet-Cookie: a=b"]);
        $this->assertSame('/my-work/' . $token, $res->getHeaderLine('Location'), 'an unknown step is ignored');
    }

    /** Three links pasted into the coverage box were silently thrown away on save. */
    public function test_several_links_in_the_link_question_are_kept(): void
    {
        $token = $this->open();
        $links = "https://kindpathreliance.org/blog?slug=a.\n\nhttps://guardian.ng/news/b/?v=6ae6\n\nhttps://kindpathreliance.org/blog?slug=c";
        Q::saveDraft($token, ['coverage' => $links], []);
        $this->assertSame($links, Q::formFor($token)['answers']['coverage'] ?? null);

        Q::saveDraft($token, ['coverage' => 'guardian.ng/news/b'], []);
        $this->assertSame('https://guardian.ng/news/b', Q::formFor($token)['answers']['coverage'] ?? null);
    }

    public function test_the_form_never_lets_the_browser_block_a_save(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        // A field the browser judges invalid on a step the script has hidden cannot be shown,
        // so the browser refuses to post at all and the page reopens at the last good save.
        $this->assertMatchesRegularExpression('/<form[^>]*data-mw-form[^>]*novalidate/', $html);
        $this->assertStringNotContainsString('type="url"', $html);
    }

    /**
     * Every step but the last can be left forwards, and the map reaches every step.
     *
     * The last QUESTION had no Next, while the works and the send step come after it — so a
     * nominee who answered everything stood on the last question with only Back, and "Send to
     * the judges" was unreachable by any button (reported 8 Dec 2026: "no submit button").
     */
    public function test_send_can_always_be_reached(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);   // past the brief, to the questions
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        preg_match_all('~<fieldset[^>]*data-mw-step[^>]*>(.*?)</fieldset>~s', $html, $m);
        $steps = $m[1];
        $this->assertGreaterThan(2, count($steps));
        foreach (array_slice($steps, 0, -1) as $i => $body) {
            $this->assertStringContainsString('data-mw-next', $body, 'step ' . ($i + 1) . ' has no way forward');
        }
        $this->assertStringContainsString('value="submit"', end($steps), 'the last step does not send');
        $this->assertSame(count($steps), substr_count($html, 'data-mw-goto='), 'the map does not reach every step');
    }

    public function test_the_links_box_lists_what_it_found(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);   // past the brief, to the questions
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        $this->assertMatchesRegularExpression('~<textarea[^>]*inputmode="url"[^>]*data-mw-links~', $html);
        $this->assertStringContainsString('data-mw-links-list', $html);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertStringContainsString('is not a whole link', $js);
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/components/my-work.css');
        $this->assertMatchesRegularExpression('~textarea\.mw__in\{[^}]*field-sizing:content~', $css, 'the box scrolls inside itself again');
    }

    /**
     * A refused send lists the questions still needing an answer, each a link to `#q-<slug>`.
     * Every question but the open one is a HIDDEN step, so a plain hash link changed the URL and
     * showed nothing (9 Dec 2026): the list that tells somebody what is stopping them could not
     * take them there. my-work.js opens the step a page link points into.
     */
    public function test_the_still_missing_list_opens_the_question_it_names(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $this->post('/my-work/' . $token, ['action' => 'submit', 'a' => [], 'declared_name' => '']);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        $this->assertMatchesRegularExpression('~still need an answer.*?<a href="#q-[a-z0-9_]+">~s', $html,
            'a refused send no longer lists what is missing');
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertMatchesRegularExpression('~closest\(\'a\[href\^="#"\]\'\).*?closest\(\'\[data-mw-step\]\'\).*?show\(i, true\)~s', $js,
            'a link to a hidden question changes the URL and shows nothing');
    }

    /**
     * Send sits two steps past the last question, so a nominee part-way through could not see
     * that it existed (9 Dec 2026). Every question carries a way to it, and the link points at
     * a step that exists, so the click handler above has something to open.
     */
    public function test_every_question_offers_review_and_send(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        $this->assertStringContainsString('id="mw-send"', $html);
        preg_match_all('~<fieldset class="mw__q" id="q-[^"]+".*?</fieldset>~s', $html, $m);
        $this->assertGreaterThan(1, count($m[0]), 'no question steps rendered');
        foreach ($m[0] as $step) {
            $this->assertStringContainsString('<a href="#mw-send">', $step,
                'a question step has no way to the send step');
        }
    }

    /**
     * The design pass of 9 Dec 2026, held where each part can silently regress:
     *  - the eleven step buttons filled the first screen of a small phone, so the numbers fold
     *    behind "Question n of N" and only Works and Send stay out;
     *  - the send step named a COUNT of missing questions and not which, so there was nothing
     *    to review before pressing Send — it lists them now, as links;
     *  - iOS autocorrected and capitalised the link fields;
     *  - only one blank work was drawn, with no way to add a second short of saving.
     */
    public function test_the_page_fits_a_phone_and_the_send_step_is_a_review(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        $this->assertMatchesRegularExpression('~<details class="mw__jump"[^>]*>\s*<summary[^>]*><span class="mw__where-l" data-mw-where-l>Question 1 of \d+</span><span class="mw__where-s" data-mw-where-s aria-hidden="true">1 of \d+</span></summary>\s*<ol>.*?data-mw-goto="0"~s', $html,
            'the question numbers are out on the page again, filling the first screen');

        preg_match('~<fieldset class="mw__q mw__send".*?</fieldset>~s', $html, $send);
        $this->assertNotEmpty($send);
        $this->assertMatchesRegularExpression('~still need an answer:.*?<li data-mw-needs="a-[a-z0-9_]+"><a href="#q-[a-z0-9_]+">~s', $send[0],
            'the send step counts the missing questions without naming them');

        preg_match_all('~<(?:input|textarea)[^>]*inputmode="url"[^>]*>~', $html, $urls);
        $this->assertNotEmpty($urls[0]);
        foreach ($urls[0] as $f) {
            $this->assertStringContainsString('autocorrect="off"', $f, 'a link field autocorrects');
            $this->assertStringContainsString('autocapitalize="none"', $f, 'a link field capitalises');
        }

        $this->assertMatchesRegularExpression('~data-mw-more data-mw-max="\d+"~', $html, 'no way to add a second work');
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertStringContainsString("querySelector('[data-mw-more]')", $js);
        $this->assertStringContainsString("querySelectorAll('[data-mw-needs]')", $js, 'the review is not recomputed from the boxes');
    }

    /**
     * A saved work folds to one line and opens to edit; the blank one stays open (9 Dec 2026:
     * five fields per item made the step a page per work on a phone). Folded fields are still
     * in the form, so a save posts them. And Return in a one-line answer means Next, not a
     * save-and-reload under a key labelled "Go".
     */
    public function test_saved_works_fold_and_return_moves_on(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        Q::saveDraft($token, [], [['uid' => 'w1', 'title' => 'Reading club', 'kind' => 'award', 'year' => '2024', 'link' => '', 'description' => '']]);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        $this->assertMatchesRegularExpression('~<details class="mw__fold"><summary><span class="mw__fold-t">Reading club</span><span class="mw__fold-m">An award · 2024</span></summary>\s*<div class="mw__fields">.*?name="w\[0\]\[title\]" value="Reading club"~s', $html,
            'a saved work is drawn as five open fields again');
        preg_match_all('~<div class="mw__work" data-mw-work>(.*?)</div>\s*(?:</details>\s*)?</div>~s', $html, $rows);
        $this->assertCount(2, $rows[1]);
        $this->assertStringNotContainsString('mw__fold', $rows[1][1], 'the blank work is folded shut');

        $this->assertMatchesRegularExpression('~<input class="mw__in" id="a-[a-z0-9_]+"[^>]*enterkeyhint="next"~', $html);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertMatchesRegularExpression("~addEventListener\('keydown'.*?e\.key !== 'Enter'.*?\[data-mw-next\].*?preventDefault\(\)~s", $js,
            'Return in an answer saves and reloads again');
    }

    /**
     * The guided form is a flow page: the tab bar took a ninth of a small phone and offered
     * four ways to leave half-way through (9 Dec 2026). The interview already was one.
     */
    public function test_the_form_has_no_tab_bar(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        $this->assertStringContainsString('data-mw-form', $html);
        $this->assertStringNotContainsString('class="ag-tabbar"', $html, 'the tab bar is back on the questionnaire');
    }

    /**
     * On a phone the header and the badge cost the first screen its question (9 Dec 2026): the
     * name moved from the three-line headline into the kicker, and the badge repeating "Question
     * n of N" is hidden while the map shows — but kept where the map is off, with no script.
     */
    public function test_the_header_and_the_badge_leave_room_for_the_question(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        $this->assertMatchesRegularExpression('~<p class="mw__kicker">[^<]+ · [^<]+</p>\s*(?:\{#.*?#\}\s*)?<h1 class="mw__h1">Tell the judges about your work</h1>~s', $html,
            'the nominee\'s name is back in the phone headline');
        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/components/my-work.css');
        $this->assertStringContainsString('.mw__map:not([hidden]) ~ .mw__q .mw__qn{ display:none }', $css,
            'the question number is drawn twice again');
    }

    /**
     * The guided form saved nothing until "Save and finish later" was pressed, so a phone that
     * discarded the tab discarded the answers (9 Dec 2026). my-work.js posts the draft as
     * `autosave` on every step change and when the page is put away. It stores the same
     * draft, answers in JSON rather than a redirect, never sends, and leaves the flash for the
     * page the person is actually looking at.
     */
    public function test_the_form_saves_itself_in_the_background(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $_SESSION['mywork_notice'] = 'pending';

        $res = $this->post('/my-work/' . $token, ['a' => ['setback' => 'kept'], 'w' => [], 'action' => 'autosave', 'declared_name' => 'Bola Adeyemi']);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('', $res->getHeaderLine('Location'), 'a background save redirected');
        $this->assertSame(['ok' => true], json_decode((string) $res->getBody(), true));
        $this->assertSame('kept', Q::formFor($token)['answers']['setback'] ?? null, 'the draft was not stored');
        $this->assertSame('pending', $_SESSION['mywork_notice'] ?? null, 'a background save ate the flash');
        $this->assertNotSame('submitted', (string) Q::byToken($token)->status, 'a background save sent the form');

        // Nothing carried, nothing saved — and said so, rather than reported as kept.
        $this->assertSame(422, $this->post('/my-work/' . $token, ['action' => 'autosave'])->getStatusCode());

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertStringContainsString("fd.set('action', 'autosave')", $js);
        $this->assertStringContainsString("ag.on(document, 'visibilitychange'", $js, 'nothing saves when the page is put away');
        $this->assertStringContainsString('navigator.sendBeacon', $js);
        $this->assertMatchesRegularExpression("~data-mw-next\],\[data-mw-back\],\[data-mw-goto\]'\);\s*if \(b\) autosave\(false\)~", $js, 'a step change does not save');
    }

    /**
     * maxlength stops taking letters and says nothing, so on a phone the limit read as a broken
     * keyboard (9 Dec 2026). Every long answer with a limit has a counter the box points at,
     * which my-work.js fills from 80% of the limit and turns into a plain sentence at it.
     */
    public function test_a_long_answer_shows_how_close_it_is_to_its_limit(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();

        preg_match_all('~<textarea class="mw__in" id="a-([a-z0-9_]+)"[^>]*maxlength="(\d+)"[^>]*>~', $html, $boxes, PREG_SET_ORDER);
        $this->assertNotEmpty($boxes);
        foreach ($boxes as [$tag, $slug, $max]) {
            $this->assertMatchesRegularExpression('~aria-describedby="[^"]*\bc-' . $slug . '\b~', $tag, $slug . ' does not point at its counter');
            $this->assertStringContainsString('<p class="mw__count" id="c-' . $slug . '" data-mw-count="' . $max . '" hidden></p>', $html, $slug . ' has no counter');
        }
        $this->assertStringContainsString('data-mw-full="That is the limit: %m% characters.', $html);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertMatchesRegularExpression("~c\.hidden = !max \|\| n < max \* 0\.8~", $js, 'the counter never shows');
    }

    /**
     * A file over the limit is stopped in the browser, before it is posted (9 Dec 2026). A post
     * over `post_max_size` is discarded whole by PHP, the answers riding with the file included.
     */
    public function test_an_oversized_file_is_stopped_before_it_is_posted(): void
    {
        $token = $this->open();
        QuestionnaireIntro::markSeen($token);
        $html = (string) $this->get('/my-work/' . $token)->getBody();
        $this->assertStringContainsString('data-max-bytes="' . (Q::MAX_FILE_MB * 1048576) . '"', $html);
        $this->assertMatchesRegularExpression('/<button[^>]*data-mw-upload[^>]*formaction="\/my-work\/' . $token . '\/upload"/', $html);
        $this->assertStringContainsString('data-mw-upload-msg', $html);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/my-work.js');
        $this->assertStringContainsString("querySelector('[data-mw-upload]')", $js);
        $this->assertStringContainsString('f.size > max', $js);
    }

    public function test_a_dead_link_is_a_quiet_404(): void
    {
        $res = $this->get('/my-work/' . str_repeat('0', 32));
        $html = (string) $res->getBody();

        $this->assertSame(404, $res->getStatusCode());
        $this->assertStringContainsString('This link is not working', $html);
        $this->assertStringNotContainsString('data-mw-form', $html);
    }

    public function test_the_page_is_not_indexed(): void
    {
        $token = $this->open();
        $this->assertStringContainsString('noindex',
            $this->get('/my-work/' . $token)->getHeaderLine('X-Robots-Tag'));
    }

    private function open(): string
    {
        $r = Q::open(self::NOM);
        $this->assertTrue($r['ok'], (string) $r['message']);
        return (string) $r['token'];
    }

    /** @param array<string,mixed> $body */
    private function post(string $path, array $body): ResponseInterface
    {
        $app = $this->app();
        $req = (new ServerRequestFactory())->createServerRequest('POST', $path)->withParsedBody($body);
        return $app->handle($req);
    }

    private function app(): \Slim\App
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($builder->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app;
    }

    private function get(string $path): ResponseInterface
    {
        $builder = new ContainerBuilder();
        $builder->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php');
        AppFactory::setContainer($builder->build());
        $app = AppFactory::create();
        (require dirname(__DIR__, 2) . '/src/routes.php')($app);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
    }

    private function excerpt(string $html): string
    {
        return mb_substr(trim(strip_tags($html)), 0, 600);
    }
}
