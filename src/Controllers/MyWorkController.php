<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\Notifier;
use AfricaGates\Services\QuestionnaireService;
use AfricaGates\Support\ClientIp;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * "Tell the judges about your work" — the nominee's own page.
 *
 * ── OPEN TO GUESTS, WITH A TOKEN AS THE WHOLE CREDENTIAL ─────────────────────
 *
 * The third page on this platform built that way, after the claim link and the interview
 * link, and for the same reason each time: a nominee has no account, and requiring one to
 * describe their own work would shut out exactly the population the awards exist to find.
 * The token opens one submission and does four things — read it, save a draft, attach a
 * file, send it.
 *
 * ── SAVING IS CHEAP AND SUBMITTING IS DELIBERATE ─────────────────────────────
 *
 * A draft save never validates anything: somebody filling this in on a phone between other
 * work must be able to leave half a sentence and come back tomorrow. A form that refuses to
 * save until it is perfect is a form that gets abandoned, and an abandoned questionnaire is
 * a judge reading a nominator's paragraph again.
 *
 * Submitting is the only step that checks the required answers, and it is the step that puts
 * the work in front of the panel — so it asks for a typed name first.
 *
 * ── AND FILE UPLOADS ARE THEIR OWN REQUEST ───────────────────────────────────
 *
 * Separate from the draft save, because an upload can fail on its own — too large, or a type
 * the platform will not store — and losing a page of typing to a rejected attachment is
 * exactly the kind of thing that stops somebody finishing.
 */
final class MyWorkController
{
    public function __construct(private readonly Twig $view) {}

    public function page(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $form  = QuestionnaireService::formFor($token);

        if ($form === null) {
            // Never says whether the token is unknown or spent: the difference between those
            // two answers is a way to test tokens.
            return $this->render($res->withStatus(404), null, $token, '', '');
        }

        $notice = (string) ($_SESSION['mywork_notice'] ?? '');
        $error  = (string) ($_SESSION['mywork_error'] ?? '');
        $missing = $_SESSION['mywork_missing'] ?? [];
        unset($_SESSION['mywork_notice'], $_SESSION['mywork_error'], $_SESSION['mywork_missing']);

        return $this->render($res, $form, $token, $notice, $error,
                             is_array($missing) ? $missing : []);
    }

    /** Save a draft, or send it to the panel — whichever button was pressed. */
    public function save(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $to    = '/my-work/' . $token;
        // Back to the step they were on, not question 1: reopening at the start after every
        // save read as "the form keeps going back".
        $here  = $to . self::stepAnchor($body);

        // A background save from my-work.js (9 Dec 2026): on every step change and whenever the
        // page is put away — the moment a phone discards a tab and the answers with it, since
        // nothing else saved until "Save and finish later" was pressed. Same draft, same rules;
        // it answers in JSON and leaves the flash alone, because nobody is looking at a reload.
        $auto = (string) ($body['action'] ?? '') === 'autosave';
        if (!$auto) unset($_SESSION['mywork_notice'], $_SESSION['mywork_error'], $_SESSION['mywork_missing']);

        $answers = is_array($body['a'] ?? null) ? $body['a'] : [];
        $works   = is_array($body['w'] ?? null) ? array_values($body['w']) : [];

        // The draft is stored on BOTH paths. A submit that fails validation must not throw
        // away what was typed on the way to failing.
        //
        // ── BUT ONLY WHEN THE FORM CARRIED A DRAFT ───────────────────────────
        //
        // saveDraft() REPLACES both lists with what it is given. The guided form always posts
        // them (every question, every work row, a blank one included); the interview's Send
        // form posts a name and nothing else, because its answers live in the ledger. Storing
        // a "draft" from that post wrote two empty lists over the nominee's works — every
        // link and file they had attached — in the instant before it went to the panel.
        $carried = array_key_exists('a', $body) || array_key_exists('w', $body);
        if ($carried) {
            $saved = QuestionnaireService::saveDraft($token, $answers, $works);
            if (!($saved['ok'] ?? false)) {
                if ($auto) return $this->json($res, ['ok' => false, 'message' => (string) $saved['message']], 422);
                $_SESSION['mywork_error'] = (string) $saved['message'];
                return $res->withHeader('Location', $here)->withStatus(302);
            }
        }

        // Never a send: sending is a person pressing the button with their name typed.
        if ($auto) return $this->json($res, ['ok' => $carried], $carried ? 200 : 422);

        if ((string) ($body['action'] ?? '') !== 'submit') {
            $_SESSION['mywork_notice'] = $carried ? (string) $saved['message'] : 'Nothing to save.';
            return $res->withHeader('Location', $here)->withStatus(302);
        }

        $r = QuestionnaireService::submit(
            $token,
            (string) ($body['declared_name'] ?? ''),
            ClientIp::from($req)
        );

        if ($r['ok'] ?? false) {
            $_SESSION['mywork_notice'] = (string) $r['message'];
        } else {
            $_SESSION['mywork_error']   = (string) $r['message'];
            $_SESSION['mywork_missing'] = $r['missing'] ?? [];
            // Open on the first question still needing an answer, so the person is shown
            // what is stopping them rather than the page they just left.
            $first = self::firstMissingSlug($token, (array) ($r['missing'] ?? []));
            if ($first !== '') $here = $to . '#q-' . $first;
        }
        return $res->withHeader('Location', $here)->withStatus(302);
    }

    /**
     * `#<step id>` from the posted `at`, or nothing. Only the shapes the page itself draws
     * are accepted, so a crafted value cannot put anything else into the Location header.
     *
     * @param array<string,mixed> $body
     */
    private static function stepAnchor(array $body): string
    {
        $at = (string) ($body['at'] ?? '');
        return preg_match('/^(q-[a-z0-9_]{1,60}|mw-works|mw-send)$/', $at) === 1 ? '#' . $at : '';
    }

    /** @param list<mixed> $missing question labels, as submit() reports them */
    private static function firstMissingSlug(string $token, array $missing): string
    {
        if ($missing === []) return '';
        foreach ((array) (QuestionnaireService::formFor($token)['questions'] ?? []) as $q) {
            if (in_array((string) ($q['label'] ?? ''), $missing, true)
                || in_array((string) ($q['slug'] ?? ''), $missing, true)) {
                $slug = (string) ($q['slug'] ?? '');
                return preg_match('/^[a-z0-9_]{1,60}$/', $slug) === 1 ? $slug : '';
            }
        }
        return '';
    }

    /**
     * The summary, for the nominee to check before they send.
     *
     * POST, because it may spend money and a GET is prefetched by browsers and link
     * scanners. Its own endpoint rather than part of the page render for the same reason
     * the judge's map is: a summary generated on every page view is generated again on
     * every refresh, and this page is one people leave open for an evening.
     */
    public function summary(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $r = \AfricaGates\Services\QuestionnaireSummary::build($token);

        return $this->json($res, [
            'ok'      => (bool) $r['ok'],
            'summary' => $r['summary'],
            'message' => (string) $r['message'],
        ]);
    }

    /**
     * The live interview: one turn in, the next question out.
     *
     * Holds a conversation and moves an outcome ledger. There used to be a second endpoint
     * beside this one — the guided chat, which walked a question list and stored an answer
     * against a slug. It is gone: it was a third way of answering, and the form now asks one
     * question at a time in the same shape.
     */
    public function interview(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $said  = trim((string) ($body['say'] ?? ''));

        $r = $said === ''
            ? \AfricaGates\Services\QuestionnaireInterview::open($token)
            : \AfricaGates\Services\QuestionnaireInterview::say($token, $said);

        return $this->json($res, $r, ($r['ok'] ?? false) ? 200 : 422);
    }

    /**
     * Leave the conversation for the form.
     *
     * A REDIRECT rather than JSON, because it is a navigation: the page that comes back is a
     * different page. It is also the reason this works with the script broken — the escape
     * hatch on every screen is a real form post, so a nominee whose JavaScript has failed can
     * still get out.
     */
    public function interviewSwitch(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $r = \AfricaGates\Services\QuestionnaireInterview::switchToForm($token);
        $_SESSION[($r['ok'] ?? false) ? 'mywork_notice' : 'mywork_error'] = (string) $r['message'];
        return $res->withHeader('Location', '/my-work/' . $token)->withStatus(302);
    }

    /**
     * Back to the conversation.
     *
     * The reverse of interviewSwitch(), which had none. A nominee who pressed "fill in the
     * form instead" — deliberately, or by accident on a phone — was in the form for the rest
     * of the cycle with no control anywhere on the page that would take them back.
     */
    public function interviewResume(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $r = \AfricaGates\Services\QuestionnaireInterview::switchToInterview($token);
        $_SESSION[($r['ok'] ?? false) ? 'mywork_notice' : 'mywork_error'] = (string) $r['message'];
        return $res->withHeader('Location', '/my-work/' . $token)->withStatus(302);
    }

    /** Talk, show, review. The nominee moving themselves between the interview's phases. */
    public function interviewPhase(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        \AfricaGates\Services\QuestionnaireInterview::setPhase($token, (string) ($body['phase'] ?? 'talk'));
        return $this->json($res, \AfricaGates\Services\QuestionnaireInterview::state($token));
    }

    /**
     * The nominee taking one of their own messages back.
     *
     * The undo route a verbatim doctrine has to have. "Stored exactly as you said it" with no
     * way out is a trap for anybody who mistypes a figure or names somebody who would rather
     * not be named — in a record a judging panel reads.
     */
    public function interviewAmend(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();

        $r = \AfricaGates\Services\QuestionnaireInterview::amend(
            $token,
            (int) ($body['turn'] ?? -1),
            (string) ($body['how'] ?? ''),
            (string) ($body['text'] ?? ''),
        );
        return $this->json($res, $r, ($r['ok'] ?? false) ? 200 : 422);
    }

    /**
     * The nominee correcting, or deleting, one of the machine's readings.
     *
     * This is the whole point of the review screen. Every value the model produced is labelled
     * machine-derived and carries the quote behind it, and none of it goes to a panel until a
     * person has had the chance to say "that is not what I meant".
     */
    public function interviewOutcome(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $slug  = (string) ($body['slug'] ?? '');

        $s = QuestionnaireService::byToken($token);
        if (!$s) return $this->json($res, ['ok' => false, 'message' => 'That link is not valid.'], 422);

        if ((string) ($body['action'] ?? '') === 'drop') {
            \AfricaGates\Services\QuestionnaireLedger::drop($s, $slug);
            $r = ['ok' => true, 'message' => 'Removed from what will be sent.'];
        } else {
            $r = \AfricaGates\Services\QuestionnaireLedger::correct($s, $slug, (string) ($body['text'] ?? ''));
            $r['message'] = ($r['ok'] ?? false) ? 'Changed to your words.' : (string) $r['reason'];
        }

        return $this->json($res, $r + \AfricaGates\Services\QuestionnaireInterview::state($token),
                           ($r['ok'] ?? false) ? 200 : 422);
    }

    /** JSON, with the headers a token-gated page needs on every one of its endpoints. */
    private function json(Response $res, array $payload, int $code = 200): Response
    {
        $res->getBody()->write((string) json_encode($payload));
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus($code);
    }

    /**
     * Read one of the AI's questions aloud. Returns MP3 bytes, not JSON.
     *
     * Addressed by TURN INDEX, never by text: the page says "speak turn 4 of my own
     * conversation", so this endpoint cannot be used to have the platform's ElevenLabs
     * account read out a stranger's paragraph. {@see QuestionnaireVoice::say()} for why that
     * shape also removes the need for a character quota.
     */
    public function speak(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();

        // Two ways to address a clip, both resolved server-side against this submission's
        // own material: a QUESTION by its slug (the form), or a TURN by its index (the
        // guided chat, retired — kept because a page left open across the deploy would
        // otherwise start erroring at the speaker button).
        $slug = trim((string) ($body['slug'] ?? ''));

        $r = $slug !== ''
            ? \AfricaGates\Services\QuestionnaireVoice::sayQuestion($token, $slug)
            : \AfricaGates\Services\QuestionnaireVoice::say($token, (int) ($body['turn'] ?? -1));

        if (!($r['ok'] ?? false)) {
            // JSON on failure, audio on success. The page needs to be able to tell the
            // nominee something ("the voice service did not answer — you can still read it")
            // and it cannot read a message out of an empty audio body.
            $res->getBody()->write((string) json_encode(['ok' => false,
                'message' => (string) ($r['message'] ?? 'Voice is not available.')]));
            return $res->withHeader('Content-Type', 'application/json')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                       ->withStatus(422);
        }

        $res->getBody()->write((string) $r['audio']);
        return $res
            ->withHeader('Content-Type', (string) ($r['mime'] ?? 'audio/mpeg'))
            ->withHeader('Content-Length', (string) strlen((string) $r['audio']))
            // Private, because the URL is behind a token that is the whole credential and a
            // shared cache holding a nominee's questionnaire audio would defeat that. Long,
            // because the clip for a given turn never changes — a replay should not cost a
            // round trip, let alone a character.
            ->withHeader('Cache-Control', 'private, max-age=86400')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * Transcribe a spoken answer and hand the words back to the page.
     *
     * Writes nothing. The nominee reads the transcription, corrects whatever the recogniser
     * misheard, and then sends it through the ordinary chat turn — so the answer stored
     * against their name is still one they approved, which is the promise the whole
     * questionnaire is built on.
     */
    public function listen(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $file  = $req->getUploadedFiles()['audio'] ?? null;

        $fail = static function (Response $res, string $message, int $status = 422): Response {
            $res->getBody()->write((string) json_encode(['ok' => false, 'message' => $message]));
            return $res->withHeader('Content-Type', 'application/json')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                       ->withStatus($status);
        };

        if ($file === null) return $fail($res, 'No recording arrived. Try the microphone again.');
        if ($file->getError() !== UPLOAD_ERR_OK) {
            return $fail($res, 'That recording did not finish uploading. On a weak connection, a '
                             . 'shorter answer usually gets through.');
        }

        $size = (int) ($file->getSize() ?? 0);
        if ($size > \AfricaGates\Services\VoiceService::MAX_AUDIO_BYTES) {
            return $fail($res, 'That recording is too long. Say it in two or three shorter pieces.');
        }

        $bytes = (string) $file->getStream()->getContents();

        $r = \AfricaGates\Services\QuestionnaireVoice::hear(
            $token,
            $bytes,
            (string) ($file->getClientFilename() ?? 'answer.webm'),
            (string) ($file->getClientMediaType() ?? 'audio/webm')
        );

        $res->getBody()->write((string) json_encode($r));
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus(($r['ok'] ?? false) ? 200 : 422);
    }

    /**
     * Read one answer as it is being written, and say the single most useful thing about it.
     *
     * ── WHY THIS IS NOT THE READINESS PANEL ──────────────────────────────────
     *
     * The readiness panel makes the same observations at the END, which is the worst moment:
     * the nominee has finished, they are ready to be done, and being sent back to four
     * questions reads as rejection rather than help. The likeliest response is to send it
     * anyway.
     *
     * Beside the box, while the thought is still in their head, "a number here would make this
     * much stronger" is a suggestion somebody acts on in ten seconds.
     *
     * Writes NOTHING. It is a read on text the nominee has not even saved yet, and a coach
     * that recorded its own opinions would be building a second, hidden assessment of a person
     * next to the one the judges are making.
     */
    public function coach(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $slug  = trim((string) ($body['slug'] ?? ''));
        $text  = (string) ($body['text'] ?? '');

        $json = function (array $payload) use ($res): Response {
            $res->getBody()->write((string) json_encode($payload));
            return $res->withHeader('Content-Type', 'application/json')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        };

        $s = QuestionnaireService::byToken($token);
        if (!$s) return $json(['ok' => false]);

        // The question is resolved from the SUBMISSION's own applicable set, not from anything
        // the caller sent: a coach that would read any slug against any text is a free
        // language-model endpoint on the operator's key.
        $question = null;
        foreach (QuestionnaireService::questionsFor($s) as $q) {
            if ((string) $q['slug'] === $slug) { $question = $q; break; }
        }
        if ($question === null) return $json(['ok' => false]);

        $r = \AfricaGates\Services\QuestionnaireCoach::read($question, $text);

        return $json(['ok' => true, 'state' => $r['state'], 'note' => $r['note'],
                      'nudge' => $r['nudge']]);
    }

    /**
     * The brief has been read. Until this, the questions do not start.
     *
     * A POST rather than a query flag, because it is a record that a person saw something —
     * and a mail scanner fetching every URL in a message must not be able to make that record
     * on their behalf. Same reasoning as the interview consent page.
     */
    public function ready(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        \AfricaGates\Services\QuestionnaireIntro::markSeen($token);
        return $res->withHeader('Location', '/my-work/' . $token)->withStatus(302);
    }

    /**
     * The spoken introduction: store it, transcribe it, hand back what we heard.
     *
     * Unlike a spoken ANSWER, this recording is KEPT — it is the artefact a judge is meant to
     * hear, not a way of typing. So it goes to disk, outside the web root, and the transcript
     * is a convenience alongside it rather than a replacement for it.
     */
    public function intro(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $file  = $req->getUploadedFiles()['audio'] ?? null;

        $json = function (array $payload, int $code = 200) use ($res): Response {
            $res->getBody()->write((string) json_encode($payload));
            return $res->withHeader('Content-Type', 'application/json')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                       ->withStatus($code);
        };

        $action = (string) ($body['action'] ?? 'record');

        if ($action === 'delete') {
            $r = \AfricaGates\Services\QuestionnaireIntro::remove($token);
            return $json(['ok' => (bool) $r['ok'], 'message' => (string) $r['message']],
                         ($r['ok'] ?? false) ? 200 : 422);
        }
        if ($action === 'consent') {
            $r = \AfricaGates\Services\QuestionnaireIntro::consent($token);
            return $json(['ok' => (bool) $r['ok'], 'message' => (string) $r['message']],
                         ($r['ok'] ?? false) ? 200 : 422);
        }

        if ($file === null) {
            return $json(['ok' => false, 'message' => 'No recording arrived. Try again.'], 422);
        }

        $r = \AfricaGates\Services\QuestionnaireIntro::record(
            $token, $file, (int) ($body['seconds'] ?? 0)
        );

        $form = QuestionnaireService::byToken($token);
        $r['state'] = \AfricaGates\Services\QuestionnaireIntro::state($form, $token);

        return $json($r, ($r['ok'] ?? false) ? 200 : 422);
    }

    /**
     * Play the recording back.
     *
     * Reachable with the submission's own token, because the nominee has no account and must
     * be able to hear what they just recorded before agreeing that a panel will. A panel
     * reaches the same file through the dossier, from a session.
     *
     * Streamed rather than redirected to a public path: the file is stored outside the web
     * root on purpose, and a nominee's voice behind nothing but an unlisted URL is a
     * confidentiality change nobody asked for.
     */
    public function introAudio(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $s     = QuestionnaireService::byToken($token);
        $path  = \AfricaGates\Services\QuestionnaireIntro::fileFor($s);

        if ($path === null) return $res->withStatus(404);

        $res->getBody()->write((string) file_get_contents($path));
        return $res
            ->withHeader('Content-Type', \AfricaGates\Services\QuestionnaireIntro::mimeFor($path))
            ->withHeader('Content-Length', (string) filesize($path))
            // Private: the URL carries a token that is the whole credential, and a shared
            // cache holding a nominee's voice would defeat that entirely.
            ->withHeader('Cache-Control', 'private, max-age=600')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * One file, attached to one listed work.
     *
     * Two callers. The form posts it as a page and is redirected back. The interview posts it
     * from inside the conversation (`Accept: application/json`) and gets the conversation's
     * state back, with a notice on the transcript so the interviewer can respond to the file
     * — the page then asks for that response with `/interview/react`.
     *
     * `request` names the interviewer's request this answers, so the file arrives titled with
     * what was asked for and the button is closed.
     */
    public function upload(Request $req, Response $res, array $args = []): Response
    {
        $token = (string) ($args['token'] ?? '');
        $body  = (array) $req->getParsedBody();
        $file  = $req->getUploadedFiles()['file'] ?? null;
        $json  = str_contains($req->getHeaderLine('Accept'), 'application/json');

        $rid   = preg_replace('/[^a-z0-9]/i', '', (string) ($body['request'] ?? '')) ?: '';
        $title = '';
        if ($rid !== '') {
            foreach ((array) (\AfricaGates\Services\QuestionnaireInterview::state($token)['requests'] ?? []) as $r) {
                if ($r['id'] === $rid) $title = $r['title'];
            }
        }

        // ── THE ANSWERS TRAVEL WITH THE FILE ─────────────────────────────────
        //
        // The form's Upload button posts the whole questionnaire here, not just the file.
        // When the upload was a separate form, everything typed since the last save was
        // discarded by the redirect — so somebody who wrote seven answers and then attached
        // a report came back to find the answers gone. Saved FIRST, so an upload that is
        // refused (too large, wrong type) still keeps every word.
        //
        // Only when the post carried them: the interview's upload sends a file alone, and a
        // "draft" built from that would write empty lists over what is stored.
        $draftSaved = false;
        if (!$json && (array_key_exists('a', $body) || array_key_exists('w', $body))) {
            $saved = QuestionnaireService::saveDraft(
                $token,
                is_array($body['a'] ?? null) ? $body['a'] : [],
                is_array($body['w'] ?? null) ? array_values($body['w']) : []
            );
            $draftSaved = (bool) ($saved['ok'] ?? false);
        }

        if ($file === null || $file->getError() === UPLOAD_ERR_NO_FILE) {
            $r = ['ok' => false, 'message' => $draftSaved
                ? 'Your answers are saved. No file was chosen — pick one, then press Upload.'
                : 'No file was chosen.'];
        } else {
            // A request's file gets a row of its own, keyed on the request, so asking for two
            // things and receiving two files never attaches the second over the first.
            $uid = (string) ($body['uid'] ?? '') ?: ($rid !== '' ? $rid : '');
            $r = QuestionnaireService::attachFile($token, $uid, $file, $title);
            if (($r['ok'] ?? false)) {
                \AfricaGates\Services\QuestionnaireInterview::fileArrived($token, $rid, $title,
                    mb_substr((string) $file->getClientFilename(), 0, 200));
            }
        }

        if ($json) {
            return $this->json($res, $r + \AfricaGates\Services\QuestionnaireInterview::state($token)
                                       + ['works' => QuestionnaireService::formFor($token)['works'] ?? []],
                               ($r['ok'] ?? false) ? 200 : 422);
        }
        $_SESSION[($r['ok'] ?? false) ? 'mywork_notice' : 'mywork_error'] = (string) $r['message'];
        // Back on the works step, where the file now shows as attached.
        return $res->withHeader('Location', '/my-work/' . $token . '#mw-works')->withStatus(302);
    }

    /** The interviewer answering a platform notice — a file arrived, a request was declined. */
    public function interviewReact(Request $req, Response $res, array $args = []): Response
    {
        $r = \AfricaGates\Services\QuestionnaireInterview::react((string) ($args['token'] ?? ''));
        return $this->json($res, $r, ($r['ok'] ?? false) ? 200 : 422);
    }

    /** "I can't share this" on one of the interviewer's upload buttons. */
    public function interviewDecline(Request $req, Response $res, array $args = []): Response
    {
        $body = (array) $req->getParsedBody();
        $r = \AfricaGates\Services\QuestionnaireInterview::declineFile((string) ($args['token'] ?? ''),
                                                                      (string) ($body['request'] ?? ''));
        return $this->json($res, $r, ($r['ok'] ?? false) ? 200 : 422);
    }

    /**
     * @param array<string,mixed>|null $form
     * @param list<string> $missing
     */
    private function render(Response $res, ?array $form, string $token,
                           string $notice, string $error, array $missing = []): Response
    {
        // ── WHICH QUESTIONNAIRE IS THIS PERSON ANSWERING? ────────────────────
        //
        // Decided by the STAMP on their own submission, written when they first opened the
        // link — never by the programme's current setting. An administrator switching a
        // programme mid-cycle must not change the rules under somebody halfway through, and
        // an AI outage must not convert their conversation into a form they never chose.
        //
        // `open()` is called here rather than on the first turn because the stamp has to exist
        // before anything renders, and because the greeting is written rather than generated —
        // so the first screen never waits on an API call and never fails at the worst possible
        // moment.
        if ($form !== null
            && \AfricaGates\Services\QuestionnaireInterview::open($token)['style']
               === \AfricaGates\Services\QuestionnaireStyle::INTERVIEW) {
            return $this->renderInterview($res, $form, $token, $notice, $error);
        }

        return $this->view->render($res, 'pages/my-work.twig', [
            'page_title'    => $form !== null ? 'Tell the judges about your work' : 'Your work',
            // The same minimal chrome the interview gets, for the same reason: this page is
            // reached by a token in an email, has exactly one thing to do, and every footer
            // link on it is an invitation to leave in the middle of describing your own work.
            'hide_chrome'   => true,
            'form'          => $form,
            'token'         => $token,
            'notice'        => $notice,
            'error'         => $error,
            'missing'       => $missing,
            'readiness'     => $form !== null
                ? \AfricaGates\Services\QuestionnaireChat::readiness($token)
                : ['ready' => false, 'missing' => [], 'thin' => [], 'works' => 0, 'files' => 0],
            // Whether the page renders a speaker and a microphone at all. With no ElevenLabs
            // key this is false and the questionnaire is exactly the working text conversation
            // it was before voice existed — no disabled buttons, no "unavailable" notices. A
            // nominee should never be shown the shape of a feature the operator has not bought.
            'voice'         => $form !== null && \AfricaGates\Services\QuestionnaireVoice::enabled(),
            // ── THE WAY BACK TO THE CONVERSATION ─────────────────────────────
            //
            // True only for somebody who WAS in the live interview and left it, and only
            // while it could actually run again. Offering it to a nominee whose programme
            // never had an interview would advertise a feature that is not theirs.
            'can_resume_interview' => $form !== null
                && \AfricaGates\Services\QuestionnaireStyle::interviewPossible(
                    (int) ($form['programme_id'] ?? 0) ?: null),
            // ── THE GUIDED CHAT IS GONE, AND `offer_chat` WITH IT ────────────
            //
            // "Answer by chatting" was a third way of answering, neither the live interview
            // nor the form: a question-by-question chat over the same draft. Three doors
            // onto one submission is not three times the help — it is a choice nobody has
            // the information to make, on the screen where somebody is describing their
            // life's work, and the flag that hid the door from some people and not others
            // made the page mean different things to different nominees.
            //
            // The form is that conversation now: one question at a time, asked rather than
            // listed, with the same microphone. The interview is still the interview.
            // ── THE BRIEF AND THE SPOKEN INTRODUCTION ────────────────────────
            //
            // `intro_ready` gates the questions. Somebody who has not been told how long this
            // takes, what a usable answer looks like, or that nothing is sent until they press
            // the button is being asked to describe their life's work in the dark.
            'brief'         => \AfricaGates\Services\QuestionnaireIntro::briefParagraphs(
                                $form !== null ? (int) ($form['programme_id'] ?? 0) : 0),
            'intro_ready'   => $form === null || \AfricaGates\Services\QuestionnaireIntro::seen(
                                QuestionnaireService::byToken($token)),
            'intro'         => \AfricaGates\Services\QuestionnaireIntro::state(
                                $form !== null ? QuestionnaireService::byToken($token) : null, $token),
            'intro_max'     => \AfricaGates\Services\QuestionnaireIntro::MAX_SECONDS,
            // What a judge is looking for, per question. Resolved here rather than in the
            // template because it is derived from the criterion and a template deciding that
            // would put the rubric's logic in the layer least able to explain itself.
            'looking_for'   => $form !== null
                ? array_reduce($form['questions'], static function (array $c, array $q): array {
                    $c[(string) $q['slug']] = \AfricaGates\Services\QuestionnaireCoach::lookingFor($q);
                    return $c;
                }, [])
                : [],
            'support_email' => Notifier::supportEmail(),
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * The live interview, which is its own screen rather than a mode on the form.
     *
     * ── WHY A SECOND TEMPLATE AND A SECOND ALPINE SCOPE ──────────────────────
     *
     * The two styles are mutually exclusive per submission — the stamp decides, once — so they
     * never appear on one page. Sharing a scope would mean every nominee in a conversation
     * carrying the form's works list, its readiness panel and its spoken-introduction state,
     * none of which their screen has, and it would mean one template holding two layouts that
     * share nothing but a token.
     *
     * @param array<string,mixed> $form
     */
    private function renderInterview(Response $res, array $form, string $token,
                                     string $notice, string $error): Response
    {
        $state = \AfricaGates\Services\QuestionnaireInterview::state($token);
        $s     = QuestionnaireService::byToken($token);
        $pid   = ($s->programme_id ?? null) !== null ? (int) $s->programme_id : null;

        return $this->view->render($res, 'pages/my-work/interview.twig', [
            'page_title' => 'Your interview',
            // ── NO SITE CHROME ON THIS SCREEN ────────────────────────────────
            //
            // No top nav, no mobile tab bar, no footer, no floating guide. Three reasons, and
            // the third is the one that decided it:
            //
            //   • It is what the design specifies — the app surface is the whole screen.
            //   • A conversation with a pinned composer cannot share a viewport with a fixed
            //     tab bar. The composer ends up underneath it.
            //   • Every one of those twenty footer links is an invitation to leave in the
            //     middle of describing your life's work, on a deadline, to somebody who may
            //     not find their way back. This page is reached by a token in an email and
            //     has exactly one thing to do.
            'hide_chrome' => true,
            'form'       => $form,
            'token'      => $token,
            'notice'     => $notice,
            'error'      => $error,
            'iv'         => $state,
            // Same rule as the form: with no ElevenLabs key the page renders no speaker and no
            // microphone at all, rather than disabled buttons. A nominee should never be shown
            // the shape of a feature the operator has not bought.
            'voice'      => \AfricaGates\Services\QuestionnaireVoice::enabled(),
            'deadline'   => $form['deadline'] ?? '',
            'persona'    => (string) (\AfricaGates\Services\QuestionnaireStyle::config($pid)['persona'] ?? ''),
            // The composer's maxlength comes from the same constant the server truncates at,
            // so the two cannot drift into a limit the nominee cannot see.
            'say_max'    => \AfricaGates\Services\QuestionnaireInterview::MAX_SAY_CHARS,
        ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
