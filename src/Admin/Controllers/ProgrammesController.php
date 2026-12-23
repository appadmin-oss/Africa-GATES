<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Support\Carbon;
use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Services\CacheService;

class ProgrammesController
{
    public function __construct(
        private readonly Twig $view,
        private readonly AuditService $audit,
        private readonly ?CacheService $cache = null,
    ) {}

    /** Bust the public programmes cache so /nominate, /vote and /awards reflect edits at once. */
    /**
     * Drop every cached view derived from a cycle's phase — not just
     * `awards:active`. Clearing only that one key is why an admin could change
     * a cycle, see "Cycle saved.", and watch /vote keep advertising the old
     * phase for up to ten minutes.
     */
    private function bustAwardsCache(): void { ($this->cache ?? new \AfricaGates\Services\CacheService())->forgetAwardViews(); }

    public function index(Request $req, Response $res): Response
    {
        $rows = DB::table('gates_award_programmes')->orderBy('sort_order')->get();
        // Attach current cycle
        $progs = $rows->map(function ($p) {
            $cycle = DB::table('gates_award_cycles')->where('programme_id', $p->id)->orderByDesc('year')->first();
            $p->cycle = $cycle ? (array)$cycle : null;
            $p->cycles_count = (int)DB::table('gates_award_cycles')->where('programme_id', $p->id)->count();
            return (array)$p;
        })->all();
        return $this->view->render($res, 'admin/programmes/index.twig', [
            'page_title' => 'Award Programmes — Admin',
            'admin_page' => 'programmes',
            'rows'       => $progs,
        ]);
    }

    public function form(Request $req, Response $res, array $args = []): Response
    {
        $id = (int)($args['id'] ?? 0);
        $row = $id ? (array)DB::table('gates_award_programmes')->where('id', $id)->first() : [];
        $campaign = \AfricaGates\Support\AwardCampaign::of($row ? (object) $row : null);
        // A refused campaign comes back as it was typed, once.
        $typed = $_SESSION['campaign_typed'] ?? null;
        unset($_SESSION['campaign_typed']);
        if (is_array($typed) && ($typed['id'] ?? 0) === $id && $id > 0) $campaign = \AfricaGates\Support\AwardCampaign::typed($campaign, (array) $typed['input']);
        return $this->view->render($res, 'admin/programmes/form.twig', [
            'page_title' => $id ? 'Edit Programme — Admin' : 'New Programme — Admin',
            'admin_page' => 'programmes',
            'row'        => $row,
            'is_new'     => !$id,
            // The award's own sections of its public "Award details" tab (Support\AwardDetails).
            'details'       => \AfricaGates\Support\AwardDetails::of($row ? (object) $row : null),
            'detail_fields' => \AfricaGates\Support\AwardDetails::FIELDS,
            'faq_max'       => \AfricaGates\Support\AwardDetails::FAQ_MAX,
            // Why somebody should vote: the award's campaign and its Supporter Spotlight.
            'campaign'        => $campaign,
            'campaign_fields' => \AfricaGates\Support\AwardCampaign::FIELDS,
            'champion_fields' => \AfricaGates\Support\AwardCampaign::CHAMPIONS,
            'champion_placeholders' => \AfricaGates\Support\AwardCampaign::PLACEHOLDERS,
            'ladder_max'      => \AfricaGates\Support\AwardCampaign::LADDER_MAX,
            'campaign_lists'  => \AfricaGates\Support\AwardCampaign::LISTS,
            'campaign_suggested' => \AfricaGates\Support\AwardCampaign::SUGGESTED,
            'list_max'        => \AfricaGates\Support\AwardCampaign::LIST_MAX,
        ]);
    }

    public function save(Request $req, Response $res, array $args = []): Response
    {
        $id = (int)($args['id'] ?? 0);
        $b = (array)$req->getParsedBody();
        $data = [
            'slug'        => preg_replace('/[^a-z0-9-]+/i','-', strtolower((string)($b['slug'] ?? ''))),
            'title'       => trim((string)($b['title'] ?? '')),
            'subtitle'    => trim((string)($b['subtitle'] ?? '')),
            'description' => trim((string)($b['description'] ?? '')),
            'scope'       => (string)($b['scope'] ?? 'continental'),
            'icon_emoji'  => (string)($b['icon_emoji'] ?? '🏆'),
            // TINYINT UNSIGNED on production: strict MySQL refuses 256 (1264) where SQLite
            // stores it, so the form's value is clamped to what the column can hold.
            'sort_order'  => max(0, min(255, (int)($b['sort_order'] ?? 0))),
            'is_active'   => isset($b['is_active']) ? 1 : 0,
            'terms'       => trim((string)($b['terms'] ?? '')) ?: null,
        ];
        // The platform is Africa GATES in everything an award says about itself, however
        // the text arrived (owner, 16 Oct 2026; Support\Brand).
        foreach (['title', 'subtitle', 'description', 'terms'] as $k) {
            if (is_string($data[$k] ?? null)) $data[$k] = \AfricaGates\Support\Brand::normalise($data[$k]);
        }
        try {
            if ($id) {
                DB::table('gates_award_programmes')->where('id', $id)->update($data);
                $this->audit->record((int)$_SESSION['admin_id'], 'programme.update', 'programme', $id);
            } else {
                $data['created_at'] = Carbon::now()->toDateTimeString();
                $id = (int)DB::table('gates_award_programmes')->insertGetId($data);
                $this->audit->record((int)$_SESSION['admin_id'], 'programme.create', 'programme', $id);
            }
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = \AfricaGates\Admin\Support\ActionError::dbMessage($e);
            return $res->withHeader('Location', $id ? '/admin/programmes/' . $id : '/admin/programmes/new')->withStatus(302);
        }
        // ── THE TERMS ARE VERSIONED, SO A CHANGED TEXT IS A NEW VERSION ──────
        //
        // The column above is still written (an older reader may hold it), but what the
        // public Terms tab shows and what a voter accepts is `gates_award_terms`. publish()
        // adds a version only when the words changed, so re-saving the form is not a new
        // version; the changelog line is the operator's, or a neutral one. Its own catch: a
        // terms table that is not migrated yet must not cost the operator the rest of the save.
        try {
            \AfricaGates\Services\AwardTerms::publish($id, (string) ($data['terms'] ?? ''),
                (string) ($b['terms_changelog'] ?? ''), (int) ($_SESSION['admin_id'] ?? 0));
        } catch (\Throwable $e) {
            error_log('[programmes] terms version not recorded: ' . $e->getMessage());
        }
        // The award's own sections of its Award details tab. Their own refusal, after the
        // rest has saved: a too-long FAQ must not cost the operator the title they changed.
        $detailsError = null;
        if (isset($b['details']) && is_array($b['details'])) {
            try {
                $detailsError = \AfricaGates\Support\AwardDetails::save($id, $b['details']);
            } catch (\Throwable $e) {
                error_log('[programmes] award details not saved: ' . $e->getMessage());
                $detailsError = 'The award details could not be saved. Everything else was.';
            }
        }
        // The campaign, likewise saved on its own after everything else.
        if ($detailsError === null && isset($b['campaign']) && is_array($b['campaign'])) {
            try {
                $campaignError = \AfricaGates\Support\AwardCampaign::save($id, $b['campaign']);
            } catch (\Throwable $e) {
                error_log('[programmes] campaign not saved: ' . $e->getMessage());
                $campaignError = 'The campaign could not be saved. Everything else was.';
            }
            if ($campaignError !== null) {
                $detailsError = $campaignError;
                $_SESSION['campaign_typed'] = ['id' => $id, 'input' => $b['campaign']];
            }
        }
        $this->bustAwardsCache();
        if ($detailsError !== null) {
            $_SESSION['flash_error'] = 'Programme saved, but not its award details or campaign: ' . $detailsError;
            return $res->withHeader('Location', '/admin/programmes/' . $id)->withStatus(302);
        }
        $_SESSION['flash_ok'] = 'Programme saved.';
        return $res->withHeader('Location', '/admin/programmes')->withStatus(302);
    }

    /**
     * ══════════════════════════════════════════════════════════════════════════
     * THE WORDS ONE AWARD USES ABOUT ITS OWN PEOPLE
     * ══════════════════════════════════════════════════════════════════════════
     *
     * Every nomination form on this platform said "nominee". The Carol Awards is for
     * choirs, which are not people; the Incorruptible Awards is for public servants.
     * A form headed *Carol Awards* that asks "What is the nominee's full name?" is
     * asking a choirmaster a question about a person, and the commonest way that goes
     * wrong is not an error — it is somebody typing their own name because the form
     * appeared to be asking for it.
     *
     * {@see \AfricaGates\Support\AwardWording} is the store and the resolver; this is
     * the only way in. Before it existed, the wording column was written by nothing:
     * the reader, the fallbacks and the caps were all complete and there was no form —
     * the shape §18 of the codebase index is about, and the shape `manageUrl()`
     * shipped in over a donor's stop button.
     *
     * A SUB-PAGE, linked from the programme it belongs to rather than added to the
     * rail. The rail is seven headings and a section can carry only one gate, so a new
     * entry is an access decision; this is not one.
     */
    public function wording(Request $req, Response $res, array $args): Response
    {
        $id  = (int) ($args['id'] ?? 0);
        $row = DB::table('gates_award_programmes')->where('id', $id)->first();
        if (!$row) {
            $_SESSION['flash_error'] = 'That award could not be found.';
            return $res->withHeader('Location', '/admin/programmes')->withStatus(302);
        }

        // Rejected values survive one render and are then dropped, so a reload of the
        // saved page is the saved page. Keyed to this programme: two awards edited in
        // two tabs otherwise prefill each other, which is the `reg_old` fault the
        // registration form shipped with.
        $old = $_SESSION['award_wording_old'][$id] ?? null;
        unset($_SESSION['award_wording_old'][$id]);

        // A REAL category from this award's own cycle, where it has one. A preview
        // built on "Category name" shows an operator a sentence that will never be
        // printed, and how the sentence reads with their own words in it is the one
        // thing they are on this page to judge.
        $cycle = DB::table('gates_award_cycles')->where('programme_id', $id)
            ->orderByDesc('year')->first();
        $category = $cycle
            ? DB::table('gates_award_categories')->where('cycle_id', $cycle->id)
                ->orderBy('sort_order')->value('title')
            : null;
        $category = is_string($category) && trim($category) !== ''
            ? trim($category) : 'this category';

        // A stand-in first name, because the form puts the nominee's first name in
        // this sentence and "them" is what it prints before anybody has typed.
        $name = 'Ada';

        $wording = \AfricaGates\Support\AwardWording::of($row);

        return $this->view->render($res, 'admin/programmes/wording.twig', [
            'page_title' => 'Wording · ' . (string) $row->title . ' — Admin',
            'admin_page' => 'programmes',
            'row'        => (array) $row,
            // The stored document, complete — every key present, house words where the
            // award has said nothing. The template never writes a `|default()`, which
            // is how a fifth copy of a default gets into a template and takes over
            // silently the day a controller stops passing one.
            'wording'    => $wording,
            'preview_name'     => $name,
            'preview_category' => $category,
            // Built by the resolver, never by the template — the admin's preview and
            // the public form have to show one sentence.
            'preview_reason'   => \AfricaGates\Support\AwardWording::reasonQuestion(
                $wording, $name, $category),
            'old'        => $old,
            'fields'     => \AfricaGates\Support\AwardWording::FIELDS,
            'kinds'      => \AfricaGates\Support\NomineeKind::ALL,
            'kinds_key'  => \AfricaGates\Support\AwardWording::KINDS_KEY,
            'is_custom'  => \AfricaGates\Support\AwardWording::isCustom($row),
        ]);
    }

    /**
     * Store it, or hand the whole attempt back with the reason.
     *
     * The refusal comes from {@see AwardWording::save()} and not from a second set of
     * checks here: a form enforcing one ceiling while the writer enforces another is
     * this codebase's most expensive shape, and the caps are already in `FIELDS`,
     * where the template reads them for `maxlength` too.
     */
    public function wordingSave(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $b  = (array) $req->getParsedBody();

        if (!DB::table('gates_award_programmes')->where('id', $id)->exists()) {
            $_SESSION['flash_error'] = 'That award could not be found.';
            return $res->withHeader('Location', '/admin/programmes')->withStatus(302);
        }

        $input = [];
        foreach (\AfricaGates\Support\AwardWording::FIELDS as $key => $_) {
            $input[$key] = $b[$key] ?? '';
        }
        $input[\AfricaGates\Support\AwardWording::KINDS_KEY] =
            is_array($b[\AfricaGates\Support\AwardWording::KINDS_KEY] ?? null)
                ? $b[\AfricaGates\Support\AwardWording::KINDS_KEY] : [];

        $error = \AfricaGates\Support\AwardWording::save($id, $input);
        if ($error !== null) {
            // Everything they typed travels back. A refusal that empties seven boxes
            // is a refusal somebody answers by giving up.
            $_SESSION['award_wording_old'][$id] = $input;
            $_SESSION['flash_error'] = $error;
            return $res->withHeader('Location', '/admin/programmes/' . $id . '/wording')->withStatus(302);
        }

        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), 'programme.wording', 'programme', $id);
        // The nomination form reads this on every render through the programme row,
        // and that row is cached with the rest of the award views.
        $this->bustAwardsCache();
        $_SESSION['flash_ok'] = 'Wording saved. The nomination form uses it from now on.';

        return $res->withHeader('Location', '/admin/programmes/' . $id . '/wording')->withStatus(302);
    }

    /** The champion's email as saved, with a made-up champion in it. Nothing is sent. */
    public function championEmailPreview(Request $req, Response $res, array $args): Response
    {
        $p = DB::table('gates_award_programmes')->where('id', (int) $args['id'])->first();
        if (!$p) throw new \Slim\Exception\HttpNotFoundException($req);
        [$subject, $html] = \AfricaGates\Services\SpotlightMail::sample((string) ($req->getQueryParams()['kind'] ?? 'award'), $p, \AfricaGates\Support\SiteUrl::base($req));
        // The email's own <style> carries its phone layout; the console's policy wants a nonce on it.
        $res->getBody()->write(str_replace('<style>', '<style nonce="' . \AfricaGates\Support\Csp::nonce() . '">',
            \AfricaGates\Services\OtpService::boot()->brandWrap($subject, $html, 'Awards')));
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store');
    }

    /**
     * The voting letter as this edition's nominees will receive it: its first nominee, or a
     * specimen when it has none. Inline, so it opens in the browser rather than downloading.
     */
    public function votingLetterPreview(Request $req, Response $res, array $args): Response
    {
        $programme = DB::table('gates_award_programmes')->where('id', (int) $args['id'])->first();
        $cycle = $programme ? DB::table('gates_award_cycles')
            ->where('id', (int) ($req->getQueryParams()['cycle'] ?? 0))
            ->where('programme_id', (int) $programme->id)->first() : null;
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);

        $cycle->programme_title = $programme->title;
        $cycle->programme_slug  = $programme->slug;
        // ?paper=letter shows the US Letter copy; the page must hold at both sizes. ?draft=1
        // previews the words open in the editor rather than the published ones.
        $words = null;
        if (!empty($req->getQueryParams()['draft'])) {
            $e = \AfricaGates\Services\CycleLetter::editing((int) $cycle->id);
            $words = ['headline' => $e['headline'], 'body' => $e['body']];
        }
        $res->getBody()->write(\AfricaGates\Services\NomineeVotingNotice::previewPdf($cycle,
            (string) ($req->getQueryParams()['paper'] ?? ''), $words));

        return $res->withHeader('Content-Type', 'application/pdf')
                   ->withHeader('Content-Disposition', 'inline; filename="voting-letter-preview.pdf"')
                   ->withHeader('Cache-Control', 'no-store');
    }

    /** The programme and one of its cycles, from the route and ?cycle=, or null. */
    private function letterCycle(Request $req, array $args): ?object
    {
        $programme = DB::table('gates_award_programmes')->where('id', (int) $args['id'])->first();
        $cid = (int) ($req->getQueryParams()['cycle'] ?? ((array) $req->getParsedBody())['cycle'] ?? 0);
        $cycle = $programme ? DB::table('gates_award_cycles')->where('id', $cid)
            ->where('programme_id', (int) $programme->id)->first() : null;
        if (!$cycle) return null;
        $cycle->programme_title = $programme->title;
        $cycle->programme_slug  = $programme->slug;
        return $cycle;
    }

    /**
     * GET /admin/programmes/{id}/cycle/letter?cycle= — the voting letter's editor (owner, 28
     * Oct 2026: "editable and viewable per cycle with an ultramodern editor"). The page is
     * the letter: the words are typed onto the sheet, with the facts the code owns drawn
     * around them, a live PDF beside it, whether it still fits one page, and every version.
     */
    public function letterEditor(Request $req, Response $res, array $args): Response
    {
        $cycle = $this->letterCycle($req, $args);
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $L = \AfricaGates\Services\CycleLetter::class;
        $e = $L::editing((int) $cycle->id);
        $v = \AfricaGates\Services\NomineeVotingNotice::previewView($cycle, ['headline' => $e['headline'], 'body' => $e['body']]);
        return $this->view->render($res, 'admin/programmes/letter.twig', [
            'page_title' => 'Voting letter · ' . (string) $cycle->programme_title . ' — Admin',
            'admin_page' => 'programmes',
            'cycle'      => $cycle,
            'words'      => $e,
            'current'    => $L::current((int) $cycle->id),
            'history'    => $L::history((int) $cycle->id),
            'fields'     => $L::FIELDS,
            'locked'     => $L::LOCKED,
            'limits'     => ['headline' => $L::MAX_HEADLINE, 'body' => $L::MAX_BODY],
            'sample'     => $v,
            'fit'        => \AfricaGates\Services\NomineeVotingNotice::fit($cycle, ['headline' => $e['headline'], 'body' => $e['body']]),
            'ready'      => $L::ready(),
            'default'    => ['headline' => $L::DEFAULT_HEADLINE, 'body' => $L::DEFAULT_BODY],
        ]);
    }

    /**
     * POST /admin/programmes/{id}/cycle/letter — autosave (action=draft), publish, restore a
     * version, or reset to the shipped words. JSON for the editor's script; a plain form post
     * (no script) is sent back to the editor with a flash.
     */
    public function letterSave(Request $req, Response $res, array $args): Response
    {
        $cycle = $this->letterCycle($req, $args);
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $L = \AfricaGates\Services\CycleLetter::class;
        $b = (array) $req->getParsedBody();
        $adminId = (int) ($_SESSION['admin_id'] ?? 0);
        $action = (string) ($b['action'] ?? 'draft');
        $head = (string) ($b['headline'] ?? '');
        $body = (string) ($b['body'] ?? '');
        $r = match ($action) {
            'publish' => $L::publish((int) $cycle->id, $head, $body, $adminId),
            'restore' => ['ok' => $L::restore((int) $cycle->id, (int) ($b['version'] ?? 0), $adminId), 'errors' => []],
            'reset'   => (function () use ($L, $cycle, $adminId) { $L::resetDraft((int) $cycle->id, $adminId); return ['ok' => true, 'errors' => []]; })(),
            default   => $L::saveDraft((int) $cycle->id, $head, $body, $adminId),
        };
        if ($action !== 'draft') {
            $this->audit->record($adminId, 'voting_letter.' . $action, 'cycle', (int) $cycle->id, ['ok' => $r['ok']]);
        }
        $e = $L::editing((int) $cycle->id);
        $out = $r + [
            'state' => $e['draft'] ? 'draft' : 'published',
            'words' => ['headline' => $e['headline'], 'body' => $e['body']],
            'fit'   => \AfricaGates\Services\NomineeVotingNotice::fit($cycle, ['headline' => $e['headline'], 'body' => $e['body']]),
            'checks'=> $L::clean($e['headline'], $e['body'])['errors'],
        ];
        $back = '/admin/programmes/' . (int) $args['id'] . '/cycle/letter?cycle=' . (int) $cycle->id;
        if ($req->getHeaderLine('X-Requested-With') !== 'fetch') {
            $_SESSION[$r['ok'] ? 'flash_ok' : 'flash_error'] = $r['ok']
                ? match ($action) { 'publish' => 'Published. Every letter from now on carries these words.', 'restore' => 'That version is back in the draft.', 'reset' => 'The shipped words are back in the draft.', default => 'Draft saved.' }
                : implode(' ', $r['errors'] ?? ['Not saved.']);
            return $res->withHeader('Location', $back)->withStatus(303);
        }
        $res->getBody()->write((string) json_encode($out));
        return $res->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST …/cycle/voting-letter/send — send the letters due on this edition now (owner, 2 Nov
     * 2026: "the voting letter was not sent"). The sweep runs on the maintenance tick, and a
     * host whose tick has stopped would wait for ever with nothing on screen to say so.
     */
    public function votingLetterSend(Request $req, Response $res, array $args): Response
    {
        $cycle = $this->letterCycle($req, $args);
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $r = \AfricaGates\Services\NomineeVotingNotice::sendNow($cycle, \AfricaGates\Services\OtpService::boot());
        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), 'voting_letter.send_now', 'cycle', (int) $cycle->id,
            ['sent' => $r['sent'], 'failed' => $r['failed']]);
        if (isset($r['error'])) {
            $_SESSION['flash_error'] = $r['error'];
        } else {
            $_SESSION['flash_ok'] = $r['sent'] === 0 && $r['failed'] === 0
                ? 'Nothing was due: every nominee who can receive the letter already has it.'
                : $r['sent'] . ($r['sent'] === 1 ? ' letter' : ' letters') . ' sent' . ($r['failed'] ? ', ' . $r['failed'] . ' failed (see Settings → Mail)' : '') . '.';
        }
        return $res->withHeader('Location', '/admin/programmes/' . (int) $args['id'] . '/cycle?cycle=' . (int) $cycle->id)->withStatus(303);
    }

    /**
     * POST …/cycle/voting-letter/correct — send the correction to every nominee whose letter
     * stated a community-return rule this edition no longer runs (4 Nov 2026: letters promised
     * Threshold terms on an edition set up as a target pool). Pressed by a person, with a
     * reason, because a correction is an admission and goes out under the award's name.
     */
    public function votingLetterCorrect(Request $req, Response $res, array $args): Response
    {
        $cycle = $this->letterCycle($req, $args);
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $r = \AfricaGates\Services\NomineeVotingNotice::sendCorrections($cycle, \AfricaGates\Services\OtpService::boot());
        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), 'voting_letter.correction_sent', 'cycle', (int) $cycle->id,
            ['sent' => $r['sent'], 'failed' => $r['failed'], 'held' => $r['held']]);
        if (isset($r['error'])) {
            $_SESSION['flash_error'] = $r['error'];
        } else {
            $_SESSION['flash_ok'] = $r['sent'] . ($r['sent'] === 1 ? ' correction' : ' corrections') . ' sent'
                . ($r['failed'] ? ', ' . $r['failed'] . ' failed (see Settings → Mail)' : '')
                . ($r['held'] ? ', ' . $r['held'] . ' held by the send rules' : '') . '.';
        }
        return $res->withHeader('Location', '/admin/programmes/' . (int) $args['id'] . '/cycle?cycle=' . (int) $cycle->id)->withStatus(303);
    }

    /** @return array<string,mixed>|null null when the counts cannot be read, never a 500 */
    private static function votingLetterStatus(object $cycle): ?array
    {
        try {
            return \AfricaGates\Services\NomineeVotingNotice::status($cycle);
        } catch (\Throwable $e) {
            error_log('[voting-letter] status for cycle ' . (int) $cycle->id . ': ' . $e->getMessage());
            return null;
        }
    }

    public function cycleEdit(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int)$args['id'];
        $programme = DB::table('gates_award_programmes')->where('id', $programmeId)->first();
        if (!$programme) throw new \Slim\Exception\HttpNotFoundException($req);
        // The cycle the PUBLIC SITE is running, not merely the highest year.
        // Editing by `orderByDesc('year')` meant that with a future cycle seeded
        // the admin edited one cycle while the site ran another — status changes
        // appeared to do nothing.
        // ── AND THE ONE THE OPERATOR ASKED FOR, IF THEY ASKED ────────────────
        //
        // Past editions used to render as CHIPS YOU CANNOT CLICK: an operator could see
        // that a programme had a 2025 and a 2026, and could only ever edit whichever one
        // the site was running. Last year's dates, label and categories were unreachable
        // from a console on a host with no shell.
        //
        // Checked against the PROGRAMME, because an id in a query string is a claim: a
        // cycle belonging to a different programme must not open here, or the screen would
        // edit one award's dates under another award's heading.
        $wanted = (int) ($req->getQueryParams()['cycle'] ?? 0);
        $picked = $wanted > 0
            ? DB::table('gates_award_cycles')->where('id', $wanted)
                ->where('programme_id', $programmeId)->first()
            : null;

        $cycle = \AfricaGates\Services\BallotGuard::currentCycleForProgramme($programmeId)
            ?? DB::table('gates_award_cycles')->where('programme_id', $programmeId)->orderByDesc('year')->first();
        $cycle = $picked ?? $cycle;
        $categories = $cycle ? DB::table('gates_award_categories')->where('cycle_id', $cycle->id)->orderBy('sort_order')->get()->map(fn($r)=>(array)$r)->all() : [];
        // What each category holds, in ONE query: the count tells an operator which
        // category a change will reach, and links into the nominee list filtered to it.
        if ($categories) {
            $held = DB::table('gates_nominees')->whereIn('category_id', array_column($categories, 'id'))
                ->whereNull('merged_into')->groupBy('category_id')
                ->selectRaw('category_id, COUNT(*) as n')->pluck('n', 'category_id')->all();
            foreach ($categories as &$c) {
                $c['nominees'] = (int)($held[$c['id']] ?? 0);
                $c['in_use'] = self::categoryInUse((int)$c['id']);
            }
            unset($c);
        }

        $phase = $cycle ? \AfricaGates\Services\CyclePolicy::stateFor($cycle) : null;
        $history = [];
        if ($cycle) {
            try {
                $history = DB::table('gates_cycle_transitions')->where('cycle_id', $cycle->id)
                    ->orderByDesc('id')->limit(12)->get()->map(fn($r) => (array) $r)->all();
            } catch (\Throwable $e) { $history = []; }
        }

        return $this->view->render($res, 'admin/programmes/cycle.twig', [
            'page_title' => $programme->title . ' — Cycle',
            'admin_page' => 'programmes',
            'programme'  => (array)$programme,
            'cycle'      => $cycle ? (array)$cycle : null,
            'categories' => $categories,
            'prizes'     => $cycle ? \AfricaGates\Support\EditionPrizes::for((int) $cycle->id) : [],
            'prizes_max' => \AfricaGates\Support\EditionPrizes::MAX,
            'prize_max'  => \AfricaGates\Support\EditionPrizes::AWARD_MAX,
            'prizes_on_milestone' => $cycle ? \AfricaGates\Support\EditionPrizes::onMilestone((int) $cycle->id) : true,
            'prize_condition' => $cycle ? \AfricaGates\Support\EditionPrizes::condition((int) $cycle->id) : null,
            // What the platform ACTUALLY thinks, so the admin can trust the
            // automation instead of inferring it from five date fields.
            'phase'      => $phase,
            // Dates ALREADY SAVED out of order. The save refuses an inverted window, but a
            // row saved before that rule, imported, or seeded can still hold one — a results
            // date before voting closes reads as "results" while voting is meant to be open,
            // and closes the ballot early. Asked of the stored row with the same rule the
            // save uses, so the screen and the save cannot disagree about what is wrong.
            'window_error' => $cycle ? \AfricaGates\Services\CycleService::windowError((array) $cycle) : null,
            // The nominee voting letter for this edition: on, sending, and how far it has got.
            'voting_letter' => $cycle ? self::votingLetterStatus($cycle) : null,
            'history'    => $history,
            // Voting extensions on record for this edition (VotingExtension), oldest first,
            // and whether the table exists yet — the form says so rather than failing.
            'extensions' => $cycle ? array_map(static fn (object $x): array => (array) $x,
                                \AfricaGates\Services\VotingExtension::forCycle((int) $cycle->id)) : [],
            'extensions_ready' => \AfricaGates\Services\VotingExtension::available(),
            'extension_reason_min' => \AfricaGates\Services\VotingExtension::REASON_MIN,
            'extension_reason_max' => \AfricaGates\Services\VotingExtension::REASON_MAX,
            // Other live editions the same extension can be applied to, from any award.
            'extension_companions' => $cycle ? \AfricaGates\Services\VotingExtension::companions((int) $cycle->id) : [],
            // Is this edition ready for its next phase? Computed from its own rows; not shown
            // once the edition is finished, where every item is history rather than a task.
            'readiness'  => $cycle && !($phase['is_finished'] ?? false) ? \AfricaGates\Services\EditionReadiness::for($cycle) : [],
            // The DISPLAY zone, not Clock::timezone(). This said UTC, and the form
            // stored what was typed verbatim — so an operator in Lagos had to convert
            // every deadline in their head, on the five fields that decide whether a
            // vote counted. Storage is still UTC; the conversion is DisplayTime's job.
            'timezone'   => \AfricaGates\Support\DisplayTime::abbr(),
            // ── IS THE PUBLIC SITE SAYING THIS RESULT IS LATE, RIGHT NOW? ────
            //
            // The notice is derived — a results date that has passed, a cycle not yet
            // announced — so no screen owns it and an operator could otherwise not tell
            // whether the sentence they are typing is live or filed for later. This is
            // the same call the public page makes, so the two cannot disagree.
            'late'       => $cycle
                            ? \AfricaGates\Services\PublicResults::delayFor((int) $cycle->id)
                            : null,
            // Statuses the transition guard will actually accept, so the
            // dropdown stops offering options that always fail.
            'selectable' => \AfricaGates\Services\CycleService::selectableFrom($cycle->status ?? null),
            // Every edition with what is actually in it — "2025" orients nobody, and
            // "2025 · 5 categories · 41 nominees · archived" tells an operator which one
            // they want before they click it.
            'editions'   => \AfricaGates\Services\CycleEdition::listFor($programmeId),
            // Whether the one on screen is the one the public site is running — the
            // question an operator editing a past edition needs answered loudly.
            'live_cycle_id' => (int) (\AfricaGates\Services\BallotGuard::currentCycleForProgramme($programmeId)->id ?? 0),
            'next_year'  => \AfricaGates\Services\CycleEdition::nextYearFor($programmeId),
            // `all_cycles` was here — every cycle on the programme, queried on every
            // render and read by nothing. `editions` above is the same list through
            // `CycleEdition::listFor()`, and IT is what the Editions panel draws, so
            // the raw copy was a second query answering a question already answered.
        ]);
    }

    /** Save what each place wins in one edition (EditionPrizes). */
    public function prizesSave(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int) $args['id'];
        $b = (array) $req->getParsedBody();
        $cycle = DB::table('gates_award_cycles')->where('id', (int) ($b['cycle_id'] ?? 0))->where('programme_id', $programmeId)->first();
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $rows = is_array($b['prizes'] ?? null) ? array_values($b['prizes']) : [];
        $error = \AfricaGates\Support\EditionPrizes::save((int) $cycle->id, $rows);
        if ($error === null) \AfricaGates\Support\EditionPrizes::setOnMilestone((int) $cycle->id, !empty($b['on_milestone']));
        if ($error === null) {
            $this->audit->record((int) ($_SESSION['admin_id'] ?? 0), 'edition.prizes', 'cycle', (int) $cycle->id,
                ['places' => count(\AfricaGates\Support\EditionPrizes::for((int) $cycle->id))]);
        }
        $_SESSION[$error === null ? 'flash_ok' : 'flash_error'] = $error ?? 'Prizes saved.';
        return $res->withHeader('Location', '/admin/programmes/' . $programmeId . '/cycle?cycle=' . (int) $cycle->id . '#prizes')->withStatus(303);
    }

    /**
     * POST …/cycle/extend — EXTEND VOTING, ON THE RECORD (Services\VotingExtension; policy:
     * docs/VOTING-EXTENSION-POLICY.md).
     *
     * Its own action, not a field of the cycle form: editing `voting_close` there moves the
     * date and records nothing, and an extension owes the public a reason, a snapshot of the
     * standings at that moment and (by default) a stop to paid checkout at the previous close.
     * It also RECORDS an extension already made by editing the date directly (new close ==
     * the current close). The whole edition moves: `voting_close` is the cycle's.
     */
    public function cycleExtend(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int) $args['id'];
        $b = (array) $req->getParsedBody();
        $cycle = DB::table('gates_award_cycles')->where('id', (int) ($b['cycle_id'] ?? 0))
            ->where('programme_id', $programmeId)->first();
        if (!$cycle) throw new \Slim\Exception\HttpNotFoundException($req);
        $back = '/admin/programmes/' . $programmeId . '/cycle?cycle=' . (int) $cycle->id . '#extend';

        $adminId = (int) ($_SESSION['admin_id'] ?? 0);
        $r = \AfricaGates\Services\VotingExtension::extend($cycle, [
            'previous_close' => (string) ($b['previous_close'] ?? ''),
            'new_close'      => (string) ($b['new_close'] ?? ''),
            'reason'         => (string) ($b['reason'] ?? ''),
            'stop_paid'      => !empty($b['stop_paid']),
            'further'        => !empty($b['further']),
        ], $adminId > 0 ? $adminId : null);

        if (!$r['ok']) {
            $_SESSION['flash_error'] = $r['error'];
            return $res->withHeader('Location', $back)->withStatus(303);
        }
        $this->auditExtension($adminId, (int) $cycle->id, $r);

        // ── THE SAME EXTENSION, FOR THE OTHER EDITIONS TICKED ─────────────────
        //
        // Each is its own extension, through the same extend() — its own row, snapshot, paid
        // cutoff and public notice — with the same new close and the same reason. Its previous
        // close is its own current close; where that already equals the new close (moved by
        // editing the date, as ABA and ACA were) it is RECORDED with the previous close typed
        // above. One edition refusing never undoes another: each says what happened to it.
        $also = [];
        $allowed = array_column(\AfricaGates\Services\VotingExtension::companions((int) $cycle->id), null, 'id');
        $newStored = \AfricaGates\Support\DisplayTime::toStored((string) ($b['new_close'] ?? ''));
        foreach (array_unique(array_map('intval', (array) ($b['also'] ?? []))) as $oid) {
            if (!isset($allowed[$oid])) continue;
            $other = DB::table('gates_award_cycles')->where('id', $oid)->first();
            if (!$other) continue;
            $name = $allowed[$oid]->programme;
            $same = $newStored !== null && \Illuminate\Support\Carbon::parse((string) $other->voting_close)->eq(\Illuminate\Support\Carbon::parse($newStored));
            $o = \AfricaGates\Services\VotingExtension::extend($other, [
                'previous_close' => $same ? (string) ($b['previous_close'] ?? '') : \AfricaGates\Support\DisplayTime::forInput((string) $other->voting_close),
                'new_close'      => (string) ($b['new_close'] ?? ''),
                'reason'         => (string) ($b['reason'] ?? ''),
                'stop_paid'      => !empty($b['stop_paid']),
                'further'        => !empty($b['further']),
            ], $adminId > 0 ? $adminId : null);
            if ($o['ok']) {
                $this->auditExtension($adminId, $oid, $o);
                $also[] = $name . ': ' . ($o['mode'] === \AfricaGates\Services\VotingExtension::MODE_RECORDED ? 'recorded' : 'extended') . '.';
            } else {
                $also[] = $name . ': not changed. ' . $o['error'];
            }
        }

        $this->bustAwardsCache();

        $_SESSION['flash_ok'] = ($r['mode'] === \AfricaGates\Services\VotingExtension::MODE_RECORDED
                ? 'Extension recorded. The voting close was already ' . \AfricaGates\Support\DisplayTime::showZoned($r['after']['voting_close']) . ' and has not changed.'
                : 'Voting extended to ' . \AfricaGates\Support\DisplayTime::showZoned($r['after']['voting_close']) . ' for every category in this edition.')
            . ' The notice is on the public voting pages.'
            . ($r['warnings'] ? ' ' . implode(' ', $r['warnings']) : '')
            . ($also ? ' Also: ' . implode(' ', $also) : '');
        return $res->withHeader('Location', $back)->withStatus(303);
    }

    /** One audit row per extension recorded, whichever edition it belongs to. */
    private function auditExtension(int $adminId, int $cycleId, array $r): void
    {
        $this->audit->record($adminId > 0 ? $adminId : null, 'cycle.voting_extended', 'cycle', $cycleId, [
            'extension_id'   => $r['id'],
            'mode'           => $r['mode'],
            'before'         => $r['before'],
            'after'          => $r['after'],
            'previous_close' => $r['row']['previous_close'],
            'new_close'      => $r['row']['new_close'],
            'paid_cutoff_at' => $r['row']['paid_cutoff_at'],
            'snapshot_ref'   => $r['snapshot_ref'],
            'reason'         => $r['row']['reason'],
        ]);
    }

    public function cycleSave(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int)$args['id'];
        $b = (array)$req->getParsedBody();
        $year = (int)($b['year'] ?? date('Y'));
        // Resolve by ID. Matching on the SUBMITTED year meant that changing the
        // year field silently INSERTED a brand-new cycle with no categories and
        // no nominees — and, because $from was then null, the transition guard
        // waved any starting status through. Creating a cycle is now explicit.
        $cycleId = (int)($b['cycle_id'] ?? 0);
        $cycle = $cycleId > 0
            ? DB::table('gates_award_cycles')->where('id', $cycleId)->where('programme_id', $programmeId)->first()
            : DB::table('gates_award_cycles')->where('programme_id', $programmeId)->where('year', $year)->first();

        // ── THE FIVE DEADLINES, THROUGH THE ONE CONVERTER ───────────────────
        //
        // These went into the database as the browser handed them over:
        // `2026-01-01T09:00`. A `T` separator and no seconds, on the columns that
        // decide whether a vote counted.
        //
        // MySQL normalises a T-separated value on its way into a DATETIME, so
        // production survived it. SQLite — dev, and the whole test harness — stores
        // the string verbatim, where `'2026-01-01T09:00'` sorts AFTER every
        // space-separated stamp of the same day, because 'T' is 0x54 and ' ' is 0x20.
        // A phase comparison that passes every test and rejects real input.
        //
        // The seconds mattered on their own: the template rendered these with
        // `slice(0,16)`, so a close stored at 23:59:59 came back 23:59:00 every time
        // somebody opened this form and pressed save without touching the field.
        //
        // Normalised BEFORE windowError() below, so validation and storage are
        // reading the same values — validating the raw POST and storing the converted
        // one is how a window passes its own ordering check and then breaks it.
        foreach (['nominations_open', 'nominations_close', 'voting_open', 'voting_close', 'results_date'] as $f) {
            $b[$f] = \AfricaGates\Support\DisplayTime::toStored($b[$f] ?? null);
        }

        // Window ordering. Nothing validated these, so it was possible to save a
        // cycle that could never open, or one whose windows overlap.
        if (($err = \AfricaGates\Services\CycleService::windowError($b)) !== null) {
            $_SESSION['flash_error'] = $err;
            return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
        }
        // ── A LATER CLOSE ONCE VOTING HAS OPENED IS AN EXTENSION ─────────────
        //
        // Moving voting_close later here, once voting has opened, extended voting with no
        // record, no snapshot, no paid cutoff and NO PUBLIC NOTICE — the supporters of two
        // awards saw their closing date move nine days with nothing saying so (ABA and ACA,
        // live, 20 Nov 2026), while the one extended through "Extend voting" carried the
        // card. So it is refused here and sent to the form that does all of that. Earlier,
        // or before voting opens, the dates are the operator's to set freely.
        if ($cycle && $cycle->voting_close && $b['voting_close']
            && ($was = Carbon::parse((string) $cycle->voting_close)) && Carbon::parse((string) $b['voting_close'])->gt($was)
            && $cycle->voting_open && Carbon::now()->gte(Carbon::parse((string) $cycle->voting_open))) {
            $_SESSION['flash_error'] = 'Voting has already opened, so a later close is an extension. Use "Extend voting" '
                . 'on this page: it moves the date, records it, and puts the reason on every public voting page. '
                . 'Nothing was saved.';
            return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle?cycle=" . (int) $cycle->id . '#extend')->withStatus(302);
        }
        $data = [
            'programme_id'      => $programmeId,
            'year'              => $year,
            'edition_label'     => trim((string)($b['edition_label'] ?? '')),
            'status'            => (string)($b['status'] ?? 'upcoming'),
            'nominations_open'  => $b['nominations_open']  ?: null,
            'nominations_close' => $b['nominations_close'] ?: null,
            'voting_open'       => $b['voting_open']       ?: null,
            'voting_close'      => $b['voting_close']      ?: null,
            'results_date'      => $b['results_date']      ?: null,
        ];
        // ── AND WHY A RESULT IS LATE, IF IT IS ───────────────────────────────
        //
        // A results date is a promise made in public, and when it passes without the
        // announcement the site says so by itself — the condition is derived, so there is
        // no flag to set or to remember to clear. This is the one part only a person can
        // write: the reason. Left empty, the page states the date it missed and that the
        // award is not decided, and invents neither a cause nor a new date.
        //
        // Through OptionalColumn so a deployment whose migration has not run yet still
        // saves a cycle: an unwritable note must never cost an operator their dates.
        // Which edition this is ("11th Edition"). Typed, because a programme may have run for
        // years before it came here and no count of our rows can know that; blank keeps the
        // stored number (EditionName falls back to the order). Bounded to the column.
        if (\AfricaGates\Support\OptionalColumn::on('gates_award_cycles', 'edition_number')
            && trim((string) ($b['edition_number'] ?? '')) !== '') {
            $data['edition_number'] = max(1, min(999, (int) $b['edition_number']));
        }
        if (\AfricaGates\Support\OptionalColumn::on('gates_award_cycles', 'results_delay_note')) {
            $note = trim((string) ($b['results_delay_note'] ?? ''));
            // Bounded where it is written, not where it renders. This is prose typed under
            // pressure onto a public page, and 1,000 characters is several paragraphs more
            // than a delay needs.
            $data['results_delay_note'] = $note === '' ? null : mb_substr($note, 0, 1000);
        }
        // Guard manual status transitions so the editor can't produce a cycle
        // state the automated, quorum-checked lifecycle machine never would:
        // no hand-jump to 'results' (winners promote through the date-driven
        // path), no backward regression, no phase-skipping.
        $from = $cycle ? (string)$cycle->status : null;
        $to   = (string)$data['status'];
        if (($err = \AfricaGates\Services\CycleService::manualTransitionError($from, $to)) !== null) {
            $_SESSION['flash_error'] = $err;
            return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
        }
        $cid = 0;
        try {
            if ($cycle) {
                DB::table('gates_award_cycles')->where('id', $cycle->id)->update($data);
                $cid = (int)$cycle->id;
            } else {
                $data['created_at'] = Carbon::now()->toDateTimeString();
                $cid = (int)DB::table('gates_award_cycles')->insertGetId($data);
            }
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = \AfricaGates\Admin\Support\ActionError::dbMessage($e);
            return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
        }
        // Record a manual phase change in the same tamper-evident ledger the cron
        // writes to, so gates_cycle_transitions is a complete history (auto + manual).
        if ($from !== null && $from !== $to) {
            try {
                DB::table('gates_cycle_transitions')->insert([
                    'cycle_id'    => $cid,
                    'from_status' => $from,
                    'to_status'   => $to,
                    'reason'      => 'manual: admin cycle editor',
                    'actor'       => 'admin:' . (int)($_SESSION['admin_id'] ?? 0),
                    'created_at'  => Carbon::now()->toDateTimeString(),
                ]);
            } catch (\Throwable $e) { /* ledger insert is best-effort — never block the save */ }
        }
        // Keep the indexed boundary in step immediately, so the divergence sweep
        // and the admin's own view agree with the dates just saved.
        try {
            $fresh = DB::table('gates_award_cycles')->where('id', $cid)->first();
            if ($fresh) {
                DB::table('gates_award_cycles')->where('id', $cid)
                    ->update(['next_boundary_at' => \AfricaGates\Services\CyclePolicy::nextBoundaryFor($fresh)]);
            }
        } catch (\Throwable $e) { /* column may predate the migration */ }

        $this->audit->record((int)$_SESSION['admin_id'], 'cycle.save', 'cycle', $cid);
        $this->bustAwardsCache();
        // A close date with no open date is savable but reaches the one branch
        // where a stale status column can affect authorization, so say so.
        $_SESSION['flash_ok'] = 'Cycle saved.'
            . (\AfricaGates\Services\CycleService::windowWarning($b) ?? '');
        return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
    }

    /**
     * Add or update a category — IN THE EDITION ON SCREEN.
     *
     * This always wrote `cycle_id` = the programme's LIVE cycle, on an update as well as
     * an insert. The cycle screen has opened past and next editions (`?cycle=`) since the
     * editions panel shipped, so pressing Update on a category of next year's edition
     * MOVED it — with every nominee and vote under it — into the edition the public was
     * voting in, and "Add" put a new category into a cycle the operator was not looking
     * at. Nothing said so: the flash read "Category saved." and the redirect went to the
     * live cycle, where the moved category now sat looking as if it had always been there.
     *
     * So an update never touches `cycle_id`, and an insert goes to the cycle the form
     * names — checked against THIS programme, because an id in a form is a claim.
     */
    public function categorySave(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int)$args['id'];
        $b = (array)$req->getParsedBody();
        $catId = (int)($b['id'] ?? 0);
        $wanted = (int)($b['cycle_id'] ?? 0);

        $cycle = null;
        if ($catId) {
            // An existing category stays in ITS edition; find it through the programme.
            $cycle = DB::table('gates_award_categories as c')->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
                ->where('c.id', $catId)->where('cy.programme_id', $programmeId)->first(['cy.*']);
            if (!$cycle) {
                $_SESSION['flash_error'] = 'That category does not belong to this programme.';
                return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
            }
        } elseif ($wanted > 0) {
            $cycle = DB::table('gates_award_cycles')->where('id', $wanted)->where('programme_id', $programmeId)->first();
        }
        $cycle ??= \AfricaGates\Services\BallotGuard::currentCycleForProgramme($programmeId)
            ?? DB::table('gates_award_cycles')->where('programme_id', $programmeId)->orderByDesc('year')->first();
        if (!$cycle) {
            $_SESSION['flash_error'] = 'Create the cycle first.';
            return $res->withHeader('Location', "/admin/programmes/$programmeId/cycle")->withStatus(302);
        }
        $back = "/admin/programmes/$programmeId/cycle?cycle=" . (int)$cycle->id;
        $data = [
            'slug'        => \AfricaGates\Support\Slug::make((string)($b['slug'] ?? '')),
            'title'       => trim((string)($b['title'] ?? '')),
            'description' => trim((string)($b['description'] ?? '')),
            // TINYINT UNSIGNED on production — see save() and CycleEdition::copy().
            'sort_order'  => max(0, min(255, (int)($b['sort_order'] ?? 0))),
        ];
        // A blank slug is derived from the title, the way every other slug here is.
        if ($data['slug'] === '' && $data['title'] !== '') {
            $data['slug'] = \AfricaGates\Support\Slug::make($data['title']);
        }
        // ── A REFUSED WRITE IS A SENTENCE, NOT A 500 ─────────────────────────
        //
        // This had no catch at all, so anything the database refused — a slug another
        // category in the cycle already holds, an empty title on a NOT NULL column —
        // reached the operator as an error page with the form's contents gone.
        try {
            if ($data['title'] === '' || $data['slug'] === '') throw new \InvalidArgumentException('blank');
            if ($catId) {
                DB::table('gates_award_categories')->where('id', $catId)->update($data);
            } else {
                $catId = (int)DB::table('gates_award_categories')->insertGetId($data + ['cycle_id' => (int)$cycle->id]);
            }
        } catch (\Throwable $e) {
            error_log('[programmes] category save: ' . $e->getMessage());
            $_SESSION['flash_error'] = 'That category could not be saved — check its slug is not '
                . 'already used by another category in this edition, and that it has a title.';
            return $res->withHeader('Location', $back)->withStatus(302);
        }
        $this->audit->record((int)$_SESSION['admin_id'], 'category.save', 'category', $catId);
        $this->bustAwardsCache();
        $_SESSION['flash_ok'] = 'Category saved.';
        return $res->withHeader('Location', $back)->withStatus(302);
    }

    /**
     * Why a category may not be deleted, or null when nothing has used it.
     *
     * Votes, nominees and judge criteria all reference a category ON DELETE CASCADE, so a
     * delete here was never "remove a heading": it erased the ballot ledger, the entries
     * and their scores in one statement, under a confirm that said only "cannot be undone".
     * A record that has been used is retired, never deleted (CLAUDE.md). Only a category
     * nothing points at yet — a typo caught before anybody was entered — may go.
     */
    public static function categoryInUse(int $catId): ?string
    {
        $n = (int) DB::table('gates_nominees')->where('category_id', $catId)->count();
        if ($n > 0) return $n . ' nominee' . ($n === 1 ? '' : 's') . ' stand' . ($n === 1 ? 's' : '') . ' in it';
        $v = (int) DB::table('gates_votes')->where('category_id', $catId)->count();
        if ($v > 0) return $v . ' vote' . ($v === 1 ? ' was' : 's were') . ' cast in it';
        foreach (['gates_nominations', 'gates_nomination_categories'] as $t) {
            if (\AfricaGates\Support\SchemaHas::column($t, 'category_id')
                && DB::table($t)->where('category_id', $catId)->exists()) return 'nominations were made in it';
        }
        return null;
    }

    public function categoryDelete(Request $req, Response $res, array $args): Response
    {
        $catId = (int)$args['catId'];
        $cat = DB::table('gates_award_categories as c')->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
            ->where('c.id', $catId)->first(['c.id', 'c.title', 'c.cycle_id', 'cy.programme_id']);
        if (!$cat) {
            $_SESSION['flash_error'] = 'That category no longer exists.';
            return $res->withHeader('Location', '/admin/programmes')->withStatus(302);
        }
        $back = '/admin/programmes/' . (int)$cat->programme_id . '/cycle?cycle=' . (int)$cat->cycle_id;
        if (($why = self::categoryInUse($catId)) !== null) {
            $_SESSION['flash_error'] = '“' . $cat->title . '” cannot be deleted: ' . $why
                . '. Deleting it would erase those records too. Rename it instead, or leave it out of the next edition.';
            return $res->withHeader('Location', $back)->withStatus(302);
        }
        DB::table('gates_award_categories')->where('id', $catId)->delete();
        $this->audit->record((int)$_SESSION['admin_id'], 'category.delete', 'category', $catId);
        $this->bustAwardsCache();
        $_SESSION['flash_ok'] = 'Category deleted.';
        return $res->withHeader('Location', $back)->withStatus(302);
    }

    // ══ SPONSORSHIP ══════════════════════════════════════════════════════════
    //
    // A SUB-PAGE OF A PROGRAMME, NOT A RAIL ENTRY. The rail is seven headings and a
    // sub-page is linked from the page it belongs under — `/admin/shop/codes` from shop
    // orders, this from the programme it sponsors. That is what keeps the rail scannable,
    // and it needs no new page key or sprite icon.

    /** GET /admin/programmes/{id}/sponsors */
    public function sponsors(Request $req, Response $res, array $args): Response
    {
        $id  = (int) ($args['id'] ?? 0);
        $row = (array) DB::table('gates_award_programmes')->where('id', $id)->first();
        if ($row === []) throw new \Slim\Exception\HttpNotFoundException($req);

        // The cycle list, so a sponsorship can be attached to one edition rather than to
        // the programme for ever. Newest first: an operator adding a sponsor is almost
        // always adding one to the edition they are running now.
        $cycles = DB::table('gates_award_cycles')->where('programme_id', $id)
            ->orderByDesc('year')->orderByDesc('id')
            ->get(['id', 'year', 'edition_label', 'status'])->all();

        $current = null;
        foreach ($cycles as $c) {
            if (in_array((string) $c->status, ['nominations','shortlisting','voting','judging','results'], true)) {
                $current = (int) $c->id; break;
            }
        }

        return $this->view->render($res, 'admin/programmes/sponsors.twig', [
            'page_title' => 'Sponsors — ' . ($row['title'] ?? 'Programme'),
            'admin_page' => 'programmes',
            'programme'  => $row,
            'cycles'     => $cycles,
            'sponsors'   => \AfricaGates\Services\ProgrammeSponsor::allFor($id),
            'tiers'      => \AfricaGates\Services\ProgrammeSponsor::TIERS,
            // ── THE CONFLICT AN OPERATOR HAS TO SEE BEFORE PUBLISHING ────────
            //
            // A sponsor who is also in the running. Reported, never blocked: whether it is
            // acceptable is a judgement for a person, and a silent refusal teaches people
            // to stop asking. Scoped to the live cycle, because a sponsor who was also a
            // nominee three editions ago is history rather than a conflict.
            'conflicts'  => \AfricaGates\Services\ProgrammeSponsor::conflicts($id, $current),
        ]);
    }

    /** POST /admin/programmes/{id}/sponsors */
    public function sponsorSave(Request $req, Response $res, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $b  = (array) $req->getParsedBody();

        $b['programme_id'] = $id;
        $sponsorId = \AfricaGates\Services\ProgrammeSponsor::save(
            $b, (int) ($_SESSION['admin_id'] ?? 0) ?: null);

        // Audited as a MONEY event, because it is one. Who was named beside an award, and
        // who decided to name them, is the question this record exists to answer years
        // later — see the migration.
        $this->audit->record((int) ($_SESSION['admin_id'] ?? 0) ?: null,
            'programme.sponsor.save', 'gates_programme_sponsors', $sponsorId);

        $this->bustAwardsCache();

        return $res->withHeader('Location', '/admin/programmes/' . $id . '/sponsors?saved=1')
                   ->withStatus(302);
    }

    /** POST /admin/programmes/{id}/sponsors/{sponsor}/delete */
    public function sponsorDelete(Request $req, Response $res, array $args): Response
    {
        $id  = (int) ($args['id'] ?? 0);
        $sid = (int) ($args['sponsor'] ?? 0);

        // A DRAFT is deleted; anything that has been PUBLISHED is ended instead. A
        // sponsorship that appeared on a public page is a commercial fact somebody may ask
        // about years later, and this codebase's rule is that a record which has been used
        // is retired rather than deleted.
        $row = (array) DB::table(\AfricaGates\Services\ProgrammeSponsor::TABLE)
            ->where('id', $sid)->where('programme_id', $id)->first();

        if ($row !== []) {
            if (($row['status'] ?? '') === \AfricaGates\Services\ProgrammeSponsor::STATUS_DRAFT) {
                DB::table(\AfricaGates\Services\ProgrammeSponsor::TABLE)->where('id', $sid)->delete();
            } else {
                DB::table(\AfricaGates\Services\ProgrammeSponsor::TABLE)->where('id', $sid)
                    ->update(['status' => \AfricaGates\Services\ProgrammeSponsor::STATUS_ENDED]);
            }
            $this->audit->record((int) ($_SESSION['admin_id'] ?? 0) ?: null,
                'programme.sponsor.remove', 'gates_programme_sponsors', $sid);
            $this->bustAwardsCache();
        }

        return $res->withHeader('Location', '/admin/programmes/' . $id . '/sponsors')
                   ->withStatus(302);
    }

    /**
     * POST /admin/programmes/{id}/editions — open next year's edition.
     *
     * A separate action from `cycleSave`, deliberately. That form posts the CURRENT
     * cycle's id, so an operator who changed the year on it did not create next year's
     * edition — they RENAMED this year's, taking its nominees, votes and scores with it.
     * Creating an edition is a different intention and gets its own button.
     */
    public function editionOpen(Request $req, Response $res, array $args): Response
    {
        $programmeId = (int) ($args['id'] ?? 0);
        $b = (array) $req->getParsedBody();

        $r = \AfricaGates\Services\CycleEdition::open(
            $programmeId,
            (int) ($b['year'] ?? 0),
            (string) ($b['edition_label'] ?? ''),
            !empty($b['copy_categories']),
            (int) ($_SESSION['admin_id'] ?? 0) ?: null);

        if ($r['ok']) {
            $this->audit->record((int) ($_SESSION['admin_id'] ?? 0) ?: null,
                'programme.edition.open', 'gates_award_cycles', $r['cycle_id']);
            $this->bustAwardsCache();
            $_SESSION['flash'] = $r['message'];
            // Straight into the new edition, because the next thing anybody does is set
            // its dates — and a redirect back to the live cycle would leave them editing
            // the wrong one while being told the new one exists.
            return $res->withHeader('Location',
                "/admin/programmes/{$programmeId}/cycle?cycle=" . $r['cycle_id'])->withStatus(302);
        }

        $_SESSION['flash_error'] = $r['message'];
        return $res->withHeader('Location', "/admin/programmes/{$programmeId}/cycle")
                   ->withStatus(302);
    }
}
