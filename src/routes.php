<?php
declare(strict_types=1);
use AfricaGates\Support\Env;
use AfricaGates\Services\SystemStatus;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;
use AfricaGates\Controllers\{HomeController,ApiController,RegistryController,AwardsController,LeaderboardController,LegacyController,OpportunityController,NominationController,PartnerController,VoteController,CommunityController,EventsController,BlogController,PaymentController,ShopController,ShopCheckoutController,GuideController,DonationController,PaidVoteController,PulseController,JudgesController,AccountController,GatedFormController,FormController,FlierController,SupportController,HelpController,ClaimController,VoteMessageController,CountdownController,EmailPrefsController,HonourController,ResultsController};
use AfricaGates\Judge\Controllers\{
    AuthController as JudgeAuthController,
    BallotController as JudgeBallotController
};
use AfricaGates\Judge\Middleware\JudgeAuthMiddleware;
use AfricaGates\Middleware\ApiVersionMiddleware;
use AfricaGates\Admin\Controllers\{
    AuthController as AdminAuthController,
    DashboardController as AdminDashboardController,
    ProfilesController as AdminProfilesController,
    NominationsController as AdminNominationsController,
    ModerationController as AdminModerationController,
    ProgrammesController as AdminProgrammesController,
    ShortlistsController as AdminShortlistsController,
    ChallengesController as AdminChallengesController,
    NomineesController as AdminNomineesController,
    LegacyController as AdminLegacyController,
    OpportunitiesController as AdminOpportunitiesController,
    EventsController as AdminEventsController,
    RegistrationsController as AdminRegistrationsController,
    DataController as AdminDataController,
    FinanceController as AdminFinanceController,
    FormsController as AdminFormsController,
    PostsController as AdminPostsController,
    PartnersController as AdminPartnersController,
    JudgesController as AdminJudgesController,
    AdminsController as AdminAdminsController,
    SettingsController as AdminSettingsController,
    AwardsPageController as AdminAwardsPageController,
    MediaController as AdminMediaController,
    ProductsController as AdminProductsController,
    ShopController as AdminShopController,
    WebhooksController as AdminWebhooksController
};
use AfricaGates\Admin\Middleware\AdminAuthMiddleware;
use AfricaGates\Admin\Middleware\SectionGuardMiddleware;
use AfricaGates\Admin\Middleware\RoleMiddleware;
use AfricaGates\Middleware\UserAuthMiddleware;

return function(App $app) {
    $app->options('/{routes:.+}', fn($req,$res)=>$res);

    /**
     * Health-check — routing works without a DB. Also: IS THE DEPLOY LIVE?
     *
     * The second question is why the extra fields are here. Production has twice been
     * running code that predates this repository — proven by planting a syntax error in
     * `Csp::policy()` on the server and still getting HTTP 200 with the old header — and
     * every CSP refusal reported since (blocked CDN scripts and stylesheets, every paid
     * vote refused by `form-action 'self'`) is that one deployment problem, not an
     * application bug. All of it is fixed in this tree; none of it was running.
     *
     * That was unanswerable from a browser, which is what made it expensive. Now:
     *
     *     curl -s https://afg.afrovanguard.org.ng/ping
     *
     * `"csp_nonce": false` — or the `rev`/`csp` fields missing entirely — means the
     * server is not loading this code, and no amount of editing it will change the
     * headers. See Support\Build. `app:doctor` does the same comparison with the actual
     * live header when you have a shell.
     *
     * `no-store`, because a cached health check answers the previous deployment's
     * question — which is the exact failure mode this endpoint exists to detect.
     */
    $app->get('/ping', function ($req, $res) {
        $res->getBody()->write((string) json_encode([
            'status' => 'ok',
            'app'    => 'Africa GATES',
            'ts'     => date('c'),
        ] + \AfricaGates\Support\Build::fingerprint()));
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('Cache-Control', 'no-store');
    });

    // ── No-SSH database migration trigger (token-gated) ──────────────────────
    // For hosts without shell access (shared cPanel etc.): set a strong
    // SETUP_TOKEN in .env, visit /__setup/migrate?token=THAT once to apply all
    // schema files + pending migrations, then DELETE the token. Idempotent and
    // safe to re-run. Returns 404 when the token is unset or wrong, so the
    // endpoint is invisible to anyone without the secret. /__setup/status shows
    // which migrations are still pending (read-only).
    $setupGuard = static function ($req): bool {
        $token = trim((string) Env::get('SETUP_TOKEN', ''));
        $given = (string)($req->getQueryParams()['token'] ?? '');
        return $token !== '' && strlen($given) >= 12 && hash_equals($token, $given);
    };
    $app->get('/__setup/migrate', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $tok = (string) ($req->getQueryParams()['token'] ?? '');
        $r   = \AfricaGates\Services\MigrationRunner::run();
        $e   = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $pending = (int) ($r['pending'] ?? 0);
        $auto    = ($r['ok'] && $pending > 0);
        // Auto-advance: while steps remain, reload to apply the next small batch.
        $refresh = $auto ? '<meta http-equiv="refresh" content="1;url=/__setup/migrate?token=' . $e(rawurlencode($tok)) . '">' : '';
        [$cls, $msg] = !$r['ok'] ? ['err', 'FAILED: ' . $r['error']]
            : ($pending > 0 ? ['run', "Working… {$pending} step(s) remaining — this page is auto-continuing."]
                            : ['ok', 'DONE — setup complete. Now open /__setup/admin to set your password, then DELETE SETUP_TOKEN from your .env.']);
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . $refresh . '<title>Africa GATES — database setup</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px}'
            . '.box{max-width:780px;margin:0 auto}h1{color:#fff;font-size:18px;margin:0 0 6px}'
            . 'pre{background:#06181a;color:#9fe6a0;padding:16px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.5;max-height:55vh}'
            . '.ok{color:#7FC87C;font-weight:600}.err{color:#ff9a9a;font-weight:600}.run{color:#ffd479;font-weight:600}a{color:#7FC87C}</style></head><body><div class="box">'
            . '<h1>Africa GATES — database setup</h1>'
            . '<p class="' . $cls . '">' . $e($msg) . '</p>'
            . '<pre>' . $e(implode("\n", $r['lines'])) . '</pre>'
            . ($auto ? '<p>If it stops advancing on its own, just reload this page — it is safe to repeat.</p>' : '')
            . '</div></body></html>';
        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus($r['ok'] ? 200 : 500);
    });
    /**
     * GET /__setup/broadcast?token=… — send the nominee campaign with no SSH.
     *
     * ── WHY THIS EXISTS ─────────────────────────────────────────────────────
     * `nominees:broadcast` needs a shell, and a cPanel deployment may not have one. The
     * same job over HTTP, token-gated the same way /__setup/migrate is: 404 without the
     * secret, so the endpoint is invisible to anyone who does not already hold a
     * credential that can migrate the database.
     *
     * ── IT SENDS IN BATCHES BECAUSE SHARED HOSTING WILL KILL THE REQUEST ────
     * A few thousand SMTP calls at a quarter-second each is far past any sane
     * max_execution_time. So each request sends a small batch and the page re-requests
     * itself — the same meta-refresh chaining /__setup/migrate already uses for
     * migrations. gates_broadcast_log's unique key per (campaign, address) is what makes
     * that safe: a batch that dies half-way resumes instead of repeating, and a browser
     * closed mid-run loses nothing but time.
     *
     * ── DRY RUN UNLESS &send=1 ──────────────────────────────────────────────
     * Landing on this URL shows the plan and sends nothing, so the token alone cannot
     * mail anybody by accident — a link opened twice, or prefetched, is a report.
     */
    $app->get('/__setup/broadcast', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);

        $q     = $req->getQueryParams();
        $tok   = (string) ($q['token'] ?? '');
        $send  = ($q['send'] ?? '') === '1';
        $cycle = max(0, (int) ($q['cycle'] ?? 0));
        $only  = trim((string) ($q['only'] ?? ''));
        // 25 keeps a batch near six seconds at the default pacing — comfortably inside
        // even a mean max_execution_time, with room for a slow SMTP handshake.
        $batch = min(100, max(1, (int) ($q['batch'] ?? 25)));

        $e    = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        // One URL builder for this page, used by the test branch's back-link and by the
        // send button and auto-continue below.
        $qsBase = fn(string $t, int $c, string $o, int $b) => '/__setup/broadcast?token=' . rawurlencode($t)
                  . ($c > 0 ? '&cycle=' . $c : '')
                  . ($o !== '' ? '&only=' . rawurlencode($o) : '')
                  . '&batch=' . $b;
        $site = \AfricaGates\Support\SiteUrl::base($req);
        $svc  = new \AfricaGates\Services\NomineeBroadcast();
        $plan = $svc->plan($cycle, $only);
        $n    = $plan['counts'];

        // ── &test=<address> — send ONE copy to yourself ────────────────────────
        //
        // Not the same thing as &only=. `only` filters the resolved nominee list, so it can
        // only reach somebody who is already a nominee in a live voting cycle — which the
        // person doing the sending usually is not. Every real campaign should be looked at
        // in a real inbox before it goes to anybody, and that has to work for an address
        // that is not in the list at all.
        //
        // It borrows the first resolved recipient's data so the personalisation, the
        // countdown's cycle and the vote link are all genuine rather than placeholders —
        // what you read is what a nominee reads. It writes NOTHING to gates_broadcast_log:
        // logging a test would mark that address as already-sent and quietly exclude it
        // from the real run.
        $testTo = trim((string) ($q['test'] ?? ''));
        if ($testTo !== '') {
            $lines = [];
            if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
                $lines[] = 'That does not look like an email address: ' . $testTo;
            } elseif ($site === '') {
                $lines[] = 'ABORTED: APP_URL is not set. Every link in this email is absolute.';
            } elseif (($plan['queue'] ?? []) === []) {
                $lines[] = (new \AfricaGates\Services\NomineeBroadcast())->whyEmpty();
            } else {
                // The first resolved recipient, whether or not they are sendable — a
                // suppressed or already-sent nominee is still a valid shape to preview.
                $sample = $plan['queue'][0];
                $mailer = \AfricaGates\Services\OtpService::boot();
                $preview = ['nominee' => $sample['nominee'], 'cycle' => $sample['cycle'],
                            'email'   => $testTo];
                $sent = $mailer->sendRawHtml(
                    $testTo,
                    '[TEST] ' . \AfricaGates\Services\NomineeBroadcast::SUBJECT,
                    $svc->html($preview, $site), $svc->plain($preview, $site),
                    'campaign-test',
                    \AfricaGates\Services\EmailOptOut::url($site, $testTo)
                );
                $lines[] = ($sent['success'] ?? false)
                    ? 'TEST SENT to ' . $testTo
                    : 'TEST FAILED: ' . (string) ($sent['error'] ?? 'unknown');
                $lines[] = '';
                $lines[] = 'Personalised as: ' . (string) $sample['nominee']->name;
                $lines[] = 'Subject carries a [TEST] prefix so it cannot be mistaken for the real one.';
                $lines[] = 'Nothing was written to the send log, so ' . $testTo;
                $lines[] = 'is still eligible for the real run.';
                if (($sent['fallback'] ?? '') === 'log') {
                    $lines[] = '';
                    $lines[] = 'NOTE: SMTP is not configured, so this went to';
                    $lines[] = 'var/logs/outgoing-mail.log instead of an inbox.';
                }
            }

            $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>Africa GATES — test send</title>'
                . '<style>body{font-family:system-ui,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px}'
                . '.box{max-width:780px;margin:0 auto}h1{color:#fff;font-size:18px;margin:0 0 10px}'
                . 'pre{background:#06181a;color:#9fe6a0;padding:16px;border-radius:10px;font-size:12.5px;line-height:1.5}'
                . 'a{color:#7FC87C}</style></head><body><div class="box">'
                . '<h1>Africa GATES — test send</h1><pre>' . $e(implode("\n", $lines)) . '</pre>'
                . '<p><a href="' . $e($qsBase($tok, $cycle, $only, $batch)) . '">← back to the broadcast page</a></p>'
                . '</div></body></html>';
            $res->getBody()->write($html);
            return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                       ->withHeader('Cache-Control', 'no-store')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        // ── &csv=1 — the two lists a person has to ACT on ─────────────────────
        //
        // The page can only count these; the console had --export-unreachable and this
        // endpoint exists precisely because there is no console. Without a download the
        // phone-only nominees — the ones needing a WhatsApp instead of an email — are
        // visible as a number and reachable by nobody, and the ambiguous list is truncated
        // to ten on screen.
        if (($q['csv'] ?? '') === '1') {
            $fh = fopen('php://temp', 'r+');
            \AfricaGates\Support\Csv::put($fh, ['kind', 'nominee_id', 'name', 'category', 'cycle_id', 'detail']);
            foreach ($plan['unreachable'] as [$nom, $cyc]) {
                \AfricaGates\Support\Csv::put($fh, ['no-email', $nom->id, $nom->name, $nom->category_title ?? '', $cyc->id,
                              'no address on file — check gates_nominations.nominee_phone']);
            }
            foreach ($plan['ambiguous'] as [$nom, $addrs]) {
                \AfricaGates\Support\Csv::put($fh, ['ambiguous', $nom->id, $nom->name, $nom->category_title ?? '', '',
                              'two approved nominations share this name: ' . implode(' | ', $addrs)]);
            }
            rewind($fh);
            $csv = (string) stream_get_contents($fh);
            fclose($fh);

            $res->getBody()->write($csv);
            return $res->withHeader('Content-Type', 'text/csv; charset=utf-8')
                       ->withHeader('Content-Disposition', 'attachment; filename="nominees-needing-attention.csv"')
                       ->withHeader('Cache-Control', 'no-store')
                       ->withHeader('X-Robots-Tag', 'noindex, nofollow');
        }

        $lines = [];
        foreach ($plan['cycles'] as $c) {
            $lines[] = sprintf('cycle %d — %s · closes %s', $c->id,
                $c->programme_title ?? ('programme ' . $c->programme_id),
                \Illuminate\Support\Carbon::parse((string) $c->voting_close)->format('D j M Y, H:i T'));
        }
        $lines[] = '';
        foreach (['nominees in these cycles' => 'nominees', 'unique addresses' => 'addresses',
                  'already unsubscribed' => 'unsubscribed', 'already sent' => 'already',
                  'ambiguous (skipped)' => 'ambiguous', 'no address at all' => 'unreachable',
                  // Named for when it was measured: plan() runs BEFORE this request's
                  // batch, so next to a live "N left" an unqualified "still to send" reads
                  // like the two numbers disagree.
                  'to send (before this batch)' => 'sendable'] as $label => $key) {
            $lines[] = sprintf('%-28s %d', $label, $n[$key]);
        }
        foreach (array_slice($plan['ambiguous'], 0, 10) as [$nom, $addrs]) {
            $lines[] = sprintf('  ambiguous: nominee %d "%s" -> %s', $nom->id, $nom->name, implode(', ', $addrs));
        }

        $sent = $failed = 0;
        if ($send) {
            if ($site === '') {
                $lines[] = '';
                $lines[] = 'ABORTED: APP_URL is not set. Every link in this email is absolute.';
                $send = false;
            } else {
                $mailer = \AfricaGates\Services\OtpService::boot();
                foreach (array_slice($plan['sendable'], 0, $batch) as $r) {
                    $svc->sendOne($r, $site, $mailer)['ok'] ? $sent++ : $failed++;
                    usleep(250000);
                }
                $lines[] = '';
                $lines[] = sprintf('this batch: %d sent, %d failed', $sent, $failed);
            }
        }

        // More to do? Re-request. `sendable` was counted BEFORE this batch, so subtract it.
        $left    = $send ? max(0, $n['sendable'] - ($sent + $failed)) : $n['sendable'];
        $auto    = $send && $left > 0;
        $qs      = fn(bool $go) => $qsBase($tok, $cycle, $only, $batch) . ($go ? '&send=1' : '');
        $refresh = $auto ? '<meta http-equiv="refresh" content="2;url=' . $e($qs(true)) . '">' : '';

        [$cls, $msg] = !$send
            ? ['run', 'DRY RUN — nothing has been sent. ' . $n['sendable'] . ' recipient(s) are ready.']
            : ($auto ? ['run', "Sending… {$left} left — this page is auto-continuing. Leave it open."]
                     : ['ok', 'DONE — ' . $sent . ' sent in this batch, nothing left to send.']);

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . $refresh . '<title>Africa GATES — nominee broadcast</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px}'
            . '.box{max-width:780px;margin:0 auto}h1{color:#fff;font-size:18px;margin:0 0 6px}'
            . 'pre{background:#06181a;color:#9fe6a0;padding:16px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.5;max-height:55vh}'
            . '.ok{color:#7FC87C;font-weight:600}.err{color:#ff9a9a;font-weight:600}.run{color:#ffd479;font-weight:600}'
            . 'a{color:#7FC87C}.btn{display:inline-block;margin-top:14px;padding:11px 18px;border-radius:999px;'
            . 'background:#7FC87C;color:#06181a;font-weight:700;text-decoration:none}</style></head><body><div class="box">'
            . '<h1>Africa GATES — nominee broadcast</h1>'
            . '<p class="' . $cls . '">' . $e($msg) . '</p>'
            . '<pre>' . $e(implode("\n", $lines)) . '</pre>'
            . (!$send && $n['sendable'] > 0
                ? '<a class="btn" href="' . $e($qs(true)) . '">Send to ' . $n['sendable'] . ' nominee(s)</a>'
                  . '<p>Sends in batches of ' . $batch . ', continuing on its own. Safe to reload or re-open.</p>'
                : '')
            . (($n['unreachable'] + $n['ambiguous']) > 0
                ? '<p><a href="' . $e($qs(false) . '&csv=1') . '">Download the '
                  . ($n['unreachable'] + $n['ambiguous']) . ' nominee(s) needing attention (CSV)</a> — '
                  . 'no email on file, or two nominations sharing one name. Neither group is mailed.</p>'
                : '')
            . ($auto ? '<p>If it stops advancing, reload — already-sent addresses are skipped.</p>' : '')
            . '</div></body></html>';

        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus(200);
    });

    /**
     * GET /__setup/deployed?token=… — "is the thing I just uploaded actually live?"
     *
     * ── WHY THIS EXISTS ──────────────────────────────────────────────────────
     *
     * This platform is deployed by uploading a zip through cPanel File Manager and
     * pressing Extract. There is no shell, no build step and no deploy log, so when a
     * new feature does not appear there is no way to tell WHICH of these it is:
     *
     *   · the files never landed (extracted to the wrong directory, or Extract
     *     skipped existing files instead of overwriting them)
     *   · the files landed but the database migration has not been run
     *   · everything landed and the feature is switched off by a setting
     *   · everything landed and works, and the operator is looking in the wrong place
     *
     * Those four have completely different fixes and identical symptoms. Guessing
     * between them over a chat window costs more than the endpoint does.
     *
     * So this reads the actual disk and the actual database and reports facts. It never
     * writes anything. It is invisible (404) without the setup token, like every other
     * /__setup route — because a public inventory of which files are on the server is a
     * reconnaissance gift.
     *
     * ── AND IT ANSWERS "WHERE DO I LOOK" ─────────────────────────────────────
     *
     * The last section resolves the live settings into a sentence naming the page and
     * the position the message box is in right now. Its own configuration decides that
     * — free voting off moves it — which is exactly the thing an operator cannot work
     * out from the outside.
     */
    $app->get('/__setup/deployed', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $root = dirname(__DIR__);
        $e    = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        /** A file must exist AND contain a marker, so a stale copy fails too. */
        $file = static function (string $rel, string $marker = '') use ($root): array {
            $p = $root . '/' . $rel;
            if (!is_file($p)) return [false, 'missing'];
            if ($marker === '') return [true, 'present'];
            $has = str_contains((string) file_get_contents($p), $marker);
            return [$has, $has ? 'present + current' : 'PRESENT BUT OLD (marker absent)'];
        };

        // ── GROUPED BY FEATURE, AND WHY ─────────────────────────────────────
        //
        // This page was written for one release — the vote-message and share work —
        // and then four more shipped behind it. It went on reporting "Everything is
        // in place" while checking nothing about any of them, which is the worst
        // possible answer for a page whose entire job is to be believed: the
        // operator opens the URL the upload notes point at, sees green, and still
        // has no idea whether the thing they just uploaded is live.
        //
        // Grouping by feature is what stops that happening again. Adding a release
        // now means adding a heading, and a heading with nothing under it is
        // obvious in a way that a missing row in a flat list of twelve is not.
        // Rows that checked a public page template were removed on 3 Oct 2026 when the
        // old pages were destroyed (docs/handoff/DESTROYED.md): a page deliberately gone
        // is not an upload that failed, and a ✗ here would send an operator hunting for
        // it. Each rebuilt page adds its row back.
        $groups = [
            'Comments on a vote, and sharing' => [
                ['One message, rendered',            'templates/partials/vote-message.twig', 'vmi__act'],
                ['Message routes + card',            'src/Controllers/VoteMessageController.php', 'messageCard'],
                ['The message card renderer',        'src/Services/FlierService.php', 'messageCard'],
                ['Moderation queue rows',            'templates/admin/moderation/index.twig', 'vote_message'],
            ],
            'The full nomination story, and every supporter' => [
                ['Sentence-aware short lines',                   'src/Support/Text.php', 'firstSentence'],
            ],
            'Profile claiming: the cooling-off period and the freeze link' => [
                ['The cooling-off rule, with code behind it', 'src/Services/ClaimGuard.php', 'payoutState'],
                ['The one-tap freeze',                       'src/Services/ClaimDispute.php', 'function freeze'],
                ['Risk signals that hold rather than refuse', 'src/Services/ClaimRisk.php', 'SHARED_CONTACT_NOMINEES'],
            ],
            'Finding a payment by the number the supporter has' => [
                ['Reference resolution',            'src/Services/PaymentLookup.php', 'function canonical'],
                ['Gateway ids captured at confirm', 'src/Services/PaymentService.php', 'gateway_ref'],
            ],
            'The support assistant, with or without an AI key' => [
                ['Model-free tool routing', 'src/Services/SupportPlan.php', 'function steps'],
                ['The queue works with no model', 'src/Services/SupportAutoResolver.php', 'SupportPlan::canAct'],
                ['The schedule takes itself over', 'src/Support/Maintenance.php', 'shouldAdopt'],
            ],
            'The Help Centre, and one door for nominations' => [
                ['Both nomination doors agree', 'src/Services/NominationAftercare.php', 'function run'],
            ],
            'A chargeback can be answered before the 16 hours run out' => [
                ['The evidence flow, end to end', 'src/Services/DisputeService.php', 'function contest'],
                ['The receipt it uploads',        'src/Services/DisputeEvidence.php', 'function jpeg'],
                ['The screen with the clock',     'templates/admin/payments-disputes.twig', 'dp-clock'],
                ['Somebody is told, twice',       'src/Services/DisputeAlert.php', 'RESPOND_WITHIN_HOURS'],
            ],
            'Judging interviews on Google Meet' => [
                ['The sitting, from invite to transcript', 'src/Services/InterviewService.php', 'function publish'],
                ['Questions built from the dossier',       'src/Services/InterviewBrief.php', 'function fromRules'],
                ['The transcript read by criterion',       'src/Services/InterviewReview.php', 'function figureCheck'],
                ['The live panel console',                 'templates/admin/interviews/run.twig', 'rn-cov'],
                ['The Meet + transcript door',             'src/Services/GoogleMeetService.php', 'function createSpace'],
                ['Apps Script: calendar + transcript',     'config/AfricaGATES_AppScript.gs', 'function meetCreate'],
            ],
            'The nominee\'s own case, in their own words' => [
                ['The questionnaire, per programme', 'src/Services/QuestionnaireService.php', 'function publishEvidence'],
                ['Sending it out',                   'src/Admin/Controllers/QuestionnairesController.php', 'function inviteAll'],
                ['Answering it as a conversation',    'src/Services/QuestionnaireChat.php', 'function probeFor'],
                ['Questions read aloud (ElevenLabs)', 'src/Services/VoiceService.php', 'function speak'],
                ['Answering by talking',              'src/Services/QuestionnaireVoice.php', 'function hear'],
                ['What the voice notice says',        'src/Services/LegalDocument.php', 'function voiceHtml'],
            ],
            'Capturing the call live (the browser extension)' => [
                ['The token-gated live API',   'src/Services/InterviewLive.php', 'function append'],
                ['Its three endpoints',        'src/Controllers/InterviewLiveController.php', 'function say'],
                ['The panel inside the call',  'extension/content.js', 'agx__qt'],
                ['Its network worker',         'extension/worker.js', 'interview/live/'],
                ['The extension manifest',     'extension/manifest.json', 'meet.google.com'],
            ],
            'A dashboard that opens on the work, not on the totals' => [
                ['What needs a person today',   'src/Admin/Services/AttentionBoard.php', 'function probes'],
                ['A zero is never a card',      'src/Admin/Services/AttentionBoard.php', 'function items'],
                ['No door a role cannot open',  'src/Admin/Services/AttentionBoard.php', 'function forRole'],
                ['The board on the page',       'templates/admin/dashboard.twig', 'cn-board'],
                ['Home, from real figures',     'src/Admin/Services/HomeBoard.php', 'function board'],
                ['A questionnaire to rehearse', 'src/Services/QuestionnaireService.php', 'function openTest'],
            ],
            // ── THE RELEASE THAT PROVED WHY THIS PAGE EXISTS ─────────────────
            //
            // A partial upload of this work produced, in production:
            //
            //     Class "AfricaGates\Services\ShopOrderService" not found
            //
            // Three NEW files carry most of it, and a deploy that copies changed files but
            // not new ones leaves the modified controllers calling classes that are not
            // there. Every symptom follows from that and none of them names the cause: the
            // shop callback 500s, and a stale PaymentDestination beside a current
            // PaymentService means the gateway call dies inside a `catch (\Throwable)` and
            // presents as "we could not start the payment".
            //
            // So the new files are checked FIRST and by marker, not merely by existence —
            // an empty file created by a failed transfer is present and useless.
            'Shop and event payments: one confirmation path' => [
                ['NEW · Shop order confirmation',  'src/Services/ShopOrderService.php',    'function confirm'],
                ['NEW · The ticket email',         'src/Services/EventTicketMailer.php',   'function send'],
                ['NEW · Inbound webhook log',      'src/Services/GatewayEventLog.php',     'function record'],
                ['Webhook routes by stream',       'src/Controllers/PaymentController.php', 'handleWebhook'],
                ['Subaccount fallback',            'src/Services/PaymentService.php',      'postInitialize'],
                ['A refusal is recorded',          'src/Services/PaymentDestination.php',  'function reportRefusal'],
                ['The kill switch',                'src/Services/PaymentDestination.php',  'PAYSTACK_SUBACCOUNTS'],
                ['Tickets in the sweep',           'src/Services/PaymentReconciler.php',   'function registrations'],
                ['A ticket can be reversed',       'src/Services/EventTicketService.php',  'function reverse'],
                ['Seats counted, not rows',        'src/Services/EventTicketService.php',  'function attendingForEvent'],
                ['The shop delegates',             'src/Controllers/ShopCheckoutController.php', 'ShopOrderService::confirm'],
                ['Events delegate',                'src/Controllers/EventsController.php', 'EventTicketMailer::send'],
                ['Ticket references are findable', 'src/Services/PaymentLookup.php',       'AFG-EVT-'],
                ['The ledger reads real status',   'src/Services/GatewayLedger.php',       "'ledger' => 'Event ticket'"],
                ['Queue handlers registered',      'src/Support/Maintenance.php',          'EventTicketMailer::send'],
                ['Migration · gateway events',     'database/migrations/2026_09_13_gateway_events.php', 'gates_gateway_events'],
                ['Migration · ticket columns',     'database/migrations/2026_09_14_ticket_payment_columns.php', 'notified_at'],
            ],
        ];

        $checks = [];
        foreach ($groups as $heading => $rows) {
            foreach ($rows as [$label, $rel, $marker]) {
                [$ok, $note] = $file($rel, $marker);
                $checks[$heading][] = [$ok, $label, $rel . ' — ' . $note];
            }
        }

        // ── the database ────────────────────────────────────────────────────
        $dbRows = [];
        try {
            // Fully qualified: routes.php has no `use` for the capsule and the rest of
            // the file spells it out too.
            $cap      = \Illuminate\Database\Capsule\Manager::class;
            $hasTable = $cap::schema()->hasTable('gates_vote_messages');
            $dbRows[] = [$hasTable, 'Table gates_vote_messages', $hasTable ? 'present' : 'MISSING — run /__setup/migrate'];
            if ($hasTable) {
                foreach (['reports', 'reported_at', 'share_token', 'cheers'] as $col) {
                    $has = $cap::schema()->hasColumn('gates_vote_messages', $col);
                    $dbRows[] = [$has, 'Column ' . $col, $has ? 'present' : 'MISSING — run /__setup/migrate'];
                }
                $dbRows[] = [true, 'Messages stored so far',
                    (string) $cap::table('gates_vote_messages')->count() . ' total, '
                    . (string) $cap::table('gates_vote_messages')->where('status', 'approved')->count() . ' approved and visible, '
                    . (string) $cap::table('gates_vote_messages')->whereIn('status', ['pending', 'quarantined'])->count() . ' waiting in /admin/moderation'];
            }

            // ── the migrations that shipped after this page was written ──────
            //
            // Each is a column a live feature reads. Missing means the files
            // landed and /__setup/migrate was skipped, which is the single most
            // common half-done upload and produces a feature that looks broken
            // rather than absent.
            foreach ([
                ['gates_nominees',   'story',             'the full “why X is nominated” text'],
                ['gates_donations',  'gateway_txn_id',    'finding a payment by its Paystack number'],
                ['gates_donations',  'gateway_ref',       'finding a payment by the gateway\'s reference'],
                ['gates_orders',     'gateway_txn_id',    'the same, for shop orders'],
                ['gates_nominee_claims', 'dispute_token',  'the “stop this claim” link'],
                ['gates_nominee_claims', 'cooling_off_until', 'the 7-day cooling-off period'],
                ['gates_interviews',     'invite_token',      'the nominee\'s own interview page'],
                ['gates_interviews',     'consent_at',        'permission to show the panel a transcript'],
                ['gates_interviews',     'live_token',        'the browser extension that captures the call'],
                ['gates_interviews',     'live_json',         'the caption buffer it writes to'],
                ['gates_nominee_submissions', 'invite_token',  'the nominee questionnaire link'],
                ['gates_programme_questions', 'criterion_id',  'filing an answer against a scoring criterion'],
                ['gates_nominee_submissions', 'chat_json',     'answering the questionnaire as a conversation'],
            ] as [$table, $col, $what]) {
                try {
                    if (!$cap::schema()->hasTable($table)) {
                        $dbRows[] = [false, $table . '.' . $col,
                            'table ' . $table . ' is MISSING — run /__setup/migrate'];
                        continue;
                    }
                    $has = $cap::schema()->hasColumn($table, $col);
                } catch (\Throwable) { $has = false; }
                $dbRows[] = [$has, $table . '.' . $col,
                    $has ? 'present — powers ' . $what
                         : 'MISSING — run /__setup/migrate, or ' . $what . ' will not work'];
            }

            // Restored stories, which is the one migration that repairs existing
            // data rather than only adding a column. Worth a number: it is the
            // difference between "the column exists" and "your nominees got their
            // text back".
            try {
                if ($cap::schema()->hasColumn('gates_nominees', 'story')) {
                    $filled = (int) $cap::table('gates_nominees')->whereNotNull('story')->where('story', '<>', '')->count();
                    $total  = (int) $cap::table('gates_nominees')->count();
                    $dbRows[] = [true, 'Nominees with their full story',
                        $filled . ' of ' . $total . ($filled === 0 && $total > 0
                            ? ' — none yet. The migration only restores a story where one nomination clearly matches the nominee; new nominations fill it from now on.'
                            : '')];
                }
            } catch (\Throwable) {}
        } catch (\Throwable $ex) {
            $dbRows[] = [false, 'Database', 'could not be read: ' . $ex->getMessage()];
        }

        // ── where the box is, given THIS site's settings ────────────────────
        $paid = \AfricaGates\Services\PaidVoteService::enabled();
        $free = !\AfricaGates\Services\PaidVoteService::freeVotingDisabled();
        $where = [];
        if ($paid) {
            $where[] = 'On the <strong>contribution panel</strong>, directly under “Your name (optional)” '
                     . 'and above the pay button: “<strong>Say something about …</strong>”. '
                     . 'It is a plain textarea — always visible, nothing to expand.';
        }
        if ($free) {
            $where[] = 'On the <strong>free vote form</strong>, under the email field: a green line reading '
                     . '“<strong>Say something about …</strong>” which opens the box when tapped.';
        }
        if (!$paid && !$free) {
            $where[] = '<strong>Nowhere — voting is closed or unconfigured on this ballot</strong>, so neither '
                     . 'form renders. The box appears with the form it belongs to.';
        }
        $where[] = 'A message only appears on the ballot <em>after</em> it is approved, so a nominee with no '
                 . 'messages yet shows no “What voters are saying” panel at all — that is deliberate, not a fault.';

        $row = static function (array $r) use ($e): string {
            [$ok, $label, $note] = $r;
            return '<tr><td>' . ($ok ? '<span class="ok">✓</span>' : '<span class="err">✗</span>')
                 . '</td><td>' . $e($label) . '</td><td class="n">' . $e($note) . '</td></tr>';
        };

        // $checks is now grouped by feature, so flatten for the verdict.
        $flatChecks = [];
        foreach ($checks as $rows) foreach ($rows as $r) $flatChecks[] = $r;
        $allOk = !in_array(false, array_column(array_merge($flatChecks, $dbRows), 0), true);

        // One table per feature, each headed by what it is FOR rather than by a
        // release number an operator has no way to recognise.
        $groupsHtml = '';
        foreach ($checks as $heading => $rows) {
            $bad = in_array(false, array_column($rows, 0), true);
            $groupsHtml .= '<h2>' . $e($heading)
                . ($bad ? ' <span class="err">— something is missing</span>' : '')
                . '</h2><table>' . implode('', array_map($row, $rows)) . '</table>';
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Africa GATES — what is deployed</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px;line-height:1.6}'
            . '.box{max-width:860px;margin:0 auto}h1{color:#fff;font-size:19px;margin:0 0 4px}h2{color:#fff;font-size:15px;margin:26px 0 8px}'
            . 'table{width:100%;border-collapse:collapse;font-size:13.5px}td{padding:6px 8px;border-top:1px solid rgba(255,255,255,.08);vertical-align:top}'
            . 'td:first-child{width:22px}.n{color:#8fa8a4;font-size:12.5px}'
            . '.ok{color:#7FC87C;font-weight:700}.err{color:#ff9a9a;font-weight:700}'
            . '.verdict{margin:14px 0 0;padding:12px 14px;border-radius:10px;font-weight:600}'
            . '.good{background:rgba(127,200,124,.14);color:#9ee89b}.bad{background:rgba(255,154,154,.14);color:#ffbcbc}'
            . 'ul{padding-left:20px}li{margin:6px 0}a{color:#7FC87C}code{background:#06181a;padding:2px 5px;border-radius:4px;font-size:12.5px}</style>'
            . '</head><body><div class="box"><h1>What is deployed</h1>'
            . '<p class="n">Read-only. Nothing on this page changes anything.</p>'
            . '<div class="verdict ' . ($allOk ? 'good' : 'bad') . '">'
            . ($allOk
                ? 'Everything is in place. If you still cannot see the box, read “Where to look” below — '
                  . 'and if your host runs a page cache (LiteSpeed Cache on cPanel does), purge it.'
                : 'Something is missing — every row marked ✗ below tells you which fix applies.')
            . '</div>'
            . $groupsHtml
            . '<h2>Database</h2><table>' . implode('', array_map($row, $dbRows)) . '</table>'
            . '<h2>Where to look, on THIS site\'s current settings</h2>'
            . '<p class="n">Paid voting: <strong>' . ($paid ? 'on' : 'off') . '</strong> · '
            . 'Free voting: <strong>' . ($free ? 'on' : 'off') . '</strong></p>'
            . '<ul><li>' . implode('</li><li>', $where) . '</li></ul>'
            . '<h2>If a row above says PRESENT BUT OLD</h2>'
            . '<p>The file is there but it is the previous version — the upload did not overwrite it. '
            . 'Re-extract with overwrite enabled, or delete that file first and upload it again.</p>'
            . '</div></body></html>';

        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    /**
     * GET /__setup/payments?token=… — "why is a transaction's status wrong, or missing?"
     *
     * ── THE REPORT THIS ANSWERS ──────────────────────────────────────────────
     *
     * "The status of the transactions on our site is either incorrect or the
     * transaction does not exist at all." Those are two different faults with two
     * different fixes, and from the outside they look identical:
     *
     *   STATUS WRONG   we have the row, and it says pending (or failed) for a payment
     *                  that actually succeeded. Cause: nothing ever re-checked it. The
     *                  browser callback is lost whenever somebody pays inside a wallet
     *                  app and never returns, the webhook can be unconfigured or have
     *                  been failing, and the sweep that exists to catch both only runs
     *                  from the maintenance schedule. If that schedule is not running,
     *                  every dropped payment stays wrong for ever.
     *
     *   NO ROW AT ALL  money at Paystack that this platform never recorded. Nothing
     *                  that starts from our own tables can find it — there is nothing
     *                  to iterate. It happens when a payment is taken outside the
     *                  checkout this code owns: a Paystack Payment Page or payment
     *                  link, a dedicated virtual account, a POS terminal, or an insert
     *                  that failed after the charge.
     *
     * {@see \AfricaGates\Services\GatewayLedger} already answers the second one by
     * walking the GATEWAY's list and asking our database about each transaction — the
     * only direction of the comparison that can find a stranger. It has been reachable
     * at /admin/payments/ledger. This page adds the local half (which decides whether
     * the answer is "stale" or "missing" before any network call), and puts both behind
     * the setup token so the question can be answered on a site where nobody can get
     * into the admin console.
     *
     * READ-ONLY, including the pull. Confirming an order, minting votes or refunding a
     * stranger's charge are decisions with money attached and they keep their own
     * guarded paths. A page that reconciled and repaired in one motion would make "let
     * me just look" a money-moving action.
     */
    $app->get('/__setup/payments', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $e   = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $q   = $req->getQueryParams();
        $cap = \Illuminate\Database\Capsule\Manager::class;
        $ngn = static fn($n) => '₦' . number_format((float) $n);

        // ── our own books ───────────────────────────────────────────────────
        $local = [];
        try {
            $byStatus = $cap::table('gates_donations')
                ->select('status', $cap::raw('COUNT(*) as n'))->groupBy('status')->pluck('n', 'status')->all();
            $local[] = [true, 'Payments on record',
                implode(' · ', array_map(
                    static fn($k, $v) => $v . ' ' . $k,
                    array_keys($byStatus), array_values($byStatus)
                )) ?: 'none at all'];

            // The stale bucket, and its AGE. A pending row minutes old is a checkout in
            // progress; one from last week is a payment nobody ever re-checked.
            $pending = (int) ($byStatus['pending'] ?? 0);
            $oldest  = $cap::table('gates_donations')->where('status', 'pending')->min('created_at');
            $hours   = null;
            if (is_string($oldest) && $oldest !== '') {
                // (int), because Carbon 3's diffInHours returns a float and "144.00020017861h
                // old" reads like a bug in the page rather than a fact about a payment.
                try { $hours = (int) \Illuminate\Support\Carbon::parse($oldest)->diffInHours(\Illuminate\Support\Carbon::now()); }
                catch (\Throwable) {}
            }
            $local[] = [$pending === 0 || ($hours !== null && $hours < 24), 'Stuck as pending',
                $pending === 0 ? 'none'
                    : $pending . ' pending, oldest ' . ($hours === null ? 'unknown age' : $hours . 'h old')
                      . ($hours !== null && $hours >= 24
                          ? ' — anything older than a day was never re-checked. That is the "status is wrong" fault.'
                          : ' — normal; a fresh pending row is a checkout in progress.')];

            // The worst bucket on the platform: money settled, votes never credited.
            $owed = (int) $cap::table('gates_donations')
                ->where('status', 'confirmed')->where('tier', 'paid-vote')
                ->whereNull('refunded_at')->where('votes_used', 0)
                ->whereNotNull('intent_nominee_id')->count();
            $local[] = [$owed === 0, 'Paid but no votes credited',
                $owed === 0 ? 'none' : $owed . ' order(s) — confirmed, not minted. Run the sweep below.'];
        } catch (\Throwable $ex) {
            $local[] = [false, 'Our books', 'could not be read: ' . $ex->getMessage()];
        }

        // ── the thing that fixes a wrong status, and whether it runs ────────
        $last  = \AfricaGates\Support\CronHealth::lastRunAt();
        $stale = \AfricaGates\Support\CronHealth::isStale();
        $local[] = [$last !== null && !$stale, 'The re-check sweep',
            $last === null
                ? 'HAS NEVER RUN. Nothing has ever re-checked a dropped payment, which is the '
                . 'single most likely reason a status is wrong. See /__setup/assistant.'
                : ('last ran ' . $last->diffForHumans() . ($stale ? ' — OVERDUE' : ' — healthy'))];

        $paystackOn = false;
        try { $paystackOn = (new \AfricaGates\Services\PaymentService())->isEnabled('paystack'); } catch (\Throwable) {}
        $local[] = [$paystackOn, 'Paystack configured here',
            $paystackOn ? 'yes' : 'NO — without a secret key nothing can be compared against the gateway'];

        // ── the gateway's books, on request ─────────────────────────────────
        $days = max(1, min(\AfricaGates\Services\GatewayLedger::MAX_DAYS, (int) ($q['days'] ?? 14)));
        $pull = null;
        if (!empty($q['pull']) && $paystackOn) {
            try { $pull = (new \AfricaGates\Services\GatewayLedger())->pull($days); }
            catch (\Throwable $ex) { $pull = ['ok' => false, 'message' => $ex->getMessage()]; }
        }

        $row = static function (array $r) use ($e): string {
            [$ok, $label, $note] = $r;
            return '<tr><td>' . ($ok ? '<span class="ok">✓</span>' : '<span class="err">✗</span>')
                 . '</td><td>' . $e($label) . '</td><td class="n">' . $e($note) . '</td></tr>';
        };

        $pullHtml = '';
        if ($pull === null) {
            $pullHtml = '<p class="n">Add <code>&amp;pull=1</code> (optionally <code>&amp;days=30</code>) to compare '
                      . 'against Paystack\'s own list of successful transactions. That is the only check that can '
                      . 'find money taken with no record here. It reads both sides and writes nothing.</p>';
        } elseif (empty($pull['ok'])) {
            $pullHtml = '<p class="verdict bad">Paystack would not answer: ' . $e($pull['message'] ?? 'unknown error') . '</p>';
        } else {
            $c = $pull['counts']; $n = $pull['naira'];
            $buckets = [
                ['agreed',   'Both sides agree',                 'nothing to do'],
                ['mismatch', 'WE HAVE IT, AND WE DISAGREE',      'this is the "status is wrong" bucket'],
                ['theirs',   'AT PAYSTACK, NO RECORD HERE',      'this is the "transaction does not exist" bucket'],
                ['ours',     'Confirmed here, not in their list','confirmed by hand, or outside this window'],
            ];
            $rows = '';
            foreach ($buckets as [$k, $label, $why]) {
                $bad = ($k === 'mismatch' || $k === 'theirs') && (int) ($c[$k] ?? 0) > 0;
                $rows .= $row([!$bad, $label,
                    (int) ($c[$k] ?? 0) . ' transaction(s), ' . $ngn($n[$k] ?? 0) . ' — ' . $why]);
            }
            $pullHtml = '<p class="n">Paystack reported <strong>' . (int) ($c['gateway'] ?? 0)
                . '</strong> successful transactions worth ' . $e($ngn($n['gateway'] ?? 0))
                . ' between ' . $e($pull['from']) . ' and ' . $e($pull['to'])
                . (!empty($pull['truncated']) ? ' <strong>(TRUNCATED — narrow the window with &amp;days=)</strong>' : '')
                . '</p><table>' . $rows . '</table>';

            // Name the actual references. A count tells somebody there is a problem; a
            // reference is the thing they can take to the Paystack dashboard.
            foreach (['theirs' => 'Money at Paystack with no record here',
                      'mismatch' => 'On record here, but we disagree with Paystack'] as $k => $heading) {
                $items = array_slice($pull['groups'][$k] ?? [], 0, 40);
                if ($items === []) continue;
                $li = '';
                foreach ($items as $it) {
                    $g = $it['gateway'] ?? [];
                    $why = isset($it['why']) ? ' — ' . implode('; ', (array) $it['why']) : '';
                    // The PAYER and the CHANNEL, not just the amount. Whoever reads this
                    // can only do two things about an orphan — contact the payer or refund
                    // them — and both need the address. The channel is the diagnosis:
                    // `dedicated_nuban` is a virtual-account transfer, `card` from a
                    // payment page, and either way it names the door the money came
                    // through, which is the thing to close.
                    $who = trim((string) ($g['name'] ?? '')) ;
                    $addr = trim((string) ($g['email'] ?? ($it['local']['email'] ?? '')));
                    $chan = trim((string) ($g['channel'] ?? ''));
                    $li .= '<li><code>' . $e($g['reference'] ?? ($it['local']['reference'] ?? '?')) . '</code> · '
                         . $e($ngn($g['amount'] ?? ($it['local']['amount'] ?? 0))) . ' · '
                         . $e($g['paid_at'] ?? ($it['local']['created_at'] ?? ''))
                         . ($addr !== '' ? ' · ' . $e($addr) : '')
                         . ($who !== '' ? ' (' . $e($who) . ')' : '')
                         . ($chan !== '' ? ' · via <code>' . $e($chan) . '</code>' : '')
                         . $e($why) . '</li>';
                }
                $pullHtml .= '<h2>' . $e($heading) . '</h2><ul>' . $li . '</ul>';
            }
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Africa GATES — payments</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px;line-height:1.6}'
            . '.box{max-width:900px;margin:0 auto}h1{color:#fff;font-size:19px;margin:0 0 4px}h2{color:#fff;font-size:15px;margin:26px 0 8px}'
            . 'table{width:100%;border-collapse:collapse;font-size:13.5px}td{padding:6px 8px;border-top:1px solid rgba(255,255,255,.08);vertical-align:top}'
            . 'td:first-child{width:22px}.n{color:#8fa8a4;font-size:12.5px}'
            . '.ok{color:#7FC87C;font-weight:700}.err{color:#ff9a9a;font-weight:700}'
            . '.verdict{margin:14px 0 0;padding:12px 14px;border-radius:10px;font-weight:600}'
            . '.bad{background:rgba(255,154,154,.14);color:#ffbcbc}'
            . 'ul{padding-left:20px}li{margin:5px 0;font-size:13px}a{color:#7FC87C}'
            . 'code{background:#06181a;padding:2px 5px;border-radius:4px;font-size:12.5px}</style>'
            . '</head><body><div class="box"><h1>Payments — ours against Paystack\'s</h1>'
            . '<p class="n">Read-only. Nothing on this page changes anything, including the comparison.</p>'
            . '<h2>Our own books</h2><table>' . implode('', array_map($row, $local)) . '</table>'
            . '<h2>Paystack\'s books</h2>' . $pullHtml
            . '<h2>What to do with each answer</h2><ul>'
            . '<li><strong>Stuck pending, older than a day</strong> — the re-check sweep is not running. '
            . 'Open <code>/__setup/assistant</code>; it says whether scheduled work happens at all. Once it '
            . 'runs, it works through the backlog by itself.</li>'
            . '<li><strong>Paid but no votes credited</strong> — the same sweep credits these. '
            . '<code>/admin/payments</code> can also repair one order at a time.</li>'
            . '<li><strong>At Paystack, no record here</strong> — the payment was taken outside this site\'s '
            . 'checkout. The <code>via</code> label on each row says which door: <code>dedicated_nuban</code> '
            . 'is a transfer to a virtual account, <code>card</code> is usually a Paystack Payment Page or '
            . 'payment link. <strong>Nothing in this platform can adopt one of these.</strong> A paid vote '
            . 'needs to know WHICH NOMINEE it is for, and a charge taken outside the ballot never carried '
            . 'that — so there is no correct order to create, only a guess. Your two real options are to '
            . 'refund it in the Paystack dashboard, or to email the payer (address shown above), ask who they '
            . 'meant to support, and have them vote through the ballot. Then close the door: stop sharing that '
            . 'payment link, because every charge through it arrives here as one of these.</li>'
            . '<li><strong>We disagree with Paystack</strong> — the amount or status differs. Never repair these '
            . 'in bulk; each one is a person and a number.</li>'
            . '</ul>'
            . '</div></body></html>';

        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    /**
     * GET /__setup/assistant?token=… — "is the support assistant actually working?"
     *
     * ── WHY THIS EXISTS ──────────────────────────────────────────────────────
     *
     * "The assistant is not working" has at least six causes with one symptom, and
     * from the outside they are indistinguishable:
     *
     *   · no AI provider key is configured anywhere
     *   · a key is configured but expired, or its free quota is spent
     *   · a key works but the circuit breaker is open after repeated failures
     *   · everything works and the widget is being looked for on the wrong page
     *   · the tools work and the model does not, so answers arrive but read flatly
     *   · the unattended ticket queue is not being swept because cron is not running
     *
     * There is no shell on this host, so none of that can be checked from a log.
     * This reads the live configuration and reports facts.
     *
     * ── AND IT DEMONSTRATES THE ROUTING, RATHER THAN DESCRIBING IT ────────────
     *
     * The last section runs {@see \AfricaGates\Services\SupportPlan} against real
     * example questions and prints which tools each one would call. That is the
     * part an operator cannot work out from the outside, and it is also the fastest
     * way to see that the assistant does useful work with no AI key at all: the
     * repair tools are deterministic code and the plan names them either way.
     *
     * Read-only by default. `&ping=1` makes ONE live model call, because "is the
     * key still valid" cannot be answered without trying it — and it is opt-in
     * because a link can be prefetched, retried and bookmarked, and each of those
     * would otherwise spend quota.
     */
    $app->get('/__setup/assistant', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $q = $req->getQueryParams();

        $ai     = \AfricaGates\Services\AiService::boot();
        $status = $ai->status();
        $agent  = new \AfricaGates\Services\SupportAgentService($ai);
        $hasAi  = $agent->available();

        // ── the model half ──────────────────────────────────────────────────
        $model = [];
        foreach (['groq', 'gemini', 'anthropic', 'openai'] as $p) {
            $on = (bool) ($status[$p] ?? false);
            // Never the key itself, not even partially — this page is reachable by
            // anybody holding the setup token, and a key is a bearer credential.
            $model[] = [$on, ucfirst($p) . ' key', $on ? 'configured' : 'not configured'];
        }
        $model[] = [$hasAi, 'A model can plan and phrase',
            $hasAi ? 'yes — ' . ($status['active'] ?? '?') . ', model ' . ($status['model'] ?? '?')
                   : 'NO — answers will be composed from the tools\' own words instead (see below)'];

        foreach (['groq', 'gemini', 'anthropic', 'openai'] as $p) {
            if (!($status[$p] ?? false)) continue;
            $open = \AfricaGates\Support\ProviderBreaker::isOpen($p);
            $model[] = [!$open, 'Circuit breaker: ' . $p,
                $open ? 'OPEN — recent calls failed, so this provider is being skipped. It closes by '
                      . 'itself; a permanently open one means the key is wrong or the quota is spent.'
                      : 'closed (healthy)'];
        }

        if (!empty($q['ping']) && $hasAi) {
            $t0 = microtime(true);
            $out = $ai->complete('Reply with the single word OK.', 'ping', 8);
            $ms  = (int) round((microtime(true) - $t0) * 1000);
            $model[] = [$out !== null, 'Live call to the provider',
                $out !== null ? 'answered in ' . $ms . 'ms — the key is valid'
                              : 'NO ANSWER after ' . $ms . 'ms — the key is rejected, out of quota, or blocked '
                              . 'outbound by the host firewall'];
        } elseif (!empty($q['ping'])) {
            $model[] = [false, 'Live call to the provider', 'skipped — no key to test'];
        }

        // ── the half that needs no model ────────────────────────────────────
        $ctx  = new \AfricaGates\Services\SupportContext(null, null);
        $work = [];
        try {
            $tools  = $ctx->tools();
            $work[] = [$tools !== [], 'Tools a visitor can reach', (string) count($tools) . ' available'];
        } catch (\Throwable $ex) {
            $tools  = [];
            $work[] = [false, 'Tools', 'could not be listed: ' . $ex->getMessage()];
        }

        $cap = \Illuminate\Database\Capsule\Manager::class;
        foreach ([
            ['gates_support_tickets', 'Tickets table'],
            ['gates_support_messages', 'Ticket replies table'],
        ] as [$table, $label]) {
            try { $has = $cap::schema()->hasTable($table); } catch (\Throwable) { $has = false; }
            $work[] = [$has, $label, $has ? 'present' : 'MISSING — run /__setup/migrate'];
        }

        // The reference columns the assistant now looks payments up by.
        foreach (['gateway_txn_id', 'gateway_ref'] as $col) {
            try { $has = $cap::schema()->hasColumn('gates_donations', $col); } catch (\Throwable) { $has = false; }
            $work[] = [$has, 'Column gates_donations.' . $col,
                $has ? 'present — Paystack receipt numbers are searchable'
                     : 'MISSING — run /__setup/migrate, or supporters quoting a Paystack number cannot be found'];
        }

        $resolver = new \AfricaGates\Services\SupportAutoResolver(
            $agent, new \AfricaGates\Services\SupportTicketService()
        );
        $work[] = [$resolver->available(), 'Unattended ticket queue',
            $resolver->available()
                ? 'enabled — it repairs payment tickets by itself, with or without a model'
                : 'unavailable'];

        try {
            $open = (int) $cap::table('gates_support_tickets')->where('status', 'open')->count();
            $answered = (int) $cap::table('gates_support_messages')
                ->where('author_type', 'agent')->count();
            $work[] = [true, 'Open tickets right now', (string) $open
                . ' open, ' . $answered . ' replies posted by the assistant so far'];
        } catch (\Throwable) {}

        // ── IS ANY OF IT ACTUALLY RUNNING? ──────────────────────────────────
        //
        // The single most consequential question on this page, and it used to be
        // answered with an instruction ("confirm the cron job is running") rather
        // than a fact — while CronHealth, which exists precisely because a stalled
        // schedule has no symptom, could read the answer in one indexed row.
        //
        // Everything automatic lives in the maintenance run: reconciliation
        // confirming payments whose callback was dropped, the refund sweep, and the
        // assistant working the ticket queue. If it stopped, nothing about the site
        // looks wrong — supporters owed money are simply not paid.
        //
        // Kept in its OWN list rather than appended to $work, because the two answer
        // different questions and the verdict is computed from $work. Folding a
        // missing cron job in there made the headline read "Something the assistant
        // needs is missing", which sends an operator to check database columns when
        // the columns are fine and the scheduler is the thing to fix.
        $sched = [];
        $last  = \AfricaGates\Support\CronHealth::lastRunAt();
        $hours = \AfricaGates\Support\CronHealth::hoursSinceLastRun();
        $stale = \AfricaGates\Support\CronHealth::isStale();
        $auto  = \AfricaGates\Support\Maintenance::autoEnabled();

        if ($last === null) {
            $sched[] = [false, 'Scheduled work',
                'HAS NEVER RUN. Nothing automatic is happening: payments whose callback was '
                . 'dropped are not being confirmed, refunds are not being sent, and tickets are '
                . 'not being worked. Add a cPanel cron job for `php bin/console maintenance:run`, '
                . 'or leave it — the site will start running it from ordinary web traffic by '
                . 'itself once it is sure nothing else is.'];
        } else {
            $ago = $hours === null ? '?'
                 : ($hours < 1 ? (string) (int) round($hours * 60) . ' minutes ago'
                              : number_format($hours, 1) . ' hours ago');
            $sched[] = [!$stale, 'Scheduled work',
                'last completed ' . $ago . ' (' . $last->toDateTimeString() . ')'
                . ($stale
                    ? ' — OVERDUE. More than ' . \AfricaGates\Support\CronHealth::STALE_HOURS
                      . ' hours means work has provably been missed, not merely delayed.'
                    : ' — healthy.')];
        }
        $adopting = \AfricaGates\Support\Maintenance::shouldAdopt();
        $sched[] = [true, 'Runs from web traffic',
            $auto      ? 'on — maintenance runs after a page response is flushed, so no visitor '
                       . 'waits for it. Set webcron_auto=off in Admin → Settings to stop it.'
          : ($adopting ? 'about to switch itself on — nothing else is running the schedule, so the '
                       . 'next page view on this site will take it over. Nothing to do.'
                       : 'off — a real cron job is expected to do this. It switches itself on if '
                       . 'the schedule is ever found to have stopped.')];

        // ── show the routing, do not describe it ────────────────────────────
        $demo = [];
        foreach ([
            'I paid but my votes have not appeared, ref AFG-PVOTE-957ef35ed73d',
            'my debit alert says 4738291042 and nothing came',
            'I voted for my sister and it is not showing',
            'my payment failed and the card was declined',
            'my verification code never arrived at ada@gmial.com',
            'why can I not pay when voting is still open?',
            'how much is one vote?',
        ] as $sample) {
            try {
                $names = array_column(\AfricaGates\Services\SupportPlan::steps($sample, $ctx), 'tool');
            } catch (\Throwable $ex) {
                $names = ['(failed: ' . $ex->getMessage() . ')'];
            }
            $demo[] = [$names !== [], $sample, $names ? implode(' → ', $names) : 'nothing — would answer from the Help Centre'];
        }

        $row = static function (array $r) use ($e): string {
            [$ok, $label, $note] = $r;
            return '<tr><td>' . ($ok ? '<span class="ok">✓</span>' : '<span class="err">✗</span>')
                 . '</td><td>' . $e($label) . '</td><td class="n">' . $e($note) . '</td></tr>';
        };

        $blocked   = in_array(false, array_column($work, 0), true);
        $schedBad  = in_array(false, array_column($sched, 0), true);
        // Said as its own sentence rather than mixed into the assistant's verdict:
        // an unrun scheduler does not stop the assistant answering, it stops the
        // platform paying people, and the two need different reactions.
        $schedNote = $schedBad
            ? ' <br><br>Separately, and more urgently: the scheduled work below is not running, '
            . 'which is what confirms dropped payments and sends refunds.'
            : '';

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Africa GATES — support assistant</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px;line-height:1.6}'
            . '.box{max-width:900px;margin:0 auto}h1{color:#fff;font-size:19px;margin:0 0 4px}h2{color:#fff;font-size:15px;margin:26px 0 8px}'
            . 'table{width:100%;border-collapse:collapse;font-size:13.5px}td{padding:6px 8px;border-top:1px solid rgba(255,255,255,.08);vertical-align:top}'
            . 'td:first-child{width:22px}.n{color:#8fa8a4;font-size:12.5px}'
            . '.ok{color:#7FC87C;font-weight:700}.err{color:#ff9a9a;font-weight:700}'
            . '.verdict{margin:14px 0 0;padding:12px 14px;border-radius:10px;font-weight:600}'
            . '.good{background:rgba(127,200,124,.14);color:#9ee89b}.warn{background:rgba(255,206,120,.14);color:#ffdda1}'
            . '.bad{background:rgba(255,154,154,.14);color:#ffbcbc}'
            . 'a{color:#7FC87C}code{background:#06181a;padding:2px 5px;border-radius:4px;font-size:12.5px}</style>'
            . '</head><body><div class="box"><h1>Support assistant</h1>'
            . '<p class="n">Read-only. Add <code>&amp;ping=1</code> to make one live call to the AI provider.</p>'
            . '<div class="verdict ' . ($blocked ? 'bad' : ($hasAi ? 'good' : 'warn')) . '">'
            . ($blocked
                ? 'Something the assistant needs is missing — every row marked ✗ under “The work” says which fix applies.'
                : ($hasAi
                    ? 'Fully operational: a model plans and phrases, and the tools do the work.'
                    : 'Operational without an AI key. It reads payments, repairs them, resends receipts and opens '
                    . 'tickets — all of that is ordinary code. What is missing is only the conversational phrasing, '
                    . 'so answers are assembled from the tools\' own sentences. Paste a Groq or Gemini key in '
                    . 'Admin → Settings → AI to add it; both have a free tier.'))
            . $schedNote
            . '</div>'
            . '<h2>The model (planning and phrasing)</h2><table>' . implode('', array_map($row, $model)) . '</table>'
            . '<h2>The work (looking things up and fixing them)</h2><table>' . implode('', array_map($row, $work)) . '</table>'
            . '<h2>Is any of it actually running?</h2>'
            . '<p class="n">Everything automatic — confirming payments whose gateway callback was '
            . 'dropped, sending refunds, working the ticket queue — happens in the maintenance run, '
            . 'never on a page view. If it stops, nothing about the site looks wrong.</p>'
            . '<table>' . implode('', array_map($row, $sched)) . '</table>'
            . '<h2>What it would do with real questions, right now</h2>'
            . '<p class="n">Chosen by rules, with no model involved — so this is exactly what happens when the '
            . 'provider is down as well.</p><table>' . implode('', array_map($row, $demo)) . '</table>'
            . '</div></body></html>';

        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    /**
     * GET /__setup/assets — build the CSS bundle without a shell.
     *
     * Same reason /__setup/migrate exists: this deploys to shared cPanel where there is
     * often no SSH, and a build step that cannot be run on the host will not be run. The
     * cost of skipping it is fifteen render-blocking stylesheets instead of one (~2.4s of
     * blocking requests on a mid-range Android), so it needs to be reachable from a
     * browser. Token-gated and 404 without the token, exactly like the migrate route.
     *
     * Writes only into public/assets/dist/. Safe to re-run: the bundle is content-hashed,
     * so an unchanged rebuild produces the same filename and every cached copy stays
     * valid.
     */
    /**
     * GET /__setup/legal — install the terms and privacy policy without a shell.
     *
     * Same reason /__setup/migrate and /__setup/assets exist: this deploys to shared
     * cPanel where there is often no SSH, and `php bin/console legal:seed` is not a
     * thing an operator can run there. A step that cannot be run on the host will not
     * be run, so it has to be reachable from a browser.
     *
     * ── WHY IT SKIPS BY DEFAULT, AND WHY THAT MATTERS MORE HERE ─────────────
     *
     * A document that already exists is kept unless `&force=1`. On the CLI that is
     * good manners; on a URL it is a safety requirement — a link can be opened by
     * accident, bookmarked, retried on a flaky connection, or prefetched by a
     * browser, and any of those silently reverting a policy an administrator had
     * revised would undo legal review with nothing to show what happened.
     *
     * Token-gated and 404 without the token, exactly like the other setup routes.
     */
    $app->get('/__setup/legal', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);

        $q     = $req->getQueryParams();
        $force = ($q['force'] ?? '') === '1';
        $only  = strtolower(trim((string) ($q['only'] ?? ''))) ?: null;

        $r  = \AfricaGates\Services\LegalSeeder::install($force, $only);
        $e  = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $ok = $r['failed'] === [];

        $lines = [];
        foreach ($r['written'] as $slug) {
            $body = \AfricaGates\Services\LegalSeeder::documents()[$slug]['body'];
            $lines[] = '+ ' . $slug . ' installed — ' . number_format(strlen($body))
                     . ' bytes, ' . substr_count($body, '<h2') . ' sections';
        }
        foreach ($r['kept'] as $slug) {
            $lines[] = '= ' . $slug . ' already exists — KEPT (add &force=1 to replace it)';
        }
        foreach ($r['failed'] as $slug => $msg) {
            $lines[] = '! ' . $slug . ' FAILED — ' . $msg;
        }
        if ($lines === []) $lines[] = 'Nothing matched — check the &only= value.';

        $tok = (string) ($q['token'] ?? '');
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Africa GATES — legal documents</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px}'
            . '.box{max-width:780px;margin:0 auto}h1{color:#fff;font-size:18px;margin:0 0 6px}'
            . 'pre{background:#06181a;color:#9fe6a0;padding:16px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.6}'
            . 'a{color:#7FC87C}.ok{color:#7FC87C;font-weight:600}.err{color:#ff9a9a;font-weight:600}'
            . '.warn{background:#3a2f12;color:#f0d9a0;padding:12px 14px;border-radius:10px;font-size:13px;line-height:1.6}'
            . '</style></head><body><div class="box">'
            . '<h1>Africa GATES — legal documents</h1>'
            . '<p class="' . ($ok ? 'ok' : 'err') . '">' . ($ok ? 'DONE' : 'FAILED') . '</p>'
            . '<pre>' . $e(implode("\n", $lines)) . '</pre>';

        if ($r['kept'] !== [] && !$force) {
            $html .= '<p>Those documents were left alone because something is already there. '
                  . 'To replace them: <a href="/__setup/legal?token=' . $e(rawurlencode($tok))
                  . '&amp;force=1">run again with force</a>.</p>';
        }

        $html .= '<p>Now edit them at <a href="/admin/legal">/admin/legal</a>, and read them at '
              . '<a href="/terms">/terms</a> and <a href="/privacy">/privacy</a>. This endpoint will '
              . 'not touch them again unless you pass <code>force=1</code>.</p>'
              . '<div class="warn"><strong>Not legal advice.</strong> This wording is an accurate, '
              . 'plain-language description of what the platform does, written from the code. It has '
              . 'not been reviewed by a lawyer — the data-protection specifics, consumer-protection '
              . 'wording and liability clause in particular want counsel before you rely on them.</div>'
              . '<p style="color:#8aa;font-size:12.5px">Delete SETUP_TOKEN from .env when you have '
              . 'finished with the setup endpoints.</p>'
              . '</div></body></html>';

        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8');
    });

    $app->get('/__setup/assets', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $r = \AfricaGates\Support\AssetBundle::build();
        $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $lines = $r['ok']
            ? array_merge([
                'Bundle: ' . $r['file'],
                'Sources: ' . $r['sources'],
                'Before:  ' . number_format($r['raw'] / 1024, 1) . ' KiB across ' . $r['sources'] . ' requests',
                'After:   ' . number_format($r['min'] / 1024, 1) . ' KiB in 1 request (' . $r['saved_pct'] . '% smaller)',
              ], array_map(fn($m) => 'WARN missing source: ' . $m, $r['missing']))
            : ['FAILED: ' . $r['error']];
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Africa GATES — asset build</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;color:#bcd;margin:0;padding:30px 16px}'
            . '.box{max-width:780px;margin:0 auto}h1{color:#fff;font-size:18px;margin:0 0 6px}'
            . 'pre{background:#06181a;color:#9fe6a0;padding:16px;border-radius:10px;overflow:auto;font-size:12.5px;line-height:1.6}'
            . '.ok{color:#7FC87C;font-weight:600}.err{color:#ff9a9a;font-weight:600}</style></head><body><div class="box">'
            . '<h1>Africa GATES — asset build</h1>'
            . '<p class="' . ($r['ok'] ? 'ok' : 'err') . '">' . ($r['ok'] ? 'DONE — the site now serves one bundled stylesheet.' : 'FAILED') . '</p>'
            . '<pre>' . $e(implode("\n", $lines)) . '</pre>'
            . '<p>Re-run this after any CSS change. Until you do, the site serves the individual '
            . 'stylesheets — correct, just slower — so forgetting it can never break styling.</p>'
            . '</div></body></html>';
        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus($r['ok'] ? 200 : 500);
    });
    /**
     * GET /__setup/checkout?token=… — why a paid vote is failing, from a browser.
     *
     * WHAT THIS REPLACES. Diagnosing a failed checkout has needed a shell: `app:doctor`
     * for the live-vs-code CSP comparison, and `tail var/logs/app.log` for the gateway's
     * own refusal message. This account has no SSH, so neither was ever available, and
     * the only signal was a supporter saying "it does not work" — which is how a broken
     * checkout survived several fixes.
     *
     * It reports the four things that decide whether a payment starts, in the order they
     * fail:
     *
     *   1. THE CSP THIS RESPONSE CARRIES, compared to Csp::policy() and
     *      Csp::staticPolicy(). A third value means something downstream is replacing it
     *      — on this account, the host's account-wide injected policy — and that single
     *      fact explains blocked CDN scripts and refused paid votes together.
     *   2. THE BUILD, so "is the server even running this code" is answered on the same
     *      page rather than inferred.
     *   3. THE GATEWAY: keys present, and behind &ping=1 one real transaction/initialize
     *      reporting the provider's OWN message. A bad key or unsupported currency says
     *      so here instead of becoming a generic chip on the ballot.
     *   4. THE LOG: whether var/logs is writable (an unwritable log dir turned this very
     *      checkout into a 500) and the recent payment lines.
     *
     * SAFETY. Same SETUP_TOKEN guard as the rest of this namespace, 404 without it,
     * no-store, noindex. No secret is ever echoed — keys are reported only as
     * present/absent. The gateway ping is opt-in because it creates a real (unpaid,
     * unused) transaction reference at the provider.
     */
    $app->get('/__setup/checkout', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $e = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $q = $req->getQueryParams();

        // ── 1. The policy a BROWSER receives ─────────────────────────────────
        // Not headers_list(): the middleware sets the CSP after this route returns, and
        // Apache's `Header always set` is applied later still, so PHP's own view of its
        // headers is both empty here and unable to see what replaced them. The only
        // honest answer comes from fetching a real response over HTTP, which is what
        // app:doctor does — reused here because the shell is unavailable on this host.
        $expected = \AfricaGates\Support\Csp::policy();
        $fallback = \AfricaGates\Support\Csp::staticPolicy();
        $norm     = static fn (string $p): string => (string) preg_replace("~'nonce-[^']*'~", "'nonce-X'", $p);

        $self = rtrim((string) $req->getUri()->withPath('')->withQuery('')->withFragment(''), '/');
        $ctx  = stream_context_create(['http' => [
            'method' => 'HEAD', 'timeout' => 8, 'ignore_errors' => true,
            'follow_location' => 0, 'header' => "User-Agent: africa-gates-preflight\r\n",
        ]]);
        $hdrs  = @get_headers($self . '/ping', true, $ctx);
        $sent  = '';
        $count = 0;
        if (is_array($hdrs)) {
            foreach ($hdrs as $name => $value) {
                if (strcasecmp((string) $name, 'Content-Security-Policy') !== 0) continue;
                // An ARRAY means TWO CSP headers. Browsers enforce them as the
                // INTERSECTION, so each can look fine alone while the pair blocks
                // everything the narrower one omits — the injected-policy signature.
                $count = is_array($value) ? count($value) : 1;
                $sent  = is_array($value) ? implode("\n\n——— and a SECOND policy ———\n\n", $value) : (string) $value;
            }
        }

        if (!is_array($hdrs)) {
            $verdict = ['unknown', 'Could not fetch ' . $self . '/ping from the server itself — some hosts block loopback HTTP. Read the Content-Security-Policy from your browser\'s Network tab instead and compare it to the value below.'];
            $sent = '(unreachable) — for comparison, PHP intends to send:' . "\n\n" . $expected;
        } elseif ($count > 1) {
            $verdict = ['bad', 'TWO Content-Security-Policy headers are on the response. Browsers enforce them as the INTERSECTION, so the narrower one wins every directive — this is the host-injected policy sitting alongside ours. The `Header always unset` line in public/.htaccess is not taking effect.'];
        } elseif ($sent === '') {
            $verdict = ['bad', 'The live response carries NO Content-Security-Policy at all.'];
        } elseif ($norm($sent) === $norm($expected)) {
            $verdict = ['ok', 'The nonce policy from Csp::policy(). Correct — and it means the host is NOT injecting, so the two Header lines in public/.htaccess can be removed.'];
        } elseif ($sent === $fallback) {
            $verdict = ['ok', 'Csp::staticPolicy() from public/.htaccess — the injected policy has been displaced. Correct. Paid votes and CDN scripts are permitted.'];
        } else {
            $verdict = ['bad', 'This matches NEITHER Csp::policy() NOR Csp::staticPolicy(), so something downstream is replacing it — on this account that is the host-injected policy. Confirm the two Header lines in public/.htaccess are live; if they are, the host is overriding .htaccess and only they can turn it off.'];
        }

        // ── 3. The gateways ──────────────────────────────────────────────────
        $svc  = new \AfricaGates\Services\PaymentService();
        $rows = [];
        foreach (['paystack', 'flutterwave'] as $p) {
            $rows[$p] = ['enabled' => $svc->isEnabled($p), 'ping' => null];
        }
        if (!empty($q['ping'])) {
            $base = (string) $req->getUri()->withPath('')->withQuery('')->withFragment('');
            foreach ($rows as $p => $d) {
                if (!$d['enabled']) continue;
                try {
                    $r = $svc->initialize($p, 100, 'preflight@africagates.invalid',
                        'AFG-PREFLIGHT-' . bin2hex(random_bytes(4)),
                        rtrim($base, '/') . '/vote/paid/callback', ['purpose' => 'preflight']);
                    $rows[$p]['ping'] = !empty($r['ok'])
                        ? 'OK — the gateway returned a checkout URL.'
                        : 'REFUSED — ' . ((string) ($r['message'] ?? 'no message returned'));
                } catch (\Throwable $ex) {
                    $rows[$p]['ping'] = 'ERROR — ' . $ex->getMessage();
                }
            }
        }

        // ── 4. The log ───────────────────────────────────────────────────────
        $logDir   = dirname(__DIR__) . '/var/logs';
        $logFile  = $logDir . '/app.log';
        $writable = is_dir($logDir) && is_writable($logDir);
        $tail     = [];
        if (is_readable($logFile)) {
            $all = (array) @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach (array_slice($all, -400) as $line) {
                foreach (['paid-vote', 'payment', 'gateway', 'donation'] as $needle) {
                    if (stripos((string) $line, $needle) !== false) { $tail[] = (string) $line; break; }
                }
            }
            $tail = array_slice($tail, -25);
        }

        $colour = static fn (string $k): string => ['ok' => '#7FC87C', 'bad' => '#E5736B', 'unknown' => '#D8B45C'][$k] ?? '#999999';
        $pre    = 'white-space:pre-wrap;word-break:break-all;background:#152420;padding:.75rem;border-radius:.4rem;font-size:.78rem';

        $h = '<!doctype html><meta charset="utf-8"><title>Checkout preflight</title>'
           . '<meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<meta name="robots" content="noindex,nofollow">'
           . '<body style="margin:0;background:#0F1A17;color:#E8F2EC;font:15px/1.6 system-ui,-apple-system,sans-serif">'
           . '<div style="max-width:56rem;margin:0 auto;padding:2rem 1.25rem">'
           . '<h1 style="font-size:1.4rem;margin:0 0 1.5rem">Checkout preflight</h1>'
           . '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">1 &middot; Content-Security-Policy</h2>'
           . '<p style="margin:.2rem 0;font-weight:600;color:' . $colour($verdict[0]) . '">'
           . $e(strtoupper($verdict[0])) . ' &mdash; ' . $e($verdict[1]) . '</p>'
           . '<pre style="' . $pre . '">' . $e($sent !== '' ? $sent : '(none set by PHP at this point)') . '</pre>'
           . '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">2 &middot; Deployed build</h2>'
           . '<pre style="' . $pre . '">' . $e((string) json_encode(\AfricaGates\Support\Build::fingerprint(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre>'
           . '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">3 &middot; Payment gateways</h2><ul style="margin:.3rem 0;padding-left:1.1rem">';
        foreach ($rows as $p => $d) {
            $h .= '<li><b>' . $e($p) . '</b>: keys '
               . ($d['enabled']
                    ? '<span style="color:#7FC87C">configured</span>'
                    : '<span style="color:#E5736B">MISSING &mdash; this provider cannot start a checkout</span>')
               . ($d['ping'] !== null ? ' &middot; live: ' . $e($d['ping']) : '') . '</li>';
        }
        $h .= '</ul><p style="font-size:.85rem;color:#A9C7BD">Add <code>&amp;ping=1</code> to run one real '
           . '<code>transaction/initialize</code> and see the gateway&rsquo;s own message.</p>'
           . '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">4 &middot; Log</h2><p style="margin:.2rem 0">var/logs writable: '
           . ($writable ? '<span style="color:#7FC87C">yes</span>'
                        : '<span style="color:#E5736B">NO &mdash; an unwritable log directory turns this checkout into a 500</span>')
           . '</p><pre style="' . $pre . '">'
           . $e($tail ? implode("\n", $tail) : '(no payment lines in the last 400 log lines)')
           . '</pre>';

        // ── 5. Can the response be detached before maintenance runs? ─────────
        // The cause of ERR_HTTP2_PROTOCOL_ERROR on this host. The web-cron shutdown
        // handler only detaches if this SAPI provides one of these functions; without
        // one it used to run the full maintenance pass — including a gateway verify per
        // stale pending order, at 15 seconds each — on the visitor's own connection,
        // until the server killed the worker mid-response.
        $ls = function_exists('litespeed_finish_request');
        $fp = function_exists('fastcgi_finish_request');
        $h .= '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">5 &middot; Background work</h2>'
           . '<p style="margin:.2rem 0">SAPI <code>' . $e(PHP_SAPI) . '</code> &middot; '
           . 'litespeed_finish_request: ' . ($ls ? '<span style="color:#7FC87C">available</span>' : 'absent')
           . ' &middot; fastcgi_finish_request: ' . ($fp ? '<span style="color:#7FC87C">available</span>' : 'absent') . '</p>'
           . '<p style="margin:.2rem 0;font-weight:600;color:' . $colour($ls || $fp ? 'ok' : 'unknown') . '">'
           . ($ls || $fp
                ? 'OK &mdash; maintenance is detached from the response, so it can never hold a visitor\'s connection open.'
                : 'NOTE &mdash; this SAPI cannot detach, so the opportunistic maintenance tick is skipped entirely (by design). Schedule real cron or the token-gated /__cron/run so maintenance still happens.')
           . '</p>';

        // ── 6. Turnstile ─────────────────────────────────────────────────────
        // "The OTP does not work" is unfalsifiable from outside: a rejected challenge
        // and a missing key produce the same 403, and the half-configured pair (secret
        // set, site key blank) makes every vote on the site fail while looking, in the
        // log, exactly like the protection doing its job. Reported as PRESENCE only —
        // neither key is ever echoed.
        $tsSite   = trim((string) \AfricaGates\Support\Env::get('TURNSTILE_SITE_KEY', ''));
        $tsSecret = trim((string) \AfricaGates\Support\Env::get('TURNSTILE_SECRET', ''));
        if ($tsSite !== '' && $tsSecret !== '') {
            $tsVerdict = ['ok', 'Both keys set — the widget renders and the server verifies it.'];
        } elseif ($tsSite === '' && $tsSecret === '') {
            $tsVerdict = ['ok', 'Neither key set — bot checks are off, and the OTP path is unaffected by them.'];
        } elseif ($tsSecret !== '') {
            $tsVerdict = ['bad', 'TURNSTILE_SECRET is set but TURNSTILE_SITE_KEY is EMPTY. No widget can render, so '
                . 'no browser can produce a token and every OTP request would 403. Enforcement is being SKIPPED so '
                . 'voting still works, and logged as an error on each request — but set both keys, or clear both.'];
        } else {
            $tsVerdict = ['unknown', 'TURNSTILE_SITE_KEY is set but TURNSTILE_SECRET is EMPTY. The widget is shown '
                . 'and nothing checks it — decorative, not protection.'];
        }
        $tsLog = [];
        if (is_readable($logFile)) {
            $all = (array) @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach (array_slice($all, -400) as $line) {
                if (stripos((string) $line, 'turnstile') !== false) $tsLog[] = (string) $line;
            }
            $tsLog = array_slice($tsLog, -15);
        }
        $h .= '<h2 style="font-size:1rem;margin:1.5rem 0 .5rem">6 &middot; Turnstile (OTP bot check)</h2>'
           . '<p style="margin:.2rem 0">TURNSTILE_SITE_KEY: '
           . ($tsSite !== '' ? '<span style="color:#7FC87C">set</span>' : '<span style="color:#E5736B">empty</span>')
           . ' &middot; TURNSTILE_SECRET: '
           . ($tsSecret !== '' ? '<span style="color:#7FC87C">set</span>' : '<span style="color:#E5736B">empty</span>')
           . '</p><p style="margin:.2rem 0;font-weight:600;color:' . $colour($tsVerdict[0]) . '">'
           . $e(strtoupper($tsVerdict[0])) . ' &mdash; ' . $e($tsVerdict[1]) . '</p>'
           . '<pre style="' . $pre . '">'
           . $e($tsLog ? implode("\n", $tsLog) : '(no turnstile lines in the last 400 log lines)')
           . '</pre>';

        $h .= '</div></body>';

        $res->getBody()->write($h);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });
    $app->get('/__setup/status', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $res->getBody()->write(json_encode(\AfricaGates\Services\MigrationRunner::status(), JSON_PRETTY_PRINT));
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    /**
     * GET /__setup/errors?token=… — "what actually went wrong?"
     *
     * ══════════════════════════════════════════════════════════════════════════
     * WHY THIS ENDPOINT HAD TO EXIST
     * ══════════════════════════════════════════════════════════════════════════
     *
     * {@see \AfricaGates\Handlers\ErrorHandler} has always written every 5xx in full —
     * class, message, file, line, stack — to `var/logs/error-detail.log`. It is written
     * precisely because detail DISPLAY is hardened off on public hosts, so the page a
     * visitor sees says "an internal error occurred" and nothing else.
     *
     * And then nothing could read it. `var/` is outside the document root by design, this
     * platform deploys to shared cPanel hosting where a shell is often nobody, and so the
     * one file written specifically to make a production crash diagnosable was reachable
     * only by whoever could open a file manager and knew it was there.
     *
     * The cost of that gap is measured in the report that produced this endpoint: a total
     * checkout outage where the only way to learn the cause was for somebody to go and find
     * a log file by hand. Every other `/__setup/*` page exists for exactly this reason —
     * this is the one that was missing.
     *
     * ══════════════════════════════════════════════════════════════════════════
     * WHAT IT SHOWS, AND WHAT IT REFUSES TO
     * ══════════════════════════════════════════════════════════════════════════
     *
     * The last N entries, NEWEST FIRST — the opposite of `tail`, because the question is
     * always "what just happened" and an operator should not have to scroll to the bottom of
     * a growing file to answer it.
     *
     * Token-gated behind the same SETUP_TOKEN as its siblings, 404 without it so the
     * endpoint is invisible, `no-store` and `noindex`. Stack traces name internal paths and
     * are not for the public — but they are exactly what a person fixing this needs, so they
     * are shown in full to whoever holds the token rather than trimmed into uselessness.
     */
    $app->get('/__setup/errors', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);

        $e    = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $file = \AfricaGates\Support\PublicFault::logFile();
        $want = max(1, min(50, (int) ($req->getQueryParams()['n'] ?? 10)));

        $h = '<!doctype html><meta charset="utf-8"><title>Recent errors — Africa GATES</title>'
           . '<meta name="viewport" content="width=device-width,initial-scale=1">'
           . '<style>body{font:14px/1.6 -apple-system,Segoe UI,Roboto,sans-serif;margin:0;'
           . 'padding:28px 20px;background:#0f1a1c;color:#dfe9e7}h1{font-size:19px;margin:0 0 4px}'
           . '.sub{color:#8fa5a6;font-size:13px;margin:0 0 20px}'
           . 'pre{background:#132327;border:1px solid #24393c;border-left:3px solid #b4553f;'
           . 'border-radius:5px;padding:12px 14px;overflow-x:auto;font-size:12px;line-height:1.55;'
           . 'white-space:pre-wrap;word-break:break-word;margin:0 0 12px}'
           . '.ok{border-left-color:#3f7f46;color:#a8ccae}.n{color:#8fa5a6;font-size:12.5px}'
           . 'code{background:#132327;padding:1px 5px;border-radius:3px}</style>'
           . '<h1>Recent errors</h1>';

        // ── IS THIS LOG EVEN CAPABLE OF BEING CURRENT? ───────────────────────
        //
        // Two ways this page can mislead, both of which have now happened:
        //
        //   THE DIRECTORY IS NOT WRITABLE.  The handler's write is `@file_put_contents`, so a
        //                                   permissions problem is silent by construction and
        //                                   the page reads "no errors" forever.
        //   THE LOG PREDATES THE CODE.      A log last written before the newest file in
        //                                   `src/` cannot contain anything about what is
        //                                   running now — so entries from an older release
        //                                   get read as a diagnosis of the current one.
        //
        // The second is the more dangerous, because the page looks like it is working.
        $dir      = dirname($file);
        $writable = is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir));
        $logAt    = is_file($file) ? (int) @filemtime($file) : 0;
        $codeAt   = 0;
        foreach (['src/Controllers', 'src/Services'] as $d) {
            $p = dirname(__DIR__) . '/' . $d;
            if (!is_dir($p)) continue;
            foreach ((array) glob($p . '/*.php') as $f) {
                $codeAt = max($codeAt, (int) @filemtime((string) $f));
            }
        }

        if (!$writable) {
            $h .= '<pre>THIS PAGE CANNOT BE TRUSTED — <code>' . $e($dir) . '</code> is NOT WRITABLE.'
                . "\n\n" . 'The error handler writes with a silenced `@file_put_contents`, so a '
                . 'permissions problem produces no error of its own and this page will read "nothing '
                . 'recorded" no matter how many times the site 500s.'
                . "\n\n" . 'Fix the directory permissions (0775, owned by the web user), then reproduce '
                . 'the fault again.</pre>';
        } elseif ($logAt > 0 && $codeAt > $logAt) {
            $h .= '<pre>EVERYTHING BELOW PREDATES THE CODE THAT IS RUNNING.'
                . "\n\n" . 'Last error written: ' . $e(date('c', $logAt))
                . "\n" . 'Newest source file: ' . $e(date('c', $codeAt))
                . "\n\n" . 'So these entries were produced by an EARLIER release and say nothing about '
                . 'the current one. Reproduce the fault now and reload this page — if nothing new '
                . 'appears, the request is not reaching PHP\'s error handler at all and the cause will '
                . 'be in your host\'s own PHP error log.</pre>';
        }

        if (!is_file($file)) {
            $h .= '<pre class="ok">Nothing here — <code>var/logs/error-detail.log</code> does not exist yet.'
                . "\n\n" . 'That means no 500 has been recorded SINCE THIS CODE WAS DEPLOYED. If you are '
                . 'seeing a 500 right now, the likeliest explanations are that the server is not running '
                . 'this deployment at all (check <code>/ping</code> — the `rev` field), or that the error '
                . 'happens before PHP reaches the error handler, in which case it will be in your host\'s '
                . 'own PHP error log rather than here.</pre>';
        } else {
            $raw = (string) @file_get_contents($file);
            // Entries are separated by a blank line and each begins with an ISO timestamp in
            // brackets — the format ErrorHandler writes. Split on that rather than on blank
            // lines alone, because a stack trace contains blank lines of its own.
            $parts = preg_split('/\n(?=\[\d{4}-\d{2}-\d{2}T)/', trim($raw)) ?: [];
            $parts = array_values(array_filter(array_map('trim', $parts)));
            // `&ref=EC4Y-Y8Y7` — the reference a person quoted from the error page, which
            // is the question this page is opened with nine times in ten.
            $wantRef = strtoupper(trim((string) ($req->getQueryParams()['ref'] ?? '')));
            if ($wantRef !== '') {
                $parts = array_values(array_filter($parts, static fn ($p) => str_contains($p, '[ref ' . $wantRef . ']')));
                if ($parts === []) {
                    $h .= '<pre>No entry carries reference <code>' . $e($wantRef) . '</code>. Check it was copied '
                        . 'exactly (no O, I, L, U, 0 or 1 are ever used), or that the log has not been cleared since.</pre>';
                }
            }
            $total = count($parts);
            $show  = array_slice(array_reverse($parts), 0, $want);

            $h .= '<p class="sub">' . $total . ' recorded · showing the '
                . count($show) . ' most recent, newest first · '
                . $e(date('c', (int) @filemtime($file))) . ' last written</p>';
            foreach ($show as $entry) {
                $h .= '<pre>' . $e($entry) . '</pre>';
            }
            if ($total === 0) {
                $h .= '<pre class="ok">The file exists but is empty — no 500 has been recorded.</pre>';
            }
        }

        $h .= '<p class="n">Add <code>&amp;n=30</code> for more, or <code>&amp;ref=XXXX-XXXX</code> for the entry a person quoted. This page is token-gated and '
            . 'noindex. Delete <code>var/logs/error-detail.log</code> to clear it.</p>';

        $res->getBody()->write($h);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    // ── Webcron: drive the maintenance hub over HTTP (token-gated) ───────────
    // For hosts without reliable shell cron: set CRON_TOKEN in .env, then point a
    // webcron service (cron-job.org, EasyCron, or a cPanel "curl a URL" job) at
    //   https://your-site/__cron/run?token=THAT          (every ~15 min)
    // It runs the SAME single-source orchestration as cron/maintenance.php
    // (AfricaGates\Support\Maintenance), selecting work by the clock. Optional
    // ?task=cpi|queue|cycles|… runs one job. A single-instance lock means an
    // overlapping hit exits cleanly (200, skipped) rather than double-running.
    // Invisible (404) without the correct token; the token also accepted via the
    // X-Cron-Token header so it needn't sit in access logs.
    $cronGuard = static function ($req): bool {
        // Token from .env (SSH hosts) OR admin Settings (no-SSH hosts set it in
        // the browser). Either matching a >=12-char given token unlocks the run.
        $token = trim((string) Env::get('CRON_TOKEN', ''));
        if ($token === '') {
            try { $token = trim((string)(\Illuminate\Database\Capsule\Manager::table('gates_settings')->where('key_name', 'cron_token')->value('value') ?? '')); }
            catch (\Throwable) { $token = ''; }
        }
        if ($token === '') return false;
        $given = (string)($req->getQueryParams()['token'] ?? ($req->getHeaderLine('X-Cron-Token') ?: ''));
        return strlen($given) >= 12 && hash_equals($token, $given);
    };
    // ── NOT `static`. THAT ONE WORD IS WHY THIS ENDPOINT ALWAYS 500'd ───────────
    //
    // Reported from production: "the cron page 500s even at the time the whole site
    // was 200." It did, on every request, and nothing about the token, the database
    // or the maintenance work had anything to do with it.
    //
    // Slim binds a route callable to the container before invoking it:
    //
    //     Slim\CallableResolver::bindToContainer(): $callable->bindTo($this->container)
    //
    // `Closure::bindTo()` returns NULL for a STATIC closure — a static closure has no
    // `$this` to rebind — and Slim declares that method's return type as `callable`.
    // So a static route handler is a guaranteed
    //
    //     TypeError: bindToContainer(): Return value must be of type callable, null returned
    //
    // before one line of the handler runs. It fails identically whether the site is
    // healthy or not, which is exactly why it looked unrelated to everything else.
    //
    // `$cronGuard` and `$setupGuard` above stay static: they are plain closures this
    // file calls itself, never handed to Slim. Only a callable Slim RESOLVES may not
    // be static. tests/Unit/WebcronTest.php dispatches this route through the real
    // app so the mistake cannot come back in a form a grep would miss.
    $cronRun = function ($req, $res) use ($cronGuard, $app) {
        if (!$cronGuard($req)) return $res->withStatus(404);
        $root = dirname(__DIR__);
        // Single-instance: don't overlap the CLI cron or another webcron hit.
        if (!\AfricaGates\Support\CronGuard::acquire('maintenance', $root . '/var/data')) {
            $res->getBody()->write(json_encode(['ok' => true, 'skipped' => 'another run in progress']));
            return $res->withHeader('Content-Type', 'application/json')->withHeader('Cache-Control', 'no-store')->withStatus(200);
        }
        $task = (string)($req->getQueryParams()['task'] ?? 'auto');
        try {
            $container = $app->getContainer();   // full services; Maintenance degrades gracefully if null
            $result = (new \AfricaGates\Support\Maintenance($container, false))->run($task);

            // ── WHY A PARTIAL RUN IS STILL A 200 ─────────────────────────────────
            //
            // Reported from production: "the cron page 500s even at the time the whole
            // site was 200." One unguarded task threw, `run()` aborted, and this handler
            // answered 500 with the word "failed" and nothing else. Two consequences,
            // both bad: an operator with no SSH had no way to learn the reason, and a
            // webcron service seeing a persistent 500 backs off or disables the job —
            // so the tasks that WERE working stopped running too.
            //
            // Tasks are now isolated (see Maintenance::task()), so the run always
            // completes and the status describes what happened rather than whether
            // anything went wrong: 200 with `ok:false` and a per-task `failures` map.
            // The scheduler keeps firing, the healthy work keeps happening, and opening
            // the URL in a browser says exactly which task is broken and why.
            $ok = ($result['failures'] ?? []) === [];
            $res->getBody()->write(json_encode(['ok' => $ok] + $result, JSON_UNESCAPED_SLASHES));
            $code = 200;
        } catch (\Throwable $e) {
            // Only reached when the ORCHESTRATOR itself could not run — no database, no
            // container. The message is returned because this endpoint is gated by a
            // >=12-character shared secret compared with hash_equals: whoever is reading
            // this response is the operator, and withholding it from them bought nothing
            // and cost days.
            error_log('[webcron] ' . $e->getMessage());
            $res->getBody()->write(json_encode([
                'ok'    => false,
                'error' => 'maintenance could not start',
                'why'   => $e->getMessage(),
                'at'    => basename($e->getFile()) . ':' . $e->getLine(),
            ], JSON_UNESCAPED_SLASHES));
            $code = 500;
        }
        return $res->withHeader('Content-Type', 'application/json')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow')
                   ->withStatus($code);
    };
    $app->get('/__cron/run',  $cronRun);
    $app->post('/__cron/run', $cronRun);
    // No-SSH admin bootstrap: create the FIRST superadmin, or reset the password +
    // clear the lockout for an existing admin. Token-gated (same SETUP_TOKEN). The
    // password is sent by POST (never in the URL). Returns 404 without the token.
    $app->map(['GET', 'POST'], '/__setup/admin', function ($req, $res) use ($setupGuard) {
        if (!$setupGuard($req)) return $res->withStatus(404);
        $tok = (string) ($req->getQueryParams()['token'] ?? '');
        $e   = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $msg = ''; $ok = false;
        if ($req->getMethod() === 'POST') {
            $b     = (array) $req->getParsedBody();
            $email = strtolower(trim((string) ($b['email'] ?? '')));
            $name  = trim((string) ($b['name'] ?? ''));
            $pass  = (string) ($b['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL))      $msg = 'Enter a valid email address.';
            elseif ($name === '')                                $msg = 'Enter a display name.';
            elseif (strlen($pass) < 10)                          $msg = 'Password must be at least 10 characters.';
            else {
                try {
                    $now = date('Y-m-d H:i:s');
                    $ip  = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
                    $tbl = \Illuminate\Database\Capsule\Manager::table('gates_admins');
                    // ONE LOGIN (owner, 29 Oct 2026): the console opens from the Africa GATES
                    // account holding this address, and there is no console sign-in. So the
                    // recovery also leaves that ACCOUNT able to sign in with this password,
                    // verified — on a fresh install mail may not work yet, and an emailed code
                    // would be the only other way in.
                    $giveAccount = static function (string $email, string $name, string $pass) use ($now): void {
                        $users = \Illuminate\Database\Capsule\Manager::table('gates_users');
                        $u = (clone $users)->whereRaw('LOWER(email) = ?', [$email])->first();
                        $row = ['password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'email_verified' => 1, 'status' => 'active'];
                        if ($u) (clone $users)->where('id', $u->id)->update($row);
                        else (clone $users)->insert($row + ['name' => $name, 'email' => $email, 'created_at' => $now]);
                    };
                    $existing = (clone $tbl)->where('email', $email)->first();
                    if ($existing) {
                        // RESET is limited to genuine recovery: NO superadmin can sign in
                        // at all, so nobody inside the console is able to fix it.
                        //
                        // It used to be "this account is locked or disabled", and both
                        // halves of that were the attack rather than the recovery. A lock
                        // is something anybody can CAUSE — five wrong passwords at
                        // /admin/login — so a holder of a leaked SETUP_TOKEN locked a live
                        // superadmin on purpose and then reset it to a password of their
                        // choosing. And `is_active = 0` is how an admin is deliberately
                        // switched off; flipping it back to 1 here quietly re-armed
                        // somebody a colleague had removed. A lock also expires on its own
                        // — waiting is the recovery for it, and needs no token.
                        $activeSupers = (int) (clone $tbl)->where('role', 'superadmin')->where('is_active', 1)->count();
                        if ($activeSupers > 0) {
                            error_log("[setup] REFUSED password reset for {$email} from {$ip} — {$activeSupers} active superadmin(s) exist");
                            $msg = 'A superadmin account is active, so reset here is disabled. Sign in at /account/login '
                                 . 'with that superadmin’s email (a code is emailed to it), ask a superadmin to '
                                 . 'act from the console (Admins), or delete SETUP_TOKEN and run `php bin/console admin:create`.';
                        } elseif ((string) ($existing->role ?? '') !== 'superadmin') {
                            // Recovery means getting a superadmin back. Re-arming some other
                            // (possibly deliberately disabled) account restores nobody's
                            // ability to administer anything.
                            error_log("[setup] REFUSED password reset for non-superadmin {$email} from {$ip}");
                            $msg = 'Only a superadmin account can be recovered here. Enter the email of a superadmin.';
                        } else {
                            (clone $tbl)->where('id', $existing->id)->update([
                                'password_hash' => password_hash($pass, PASSWORD_BCRYPT),
                                'is_active' => 1, 'failed_attempts' => 0, 'locked_until' => null, 'updated_at' => $now,
                            ]);
                            $giveAccount($email, (string) ($existing->name ?? $name), $pass);
                            error_log("[setup] superadmin recovery: password reset + unlock for {$email} from {$ip}");
                            $ok = true; $msg = "Password reset and account unlocked for {$email} (role unchanged).";
                        }
                    } else {
                        // CREATE is limited to first-run: only when NO admin exists
                        // yet. Once provisioned, add further admins from inside the
                        // console (Admins, superadmin-only) — not via the token.
                        $adminCount = (int) (clone $tbl)->count();
                        if ($adminCount > 0) {
                            error_log("[setup] REFUSED create superadmin {$email} from {$ip} — {$adminCount} admin(s) already exist");
                            $msg = 'An admin account already exists, so first-admin creation here is disabled. '
                                 . 'Add admins from the console (Admins), recover a superadmin here when none is active, or use `php bin/console admin:create`.';
                        } else {
                            (clone $tbl)->insert([
                                'email' => $email, 'name' => $name, 'role' => 'superadmin',
                                'password_hash' => password_hash($pass, PASSWORD_BCRYPT),
                                'is_active' => 1, 'failed_attempts' => 0, 'created_at' => $now, 'updated_at' => $now,
                            ]);
                            $giveAccount($email, $name, $pass);
                            error_log("[setup] created first superadmin {$email} from {$ip}");
                            $ok = true; $msg = "Created superadmin {$email}.";
                        }
                    }
                } catch (\Throwable $ex) {
                    $msg = 'Database error: ' . $ex->getMessage() . ' — run /__setup/migrate first.';
                }
            }
        }
        $action = '/__setup/admin?token=' . rawurlencode($tok);
        $banner = $msg !== '' ? '<p class="' . ($ok ? 'ok' : 'err') . '">' . $e($msg) . '</p>' : '';
        $next   = $ok ? '<p class="ok">Now sign in at <a href="/account/login?with=password&amp;next=%2Fadmin">/account/login</a> with this email and password — the console opens from your account. Then DELETE the SETUP_TOKEN line from your .env.</p>' : '';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Africa GATES — admin setup</title>'
            . '<style>body{font-family:system-ui,"Segoe UI",Roboto,sans-serif;background:#10292C;margin:0;padding:40px 16px}'
            . '.card{max-width:440px;margin:0 auto;background:#fff;border-radius:16px;padding:28px 26px;box-shadow:0 20px 50px -20px rgba(0,0,0,.55)}'
            . 'h1{font-size:20px;margin:0 0 4px;color:#0f172a}.sub{color:#64748b;font-size:13px;margin:0 0 16px}'
            . 'label{display:block;font-size:13px;font-weight:600;margin:14px 0 6px;color:#0f172a}'
            . 'input{width:100%;box-sizing:border-box;padding:11px 13px;border:1px solid #cbd5e1;border-radius:9px;font-size:15px}'
            . 'button{width:100%;margin-top:18px;padding:12px;border:0;border-radius:999px;background:#237b22;color:#fff;font-weight:700;font-size:15px;cursor:pointer}'
            . '.ok{color:#15803d;font-size:14px;line-height:1.5}.err{color:#b91c1c;font-size:14px}a{color:#237b22}</style></head><body><div class="card">'
            . '<h1>Admin setup</h1><p class="sub">Create the first superadmin, or reset the password &amp; unlock an existing admin. Delete SETUP_TOKEN from .env when done.</p>'
            . $banner . $next
            . '<form method="post" action="' . $e($action) . '">'
            . '<label>Email</label><input type="email" name="email" required placeholder="you@afrovanguard.org.ng" autocomplete="username">'
            . '<label>Display name</label><input type="text" name="name" required placeholder="Your name">'
            . '<label>New password (min 10 characters)</label><input type="password" name="password" required minlength="10" autocomplete="new-password">'
            . '<button type="submit">Create / reset admin</button></form></div></body></html>';
        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', 'text/html; charset=utf-8')
                   ->withHeader('Cache-Control', 'no-store')
                   ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    });

    $container = $app->getContainer();
    $app->group('', function(RouteCollectorProxy $g) use ($container) {
        $twig = $container->get(\Slim\Views\Twig::class);
        $tv = fn($req) => $twig;
        $g->get('[/]',            HomeController::class.':index');
        $g->get('/awards',        AwardsController::class.':index');
        $g->get('/awards/{p}',    AwardsController::class.':programme');
        // "Notify me" on a coming-soon award (Phase 5): the form posts here, and the signed
        // links in the two mails land on one page that shows on GET and acts on POST — mail
        // scanners fetch every link (AwardAlert, the event alerts' rule).
        $g->post('/awards/{p}/notify', AwardsController::class.':notify');
        $g->map(['GET', 'POST'], '/awards/alerts/{token:[a-f0-9]{32}}/{action:confirm|stop}',
                AwardsController::class.':alertPage');
        $g->get('/leaderboard',   LeaderboardController::class.':index');
        // ── THE PUBLIC RECORD OF AN AWARD ────────────────────────────────────
        //
        // /results was an ALIAS to /leaderboard until now, and that was the honest answer
        // while no page existed: the leaderboard is a ranking of registry profiles and
        // names neither an award nor the person who won it. The result itself had no page
        // at all — the congratulations email pointed at the leaderboard too.
        //
        // The card route is declared FIRST. FastRoute matches in declaration order and
        // `{slug}` would otherwise swallow `{slug}/card.png`; the same ordering rule the
        // flier routes below are written against, for the same reason.
        $g->get('/results',                    ResultsController::class.':index');
        // THE HALL. A real page now rather than a redirect at /results — see
        // ResultsController::hall(). Declared here beside the ledger it is the other half
        // of, and REMOVED from the near-miss redirect table below: a path that is both a
        // route and a redirect is a route whose middleware never runs.
        $g->get('/winners',                    ResultsController::class.':hall');
        // Winners and finalists of announced awards, with their businesses (Business\Marketplace).
        $g->get('/winners/businesses', \AfricaGates\Controllers\BusinessController::class.':marketplace');
        $g->get('/results/{slug:[0-9]+[^/]*}/card.png', ResultsController::class.':card');
        $g->get('/results/{slug:[0-9]+[^/]*}', ResultsController::class.':show');
        // ONE EDITION. Declared after the award route and DISJOINT from it by
        // construction rather than by ordering: that pattern begins with a digit and this
        // one with a letter, so neither can ever shadow the other — which is the fault
        // RouteTableIntegrityTest exists to catch, and the reason the constraint is
        // written out instead of a bare `{edition}`.
        $g->get('/results/{edition:[a-z][a-z0-9-]*}', ResultsController::class.':edition');
        $g->get('/judges',        JudgesController::class.':index');
        $g->get('/judges/{slug}', JudgesController::class.':show');
        // A 301 to Discover's People tab since Phase 6 (Discover is the directory —
        // owner-delegated, 5 Oct 2026); a URL naming ONE profile goes to that profile.
        $g->get('/registry',      RegistryController::class.':index');
        // ── DISCOVER (Phase 4, design/DiscoverPage.dc.html) ──────────────────
        //
        // Was a 302 to /registry while no page existed — 302 deliberately, because a 301
        // says the address is never the page and it was about to be (PublicIaTest reads
        // exactly that distinction). The page is here now. `/discover/count` is the
        // filter panel's live "Show N results"; it is a literal with no placeholder
        // anywhere above it, so nothing can shadow it (RouteTableIntegrityTest).
        $g->get('/discover',       \AfricaGates\Controllers\DiscoverController::class.':index');
        // Advertising: the rate card, the trial and the rules, public before anybody signs
        // up (Services\Ads). The two endpoints an ad reports through: a view (ads.js, POST,
        // the single-use token is the credential and the CSRF header rides along) and a
        // click, counted once and sent on to the advertiser.
        $g->get('/advertise',      \AfricaGates\Controllers\AdsController::class.':advertise');
        $g->get('/advertise/library', \AfricaGates\Controllers\AdsController::class.':library');
        $g->post('/ads/seen',      \AfricaGates\Controllers\AdsController::class.':seen');
        $g->post('/ads/video',     \AfricaGates\Controllers\AdsController::class.':video');
        // A page's engaged view (Services\PageViews): once it has been visible a few seconds.
        $g->post('/views',         \AfricaGates\Controllers\PageViewsController::class.':engaged');
        // "Hide" on a site notice (Services\SiteNotice): kept in the visitor's session, keyed
        // by the notice's content, and back to the same page. A plain form, so it works with
        // no script. Only a path on this site is gone back to.
        $g->post('/notice/hide', function ($req, $res) {
            $b = (array) ($req->getParsedBody() ?? []);
            \AfricaGates\Services\SiteNotice::hide((string) ($b['id'] ?? ''));
            // A pop-up card closed: never drawn to this person again (a member's account too).
            \AfricaGates\Services\Announcements\Picker::closed((string) ($b['id'] ?? ''));
            $back = \AfricaGates\Services\SiteNotice::safeUrl((string) ($b['back'] ?? ''));
            if ($back === null || !str_starts_with($back, '/')) $back = '/';
            return $res->withHeader('Location', $back)->withStatus(303);
        });
        // The pop-up's counts (Announcements\Picker::event): shown, pressed, closed — for a card
        // drawn to THIS session only, once each, and only where measurement is allowed. A count
        // per card per day; nobody is recorded. 204 either way, so a refusal says nothing.
        $g->post('/notice/event', function ($req, $res) {
            $b = (array) ($req->getParsedBody() ?? []);
            // "shown" first clears the card this visit still owed — memory, not measurement,
            // so whatever the visitor said about counting (Picker::shown).
            if ((string) ($b['event'] ?? '') === 'shown') \AfricaGates\Services\Announcements\Picker::shown((string) ($b['id'] ?? ''));
            if (\AfricaGates\Services\CookiePrefs::allows($req, \AfricaGates\Services\CookiePrefs::ANALYTICS)) {
                \AfricaGates\Services\Announcements\Picker::event((string) ($b['id'] ?? ''), (string) ($b['event'] ?? ''));
            }
            return $res->withStatus(204);
        });
        $g->post('/ads/hide',      \AfricaGates\Controllers\AdsController::class.':hide');
        $g->post('/ads/report',    \AfricaGates\Controllers\AdsController::class.':report');
        $g->get('/ads/go/{token:[0-9]+\.[a-z_]+\.[0-9]{8}\.[a-f0-9]{12}\.[a-f0-9]{32}}', \AfricaGates\Controllers\AdsController::class.':go');
        $g->get('/discover/count', \AfricaGates\Controllers\DiscoverController::class.':count');
        $g->get('/registry/{slug}',RegistryController::class.':profile');
        // The IndexNow key (Services\Seo\IndexNow): the engines fetch it to confirm a
        // submission came from this site. Only the current key answers.
        $g->get('/indexnow/{key:[a-f0-9]{32}}.txt', function ($req, $res, $args) {
            if (!\AfricaGates\Services\Seo\IndexNow::enabled() || !hash_equals(\AfricaGates\Services\Seo\IndexNow::key(), (string) $args['key'])) {
                throw new \Slim\Exception\HttpNotFoundException($req);
            }
            $res->getBody()->write((string) $args['key']);
            return $res->withHeader('Content-Type', 'text/plain; charset=utf-8');
        });
        // A nominee's profile at their handle, the way an account is a page on X
        // (Social\Handles, Social\SocialProfile). /registry/{slug} forwards here.
        $g->get('/@{handle:[A-Za-z0-9_]{2,30}}',         \AfricaGates\Controllers\HandleController::class.':show');
        $g->post('/@{handle:[A-Za-z0-9_]{2,30}}/follow', \AfricaGates\Controllers\HandleController::class.':follow');
        // The profile's two writes (Phase 6): the owner's About, and a member's Follow.
        // Plain forms that post and redirect back — both work without script. Owner checks
        // are ProfilePage::owns(), the one answer the page itself uses.
        $g->post('/registry/{slug}/edit',   RegistryController::class.':edit');
        $g->post('/registry/{slug}/follow', RegistryController::class.':follow');
        // The owner's business showcase, and a visitor's enquiry to them (Services\Business).
        $g->post('/registry/{slug}/business', RegistryController::class.':business');
        $g->post('/registry/{slug}/enquire',  \AfricaGates\Controllers\BusinessController::class.':enquireProfile');
        // Every nominee's and profile's business, alphabetical, by sector and country.
        $g->get('/businesses', \AfricaGates\Controllers\BusinessController::class.':directory');
        // The public withdrawal log (REFERENCE §11): every recognition withdrawn, and why.
        $g->get('/recognitions/withdrawn', \AfricaGates\Controllers\RecognitionsController::class.':withdrawn');
        // ── NEAR-MISS URLS ───────────────────────────────────────────────────
        //
        // People type the word they have in mind, not the segment we chose. They type the
        // plural of a singular page, the singular of a plural one, the noun instead of the
        // verb, and the thing they are looking for instead of the section it lives in —
        // /results rather than /leaderboard, /tickets rather than /events. Every one of
        // those was a 404, which is the worst possible answer: it reads as "this platform
        // has nothing for you" at the exact moment somebody was trying to reach us.
        //
        // /tickets is the case that proved it. The "final hours" email design linked to it
        // for "get them a seat" and it was never a route here — confirmed 404 against the
        // real router. A campaign to every nominee would have sent its readers into a dead
        // end, and nobody would have reported it.
        //
        // 301 and not 302, because these are permanent facts about spelling rather than
        // temporary moves, so browsers and search engines can stop asking. Same pattern the
        // /register and /signin bounces below already use — this is that idea as a table,
        // because thirty inline closures is a list nobody audits.
        //
        // THE QUERY STRING IS CARRIED. Losing it would silently drop the ?ref= on every
        // campaign link that happens to arrive at an alias, which is the one thing making
        // this measurable.
        //
        // Every entry here was checked against the running router: the alias 404s today
        // (so nothing is shadowed) and the target answers 200 (so nothing lands on another
        // dead end). AliasRedirectTest re-checks both, because the failure mode is a
        // rename somewhere else quietly turning one of these into a redirect to nowhere.
        // NOTE: there is deliberately NO /judge alias — /judge is the judge portal group.
        $aliases = [
            // plural ↔ singular
            '/event'           => '/events',
            '/award'           => '/awards',
            '/opportunity'     => '/opportunities',
            '/legacies'        => '/legacy',
            '/blogs'           => '/blog',
            '/communities'     => '/community',
            '/pulses'          => '/pulse',
            '/partners'        => '/partner',
            '/shops'           => '/shop',
            '/leaderboards'    => '/leaderboard',
            '/registries'      => '/discover?tab=people',
            // Straight to the canonical path, not to /donate — which is itself a 301
            // now, and a redirect chain costs a round trip and loses ranking signal.
            // Spelled literally, unlike everywhere else, because this table is a flat
            // auditable list by design and AliasRedirectTest parses the pairs out of it;
            // GivingUrlTest pins these four against GivingUrl::BASE so the two agree.
            '/donation'        => '/giving',
            '/donations'       => '/giving',
            '/donate-now'      => '/giving',
            '/give'            => '/giving',
            '/votes'           => '/vote',
            '/cookie'          => '/cookies',
            // `/search` and `/find` were aliases to the HTML `/activity` page here. Both
            // were retired on 3 Oct 2026 (owner, GAPS C16): `/search` is the search
            // palette's JSON endpoint now (SearchController, below), and `/activity` is a
            // page the redesign retires into Discover — an alias to it would chain.
            // the thing they want, not the section it lives in
            '/ticket'          => '/events',
            '/tickets'         => '/events',
            '/ceremony'        => '/events',
            // NOT '/winners' — that is a real route now (the hall of fame), declared
            // above. Leaving it here would have registered the same path twice, and the
            // second registration is dead code that reads as live.
            '/result'          => '/results',
            '/hall'            => '/winners',
            '/lovex'           => '/love-exchange',
            '/hall-of-fame'    => '/winners',
            '/past-winners'    => '/winners',
            '/rank'            => '/leaderboard',
            '/ranks'           => '/leaderboard',
            '/ranking'         => '/leaderboard',
            '/rankings'        => '/leaderboard',
            '/nominee'         => '/leaderboard',
            '/nominees'        => '/leaderboard',
            '/profile'         => '/discover?tab=people',
            '/profiles'        => '/discover?tab=people',
            '/store'           => '/shop',
            '/merch'           => '/shop',
            '/sponsor'         => '/partner',
            '/sponsors'        => '/partner',
            '/news'            => '/blog',
            '/press'           => '/blog',
            '/about'           => '/philosophy',
            '/contact'         => '/support',
            '/contact-us'      => '/support',
            // noun where the route is a verb
            '/nomination'      => '/nominate',
            '/nominations'     => '/nominate',
            '/voting'          => '/vote',
            '/ballot'          => '/vote',
            // the names these pages have everywhere else on the web
            '/faq'             => '/help',
            '/faqs'            => '/help',
            '/help-center'     => '/help',
            '/integrity-center' => '/integrity',
            '/policy'          => '/privacy',
            '/privacy-policy'  => '/privacy',
            '/tos'             => '/terms',
            '/terms-of-service' => '/terms',
            '/terms-and-conditions' => '/terms',
            '/login'           => '/account/login',
            '/log-in'          => '/account/login',
            '/sign-in'         => '/account/login',
            '/signup'          => '/account/register',
            '/sign-up'         => '/account/register',
            '/join'            => '/account/register',
            // A bare /unsubscribe cannot identify anybody, so it lands on the page's
            // "this link didn't work" state — which offers support rather than nothing.
            // Better than a 404 for somebody actively trying to stop receiving mail.
            '/unsubscribe'     => '/email/unsubscribe',
            '/optout'          => '/email/unsubscribe',
            '/opt-out'         => '/email/unsubscribe',
        ];
        foreach ($aliases as $from => $to) {
            $g->get($from, function ($req, $res) use ($to) {
                $qs = $req->getUri()->getQuery();
                // A target may carry its own query (`/discover?tab=people`), so the
                // visitor's is appended with `&` there rather than a second `?`.
                return $res->withHeader('Location', $to . ($qs !== '' ? (str_contains($to, '?') ? '&' : '?') . $qs : ''))
                           ->withStatus(301);
            });
        }

        // /register is retired — the member account sign-up (/account/register) is
        // the single canonical registration. Bounce old links/bookmarks there.
        $g->get('/register',         fn($req,$res)=>$res->withHeader('Location','/account/register')->withStatus(301));
        $g->post('/register',        fn($req,$res)=>$res->withHeader('Location','/account/register')->withStatus(303));
        $g->get('/register/success', fn($req,$res)=>$res->withHeader('Location','/account')->withStatus(301));
        $g->get('/legacy',        LegacyController::class.':index');
        $g->get('/legacy/{slug}', LegacyController::class.':event');
        // ── SOMEBODY REPLYING STOP ──────────────────────────────────────────
        //
        // Every check-in text ends "Reply STOP to end texts", and without this that is a
        // promise nothing keeps. Signature-verified against the Twilio auth token; see
        // the controller for why an unverified version of this endpoint would be a way to
        // silence somebody else's security alerts.
        //
        // No CSRF: the caller is a carrier, not a browser with a session. The signature IS
        // the authentication, which is why it is not optional.
        $g->post('/hooks/sms-inbound', \AfricaGates\Controllers\SmsInboundController::class.':receive');

        // What the mail provider learned after a message left: hard bounces, spam
        // complaints, unsubscribes from its own footer. The token in the path is the
        // credential — see MailEvents for why, and MailEventsController for the answer
        // a wrong one gets.
        $g->post('/hooks/mail-events/{token:[a-f0-9]{32}}', \AfricaGates\Controllers\MailEventsController::class.':receive');

        $g->get('/opportunities',  OpportunityController::class.':index');
        $g->get('/events',         EventsController::class.':index');
        $g->get('/events.ics',     EventsController::class.':feedCalendar');
        // ── PAID TICKETS ─────────────────────────────────────────────────────
        //
        // BEFORE `/events/{slug}`, and that ordering is load-bearing: Slim matches in
        // registration order, so a `{slug}` route declared first would swallow
        // `/events/redirect` and `/events/callback` and a buyer would come back from
        // Paystack to a 404 instead of a ticket.
        //
        // `register` answers with a hand-off URL when the chosen tier costs money, and
        // these are the rest of that journey. Same shape as the shop: an interstitial
        // performs the redirect (a 302 straight to a gateway from inside a form POST is
        // governed by `form-action`, and a CSP without the gateway hosts blocks it in the
        // browser before any PHP runs), the callback re-verifies server-to-server rather
        // than believing a query string, and the ticket page is reachable with the
        // reference alone — an attendee has no account, and a login has no business
        // standing between somebody and the door they are queueing at.
        $g->get('/events/redirect',        EventsController::class.':redirect');
        $g->get('/events/callback',        EventsController::class.':callback');
        // The calendar files. Registered BEFORE `/events/{slug}`, because `{slug}` would
        // otherwise swallow `calendar.ics` as a slug and answer 404 for a real event — the
        // same ordering trap the back-in-stock stop link hit in the shop.
        // The ticket as a fixed-size PDF. Deliberately NOT the browser's print dialogue: see
        // TicketPdf — "Fit to page" silently rescales the QR below what a scanner resolves,
        // and nobody finds out until a queue has stopped.
        $g->get('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/ticket.pdf', EventsController::class.':ticketPdf');
        $g->get('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/qr.png',     EventsController::class.':ticketQr');
        $g->get('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/calendar.ics',
                EventsController::class.':ticketCalendar');
        $g->get('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}', EventsController::class.':ticket');
        // ── SELF-SERVICE ON A TICKET, WITH NO ACCOUNT ───────────────────────
        //
        // Same doctrine as the ticket page itself: an attendee has none. Resending is safe on
        // the reference alone because it can only ever send to the address already on the
        // booking. CHANGING a ticket — renaming the holder, handing it to somebody else —
        // needs a code emailed to that address first, because the reference travels in a QR
        // that gets photographed, and a bearer token that can also transfer the thing it
        // bears is a ticket anybody who glanced at a screen can steal.
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/resend',   EventsController::class.':resend');
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/code',     EventsController::class.':selfCode');
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/rename',   EventsController::class.':rename');
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/transfer', EventsController::class.':transfer');
        // The quote is a READ and its own endpoint, so the amount is on screen before the
        // irreversible step rather than after it.
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/cancel-quote', EventsController::class.':cancelQuote');
        $g->post('/events/ticket/{ref:[A-Za-z0-9\-]{8,60}}/cancel',       EventsController::class.':cancel');
        // The "I will be there" flier. BEFORE `/events/{slug}`, like the calendar above it, or
        // `{slug}` swallows it.
        //
        // GET and a signed token, never a registration id: the flier prints a NAME, so an
        // enumerable address would let anybody render a stranger's name over this event's
        // branding and post it. See EventFlierToken.
        $g->get('/events/{slug}/flier.png', EventsController::class.':flier');
        $g->get('/events/{slug}/video', \AfricaGates\Controllers\ShareVideoController::class.':event');
        // The generator. A POST that returns the PNG in the same request the photo arrives
        // in, so the upload is never written to this disk — see flierMake().
        //
        // ── AND IT IS THE EXTENSIONLESS PATH THE BROWSER POSTS TO ────────────
        //
        // Production answered `POST /events/{slug}/flier.png` with **406 Not Acceptable** —
        // a status no route in this application returns, for any input, which puts it in
        // front of PHP rather than inside it. Two things in that request line are shapes a
        // shared host rejects: a POST body on a path a static handler claims by extension,
        // and a multipart image, which is what cPanel's mod_security (default deny
        // `status:406`) has rules for. There is no shell here to read the filter or relax it.
        //
        // So the address the generator posts to has no `.png` on it, which removes the whole
        // static-handler class of refusal. The `.png` POST below stays as an alias: it costs
        // one line, and it is what keeps a page already cached in somebody's browser working
        // on a host that never had the filter.
        $g->post('/events/{slug}/flier',     EventsController::class.':flierMake');
        $g->post('/events/{slug}/flier.png', EventsController::class.':flierMake');
        $g->get('/events/{slug}/calendar.ics', EventsController::class.':calendar');
        // ── TRADING AT AN EVENT ───────────────────────────────────────
        //
        // BEFORE the bare /events/{slug} below. FastRoute matches in declaration order for
        // patterns of the same shape, and a two-segment path registered after a one-segment
        // wildcard is a path that never runs.
        //
        // The call page is public and stays reachable after the deadline: a vendor who
        // arrives a week late is owed "this closed on the 14th" rather than a 404 that reads
        // as though the whole thing was imaginary.
        // "Email me when tickets go on sale" (Phase 7, coming soon): the form posts here, and
        // the signed links in the two mails land on one page that shows on GET and acts on
        // POST — mail scanners fetch every link. See EventSaleAlert. Before the bare
        // /events/{slug} for the reason given above.
        $g->post('/events/{slug}/notify', EventsController::class.':alertWant');
        $g->map(['GET', 'POST'], '/events/alerts/{token:[a-f0-9]{32}}/{action:confirm|stop}',
                EventsController::class.':alertPage');
        $S = \AfricaGates\Controllers\StandApplyController::class;
        $g->get ('/events/{slug}/stands',       $S.':call');
        $g->get ('/events/{slug}/stands/apply', $S.':form');
        $g->post('/events/{slug}/stands/apply', $S.':submit');
        // Reading a description back and suggesting the trade it fits. POST because it
        // carries the vendor's free text, which has no business in a URL, a referrer or
        // an access log.
        $g->post('/events/{slug}/stands/suggest-category', $S.':suggestCategory');
        $g->get('/events/{slug}',  EventsController::class.':show');
        $g->post('/events/{slug}/register', EventsController::class.':register');
        // A price preview for a typed discount code, and the queue for a tier that has gone.
        // Both POST: the quote takes an email address, and a waitlist join creates a row.
        $g->post('/events/{slug}/quote',    EventsController::class.':quote');
        $g->post('/events/{slug}/waitlist', EventsController::class.':waitlist');

        // ── THE DOOR ─────────────────────────────────────────────────────────
        //
        // A time-boxed link an organiser creates on the event's own admin screen and sends to
        // whoever is working the gate. Public by URL and gated entirely by the token, because
        // a door is staffed by volunteers and venue staff who must not be holding admin
        // accounts on a platform that runs an awards cycle and moves money.
        //
        // The POST is CSRF-EXEMPT and deliberately so: there is no session and no login, the
        // token IS the credential, and the only thing the endpoint can do is check a code
        // against one event. See CsrfMiddleware.
        //
        // Registered outside the `/events` prefix so `{slug}` can never swallow it, and short
        // because somebody types it into a phone at a venue.
        $g->get('/door/{token:[a-f0-9]{64}}',        \AfricaGates\Controllers\DoorController::class.':page');
        $g->post('/door/{token:[a-f0-9]{64}}/check', \AfricaGates\Controllers\DoorController::class.':check');
        // Taking an admission back, at the door where the mistake is noticed. Same credential,
        // same exemption, and it needs the CODE — so it can only reach a ticket whose code the
        // holder already has, which is the same bar as admitting one.
        $g->post('/door/{token:[a-f0-9]{64}}/undo',  \AfricaGates\Controllers\DoorController::class.':undo');
        // The scans a gate took while the line was down. Same credential, same exemption:
        // an offline steward has no session to carry a token in, and the endpoint can do
        // nothing a live scan cannot already do.
        $g->post('/door/{token:[a-f0-9]{64}}/sync',  \AfricaGates\Controllers\DoorController::class.':sync');
        // Make this event's greetings from the door itself, when it opens. The sweep that
        // was supposed to have done it runs from cron, and on a host with no shell cron is
        // a Worker somebody has to have set up — where that never happened, no clip has
        // ever existed and every scan fell through to silence.
        $g->post('/door/{token:[a-f0-9]{64}}/prime', \AfricaGates\Controllers\DoorController::class.':prime');
        // The greeting, as audio. A GET behind the same pass, because the clip says a guest's
        // name out loud and a public path for it would be the attendee list read aloud.
        $g->get('/door/{token:[a-f0-9]{64}}/welcome/{key:[a-f0-9]{40}}',
                \AfricaGates\Controllers\DoorController::class.':welcome');
        $g->get('/blog',           BlogController::class.':index');
        $g->get('/blog/{slug}',    BlogController::class.':show');
        $g->get('/pulse',          PulseController::class.':index');
        // Reels is the same page on its video tab. A real URL rather than only a
        // client-side tab, because the main navigation, the home page and the
        // status page all advertise Reels as a place — so it has to be linkable,
        // shareable and indexable like one. The template reads the path.
        $g->get('/pulse/reels',    PulseController::class.':index');
        // Members post to the feed. Goes through CommunityService::postThread, so it
        // inherits the spam filter, the moderation verdict and the moderation queue.
        $g->post('/pulse',         PulseController::class.':post');
        // ── /activity IS RETIRED INTO DISCOVER'S LIVE TAB (Phase 4, §8.23) ──────
        //
        // 301, because this address will never be the page again (PublicIaTest's
        // distinction), and it keeps exactly the two keys the timeline reads — `q` and
        // `literal` — so a search somebody bookmarked or was sent lands on the same
        // search. Nothing else in a stranger's query string is carried. Its controller
        // and template were destroyed; the index behind it (ActivityFeedService) is the
        // one Discover reads. One route, never a twin beside a live handler.
        $g->get('/activity', function ($req, $res) {
            $keep = ['tab' => 'live'];
            foreach (['q', 'literal'] as $k) {
                $v = $req->getQueryParams()[$k] ?? null;
                if (is_string($v)) $keep[$k] = $v;
            }
            return $res->withHeader('Location', '/discover?' . http_build_query($keep, '', '&', PHP_QUERY_RFC3986))
                       ->withStatus(301);
        });
        // ── THE SEARCH PALETTE'S DATA (REFERENCE §7.1) ───────────────────────
        // `GET /search.json?q=&scope=` is the endpoint (owner, AUDIT 5 Oct 2026, Q13 —
        // superseding the 3 Oct choice of `/search` itself). Same index behind it
        // (ActivityFeedService); the scope map stays on the server, grouped there, so the
        // script never names a source. `/search` is a PAGE address — somebody types it, or
        // a browser's site search sends them there — so it 301s to Discover with only the
        // query kept, as `/activity` does.
        $g->get('/search.json',    \AfricaGates\Controllers\SearchController::class.':search');
        // ── THE PAGE'S CURRENT TOKEN (csrf-fresh.js) ─────────────────────────
        // A page left open keeps the token it was drawn with; this hands it the session's
        // current one so a form posts with what the server will accept. Same-origin only
        // by the browser's own rule (no CORS here), `no-store`, and it reveals nothing a
        // page of this site did not already print. Reading it also touches the session,
        // which is what keeps an open page's session from being collected under it.
        $g->get('/session/token.json', function ($req, $res) {
            $res->getBody()->write(json_encode(['token' => (string) ($_SESSION['csrf_token'] ?? '')]));
            return $res->withHeader('Content-Type', 'application/json')
                       ->withHeader('Cache-Control', 'no-store')
                       ->withHeader('X-Robots-Tag', 'noindex');
        });
        $g->get('/search', function ($req, $res) {
            $q = $req->getQueryParams()['q'] ?? null;
            return $res->withHeader('Location', '/discover' . (is_string($q) && trim($q) !== '' ? '?' . http_build_query(['q' => $q], '', '&', PHP_QUERY_RFC3986) : ''))
                       ->withStatus(301);
        });
        $g->get('/nominate',      NominationController::class.':form');
        $g->post('/nominate',     NominationController::class.':submit');
        // The done screen (NominationFlow.dc.html step 6): a controller method now, because it
        // draws the award's own timeline and mints the share link once on the server.
        $g->get('/nominate/success', NominationController::class.':success');
        // The nominator's answer to the review desk's "Ask for more": one link, emailed,
        // that takes what was asked for and sends the nomination back to the queue.
        // Two segments, so `/nominate/{slug}` below never matches it.
        $g->get('/nominate/answer/{token:[a-f0-9]{64}}',  NominationController::class.':answerForm');
        $g->post('/nominate/answer/{token:[a-f0-9]{64}}', NominationController::class.':answer');
        // ── ONE AWARD'S OWN NOMINATION PAGE ──────────────────────────────────
        //
        // AFTER `/nominate/success`, and the order is the whole of it: a literal
        // declared after a placeholder that matches it is served by the PLACEHOLDER
        // and answers 200 with the wrong page — which reads as a bug in the handler
        // rather than a routing mistake. RouteTableIntegrityTest holds exactly this
        // shape, so getting it the wrong way round fails the build.
        //
        // The slug is constrained, so `/nominate/Success` and `/nominate/../x` never
        // reach it. A constrained placeholder is not `[^/]+`, and treating it loosely
        // is what condemned nearly every admin sub-page in an earlier sweep.
        $g->get('/nominate/{slug:[a-z0-9-]+}', NominationController::class.':award');
        // Paid-voting routes are STATIC and must be registered BEFORE the
        // /vote/{program}/{slug} variable route, or FastRoute treats them as
        // shadowed and aborts routing for the whole app.
        $g->post('/vote/paid/start',   PaidVoteController::class.':start');
        // The same-origin hop to the gateway. A 302 from the POST straight to Paystack is
        // part of a FORM SUBMISSION, so `form-action` governs it — and a policy without the
        // gateway hosts blocks the POST in the browser, before any PHP runs, with nothing in
        // any server log. This route is what makes paid checkout independent of the CSP.
        // See AfricaGates\Services\GatewayHandoff.
        $g->get('/vote/paid/redirect', PaidVoteController::class.':handoff');
        $g->get('/vote/paid/callback', PaidVoteController::class.':callback');
        $g->get('/vote/paid/success',  PaidVoteController::class.':success');
        // PROOF. Supporters told the unminted-vote incident was resolved asked for
        // evidence, which is the right response to being told something by a
        // platform that had just been publicly wrong. An aggregate cannot answer
        // "where are MY votes", so this answers exactly one order — reading the
        // live vote ROWS rather than the counter that claims they exist.
        //
        // No auth. The reference is a bearer token and the page deliberately holds
        // nothing about the payer, so requiring a login would only lock out the
        // majority who never had an account while protecting nothing.
        $g->get('/vote/verify', function($req, $res) use ($tv) {
            $ref = trim((string) ($req->getQueryParams()['ref'] ?? ''));
            return $tv($req)->render($res, 'pages/vote-verify.twig', [
                'page_title'       => 'Verify a payment — Africa GATES',
                'meta_description' => 'Check exactly what happened to a paid vote — what was charged, what was '
                                    . 'delivered to the tally, and when.',
                'gates_page'       => 'verify',
                'ref'              => $ref,
                'proof'            => $ref !== ''
                    ? \AfricaGates\Services\VoteProof::forReference($ref)
                    : ['found' => false],
            ]);
        });
        /**
         * A guest of honour's mobile ID — see HonourController.
         *
         * The two sub-paths are declared BEFORE `/honour/{reference}` for the same reason
         * the legal downloads are: Slim's default placeholder matches any run of
         * non-slash characters, and while that means `{reference}` cannot swallow
         * `qr.svg` today, the ordering is the thing that keeps it true if somebody ever
         * widens the pattern.
         */
        $g->get('/honour/{reference}/qr.svg', HonourController::class.':qr');
        // The challenge cover's pattern tile, one per cover tone (DEFAULT-GRAPHICS §7a). Built
        // from Accent on each request (CoverKind::gamesSvg) so its colour has one source;
        // cached a day, as it changes only when the palette does.
        $g->get('/img/patterns/games-{tone:[a-z]+}.svg', function ($req, $res, array $args) {
            $tone = (string) $args['tone'];
            if (!in_array($tone, \AfricaGates\Support\Accent::coverTones(), true)) return $res->withStatus(404);
            $res->getBody()->write(\AfricaGates\Support\CoverKind::gamesSvg($tone));
            return $res->withHeader('Content-Type', 'image/svg+xml')
                       ->withHeader('Cache-Control', 'public, max-age=86400')
                       ->withHeader('X-Content-Type-Options', 'nosniff');
        });
        // The default cover as a share image, for an event with no uploaded photo (§7).
        $g->get('/og/{subject:[a-z]+}/{id:[0-9]+}-{ratio:[0-9]+x[0-9]+}.png', \AfricaGates\Controllers\CoverImageController::class.':show');
        // The seasonal greeting's SVG pattern tiles, built from Accent (HolidayTheme::patternSvg).
        $g->get('/img/holiday/{pattern:[a-z]+}-{tone:[a-z]+}.svg', function ($req, $res, array $args) {
            $svg = \AfricaGates\Services\HolidayTheme::patternSvg((string) $args['pattern'], (string) $args['tone']);
            if ($svg === null) return $res->withStatus(404);
            $res->getBody()->write($svg);
            return $res->withHeader('Content-Type', 'image/svg+xml')
                       ->withHeader('Cache-Control', 'public, max-age=86400')
                       ->withHeader('X-Content-Type-Options', 'nosniff');
        });
        $g->get('/honour/{reference}/tick',   HonourController::class.':tick');
        $g->get('/honour/{reference}',        HonourController::class.':page');

        $g->get('/vote',                  VoteController::class.':index');
        $g->get('/vote/{program}',        VoteController::class.':program');
        // Live tallies for the race page. BEFORE /vote/{program}/{slug} — that pattern
        // would otherwise swallow "tallies" as a nominee slug. It is safe here because
        // the slug route requires a leading digit, but the ordering is what the rest of
        // this block already relies on and it should not be the one exception.
        $g->get('/vote/{program}/tallies', VoteController::class.':tallies');
        // Before /vote/{program}/{slug}, which would otherwise answer it as a nominee.
        $g->get('/vote/{program}/spotlight', VoteController::class.':spotlight');
        // The supporters who brought the most people to vote (MobiliserHonours). Before /{slug}.
        $g->get('/vote/{program}/mobilisers', \AfricaGates\Controllers\MobilisersController::class.':award');
        // What your support unlocks, and the Champion of the Day announced (DailyChampion).
        $g->get('/vote/{program}/offer', VoteController::class.':offer');
        // A day (2026-11-16), a week (2026-W47) or the whole award (DailyChampion::kindOf).
        $g->get('/vote/{program}/champion/{day:(?:[0-9]{4}-(?:[0-9]{2}-[0-9]{2}|W[0-9]{2})|award)}.png', VoteController::class.':championCard');
        $g->get('/vote/{program}/champion/{day:(?:[0-9]{4}-(?:[0-9]{2}-[0-9]{2}|W[0-9]{2})|award)}', VoteController::class.':champion');
        $g->get('/champions/{code:CD[0-9]+-[A-Fa-f0-9]{10}}', VoteController::class.':championCheck');
        // The flier routes go BEFORE /vote/{program}/{slug}: FastRoute matches in
        // declaration order for same-length paths, and `{slug}` would otherwise
        // swallow nothing here — but `{slug}/flier` is longer, so order is not
        // strictly required. Declared first anyway, so a future change to the slug
        // pattern cannot silently capture them. `[0-9]+[^/]*` pins the canonical
        // `{id}-{name}` shape the controller casts from.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/flier',      FlierController::class.':page');
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/flier.svg',  FlierController::class.':svg');
        // The raster, and the og:image target — a crawler cannot run JavaScript and no
        // major chat app renders SVG in a link preview.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/flier.png',  FlierController::class.':png');
        // The LINK-PREVIEW card: 1200×630, the aspect ratio Facebook and LinkedIn crop an
        // og:image to. The 4:5 flier lost its bottom third — the vote URL and the rally
        // copy — in every preview. See FlierService::ogCard().
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/card.png',   FlierController::class.':card');
        // "I backed …": the SUPPORTER's card about their own vote (Services\BackedCard).
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/backed.png', VoteController::class.':backed');
        // A milestone the nominee reached, as the card they post (Services\MilestoneCard).
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/milestone/{kind:[a-z0-9]+}-{value:[0-9]+}.png', VoteController::class.':milestoneCard');
        // A printable A4 poster with the QR code to vote, for a church, a market, a school.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/poster', VoteController::class.':poster');
        // The nominee's voice thank-you (NomineeVoice), with byte ranges so Safari plays it.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/voice', VoteController::class.':voice');
        // "Tell me when they reach a milestone" — only for an address that backed them.
        $g->post('/vote/follow', VoteController::class.':follow');
        // The 9:16 share video (ShareVideoController). Beside card.png, before /{slug}.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/video', \AfricaGates\Controllers\ShareVideoController::class.':nominee');
        // Every message of support for one nominee, paginated. Before /{slug} for the
        // same reason the flier routes are: FastRoute matches in declaration order.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/messages',   VoteMessageController::class.':forNominee');
        // Everyone who ticked the box asking to be named. The ballot shows the ten
        // biggest backers and used to end with "and 40 more" leading nowhere.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/supporters', VoteMessageController::class.':supporters');
        // A nominee's business (Services\Business): the badge for their own website, the press
        // kit, and "work with me". Before /{slug}, like every nominee sub-page.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/badge.svg', \AfricaGates\Controllers\BusinessController::class.':badge');
        // A nominee's moment, as a card for a status (1080×1920) or a feed (1080×1080) — Business\Moments.
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/moment/{kind:[a-z_0-9]+}-{value:[0-9]+}-{format:status|square}.png', \AfricaGates\Controllers\BusinessController::class.':momentCard');
        $g->get('/vote/{program}/{slug:[0-9]+[^/]*}/press',     \AfricaGates\Controllers\BusinessController::class.':press');
        $g->post('/vote/{program}/{slug:[0-9]+[^/]*}/enquire',  \AfricaGates\Controllers\BusinessController::class.':enquireNominee');
        $g->get('/vote/{program}/{slug}', VoteController::class.':nominee');

        // ── A MESSAGE OF SUPPORT, AT ITS OWN URL ─────────────────────────────
        //
        // Short on purpose: this link is typed into WhatsApp, pasted into a Facebook
        // post and read aloud. `/m/{token}` survives that; `/vote/message/{token}`
        // does not. It sits OUTSIDE the /vote tree for the same reason — a message
        // outlives the ballot it came from, and the roll of honour keeps linking to
        // it long after voting closes.
        //
        // Why a token instead of an id, and why the page re-checks approval on every
        // read: see VoteMessageController.
        // The card BEFORE the page: FastRoute matches in declaration order, and
        // `/m/{token}` would otherwise swallow nothing here (the patterns differ) but
        // the ordering convention in this file is worth keeping — see the flier routes
        // above for the case where it genuinely mattered.
        $g->get('/m/{token:[A-Za-z0-9_-]{16,32}}/card.png', VoteMessageController::class.':card');
        $g->get('/m/{token:[A-Za-z0-9_-]{16,32}}', VoteMessageController::class.':permalink');
        $g->get('/partner',       PartnerController::class.':form');
        $g->post('/partner',      PartnerController::class.':submit');
        $g->get('/partner/success',fn($req,$res)=>$tv($req)->render($res,'pages/partner-success.twig',['page_title'=>'Thank you — Africa GATES','meta_description'=>'Thank you for your interest in partnering with Africa GATES. Our team will be in touch to explore how we can champion African excellence together.','gates_page'=>'partner']));

        // ── Shop (storefront + gateway checkout; static routes before {slug}) ──
        $g->get('/shop',           ShopController::class.':index');
        $g->post('/shop/checkout', ShopCheckoutController::class.':checkout');
        // Delivery + a discount code priced before anybody commits. A preview only — the same
        // totals() the real checkout calls, so the two cannot disagree about what is owed.
        $g->post('/shop/quote',    ShopCheckoutController::class.':quote');
        $g->get('/shop/redirect',  ShopCheckoutController::class.':handoff');  // see GatewayHandoff
        $g->get('/shop/callback',  ShopCheckoutController::class.':callback');
        $g->get('/shop/success',   ShopCheckoutController::class.':success');
        // A buyer's own order, reachable with the reference alone — same doctrine as an event
        // ticket. BEFORE `/shop/{slug}`: Slim matches in registration order, so a product
        // called "order" is not what decides this.
        $g->get('/shop/order/{ref:[A-Za-z0-9\-]{8,72}}', ShopCheckoutController::class.':order');
        // One click to come off the back-in-stock list, no account — same doctrine as a ticket.
        // BEFORE `/shop/{slug}`, like the others: Slim matches in registration order.
        $g->get('/shop/back-in-stock/stop/{token:[a-f0-9]{32}}', ShopController::class.':stopAlert');
        $g->get('/shop/{slug}',    ShopController::class.':item');
        $g->post('/shop/{slug}/notify-me', ShopController::class.':notifyMe');

        // ── Payments (Paystack / Flutterwave behind PaymentService) ──────────
        //   /pay/init     RETIRED — 410. See below.
        //   /pay/callback browser return; verified server-side before crediting
        //   /pay/success  read-only confirmation page
        //   /pay/webhook  server-to-server, signature-verified, CSRF-EXEMPT
        //
        // /pay/init sold "vote packs": a donation row carrying `bonus_votes`, described as
        // "redeemable later via BonusVoteService". Nothing redeems them — redeem() has no
        // caller and no template posts here — so it took money for votes that could never be
        // cast, and anybody who found the endpoint could buy them. Paid voting is
        // PaidVoteController, which mints at confirmation. 410 rather than 404 so a stale
        // form says "this has gone" rather than "this never existed"; the callback, success
        // page and webhook stay, because a checkout already started here may still settle.
        $g->post('/pay/init', function ($req, $res) {
            $res->getBody()->write('This checkout has been retired. Nothing has been charged.');
            return $res->withStatus(410)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        });
        $g->get('/pay/redirect',  PaymentController::class.':handoff');  // see GatewayHandoff
        $g->get('/pay/callback',  PaymentController::class.':callback');
        $g->get('/pay/success',   PaymentController::class.':success');
        $g->post('/pay/webhook',  PaymentController::class.':webhook');

        // ── GIVING ───────────────────────────────────────────────────────────
        //
        //   GET  /giving                the giving page (ours, or a partner's appeal)
        //   POST /giving                first-party form post (CSRF) → hosted checkout
        //   GET  /giving/redirect       the interstitial that performs the hand-off
        //   GET  /giving/callback       browser return; verified server-side
        //   GET  /giving/success        read-only thank-you
        //   GET  /giving/manage/{token} one standing gift, and the button that stops it
        //   GET  /giving/{slug}[/{campaign}]  a partner organisation's appeal
        //
        // ── ONE NOUN, AFTER THREE ────────────────────────────────────────────
        //
        // `/donate` was the original and is what twenty-two files linked to. `/gift` was
        // added later and declared canonical in a comment right here — and reached six
        // files, so the rename was announced and never finished: both answered 200 with
        // identical content, which is two canonical URLs for one page and receipts that
        // disagree about where the giving page lives. And `giving` was ALREADY a noun
        // inside the flow (`/donate/giving/{token}` is a donor's standing gift), so the
        // word meant two things.
        //
        // Everything older 301s, below, and those redirects are permanent rather than a
        // tidy-up: the manage link is printed in receipts already sent.
        //
        // Every path here is built by {@see \AfricaGates\Support\GivingUrl}, which is
        // also where the reserved-word list lives. Nothing else may spell `/giving`.
        //
        // FIXED SEGMENTS COME FIRST. FastRoute matches in declaration order for patterns of
        // the same shape, so `/giving/{slug}` registered earlier would swallow `apply`,
        // `manage` and the rest — and a partner whose name slugs to one of those words is
        // shadowed permanently in the other direction, which is why PartnerOrg refuses
        // those slugs at mint time rather than leaving an approved partner with no page.
        // The application moved into the one registration door. Both verbs answer, and
        // permanently: this path was in the sitemap, so it is indexed, and 308 on the POST
        // rather than 301 or 302 — those are downgraded to GET by every browser, which
        // would drop a filled-in application and land somebody on an empty form with no
        // idea why. See GivingUrl::apply().
        $g->get('/giving/apply',  fn($req, $res) => $res
            ->withHeader('Location', \AfricaGates\Support\GivingUrl::apply())->withStatus(301));
        $g->post('/giving/apply', fn($req, $res) => $res
            ->withHeader('Location', \AfricaGates\Support\GivingUrl::apply())->withStatus(308));
        $g->get('/giving',          DonationController::class.':page');
        $g->post('/giving',          DonationController::class.':start');
        $g->get('/giving/redirect', DonationController::class.':handoff');  // see GatewayHandoff
        $g->get('/giving/callback', DonationController::class.':callback');
        $g->get('/giving/success',  DonationController::class.':success');
        // ── A DONOR MUST BE ABLE TO STOP GIVING ──────────────────────────────
        //
        // Reached from the receipt, not from an account: most donors here have none, and a
        // cancellation behind a sign-up is the pattern people take to their bank instead.
        // The token identifies ONE gift, so a forwarded receipt cannot list somebody's
        // others. Public by design — holding the link is the authorisation.
        $g->get('/giving/manage/{token:[a-f0-9]{32}}',      DonationController::class.':giving');
        $g->post('/giving/manage/{token:[a-f0-9]{32}}/stop', DonationController::class.':givingStop');
        // ── PARTNER ORGANISATION DASHBOARD ───────────────────────────────
        //
        // No organisation id appears in any of these paths. The organisation is whichever
        // one the signed-in user belongs to — an id in a URL is an invitation to change it,
        // and that is the standard way a multi-tenant dashboard leaks one tenant to another.
        // Namespaced /org, NOT /partner: /partner is already the partnership-enquiry form
        // (PartnerController::form) and registering a second route on it makes FastRoute
        // refuse the whole route table, which takes every page on the site down rather than
        // just this one.
        // Forwarding addresses only: an organisation opens from the one account sign-in.
        $g->get ('/org/login',  \AfricaGates\Controllers\OrgDashboardController::class.':toAccount');
        $g->post('/org/login',  \AfricaGates\Controllers\OrgDashboardController::class.':toAccount');
        $g->post('/org/logout', \AfricaGates\Controllers\OrgDashboardController::class.':logout');
        $g->get ('/org',        \AfricaGates\Controllers\OrgDashboardController::class.':dashboard');
        // Opened from a member's account, a payout needs the organisation's own password first.
        $g->post('/org/payout', \AfricaGates\Controllers\OrgDashboardController::class.':requestPayout')
            ->add(new \AfricaGates\Middleware\AccountReconfirmMiddleware('org'));
        // Appeals. The id is in the path and is checked against the SESSION's organisation in
        // the controller — a path id is a claim, not an authorisation.
        $g->post('/org/appeal',                    \AfricaGates\Controllers\OrgDashboardController::class.':saveCampaign');
        $g->post('/org/appeal/{id:[0-9]+}',        \AfricaGates\Controllers\OrgDashboardController::class.':saveCampaign');
        $g->post('/org/appeal/{id:[0-9]+}/submit', \AfricaGates\Controllers\OrgDashboardController::class.':submitCampaign');
        $g->post('/org/appeal/{id:[0-9]+}/close',  \AfricaGates\Controllers\OrgDashboardController::class.':closeCampaign');
        // Stands. Accepting an offer commits the organisation to a fee, so it sits behind
        // the same owner-only gate as a payout; the id is checked against the SESSION's
        // organisation inside the service, because a path id is a claim rather than a right.
        $g->post('/org/stand/{id:[0-9]+}/accept', \AfricaGates\Controllers\OrgDashboardController::class.':acceptStand');
        // A vendor files their own certificates. The alternative — emailing them to an
        // administrator — makes the eligibility check dishonest, because an application
        // marked incomplete may just be one whose insurance is sitting unread in an inbox.
        $g->post('/org/document', \AfricaGates\Controllers\OrgDashboardController::class.':uploadDocument');

        // ── PHOTOGRAPHS OF WHAT A VENDOR SELLS ──────────────────────────────
        //
        // Three writes and no read. The form promises nothing is published while the call
        // is running, and a photograph is a file on a web server — so there is no route
        // that serves one. The vendor's dashboard and the admin screens already hold the
        // rows; until an offer is accepted there is no public reader, and the way to have
        // no public reader is to write none.
        $g->post  ('/org/stands/{application:[0-9]+}/photos',                \AfricaGates\Controllers\StandPhotoController::class.':add');
        $g->delete('/org/stands/{application:[0-9]+}/photos/{photo:[0-9]+}', \AfricaGates\Controllers\StandPhotoController::class.':remove');
        $g->post  ('/org/stands/{application:[0-9]+}/photos/order',          \AfricaGates\Controllers\StandPhotoController::class.':order');
        // ── THE CATALOGUE ────────────────────────────────────────────────────
        //
        // What this vendor sells, as rows. The stand application's one free-text paragraph
        // is still there and is still the right record of what they said when they applied;
        // this is what they sell NOW, and it is what makes "this is a food trader" a fact
        // the category quota can count rather than a reading somebody has to make.
        $g->post('/org/item',                    \AfricaGates\Controllers\OrgDashboardController::class.':saveItem');
        $g->post('/org/item/{id:[0-9]+}',        \AfricaGates\Controllers\OrgDashboardController::class.':saveItem');
        $g->post('/org/item/{id:[0-9]+}/delete', \AfricaGates\Controllers\OrgDashboardController::class.':deleteItem');
        $g->post('/org/item/{id:[0-9]+}/show',   \AfricaGates\Controllers\OrgDashboardController::class.':toggleItem');
        // How their own donation page looks. We provide the donation service; the look
        // belongs to whoever is doing the asking.
        $g->post('/org/brand',                   \AfricaGates\Controllers\OrgDashboardController::class.':saveBrand');

        // ── A PARTNER ORGANISATION'S OWN APPEAL ──────────────────────────────
        //
        // Registered LAST so every fixed path above wins — and the pattern additionally
        // excludes those words by name, because route order is the kind of invariant that
        // survives until somebody tidies the file and a partner called "success" silently
        // takes over the thank-you page.
        //
        // The exclusion list is BUILT from GivingUrl::RESERVED rather than typed, so it
        // cannot drift from the list PartnerOrg refuses at slug-minting time. Two lists of
        // reserved words is how one of them comes to be missing the word that matters.
        $reservedGiving = implode('$|', \AfricaGates\Support\GivingUrl::RESERVED) . '$';

        // The season's gift shop, by a name a flyer can carry. 302, never 301: next season
        // it points at a different appeal, and a browser keeps a 301 for ever. With nothing
        // featured (or the appeal closed) it lands on Love Exchange itself, not a 404 —
        // whoever typed it off a poster is owed the programme, not an error.
        $g->get('/love-exchange/christmas', fn($req, $res) => $res
            ->withHeader('Location', \AfricaGates\Services\GiftShop::featuredUrl() ?? '/love-exchange')
            ->withStatus(302));
        $g->get('/giving/{slug:(?!' . $reservedGiving . ')[a-z0-9][a-z0-9-]{1,118}}',
                DonationController::class.':page');
        // A specific appeal inside that organisation. Two segments, because a campaign slug
        // is only unique WITHIN an organisation — one flat namespace would make two charities
        // running a "school-roof" appeal collide, and a collision here sends money to the
        // wrong charity.
        $g->get('/giving/{slug:(?!' . $reservedGiving . ')[a-z0-9][a-z0-9-]{1,118}}/{campaign:[a-z0-9][a-z0-9-]{1,118}}',
                DonationController::class.':page');
        $g->get('/giving/{slug:(?!' . $reservedGiving . ')[a-z0-9][a-z0-9-]{1,118}}/{campaign:[a-z0-9][a-z0-9-]{1,118}}/video',
                \AfricaGates\Controllers\ShareVideoController::class.':campaign');

        // ── AND EVERY OLDER PATH, PERMANENTLY ────────────────────────────────
        //
        // Not a tidy-up. `/donate` is on receipts, in sent email, in other people's
        // websites and in search results; `/donate/giving/{token}` is a donor's link for
        // STOPPING a monthly gift, printed in receipts that have already gone out. A donor
        // who cannot easily stop is not a supporter, they are a dispute waiting for a quiet
        // month — so that one has to answer for as long as those receipts exist.
        //
        // 301 for a GET so browsers and search engines stop asking. 308 for a POST, not
        // 301 or 302: those are downgraded to GET by every browser, which would silently
        // drop a donor's amount and land them on the giving page with an empty form and no
        // idea why. 308 preserves the method and the body, so a stale page still checks
        // out. The CSRF token rides along in that body and is still valid.
        //
        // The query string is carried on every one of these — losing it drops the `?ref=`
        // a gateway appends to a callback, and the `?give=` that explains a refusal.
        //
        // ── THE RETURNED CLOSURE MAY NOT BE `static`, AND IT IS A 500 ────────
        //
        // Slim resolves every route handler through `CallableResolver::bindToContainer()`,
        // which calls `$callable->bindTo($this->container)` on any Closure. `bindTo` on a
        // STATIC closure cannot work — there is no `$this` to bind — so PHP emits
        // "Cannot bind an instance to a static closure" as a WARNING and the call returns
        // NULL. Slim then hands that null on as the route's callable, and the request dies
        // with a 500.
        //
        // THE WARNING IS NOT THE COST, AND THAT IS WHY THIS COMMENT IS LONG. It was first
        // read here as log noise — "nothing uses `$this`, so the warning bought nothing and
        // cost a line in the error log per hit" — which is the natural reading and is wrong
        // in the one way that matters: every one of these paths was answering 500. Measured
        // by dispatching the whole route table: EIGHTEEN verb-path pairs, not seven.
        // `/donate` and `/gift`, the `/apply`, `/redirect`, `/callback` and `/success`
        // under each, the partner-appeal slugs, and `/donate/giving/{token}` — the link a
        // donor follows to stop a monthly gift.
        //
        // These redirects are permanent rather than a tidy-up for the reason stated above:
        // twenty-two files link to `/donate`, and the manage link is printed in receipts
        // already sent. So the failure landed on people following a link this platform
        // sent them.
        //
        // Nothing points at it: a warning rather than an error, a 500 rendered as the
        // site's own error page, and a server log naming a line in a vendor file with no
        // mention of which route. The OUTER closure may stay static — it is a factory and
        // never reaches the resolver — and `static fn` is correct in dozens of other places
        // in this file, all of them helpers called from inside a handler.
        // `RouteTableIntegrityTest::test_no_route_handler_is_a_static_closure` holds the
        // rule for the whole table rather than for these eighteen.
        $bounce = static function (callable $to, int $code) {
            return function ($req, $res, array $args = []) use ($to, $code) {
                $qs  = $req->getUri()->getQuery();
                $url = $to($args);
                return $res->withHeader('Location', $url . ($qs !== '' ? '?' . $qs : ''))
                           ->withStatus($code);
            };
        };
        $GU = \AfricaGates\Support\GivingUrl::class;

        foreach (['/donate', '/gift'] as $old) {
            $g->get($old, $bounce(static fn (): string => $GU::page(), 301));
            $g->post($old, $bounce(static fn (): string => $GU::page(), 308));
            $g->get($old . '/apply',    $bounce(static fn (): string => $GU::apply(), 301));
            $g->post($old . '/apply',    $bounce(static fn (): string => $GU::apply(), 308));
            $g->get($old . '/redirect', $bounce(static fn (): string => $GU::redirect(), 301));
            // `success` and `callback` keep their query string through $bounce, which is
            // the whole of what they carry — a bare /giving/success has no reference to
            // look up and says so.
            $g->get($old . '/callback', $bounce(static fn (): string => $GU::BASE . '/callback', 301));
            $g->get($old . '/success',  $bounce(static fn (): string => $GU::BASE . '/success', 301));
        }

        // The donor's stop button, at the path the receipts print. Registered before the
        // `{slug}` bounce below, because a 32-character hex token also matches the slug
        // pattern — and a donor sent to a partner appeal instead of their cancellation
        // page is the exact failure this link exists to prevent.
        $g->get('/donate/giving/{token:[a-f0-9]{32}}',
                 $bounce(static fn (array $a): string => $GU::manage((string) $a['token']), 301));
        $g->post('/donate/giving/{token:[a-f0-9]{32}}/stop',
                 $bounce(static fn (array $a): string => $GU::stop((string) $a['token']), 308));

        // A partner's appeal at either old prefix. Registered after the fixed paths above
        // for the same reason the canonical ones are.
        foreach (['/donate', '/gift'] as $old) {
            $g->get($old . '/{slug:(?!' . $reservedGiving . ')[a-z0-9][a-z0-9-]{1,118}}',
                    $bounce(static fn (array $a): string => $GU::org((string) $a['slug']), 301));
            $g->get($old . '/{slug:(?!' . $reservedGiving . ')[a-z0-9][a-z0-9-]{1,118}}/{campaign:[a-z0-9][a-z0-9-]{1,118}}',
                    $bounce(static fn (array $a): string
                        => $GU::org((string) $a['slug'], (string) $a['campaign']), 301));
        }
        // (Paid-voting routes are registered above, before /vote/{program}.)
        // Admin-editable legal/policy docs (gates_legal_docs via LegalService).
        // Content is no longer hardcoded; a missing/unpublished doc → 404.
        // /cookies' own state (the old `$cookieControl` panel) is not built here any more:
        // the consent state is CookiePrefs::state(), primed for every request by
        // VisitTrackingMiddleware and read by the layout through `consent()`, so the page,
        // the notice and the preferences sheet cannot describe one visitor two ways. The
        // page itself (DocPage, `doc=cookies`) is Phase 9's.
        $legalRender = function($req,$res,string $slug) use ($tv){
            $doc = \AfricaGates\Services\LegalService::get($slug);
            if (!$doc) return $res->withStatus(404);

            $L     = \AfricaGates\Services\LegalDocument::class;
            // One answer to "where does this document live" (LegalService::path()): the
            // canonical URL, the citation and both downloads all read it, so a document under
            // /legal/{slug} no longer cites itself at an address that 404s.
            $path  = \AfricaGates\Services\LegalService::path($slug);
            $url   = \AfricaGates\Support\SiteUrl::base($req) . $path;
            $today = date('Y-m-d');
            $eff   = $L::effectiveDate($doc);

            // DocPage (Phase 9): the body arrives already cut into its numbered sections,
            // from the same walk that anchors it — so a contents entry and the heading it
            // jumps to cannot disagree. The .txt and .md are built from the same body.
            $cut = $L::sections($doc);

            return $tv($req)->render($res,'pages/legal.twig',[
                'page_title'=>$doc['title'].' — Africa GATES',
                'meta_description'=>'The '.$doc['title'].' for Africa GATES — the continental Cultural Power Index recognising African excellence.',
                'gates_page'=>'legal',
                'legal_doc'=>$doc,
                'legal_tabs'=>\AfricaGates\Services\LegalService::published(),
                'doc_lead'=>$cut['lead'],
                'doc_sections'=>$cut['sections'],
                'doc_read_minutes'=>$L::readMinutes($doc),
                'doc_contact'=>$L::contact($doc),
                'doc_author'=>$L::AUTHOR,
                'doc_publisher'=>$L::PUBLISHER,
                'doc_effective'=>$eff,
                'doc_url'=>$url,
                'doc_citations'=>$L::citations($doc, $url, $today),
                'doc_file_stem'=>$L::fileStem($doc),
                'doc_txt_url'=>$path.'/download/txt',
                'doc_md_url'=>$path.'/download/md',
            ]);
        };

        /**
         * A legal document as a file.
         *
         * Same two formats and the same `Content-Disposition: attachment` as the
         * philosophy, from the same body the page renders. A policy is the document
         * people most reasonably want to keep a copy of, and "keep a copy" has to mean
         * the copy they were actually shown.
         */
        $legalFile = function($req,$res,string $slug,string $fmt){
            $doc = \AfricaGates\Services\LegalService::get($slug);
            if (!$doc) return $res->withStatus(404);

            $L    = \AfricaGates\Services\LegalDocument::class;
            $url  = \AfricaGates\Support\SiteUrl::base($req) . \AfricaGates\Services\LegalService::path($slug);
            $body = $fmt === 'md' ? $L::markdown($doc, $url) : $L::plainText($doc, $url);

            $res->getBody()->write($body);
            return $res
                ->withHeader('Content-Type', $fmt === 'md' ? 'text/markdown; charset=utf-8' : 'text/plain; charset=utf-8')
                ->withHeader('Content-Disposition', 'attachment; filename="'.$L::fileStem($doc).'.'.$fmt.'"')
                // Revised rarely, and the Copy button fetches the .txt on every click.
                ->withHeader('Cache-Control', 'public, max-age=3600');
        };

        // Love Exchange: give what you have, receive what you need. A need is checked at a
        // Love Station near the person and closed only by their thank-you. Pilot: Alimosho,
        // Lagos. A module (src/LoveExchange): every route is declared in its own Routes class.
        \AfricaGates\LoveExchange\Routes::publicRoutes($g);
        \AfricaGates\LoveExchange\Routes::stationRoutes($g);

        // The legal directory: every document, grouped by who it is for, each with the one
        // question it answers (LegalService::directory()). Before it there was no page that
        // listed them, so a reader had to know a document's name to find it.
        $g->get('/legal', function($req,$res) use ($tv){
            return $tv($req)->render($res, 'pages/legal-index.twig', [
                'page_title' => 'Legal — Africa GATES',
                'meta_description' => 'Every Africa GATES policy in one place: terms, privacy, cookies, refunds, advertising and trading terms.',
                'gates_page' => 'legal',
                'groups' => \AfricaGates\Services\LegalService::directory(),
            ]);
        });
        $g->get('/privacy', fn($req,$res)=>$legalRender($req,$res,'privacy'));
        $g->get('/terms',   fn($req,$res)=>$legalRender($req,$res,'terms'));
        // Downloads. Declared BEFORE the {slug} routes below, because Slim's default
        // placeholder matches any run of non-slash characters — `/legal/{slug}` would
        // happily swallow `privacy.txt` as a slug and render the page instead of
        // serving the file.
        // Extensionless first — see the note on /philosophy/download for why an
        // extension-shaped URL is the wrong thing to depend on. Declared ahead of
        // /terms/{slug} and /legal/{slug} so "download" cannot be read as a slug.
        $g->get('/terms/download/{fmt:txt|md}',   fn($req,$res,$args)=>$legalFile($req,$res,'terms',(string)$args['fmt']));
        $g->get('/privacy/download/{fmt:txt|md}', fn($req,$res,$args)=>$legalFile($req,$res,'privacy',(string)$args['fmt']));
        $g->get('/cookies/download/{fmt:txt|md}', fn($req,$res,$args)=>$legalFile($req,$res,'cookies',(string)$args['fmt']));
        $g->get('/legal/{slug}/download/{fmt:txt|md}', fn($req,$res,$args)=>$legalFile($req,$res,strtolower((string)($args['slug']??'')),(string)$args['fmt']));
        $g->get('/privacy.txt', fn($req,$res)=>$legalFile($req,$res,'privacy','txt'));
        $g->get('/privacy.md',  fn($req,$res)=>$legalFile($req,$res,'privacy','md'));
        $g->get('/terms.txt',   fn($req,$res)=>$legalFile($req,$res,'terms','txt'));
        $g->get('/terms.md',    fn($req,$res)=>$legalFile($req,$res,'terms','md'));
        $g->get('/cookies.txt', fn($req,$res)=>$legalFile($req,$res,'cookies','txt'));
        $g->get('/cookies.md',  fn($req,$res)=>$legalFile($req,$res,'cookies','md'));
        $g->get('/legal/{slug}.txt', fn($req,$res,$args)=>$legalFile($req,$res,strtolower((string)($args['slug']??'')),'txt'));
        $g->get('/legal/{slug}.md',  fn($req,$res,$args)=>$legalFile($req,$res,strtolower((string)($args['slug']??'')),'md'));
        $g->get('/legal/{slug}', fn($req,$res,$args)=>$legalRender($req,$res,strtolower((string)($args['slug']??''))));
        // Per-programme terms (admin-editable). Unknown slug falls back to the general terms.
        // Per-programme terms (DocPage `doc=programme-terms`, Phase 9). The text is the
        // version in force from AwardTerms — the one reader of gates_award_terms — with its
        // number, effective date and changelog, because "which words did I agree to?" is the
        // question every dispute arrives with. Unknown slug falls back to the general terms.
        $g->get('/terms/{slug}', function($req,$res,$args) use ($tv){
            $p = \Illuminate\Database\Capsule\Manager::table('gates_award_programmes')->where('slug',(string)($args['slug']??''))->where('is_active',1)->first();
            if (!$p) return $res->withHeader('Location','/terms')->withStatus(302);
            $L     = \AfricaGates\Services\LegalDocument::class;
            $cur   = \AfricaGates\Services\AwardTerms::current((int) $p->id);
            $url   = \AfricaGates\Support\SiteUrl::base($req) . '/terms/' . $p->slug;
            $host  = \AfricaGates\Support\ProgrammeHost::forProgramme((int) $p->id);
            // Cut and sanitised by the same walk as every policy, so the contents and the
            // headings cannot disagree and an operator's markup is held to the same tag set.
            $doc   = $cur ? ['slug' => 'terms-' . $p->slug, 'title' => $p->title,
                             'body_html' => $cur['body'], 'updated_at' => $cur['effective_at']] : null;
            $cut   = $doc ? $L::sections($doc) : ['lead' => '', 'sections' => []];
            $by    = $host['name'] ?? $L::AUTHOR;
            return $tv($req)->render($res,'pages/programme-terms.twig',[
                'page_title'=>$p->title.' — Terms — Africa GATES',
                'meta_description'=>'The terms for the '.$p->title.' programme on Africa GATES — eligibility, voting and nomination rules.',
                'gates_page'=>'legal',
                'programme'=>['title' => (string) $p->title, 'slug' => (string) $p->slug],
                'terms'=>$cur,
                'terms_log'=>$cur ? \AfricaGates\Services\AwardTerms::history((int) $p->id) : [],
                'doc_lead'=>$cut['lead'],
                'doc_sections'=>$cut['sections'],
                'doc_author'=>$by,
                'doc_url'=>$url,
                'doc_citations'=>$cur ? \AfricaGates\Support\Citation::formats([
                    'title' => $p->title . ' terms', 'author' => $by, 'publisher' => $L::PUBLISHER,
                    'version' => (string) $cur['version'], 'published' => substr($cur['effective_at'], 0, 10),
                    'updated' => substr($cur['effective_at'], 0, 10), 'url' => $url, 'key' => 'terms-' . $p->slug,
                ]) : [],
            ]);
        });
        $g->get('/cookies', fn($req,$res)=>$legalRender($req,$res,'cookies'));

        /**
         * The nominee's own answer — /n/confirm/{token}
         *
         * A short path on purpose: it travels inside a 160-character SMS beside a
         * sentence that has to explain itself to somebody who did not ask to be
         * contacted, and every character of path is one not available to the
         * explanation.
         *
         * The token is constrained to its exact shape, so a probe for
         * `/n/confirm/../../something` never reaches the handler and a mistyped link
         * is a 404 from the router rather than a database lookup on rubbish.
         */
        $nomineeConfirm = new \AfricaGates\Controllers\NomineeConfirmController(
            $container->get(\Slim\Views\Twig::class));

        /**
         * The challenge pages. One template renders every challenge, and every word
         * on them comes from `ChallengeCopy` — the ported design function — so a card,
         * a strip and the full page can never promise different prizes.
         *
         * `/challenges` is not in the design pack and is built in the house card
         * idiom: the handoff puts "Challenges" under Participate in the mega menu
         * while one is open, and a nav entry needs somewhere to land. A menu item
         * pointing at nothing is this codebase's oldest fault.
         */
        $challenges = new \AfricaGates\Controllers\ChallengeController(
            $container->get(\Slim\Views\Twig::class));

        $g->get('/challenges', fn($req, $res) => $challenges->index($req, $res));
        $g->get('/challenges/{slug:[a-z0-9-]{1,160}}',
            fn($req, $res, $args) => $challenges->show($req, $res, $args));
        // Joining is a POST: it writes the entry `attachNomination()` counts against.
        $g->post('/challenges/{slug:[a-z0-9-]{1,160}}/join',
            fn($req, $res, $args) => $challenges->join($req, $res, $args));

        /**
         * The 1080x1080 share graphic — /challenges/{slug}/flier.png
         *
         * Public, because the point of it is that an entrant posts it. It carries only
         * what the page already says: the kicker, the campaign's own lines, who wins, the
         * prize, what qualifies, and the date it closes.
         * A draft or cancelled challenge has no flier for the same reason it has no
         * page — it would be publishing an offer nobody approved.
         */
        $g->get('/challenges/{slug:[a-z0-9-]{1,160}}/flier.png',
            function ($req, $res, $args) {
                $c = \AfricaGates\Services\ChallengeService::bySlug((string) $args['slug']);

                if (!$c || in_array($c->status, ['draft', 'cancelled'], true)) {
                    return $res->withStatus(404);
                }

                // The host's mark sits beside ours on the flier, resolved from the
                // challenge's scopes exactly as the page resolves it.
                $host = \AfricaGates\Support\ProgrammeHost::forScopes(
                    \AfricaGates\Services\ChallengeService::scopeIds($c, 'award_cycle'),
                    \AfricaGates\Services\ChallengeService::scopeIds($c, 'category'));
                $png = \AfricaGates\Services\ChallengeFlier::png((array) $c, [
                    'claimed'   => \AfricaGates\Services\ChallengeService::claimed((int) $c->id),
                    'host_logo' => (string) ($host['logo'] ?? ''),
                ]);

                // GD or FreeType missing is a 503, not a broken image: an empty square
                // posted to a timeline is worse than a download that plainly failed.
                if ($png === null) return $res->withStatus(503);

                $res->getBody()->write($png);

                return $res->withHeader('Content-Type', 'image/png')
                    ->withHeader('Cache-Control', 'public, max-age=900')
                    ->withHeader('Content-Disposition',
                        'inline; filename="' . $args['slug'] . '-flier.png"');
            });

        $g->get('/n/confirm/{token:[a-f0-9]{40}}',
            fn($req, $res, $args) => $nomineeConfirm->show($req, $res, $args));
        $g->post('/n/confirm/{token:[a-f0-9]{40}}',
            fn($req, $res, $args) => $nomineeConfirm->answer($req, $res, $args));

        /**
         * POST /cookies/choice — the answer, from the notice, the preferences sheet or /cookies.
         *
         * ── A FORM POST, WITH NO JAVASCRIPT ANYWHERE IN THE PATH ─────────────
         *
         * A privacy control that needs scripts is a privacy control missing for exactly the
         * people most likely to have switched them off. So this is a plain POST that sets a
         * cookie and redirects (303), and it is the ONLY writer of `ag_consent` — see
         * CookiePrefs::write(). `answer` is `all`, `essential`, `save` (with a `1` per
         * switched-on category) or `choose`; anything else is read as `essential`, because a
         * request we could not understand about whether somebody agreed is one in which they
         * did not (CookiePrefs::fromPost()).
         *
         * `choose` stores NOTHING: it is the notice's third button, which without a script
         * has to reach the preferences sheet somehow. It sends the visitor back to the page
         * they were on with `#ag-consent`, which the sheet answers with `:target` — a
         * fragment, so nothing about it is stored or logged, and the notice stays up because
         * nothing was answered.
         *
         * ── THE LANGUAGE COOKIE FOLLOWS THE ANSWER AT ONCE ───────────────────
         *
         * `ag_lang` is persistent only with Preferences. A visitor who chose French before
         * answering has a session cookie; saying yes now makes it a year, saying no makes a
         * year-long one a session cookie again. Re-written here, on the same response, so
         * the Preferences switch changes what is on the device the moment it is pressed
         * rather than the next time somebody happens to pick a language.
         */
        $g->post('/cookies/choice', function($req,$res){
            $P    = \AfricaGates\Services\CookiePrefs::class;
            $b    = (array) ($req->getParsedBody() ?? []);

            // Re-validated here and not trusted from the field: a hidden input is something
            // anybody can edit, and this value ends up in a Location header — see
            // CookiePrefs::safeReturn(), which refuses `//host` as well as an absolute URL.
            $back = $P::safeReturn((string) ($b['return'] ?? '/'));

            if (strtolower(trim((string) ($b['answer'] ?? ''))) === 'choose') {
                return $res->withHeader('Location', $back . '#ag-consent')->withStatus(303);
            }

            $answers = $P::fromPost($req, $b);
            $res     = $P::write($res, $answers, isset($req->getCookieParams()[$P::LEGACY]));

            $lang = (string) ($req->getCookieParams()[\AfricaGates\Support\Languages::COOKIE] ?? '');
            if (\AfricaGates\Support\Languages::supported($lang)) {
                $res = \AfricaGates\Support\Languages::apply($res, $lang,
                    $P::allows($req, $P::PREFERENCES, $answers));
            }

            // So the page can confirm it heard. A control that changes nothing you can see
            // is a control people press twice. The words are the layout's, chosen by key.
            $all = true; $none = true;
            foreach ($P::OPTIONAL as $c) {
                if (!$P::offered($c)) continue;
                if ($answers[$c] === true) $none = false; else $all = false;
            }
            $_SESSION['consent_saved'] = $P::signal($req) !== null && !$none ? 'signal'
                : ($none ? 'essential' : ($all ? 'all' : 'mine'));

            return $res->withHeader('Location', $back)->withStatus(303);
        });
        // Its own path as well as /legal/refunds. This is the page somebody looks for while
        // deciding whether to pay, and while holding a receipt they want reversed — both
        // times by guessing the URL or following a footer link, neither of which finds a
        // document buried a level down.
        $g->get('/refunds', fn($req,$res)=>$legalRender($req,$res,'refunds'));
        // The trading terms a stand vendor agrees to when they accept a pitch. Its own path
        // because it is LINKED FROM the acceptance screen and from the offer email, and a
        // trader who wants to read it before pressing the button should not have to find it
        // under a footer heading called Legal.
        $g->get('/vendor-terms', fn($req,$res)=>$legalRender($req,$res,'vendor-terms'));
        // Their own downloads, beside the page: the document toolbar offers `/<slug>/download/…`
        // for every legal page, and these two were the only ones it 404'd on (Phase9PagesTest).
        $g->get('/refunds/download/{fmt:txt|md}',      fn($req,$res,$args)=>$legalFile($req,$res,'refunds',(string)$args['fmt']));
        $g->get('/vendor-terms/download/{fmt:txt|md}', fn($req,$res,$args)=>$legalFile($req,$res,'vendor-terms',(string)$args['fmt']));
        // ── THE PAGE HAS TO READ THE ENGINE, NOT REMEMBER IT ─────────────────
        //
        // These numbers were prose. The route passed no data at all, so
        // "45% public + 55% judges" was a sentence somebody typed, and
        // RuleEngine lets an operator change the real weights per programme
        // and per cycle. The two could drift apart with nothing to notice —
        // and of all the pages on this site, the METHODOLOGY page is the one
        // that must not describe a system the code is not running.
        //
        // Read from the same RuleEngine the scorer uses, so the published
        // claim cannot become false without the published claim changing.
        //
        // ── AND WHY IT IS A CLOSURE ─────────────────────────────────────────
        //
        // Three routes now publish this document — the article, the .txt and the
        // .md — and a download that disagrees with the page it came from is worse
        // than no download at all. Resolving the figures ONCE, here, is what makes
        // "the download is the page" true by construction rather than by care.
        $integrityFigures = static function (): array {
            $rules = new \AfricaGates\Services\RuleEngine();
            $w     = $rules->weights();
            $eff   = $rules->effective();

            // The community-return figures, shaped for publishing by the service that
            // enforces them — the same call the Help Centre articles make, so the
            // summary here and the deep dive there cannot format one setting two ways.
            $ret = \AfricaGates\Services\CommunityReturnService::displayRules($eff);

            return [
                'community_pct'    => (int) round($w['community'] * 100),
                'judge_pct'        => (int) round($w['judge'] * 100),
                'paid_cap_pct'     => (int) ($eff['max_paid_weight_pct'] ?? 50),
                // The cap's floor, from the constant that enforces it: "up to 50% of other
                // support" alone is false for a nominee with none, who may still hold ten.
                'bonus_floor'      => \AfricaGates\Services\BonusVoteService::MIN_BONUS_CAP,
                // What a contribution does to the community half, from the one resolver the
                // ballot and the award page use — never a typed claim (AUDIT 2026-10-05 #10).
                'paid_sentence'    => \AfricaGates\Services\PaidVoteCopy::sentence(),
                'min_judges'       => (int) ($eff['min_judges_per_nominee'] ?? 2),
                'fraud_block'      => (int) ($eff['fraud_block'] ?? 80),
                'fraud_flag'       => (int) ($eff['fraud_flag'] ?? 60),
                'fraud_monitor'    => (int) ($eff['fraud_monitor'] ?? 30),
                'return_on'        => $ret['on'],
                // WHY it is off, not just that it is. The section prints a different
                // note for "the share is 0%" than for "this site sells no votes", and
                // a template deriving that itself would be a second reader of a
                // setting the service already resolves.
                'return_off_reason'=> $ret['off_reason'],
                // The house rule in one sentence, whatever its model, or that none is running.
                'return_sentence'  => $ret['sentence'],
                // The withdrawal terms, from the resolver the withdrawals use — never typed
                // into the page. No edition's rule: each award publishes its own.
                'return_terms'     => \AfricaGates\Services\CommunityReturnWithdrawals::terms($eff),
            ];
        };

        /**
         * The philosophy document as a file.
         *
         * Two formats because the two audiences want different things: `.md` keeps the
         * headings and quotes for anyone republishing or quoting it, `.txt` is what
         * pastes cleanly into an email or a court filing. Both come from the same
         * structure as the page, so there is no third copy to fall out of date.
         *
         * `Content-Disposition: attachment` is the point of the route — a browser that
         * renders Markdown inline would give the Download button nothing to download.
         */
        $integrityFile = static function ($req, $res, string $fmt) use ($integrityFigures) {
            $doc  = \AfricaGates\Services\CommunityVotingPhilosophy::class;
            $figs = $integrityFigures();
            $url  = \AfricaGates\Support\SiteUrl::base($req) . $doc::PATH;

            $body = $fmt === 'md'
                ? $doc::markdown($figs, $url)
                : $doc::plainText($figs, $url);

            $res->getBody()->write($body);
            return $res
                ->withHeader('Content-Type', $fmt === 'md'
                    ? 'text/markdown; charset=utf-8'
                    : 'text/plain; charset=utf-8')
                ->withHeader(
                    'Content-Disposition',
                    'attachment; filename="' . $doc::fileStem() . '.' . $fmt . '"'
                )
                // The document changes only when an operator changes a programme
                // setting, so an hour of caching is safe and keeps the Copy button
                // (which fetches the .txt) off the database on every click.
                ->withHeader('Cache-Control', 'public, max-age=3600');
        };
        // ── EXTENSIONLESS FIRST, DOTTED AS AN ALIAS ─────────────────────────
        //
        // `/philosophy.txt` was the only address, and it was reported as not working
        // on the live host while serving fine locally. An extension-shaped URL is at
        // the mercy of the web server before PHP ever sees it: MultiViews and
        // mod_negotiation, static-file handlers, and this project's own root
        // .htaccess — which denies whole extension classes by FilesMatch and remaps
        // everything into public/ — all get a say. None of that is visible from here,
        // and none of it can touch a path with no extension.
        //
        // So the canonical download paths have no extension. The dotted ones stay
        // registered because they have been published in the deploy notes and may
        // already be shared, and because if they DO work on a given host there is no
        // reason to break them.
        $g->get('/philosophy/download/{fmt:txt|md}', fn($req, $res, $args) => $integrityFile($req, $res, (string) $args['fmt']));
        $g->get('/philosophy.txt', fn($req, $res) => $integrityFile($req, $res, 'txt'));
        $g->get('/philosophy.md',  fn($req, $res) => $integrityFile($req, $res, 'md'));
        // The document lived at /integrity until it earned its own page. Anything
        // already published — a citation, a shared link, a saved download — must keep
        // resolving, so the old addresses redirect permanently rather than 404.
        $g->get('/integrity.txt', fn($req, $res) => $res->withHeader('Location', '/philosophy.txt')->withStatus(301));
        $g->get('/integrity.md',  fn($req, $res) => $res->withHeader('Location', '/philosophy.md')->withStatus(301));

        /**
         * The philosophy, in full.
         *
         * /integrity carries the précis and links here; this page carries the argument.
         * Splitting them is what stopped sixteen sections of Ubuntu sitting between a
         * reader arriving from a ballot and the answer to "how is a winner decided".
         */
        // ── THE STYLE PAGE ──────────────────────────────────────────────────
        //
        // Phase 1 of the redesign: every token and every base component, in every
        // state, rendered through the REAL layout so the cascade it specimens is
        // the cascade that ships. Somebody building a later phase reads this
        // rather than three stylesheets.
        //
        // Dev only, and gated on APP_ENV rather than on a token: there is nothing
        // secret on it, and a token would mean the one page whose whole job is to
        // be looked at needs a credential to look at. 404 rather than 403 in
        // production, so it is not discoverable either.
        $g->get('/_dev/ui', function ($req, $res) use ($tv) {
            if (\AfricaGates\Support\Env::get('APP_ENV', 'production') === 'production') {
                return $res->withStatus(404);
            }
            // `?bar=root` draws the ROOT app bar instead of the child one, and `?flow=1`
            // drops the tab bar as a flow page does — so every prop combination of the
            // shared chrome (Phase 2) can be walked on this one dev page.
            $q = $req->getQueryParams();
            $vars = [
                'page_title'  => 'Tokens & base components',
                'meta_robots' => 'noindex, nofollow',
            ];
            if (($q['bar'] ?? '') === 'root') {
                $vars['app_bar'] = ['variant' => 'root', 'title' => 'Base components'];
                $vars['tab'] = 'discover';
            }
            if (($q['flow'] ?? '') === '1') $vars['flow_page'] = true;
            // `?sticky=1`: a flow page with a mock bottom action bar (Phase 3), the bar Gee
            // must clear at 108px.
            if (($q['sticky'] ?? '') === '1') { $vars['flow_page'] = true; $vars['mock_sticky'] = true; }
            return $tv($req)->render($res, 'pages/dev-ui.twig', $vars);
        });

        // ── THE CELEBRATION SHOWCASE (Phase 3) ──────────────────────────────
        //
        // One celebration per load, chosen by `?kind=&size=&layout=`, so every prop
        // combination of Celebration.dc.html can be screenshotted at every width — and
        // with no query, an index of all twenty. Dev only, 404 in production, like
        // /_dev/ui above.
        //
        // It does NOT bypass the decision. `win` asks Services\Celebration about the
        // newest released, decided award in THIS database — the same question a result
        // page asks — and where there is none the partial draws nothing and the page says
        // why. A showcase that celebrated a winner the database does not hold would be a
        // second path into the one moment the guard exists for.
        $g->get('/_dev/celebration', function ($req, $res) use ($tv) {
            if (\AfricaGates\Support\Env::get('APP_ENV', 'production') === 'production') {
                return $res->withStatus(404);
            }
            $q      = $req->getQueryParams();
            $kinds  = \AfricaGates\Services\Celebration::KINDS;
            $kind   = in_array($q['kind'] ?? '', $kinds, true) ? (string) $q['kind'] : '';
            $size   = in_array($q['size'] ?? '', \AfricaGates\Services\Celebration::SIZES, true) ? (string) $q['size'] : 'full';
            $layout = in_array($q['layout'] ?? '', ['phone', 'desktop'], true) ? (string) $q['layout'] : 'auto';

            $award = null;
            try {
                foreach (\Illuminate\Database\Capsule\Manager::table('gates_award_categories as c')
                    ->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
                    ->whereIn('cy.status', \AfricaGates\Services\PublicResults::RELEASED)
                    ->orderByDesc('c.id')->limit(20)->pluck('c.id') as $cid) {
                    $r = \AfricaGates\Services\PublicResults::category((int) $cid);
                    if ($r !== null && $r['held'] === null && !empty($r['winner'])) { $award = $r; break; }
                }
            } catch (\Throwable) {
                $award = null;
            }

            return $tv($req)->render($res, 'pages/dev-celebration.twig', [
                'page_title'  => 'Celebrations',
                'meta_robots' => 'noindex, nofollow',
                'kind' => $kind, 'size' => $size, 'layout' => $layout,
                'kinds' => $kinds, 'award' => $award,
                'flow_page' => true,
            ]);
        });

        // ── /offline — what the service worker shows when a page cannot be reached ──
        // (public/sw.js, 10 Nov 2026). Fetched ONCE by the worker as a signed-out visitor and
        // kept, so it carries nobody's details: no header, no tab bar, no notice, no Gee.
        // Not a page anybody navigates to, so it is noindex and in no nav.
        $g->get('/offline', function ($req, $res) use ($tv) {
            return $tv($req)->render($res->withHeader('Cache-Control', 'no-store'), 'pages/offline.twig', [
                'page_title'  => 'You’re offline — Africa GATES',
                'meta_robots' => 'noindex, nofollow',
                'seo_head'    => false,
                'hide_chrome' => true,
                'flow_page'   => true,
                'consent_off' => true,
            ]);
        });

        $g->get('/philosophy', function ($req, $res) use ($tv, $integrityFigures) {
            $doc   = \AfricaGates\Services\CommunityVotingPhilosophy::class;
            $figs  = $integrityFigures();
            $url   = \AfricaGates\Support\SiteUrl::base($req) . $doc::PATH;
            $today = date('Y-m-d');

            return $tv($req)->render($res, 'pages/philosophy.twig', $figs + [
                'page_title'       => 'The philosophy behind Africa GATES community voting',
                'meta_description' => sprintf(
                    'Why Africa GATES voting carries a token contribution, what a vote actually '
                    . 'represents, and why the public vote is deliberately limited to %d%% of the outcome.',
                    (int) $figs['community_pct']
                ),
                'og_type'          => 'article',
                'og_title'         => 'Reimagining recognition through communal spirit',
                'breadcrumbs'      => [
                    ['label' => 'Home', 'url' => '/'],
                    ['label' => 'Integrity Centre', 'url' => '/integrity'],
                    ['label' => 'Philosophy'],
                ],
                'gates_page'       => 'philosophy',
                'doc_sections'     => $doc::sections($figs),
                'doc_standfirst'   => $doc::standfirst($figs),
                'doc_title'        => $doc::TITLE,
                'doc_subtitle'     => $doc::SUBTITLE,
                'doc_author'       => $doc::AUTHOR,
                'doc_publisher'    => $doc::PUBLISHER,
                'doc_version'      => $doc::VERSION,
                'doc_published'    => $doc::PUBLISHED,
                'doc_updated'      => $doc::UPDATED,
                'doc_read_minutes' => $doc::readMinutes($figs),
                'doc_url'          => $url,
                'doc_accessed'     => $today,
                'doc_citations'    => $doc::citations($url, $today),
                'doc_file_stem'    => $doc::fileStem(),
            ]);
        });

        $g->get('/integrity', function ($req, $res) use ($tv, $integrityFigures) {
            $phil  = \AfricaGates\Services\CommunityVotingPhilosophy::class;
            $meth  = \AfricaGates\Services\MethodologyDocument::class;
            $figs  = $integrityFigures();
            $base  = \AfricaGates\Support\SiteUrl::base($req);
            $url   = $base . $meth::PATH;
            // One clock reading for the whole request: the visible "accessed" date and
            // the citation strings must not disagree because two callers each asked the
            // system what day it is.
            $today = date('Y-m-d');

            $cPct = (int) $figs['community_pct'];
            $jPct = (int) $figs['judge_pct'];

            return $tv($req)->render($res, 'pages/integrity.twig', $figs + [
                // ── SEO ──────────────────────────────────────────────────────
                // The title leads with the QUESTION people search, not with the
                // internal name of the page. Nobody types "awards integrity and
                // methodology"; they type "how is the winner decided".
                'page_title'       => 'How the Cultural Power Index is scored — Africa GATES',
                // Under 155 characters, and it states the two figures rather than
                // promising them — a description that answers gets the click that a
                // description that teases does not.
                'meta_description' => sprintf(
                    'How Africa GATES decides a winner: %d%% community votes — every vote counts, '
                    . 'free or paid — and %d%% independent judges, who never see a vote count.',
                    $cPct, $jPct
                ),
                'og_type'          => 'article',
                'og_title'         => 'How a winner is decided, and what money reaches',
                'breadcrumbs'      => [
                    ['label' => 'Home', 'url' => '/'],
                    ['label' => 'Integrity Centre'],
                ],
                'gates_page'       => 'integrity',

                // ── THE DOCUMENT ─────────────────────────────────────────────
                // Identity from MethodologyDocument: this page is its own citable
                // document, not an appendix to the philosophy, and citing it as the
                // philosophy would send a reader to the wrong title and version.
                'doc_title'        => $meth::TITLE,
                'doc_subtitle'     => $meth::SUBTITLE,
                'doc_author'       => $meth::AUTHOR,
                'doc_publisher'    => $meth::PUBLISHER,
                'doc_version'      => $meth::VERSION,
                'doc_published'    => $meth::PUBLISHED,
                'doc_updated'      => $meth::UPDATED,
                'doc_url'          => $url,
                'doc_accessed'     => $today,
                'doc_citations'    => $meth::citations($url, $today),

                // The philosophy, in précis. Same source as /philosophy, so the two
                // cannot quote different figures; see the class for why it is a
                // separate rendering rather than the first N sections.
                'doc_summary'      => $phil::summary($figs),
                // WHICH rule the prose may describe as the rule (Phase 9). RuleEngine still
                // resolves the older bases and the curved scale for reproducing announced
                // standings; a page stating `ideal` and the linear mark as plain fact while
                // either is switched on is the handbook's fault again (CLAUDE.md, template
                // variables). The template states the default's arithmetic only when it is
                // the arithmetic in force, and says so plainly when it is not.
                // The split inside the community half and the exchange rate it fixes, read
                // from the one constant the scorer uses rather than typed as "70%" and "2.33".
                'people_pct'       => (int) round(\AfricaGates\Services\CpiService::REACH_PEOPLE_SHARE * 100),
                'supporter_votes'  => rtrim(rtrim(number_format(\AfricaGates\Services\CpiService::REACH_PEOPLE_SHARE
                                        / (1 - \AfricaGates\Services\CpiService::REACH_PEOPLE_SHARE), 2), '0'), '.'),
                'rule_is_default'  => (static function (): bool {
                    $e = (new \AfricaGates\Services\RuleEngine())->effective();
                    return ($e['community_basis'] ?? \AfricaGates\Services\CpiService::BASIS_IDEAL) === \AfricaGates\Services\CpiService::BASIS_IDEAL
                        && ($e['community_scope'] ?? \AfricaGates\Services\CpiService::SCOPE_EDITION) === \AfricaGates\Services\CpiService::SCOPE_EDITION
                        && ($e['judge_scale'] ?? \AfricaGates\Services\CpiService::SCALE_LINEAR) === \AfricaGates\Services\CpiService::SCALE_LINEAR;
                })(),
                // No reading time. The philosophy can count its own words because it
                // IS its data; this page's prose is in its template, so any figure
                // here would be typed, and a typed reading time is one more number
                // that silently stops being true the next time a section is added.
                // The masthead macro omits the field when it is absent.
            ]);
        });
        $g->get('/support', fn($req,$res)=>$tv($req)->render($res,'pages/support.twig',['page_title'=>'Support & Appeals — Africa GATES','meta_description'=>'Get help with Africa GATES — the CPI, voting, nominations and your profile — and appeal any moderation decision through an independent review.','gates_page'=>'support']));
        // /signin was a non-functional mock (fake success, no auth). Retire it —
        // the real, working member sign-in is /account/login.
        $g->get('/signin',  fn($req,$res)=>$res->withHeader('Location','/account/login')->withStatus(301));
        // ── /status TELLS THE TRUTH OR SAYS IT DOES NOT KNOW ────────────────
        //
        // This route used to build its own answer inline, and the answer was fiction:
        // four components were the literal string 'Operational' with no way to report
        // anything else, and the other two checked whether an ENVIRONMENT VARIABLE NAME
        // EXISTED — which is equally true of a revoked key, a typo'd key and a key
        // belonging to somebody else's account.
        //
        // {@see SystemStatus} measures instead, from evidence the platform already
        // records, and has an honest fourth state for the things it could not check.
        $g->get('/status', function($req,$res) use ($tv, $container) {
            $st = SystemStatus::report();
            // The record answers the question the live check cannot: "was it broken
            // earlier?" A supporter whose payment failed at nine and who loads a green page
            // at noon otherwise concludes the fault was theirs.
            //
            // ONE call, four views. `timeline()` loads the snapshot log once and folds it
            // into the per-day strip, the per-component bars, the incident list and the
            // uptime figure — the alternative was four passes over ~1,340 rows on a page
            // that is loaded precisely when people suspect the site is struggling.
            $tl = SystemStatus::timeline();
            return $tv($req)->render($res,'pages/status.twig', $st + [
                'history'          => $tl['days'],
                'history_note'     => SystemStatus::historyNote($tl['days']),
                'history_days'     => SystemStatus::HISTORY_DAYS,
                'component_history'=> $tl['components'],
                'incidents'        => $tl['incidents'],
                'uptime'           => $tl['uptime'],
                'page_title'       => 'Is it working? — Africa GATES',
                'meta_description' => 'A live check of Africa GATES: voting and profiles, scheduled work, messages going out, payments, email and the AI helpers.',
                'gates_page'       => 'status',
                'status_labels'    => SystemStatus::LABELS,
                // Phase 9 (StatusPageV2): the planned-work notice from its one reader, and
                // "Get updates" only where mail can actually leave (StatusAlert::senderReady).
                'planned'          => \AfricaGates\Services\PlannedWork::current(),
                'can_subscribe'    => \AfricaGates\Services\StatusAlert::senderReady($container->get(\AfricaGates\Services\OtpService::class)),
                'subscribe_said'   => (static function (): ?string { $m = $_SESSION['status_alert_said'] ?? null; unset($_SESSION['status_alert_said']); return is_string($m) ? $m : null; })(),
            ]);
        });

        // ── "GET STATUS UPDATES" — double opt-in (Phase 9, StatusAlert) ─────────
        //
        // A plain form that posts, throttled per connection, answering the same sentence
        // whatever happened, then post/redirect/get so a refresh does not resubmit and the
        // address never lands in a URL. The confirm and stop links SHOW on GET and ACT on
        // POST: mail scanners fetch every link in a message (the newsletter's rule).
        $g->post('/status/subscribe', function($req,$res) use ($container) {
            $mailer = $container->get(\AfricaGates\Services\OtpService::class);
            if (!\AfricaGates\Services\StatusAlert::senderReady($mailer)) {
                return $res->withHeader('Location', '/status')->withStatus(303);
            }
            $ip = hash('sha256', \AfricaGates\Support\ClientIp::from($req));
            $rl = $container->get(\AfricaGates\Services\RateLimitService::class);
            if (!$rl->check($ip, 'status_alert', 10, 3600)) {
                $_SESSION['status_alert_said'] = \AfricaGates\Support\Translator::t('Too many requests from this connection in the last hour. Try again later.');
            } else {
                $r = \AfricaGates\Services\StatusAlert::want((string) (((array) $req->getParsedBody())['email'] ?? ''), $ip,
                    rtrim(\AfricaGates\Support\SiteUrl::base($req), '/'),
                    \AfricaGates\Services\Newsletter\NewsletterAudience::transport($mailer));
                $_SESSION['status_alert_said'] = \AfricaGates\Support\Translator::t($r['message']);
            }
            return $res->withHeader('Location', '/status#st-sub')->withStatus(303);
        });
        $g->map(['GET', 'POST'], '/status/alerts/{token:[a-f0-9]{32}}/{action:confirm|stop}', function($req,$res,$args) use ($tv) {
            $token = (string) $args['token']; $action = (string) $args['action'];
            $A = \AfricaGates\Services\StatusAlert::class;
            $row = $A::find($token); $done = false;
            if ($row && $req->getMethod() === 'POST') { $row = $action === 'stop' ? $A::stop($token) : $A::confirm($token); $done = true; }
            return $tv($req)->render($res->withStatus($row ? 200 : 404), 'pages/status-alert.twig', [
                'page_title'  => \AfricaGates\Support\Translator::t('Status updates') . ' — Africa GATES',
                'gates_page'  => 'status',
                'meta_robots' => 'noindex, nofollow',
                'alert'       => $row ? ['token' => (string) $row->token, 'action' => $action,
                                         'confirmed' => $row->confirmed_at !== null, 'stopped' => $row->cancelled_at !== null] : null,
                'done'        => $done,
            ])->withHeader('X-Robots-Tag', 'noindex, nofollow');
        });

        // ── THE SAME BOARD, FOR ANYTHING THAT IS NOT A PERSON ────────────────
        //
        // Every status page people are used to publishes one of these, and it is not
        // decoration: an uptime monitor cannot scrape a Twig template without breaking the
        // next time somebody moves a div, and with no shell on this host a machine-readable
        // state is the only thing an external watcher can act on. The Cloudflare Worker that
        // already drives /__cron/run is the obvious first consumer.
        //
        // `no-store`, like the page: a cached status board is the one artefact whose staleness
        // is indistinguishable from the outage it is meant to report.
        $g->get('/status.json', function($req,$res) {
            $res->getBody()->write((string) json_encode(
                SystemStatus::payload(),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
            ));
            return $res
                ->withHeader('Content-Type', 'application/json; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store')
                // So a dashboard on somebody else's origin can read it. This is public
                // information by definition — it is the page anyone can already load.
                ->withHeader('Access-Control-Allow-Origin', '*');
        });
        // Support assistant. A SEPARATE path from /support, which is the appeals
        // hub above and stays exactly as it is — registering a second '/support'
        // would have been dead code, because Slim matches the first route and the
        // assistant would never have been reachable at all.
        // ── THE VENDOR'S OWN OFFER PAGE ──────────────────────────────────────
        //
        // Fourth surface on this platform behind a token alone, after the questionnaire,
        // the interview and the claim link, and for the same reason each time: the person
        // it serves has no account, and an offer with a two-day clock cannot afford a
        // password-reset round trip for a password set six weeks ago on a phone.
        //
        // The GET shows the offer. Accepting and paying are POSTs from that page —
        // a one-click accept URL would be a state change from a GET, and a corporate mail
        // filter prefetching links would accept a pitch on somebody's behalf.
        $g->get ('/stand/{token:[a-f0-9]{48}}',          \AfricaGates\Controllers\StandOfferController::class.':page');
        $g->post('/stand/{token:[a-f0-9]{48}}/accept',   \AfricaGates\Controllers\StandOfferController::class.':accept');
        $g->post('/stand/{token:[a-f0-9]{48}}/pay',      \AfricaGates\Controllers\StandOfferController::class.':pay');
        $g->get ('/stand/{token:[a-f0-9]{48}}/redirect', \AfricaGates\Controllers\StandOfferController::class.':handoff');
        $g->get ('/stand/{token:[a-f0-9]{48}}/callback', \AfricaGates\Controllers\StandOfferController::class.':callback');

        // ── THE SUPPORT DESK IS GEE'S HELP-DESK MODE NOW (REFERENCE §8.22) ─────────
        //
        // The page is retired, not its address: it is in sent emails, help articles and the
        // assistant's own answers. 301 to the Help Centre with Gee opened in support mode,
        // keeping `q` — the four pages that hand a question over (highlight-to-ask, "No, ask
        // the assistant", a search that found nothing, the repair button on /vote/verify)
        // still arrive with it. `ref`, `topic` and `ask` travel too: the repair button sends
        // a reference and asks for the repair to run, and dropping them here would turn
        // that button into an empty composer. gee.js reads all four, and only beside
        // `gee=support`.
        $g->get('/support/assistant', function ($req, $res) {
            $keep = array_intersect_key($req->getQueryParams(), array_flip(['q', 'ref', 'topic', 'ask']));
            $keep = array_filter(array_map(static fn ($v): string => is_string($v) ? $v : '', $keep),
                static fn (string $v): bool => $v !== '');
            return $res->withHeader('Location', '/help?' . http_build_query(['gee' => 'support'] + $keep))
                       ->withStatus(301);
        });
        // Ticket threads. The page redirects a guest to sign-in; the write
        // endpoints refuse one, because a ticket is a promise to reply and a
        // reply needs a verified address.
        $g->get('/support/tickets',   SupportController::class.':tickets');
        // ── ONE TICKET, NO ACCOUNT ──────────────────────────────────────────
        //
        // The rule above is right about members and wrong about everyone else. Paid
        // voting takes an email and a card and creates no account, so the whole
        // unminted-vote incident population was given the repair tools and then no
        // way to answer the reply they got; and the claim rules require a human
        // route that works WITHOUT an account, while the assisted path routes to a
        // ticket the person could not open. A thread the requester cannot reply to
        // is a monologue.
        //
        // The link IS the verified address: it was mailed to the address on the
        // ticket and dies if that address changes. Scoped to one thread, expiring,
        // and unable to list — see TicketLinkService.
        //
        // The 64-hex pattern cannot collide with /support/tickets or any other
        // /support/… path, so registration order here is not load-bearing.
        $g->get('/support/t/{token:[a-f0-9]{64}}',        SupportController::class.':linkedThread');
        $g->post('/support/t/{token:[a-f0-9]{64}}/reply', SupportController::class.':linkedReply');

        // Ticket evidence. The ONLY way these bytes leave the server — the files
        // live outside the document root, so there is no static path to guess.
        // Access is decided per request inside the controller (staff, the member
        // who owns the ticket, or a valid thread token in `?t=`), and a refusal
        // is a 404 because confirming an attachment exists is itself a disclosure.
        $g->get('/support/attachment/{id:[0-9]+}',
                \AfricaGates\Controllers\SupportAttachmentController::class.':show');

        // Nominee page claiming. GUESTS, deliberately: the population is nominees who
        // have never had an account here, so a login wall would gate a page on having
        // the very thing the page exists to give you. Neither POST accepts a
        // destination — only an opaque channel key that must resolve to a contact
        // already on an approved nomination. See ClaimController and
        // docs/CLAIM-FAIRNESS-AND-FRAUD.md §2.
        // BEFORE /claim/{id}: "dispute" is not a number, so the patterns cannot collide
        // — but the ordering convention in this file is worth keeping.
        //
        // ── "THIS WAS NOT ME", IN ONE TAP ────────────────────────────────────
        //
        // Reached from the link in every claim notification. GET renders a confirm page
        // and POST performs the freeze, and that split is not ceremony: Gmail, Outlook
        // and every link-safety scanner FETCH the URLs in a message before a human sees
        // them, so a freeze on GET would fire automatically on a large share of honest
        // claims with nothing in the log to explain it. See ClaimDispute.
        $g->get('/claim/dispute/{token:[a-f0-9]{32}}',  ClaimController::class.':disputePage');
        $g->post('/claim/dispute/{token:[a-f0-9]{32}}', ClaimController::class.':disputeFreeze');

        $g->get('/claim/{id:[0-9]+}',          ClaimController::class.':page');
        $g->post('/claim/{id:[0-9]+}/code',    ClaimController::class.':send');
        $g->post('/claim/{id:[0-9]+}/confirm', ClaimController::class.':confirm');

        // ── THE NOMINEE'S OWN QUESTIONNAIRE ──────────────────────────────────
        //
        // Third page on this platform with a token as its whole credential, after the claim
        // link and the interview link, for the same reason each time: a nominee has no
        // account, and requiring one to describe their own work would shut out exactly the
        // population the awards exist to find.
        //
        // Uploads are their own POST: a rejected file must not cost a page of typing.
        $g->get('/my-work/{token:[a-f0-9]{32}}',         \AfricaGates\Controllers\MyWorkController::class.':page');
        $g->post('/my-work/{token:[a-f0-9]{32}}',        \AfricaGates\Controllers\MyWorkController::class.':save');
        $g->post('/my-work/{token:[a-f0-9]{32}}/upload', \AfricaGates\Controllers\MyWorkController::class.':upload');
        // ── the live interview ───────────────────────────────────────────────
        //
        // Reachable with the invite token alone, no account, which is existing doctrine for
        // this page: a nominee has none, and demanding one to describe their own work shuts
        // out exactly the people these awards exist to find.
        //
        // `switch` is a plain form post rather than JSON on purpose. It is the escape hatch
        // shown on every screen of the conversation, and an escape hatch that needs working
        // JavaScript is not one.
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview',         \AfricaGates\Controllers\MyWorkController::class.':interview');
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/switch',  \AfricaGates\Controllers\MyWorkController::class.':interviewSwitch');
        // The way back. `switch` sent a nominee to the form and nothing reversed it, so
        // pressing it once — deliberately or by accident on a phone — meant the form for the
        // rest of the cycle.
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/resume',  \AfricaGates\Controllers\MyWorkController::class.':interviewResume');
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/phase',   \AfricaGates\Controllers\MyWorkController::class.':interviewPhase');
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/amend',   \AfricaGates\Controllers\MyWorkController::class.':interviewAmend');
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/outcome', \AfricaGates\Controllers\MyWorkController::class.':interviewOutcome');
        // The interviewer's upload buttons: a file arriving and "I can't share this" each leave
        // a notice on the transcript, and `react` runs the one interviewer turn that answers it.
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/react',   \AfricaGates\Controllers\MyWorkController::class.':interviewReact');
        $g->post('/my-work/{token:[a-f0-9]{32}}/interview/decline', \AfricaGates\Controllers\MyWorkController::class.':interviewDecline');
        // Voice, both directions. `speak` returns MP3 bytes and is addressed by TURN INDEX,
        // never by text, so it cannot be used to have the platform's ElevenLabs account read
        // out a stranger's paragraph; `listen` transcribes a recording and hands the words
        // back to the PAGE for the nominee to confirm, because an answer stored against
        // somebody's name has to be one they approved.
        $g->post('/my-work/{token:[a-f0-9]{32}}/speak',  \AfricaGates\Controllers\MyWorkController::class.':speak');
        $g->post('/my-work/{token:[a-f0-9]{32}}/listen', \AfricaGates\Controllers\MyWorkController::class.':listen');
        // ── THE BRIEF, AND A MINUTE IN THEIR OWN VOICE ───────────────────────
        //
        // `ready` records that somebody read what is expected of them; the questions do not
        // start before it, and it is a POST because a mail scanner fetching every URL in a
        // message must not be able to make that record on their behalf.
        //
        // `intro` stores a spoken introduction — and unlike a spoken ANSWER, that recording is
        // KEPT: it is the artefact a judge is meant to hear rather than a way of typing. The
        // file lives outside the web root and `intro.audio` streams it, so a nominee can play
        // back their own recording without an account and nothing sits behind an unlisted URL.
        $g->post('/my-work/{token:[a-f0-9]{32}}/ready',  \AfricaGates\Controllers\MyWorkController::class.':ready');
        // Help WHILE an answer is being written rather than a verdict after it is finished.
        // Writes nothing, and resolves the question from the submission's own applicable set
        // rather than from anything the caller sends — otherwise it is a free language-model
        // endpoint on the operator's key.
        // The summary a nominee checks before sending — and the same one the panel then
        // reads. POST because it may spend money, and a GET is prefetched by link scanners.
        $g->post('/my-work/{token:[a-f0-9]{32}}/summary', \AfricaGates\Controllers\MyWorkController::class.':summary');
        $g->post('/my-work/{token:[a-f0-9]{32}}/coach',  \AfricaGates\Controllers\MyWorkController::class.':coach');
        $g->post('/my-work/{token:[a-f0-9]{32}}/intro',  \AfricaGates\Controllers\MyWorkController::class.':intro');
        $g->get('/my-work/{token:[a-f0-9]{32}}/intro.audio', \AfricaGates\Controllers\MyWorkController::class.':introAudio');

        // ── THE NOMINEE'S OWN INTERVIEW PAGE ─────────────────────────────────
        //
        // Guest-accessible with a 32-hex token as the whole credential, because a nominee
        // has no account and demanding they make one to attend their own interview would
        // gate the appointment on the thing the appointment leads to.
        //
        // GET renders and writes nothing; confirming, consenting and declining are all
        // POST — same reasoning as the freeze link two blocks up. A mail scanner that
        // fetches every URL in a message must not be able to record a person's permission
        // to be recorded.
        $g->get('/interview/{token:[a-f0-9]{32}}',  \AfricaGates\Controllers\InterviewController::class.':page');
        $g->post('/interview/{token:[a-f0-9]{32}}', \AfricaGates\Controllers\InterviewController::class.':submit');

        // The Help Centre. One URL per answer, so support can paste one into a
        // reply, the assistant can cite one, a receipt email can point at the
        // exact paragraph and a search engine can index it — none of which a
        // single page of accordions could do. See HelpController.
        $g->get('/help', HelpController::class . ':index');
        // Every answer in one category. BEFORE the article route: both patterns
        // exclude slashes, so `c/payments` could never match {slug} anyway, but the
        // ordering is the thing that keeps that true if either pattern is ever
        // loosened. A category has its own page because without one the index had
        // to print all 33 answers inline — see HelpController::category().
        $g->get('/help/c/{cat:[a-z0-9-]+}', HelpController::class . ':category');
        // Registered after the index, and the pattern excludes slashes, so it can
        // never shadow a deeper /help/... path added later.
        $g->get('/help/{slug:[a-z0-9-]+}', HelpController::class . ':article');

        // ── Live countdown for email heroes ─────────────────────────────────
        // Deliberately unauthenticated and un-personalised: it is fetched by an inbox,
        // which sends no cookies. Carries no recipient identifier for the same reason
        // a tracking pixel would be a disclosure — see CountdownController.
        $g->get('/email/countdown.gif', CountdownController::class . ':gif');

        // The stop link in every bulk email's footer. GET confirms, POST acts — mail
        // scanners fetch links without a human involved. See EmailPrefsController.
        $g->get('/email/unsubscribe',  EmailPrefsController::class . ':show');
        $g->post('/email/unsubscribe', EmailPrefsController::class . ':stop');

        // A link pressed in an announcement (Mail\MailTraction): counted, then forwarded at
        // once. The token is signed, so this is not an open redirect; the unsubscribe link
        // above never comes through here.
        $g->get('/m/c/{token:[A-Za-z0-9_.-]+}', \AfricaGates\Controllers\MailClickController::class . ':go');

        // The newsletter's way in, and its yes. /newsletter is a plain form that posts —
        // the only signup that existed was a script bound to a form no template renders.
        // /email/confirm is GET-shows, POST-confirms, for the same scanner reason as
        // the unsubscribe above. See NewsletterController.
        $g->get('/newsletter',          \AfricaGates\Controllers\NewsletterController::class . ':show');
        $g->post('/newsletter',         \AfricaGates\Controllers\NewsletterController::class . ':join');
        $g->get('/email/confirm',  \AfricaGates\Controllers\NewsletterController::class . ':confirmShow');
        $g->post('/email/confirm', \AfricaGates\Controllers\NewsletterController::class . ':confirm');

        // The way off the Supporter Spotlight: GET shows, POST hides, for the same mail-scanner
        // reason as the confirmation above. See SpotlightController.
        $g->get('/spotlight/hide',  \AfricaGates\Controllers\SpotlightController::class . ':show');
        // Anybody checking a supporter's certificate of community recognition (SupporterRecord).
        $g->get('/certificates/{code:[0-9]+-[0-9]+-[a-f0-9]{12}}', \AfricaGates\Controllers\AccountController::class . ':certificateCheck');
        // Anybody checking an AWARD certificate, by the number or QR printed on it.
        $g->get('/certificate', \AfricaGates\Controllers\CertificateController::class . ':lookup');
        $g->get('/certificate/{code}', \AfricaGates\Controllers\CertificateController::class . ':verify');
        $g->get('/certificate/{code}/pdf', \AfricaGates\Controllers\CertificateController::class . ':pdf');
        $g->post('/spotlight/hide', \AfricaGates\Controllers\SpotlightController::class . ':hide');

        // SEO: robots.txt + sitemap.xml
        $g->get('/robots.txt', function($req, $res) {
            $scheme = $req->getUri()->getScheme();
            $host = $req->getUri()->getHost();
            $port = $req->getUri()->getPort();
            $base = $scheme . '://' . $host . ($port && !in_array($port, [80, 443], true) ? ':' . $port : '');
            $body = "User-agent: *\n"
                  . "Allow: /\n"
                  . "Disallow: /admin\n"
                  . "Disallow: /admin/\n"
                  . "Disallow: /judge\n"
                  . "Disallow: /judge/\n"
                  . "Disallow: /api/\n"
                  . "\n"
                  . "Sitemap: {$base}/sitemap.xml\n";
            $res->getBody()->write($body);
            return $res->withHeader('Content-Type', 'text/plain; charset=utf-8');
        });
        // ── /sitemap.xml is an INDEX, and the sections are real content ─────
        //
        // The old handler was a hand-written list of fifteen top-level paths, all of
        // which a crawler finds from the home page anyway, and none of which is a page
        // that can rank. Not one nominee ballot, registry profile or help answer was in
        // it. See SitemapService for why that matters and why every `lastmod` here comes
        // from a column rather than from `date('Y-m-d')`.
        //
        // `Cache-Control: public` with a short max-age on purpose: the body is rebuilt
        // from cached section queries, and a crawler that fetches nine section files
        // back to back should be served the same bytes from the edge.
        $sitemapBase = static function ($req): string {
            $uri  = $req->getUri();
            $port = $uri->getPort();
            return $uri->getScheme() . '://' . $uri->getHost()
                 . ($port && !in_array($port, [80, 443], true) ? ':' . $port : '');
        };
        $g->get('/sitemap.xml', function($req, $res) use ($container, $sitemapBase) {
            $xml = $container->get(\AfricaGates\Services\SitemapService::class)
                             ->index($sitemapBase($req));
            $res->getBody()->write($xml);
            return $res->withHeader('Content-Type', 'application/xml; charset=utf-8')
                       ->withHeader('Cache-Control', 'public, max-age=3600');
        });
        // The paged variant is declared first for readability only — `[a-z]+` cannot
        // match `nominees-2`, so the two patterns are disjoint either way.
        $sitemapSection = function($req, $res, array $args) use ($container, $sitemapBase) {
            $xml = $container->get(\AfricaGates\Services\SitemapService::class)->section(
                (string) ($args['section'] ?? ''),
                $sitemapBase($req),
                (int) ($args['page'] ?? 1)
            );
            // A section that does not exist, or a page past the end, is genuinely not a
            // URL — 404 rather than an empty <urlset>, which Search Console reports as a
            // sitemap containing no URLs and which looks like a broken feed.
            if ($xml === null) throw new \Slim\Exception\HttpNotFoundException($req);
            $res->getBody()->write($xml);
            return $res->withHeader('Content-Type', 'application/xml; charset=utf-8')
                       ->withHeader('Cache-Control', 'public, max-age=3600');
        };
        $g->get('/sitemap-{section:[a-z]+}-{page:[0-9]+}.xml', $sitemapSection);
        $g->get('/sitemap-{section:[a-z]+}.xml',                $sitemapSection);
        // ── API (versioned) ──────────────────────────────────────────────────
        // The same handlers are mounted under BOTH /api/v1 (canonical) and /api
        // (legacy alias == v1) so existing first-party callers keep working while
        // integrations + AI agents can pin a version. Every response carries an
        // X-API-Version header (see ApiVersionMiddleware).
        $apiRoutes = function(RouteCollectorProxy $a) {
            $a->get('/registry',         ApiController::class.':registry');
            // The events calendar for other sites (Afrovanguard). See EventsFeed.
            $a->get('/events',           EventsController::class.':feed');

            /**
             * GET /api/v1/promos?placement=account — the band's own slides.
             *
             * Reads `PromoService::payload()`, which calls the SAME method the
             * server-rendered band uses. Two readers of one placement is how an
             * endpoint and a page come to disagree about what is running, and the pair
             * most likely to differ is the one that publishes a value and the one that
             * acts on it.
             *
             * It takes the signed-in state from the SESSION, never from a parameter: a
             * client that could ask for the signed-in set would be able to read
             * promos aimed at members while signed out.
             */
            $a->get('/promos', function ($req, $res) {
                $placement = (string) ($req->getQueryParams()['placement'] ?? '');
                $payload   = \AfricaGates\Services\PromoService::payload(
                    $placement, !empty($_SESSION['user_id']));

                $res->getBody()->write((string) json_encode($payload,
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return $res->withHeader('Content-Type', 'application/json')
                    // A band that differs by session must never be cached by a shared
                    // proxy: one visitor's signed-in slides served to the next is a
                    // disclosure, small but gratuitous.
                    ->withHeader('Cache-Control', 'private, max-age=60');
            });
            $a->get('/registry/{slug}',  ApiController::class.':profileBySlug');
            $a->get('/awards',           ApiController::class.':awardsIndex');
            $a->get('/nominees',         ApiController::class.':nominees');
            $a->post('/otp/request',     ApiController::class.':otpRequest');
            $a->post('/vote',            ApiController::class.':castVote');
            $a->post('/funnel',          ApiController::class.':trackFunnel');
            // Messages of support. A FREE voter's message rides along with the vote
            // itself (POST /vote), because the OTP in that same request is what proves
            // who they are. This endpoint is for the PAID path, where the checkout has
            // been to a bank and back and the payment reference is the proof. See
            // VoteMessageController::post().
            $a->post('/vote-message',        VoteMessageController::class.':post');
            $a->post('/vote-message/cheer',  VoteMessageController::class.':cheer');
            // Open to anyone, on purpose: the reader who most needs to report something
            // about a named child is a stranger who followed a WhatsApp link and has no
            // account here. Rate-limited per network per message. See the controller.
            $a->post('/vote-message/report', VoteMessageController::class.':report');
            $a->post('/nominations/draft', ApiController::class.':saveDraft');
            $a->get('/nominations/draft',  ApiController::class.':loadDraft');
            $a->post('/nominations/share-link', ApiController::class.':createShareLink');
            $a->post('/nominations/polish',     ApiController::class.':polishStory');
            $a->post('/nominations/suggest-category', ApiController::class.':suggestCategory');
            $a->get('/leaderboard',      ApiController::class.':leaderboard');
            $a->get('/dashboard',        ApiController::class.':dashboard');
            $a->get('/map-pins',         ApiController::class.':mapPins');
            $a->get('/legacy',           ApiController::class.':legacy');
            $a->get('/opportunities',    ApiController::class.':opportunities');
            $a->post('/nominations',     ApiController::class.':submitNomination');
            $a->post('/register',        ApiController::class.':register');
            $a->post('/newsletter/subscribe', ApiController::class.':newsletterSubscribe');
            // Community endpoints
            $a->post('/community/comment',  CommunityController::class.':comment');
            $a->post('/community/cheer',    CommunityController::class.':cheer');
            $a->post('/community/poll',     CommunityController::class.':pollVote');
            $a->post('/community/report',   CommunityController::class.':report');
            $a->post('/community/delete',   CommunityController::class.':deleteOwn');
            $a->post('/community/summarize',CommunityController::class.':summarize');
            $a->post('/community/assist',   CommunityController::class.':assist');
            $a->post('/community/follow',   CommunityController::class.':follow');
            $a->post('/community/bookmark', CommunityController::class.':bookmark');
            $a->post('/community/repost',   CommunityController::class.':repost');
            $a->get('/community/activity',  CommunityController::class.':activity');
            // Pulse feed: page N of the infinite scroll, and the new-posts pill count.
            // Public, because reading Pulse is public. The per-viewer fields
            // (cheered/saved/is_mine) come from the SESSION, never a parameter, so
            // one reader cannot ask the server what another reader has liked.
            $a->get('/pulse/feed',          PulseController::class.':feed');
            $a->get('/pulse/new',           PulseController::class.':feedNew');
            // Alerts. Members only, and scoped from the SESSION inside
            // AlertService — no parameter here names a member, so one reader
            // cannot ask the server what happened to another reader's posts.
            $a->get('/pulse/alerts',        PulseController::class.':alerts');
            $a->get('/pulse/alerts/count',  PulseController::class.':alertCount');
            $a->post('/pulse/alerts/read',  PulseController::class.':alertsRead');
            // Support assistant. Both are same-origin POSTs (the /api/ CSRF rule),
            // and neither accepts an identity — see SupportController.
            $a->post('/support/chat',       SupportController::class.':chat');
            $a->post('/support/escalate',   SupportController::class.':escalate');
            // Gee's help desk, before anybody types: the member's own unresolved payment
            // and newest open support ticket, the status line and the reply promise.
            $a->get('/support/desk',        SupportController::class.':desk');
            $a->post('/support/ticket',     SupportController::class.':ticketCreate');
            $a->post('/support/reply',      SupportController::class.':ticketReply');
            // Gee — the page-aware AI guide
            $a->post('/guide',              GuideController::class.':chat');
            // A thumb on one of Gee's answers. No words travel — see GeeRatings.
            $a->post('/guide/rate',         GuideController::class.':rate');
            // Inbound Make.com agent bridge — bearer-authenticated, 404 until configured.
            $a->post('/agent/gee',          GuideController::class.':agent');
            // ── LIVE INTERVIEW CAPTURE (the browser extension) ───────────────
            //
            // Not under /admin, because the caller is an extension service worker inside a
            // Meet tab: no admin cookie is sent (SameSite=Lax, deliberately unchanged) and
            // its Origin is chrome-extension://…, which can never be same-origin.
            //
            // Authenticated by a per-sitting live token checked in InterviewLive, and
            // CSRF-exempt for the same reason /agent/gee is. Three verbs, one sitting, and
            // no parameter that can name a different interview.
            $a->post('/interview/live/hello',  \AfricaGates\Controllers\InterviewLiveController::class.':hello');
            $a->post('/interview/live/say',    \AfricaGates\Controllers\InterviewLiveController::class.':say');
            $a->post('/interview/live/finish', \AfricaGates\Controllers\InterviewLiveController::class.':finish');
            // ── THE RECORDING BOT'S CALLBACK ─────────────────────────────────
            //
            // Server-to-server from the Attendee instance, so no cookie, no Origin, and
            // CSRF-exempt for the same reason /pay/webhook is. Guarded by a shared secret
            // in a header, and the body is used only to look up which sitting is meant —
            // everything else is re-fetched from Attendee over an authenticated
            // connection. Optional: the cron sweep recovers all of this by polling, and
            // no callback is registered at all unless the secret is set. See
            // InterviewBotController.
            $a->post('/interview/bot/webhook', \AfricaGates\Controllers\InterviewBotController::class.':webhook');
        };
        $g->group('/api/v1', $apiRoutes)->add(new ApiVersionMiddleware('1'));
        $g->group('/api',    $apiRoutes)->add(new ApiVersionMiddleware('1', true));

        // Gated single-use forms (verified nominees + invited judges)
        $g->get('/form/{token}',             GatedFormController::class.':show');
        $g->post('/form/{token}',            GatedFormController::class.':submit');

        // Admin-built public forms (form builder) — /f/{key}
        $g->get('/f/{key}',                  FormController::class.':show');
        $g->post('/f/{key}',                 FormController::class.':submit');

        // Public community surfaces (forum)
        $g->get('/community',                CommunityController::class.':threadsIndex');
        $g->get('/community/new',            CommunityController::class.':threadNew');
        $g->post('/community/new',           CommunityController::class.':threadCreate');
        $g->get('/community/{slug}',         CommunityController::class.':threadShow');
        $g->post('/community/{slug}/reply',  CommunityController::class.':replyForm');
    });

    // ═══ JUDGES ═══════════════════════════════════════════════════════
    $app->group('/judge', function (RouteCollectorProxy $j) {
        // Forwarding addresses only: the panel opens from the one account sign-in.
        $j->get('/login',              JudgeAuthController::class.':toAccount');
        $j->post('/login/request',     JudgeAuthController::class.':toAccount');
        $j->post('/login/verify',      JudgeAuthController::class.':toAccount');
        $j->get('/logout',             JudgeAuthController::class.':logout');
        $j->post('/logout',            JudgeAuthController::class.':logout');

        $j->get('[/]',                 JudgeBallotController::class.':dashboard');
        $j->get('/ballot',             JudgeBallotController::class.':ballot');
        $j->get('/ballot/{programmeId:[0-9]+}', JudgeBallotController::class.':ballot');
        $j->post('/score/{nomineeId:[0-9]+}',   JudgeBallotController::class.':saveScore');
        $j->post('/conflict/{programmeId:[0-9]+}', JudgeBallotController::class.':declareConflict');
        $j->post('/conflict/{programmeId:[0-9]+}/withdraw', JudgeBallotController::class.':withdrawConflict');

        // A nominee's uploaded evidence, streamed rather than linked. The stored path is
        // relative and PDFs are deliberately kept off the CDN, so a bare link 404s and a
        // public path would expose private moderation material — see EvidenceController.
        $j->get('/evidence/{id:[0-9]+}', \AfricaGates\Judge\Controllers\EvidenceController::class.':stream');

        // The dossier map, on demand. POST and not GET, because it may spend money — a GET
        // is prefetched by browsers and link scanners, and a summary generated by somebody
        // hovering over a link is a bill with no reader. Returns JSON so the ballot fills
        // the panel in place rather than reloading a page a judge has scrolled halfway down.
        $j->post('/orient/{nomineeId:[0-9]+}',
            \AfricaGates\Judge\Controllers\BallotController::class.':orient');

        // The judge saying the map misread the dossier. The map is written ABOVE the
        // evidence and read before it, so it frames everything after — and the judge
        // reading both is the only person positioned to notice when it is wrong. A model
        // artefact that shapes a judging decision and has no correction path is a signal
        // nothing collects. See JudgeAssist::flag().
        $j->post('/orient/{nomineeId:[0-9]+}/flag',
            \AfricaGates\Judge\Controllers\BallotController::class.':flagMap');

        // ── A JUDGE'S OWN SITTINGS, FOR THEIR OWN CALENDAR ───────────────────
        //
        // GET, unlike the map above, because it spends nothing and a calendar file has to
        // be reachable from a link in an email — the whole point is that it is one tap on a
        // phone. Every sitting in one file, so a judge on six presses one thing.
        //
        // Served as an attachment with an .ics name: inline, iOS Mail and several Android
        // clients render it as text instead of offering to add it. See Ics::filename().
        $j->get('/schedule.ics', function ($req, $res) {
            $judgeId = (int) ($_SESSION['judge_id'] ?? 0);
            $judge   = \Illuminate\Database\Capsule\Manager::table('gates_judges')
                ->where('id', $judgeId)->first(['name']);

            $ics = \AfricaGates\Services\JudgeSchedule::icsFor(
                \AfricaGates\Services\JudgeSchedule::forJudge($judgeId),
                (string) ($judge->name ?? '')
            );

            $res->getBody()->write($ics);
            return $res
                ->withHeader('Content-Type', \AfricaGates\Support\Ics::MIME)
                ->withHeader('Content-Disposition', 'attachment; filename="'
                    . \AfricaGates\Support\Ics::filename('africa-gates-judging') . '"')
                // A schedule changes. A cached copy of it is a judge in the wrong room.
                ->withHeader('Cache-Control', 'no-store');
        });
    })->add(new JudgeAuthMiddleware());

    // ═══ MEMBER ACCOUNTS ══════════════════════════════════════════════
    $app->group('/account', function (RouteCollectorProxy $a) {
        $a->get('/login',         AccountController::class.':loginForm');
        $a->post('/login',        AccountController::class.':loginSubmit');
        $a->post('/login/otp',    AccountController::class.':otpRequest');
        $a->post('/login/verify', AccountController::class.':otpVerify');
        $a->get('/register',      AccountController::class.':registerForm');
        $a->post('/register',     AccountController::class.':registerSubmit');
        $a->get('/verify',         AccountController::class.':verifyEmail');
        $a->post('/verify/resend', AccountController::class.':resendVerification');
        // Forgotten password. The one-time code was always the recovery route; this is
        // the one people go looking for, and being offered a code instead reads as the
        // site not having what they asked for.
        $a->get('/forgot',        AccountController::class.':forgotForm');
        $a->post('/forgot',       AccountController::class.':forgotSubmit');
        $a->get('/reset',         AccountController::class.':resetForm');
        $a->post('/reset',        AccountController::class.':resetSubmit');
        // Passkeys. POST for the options too: a GET a prefetch or a mail scanner can
        // reach would spend the challenge, and a spent challenge is a ceremony that
        // fails for somebody who did nothing wrong.
        $a->post('/login/passkey/options', AccountController::class.':passkeyLoginOptions');
        $a->post('/login/passkey',         AccountController::class.':passkeyLogin');
        $a->post('/passkeys/options',      AccountController::class.':passkeyCreateOptions');
        $a->post('/passkeys',              AccountController::class.':passkeyRegister');
        $a->post('/passkeys/{id:[0-9]+}/delete', AccountController::class.':passkeyForget');
        $a->get('/logout',        AccountController::class.':logout');
        $a->post('/logout',       AccountController::class.':logout');
        // Mint this member's referral code. POST, because it creates something.
        // A nominee's own details (NomineeDetails): their contact, photographs, evidence and
        // bio, on their account for good. The nominator's reason is shown and never editable.
        $a->get('/nomination[/{id:[0-9]+}]',  \AfricaGates\Controllers\NomineeProfileController::class . ':page');
        $a->post('/nomination/{id:[0-9]+}',   \AfricaGates\Controllers\NomineeProfileController::class . ':save');
        $a->get('/nomination/pending/{nid:[0-9]+}',  \AfricaGates\Controllers\NomineeProfileController::class . ':pending');
        $a->post('/nomination/pending/{nid:[0-9]+}', \AfricaGates\Controllers\NomineeProfileController::class . ':save');
        $a->post('/referral', AccountController::class . ':referral');
        // Ask to be paid what the referrals earned. Creates a request; an admin settles it
        // against a real transfer reference — see ReferralPayout.
        $a->post('/payout', AccountController::class . ':payout');
        // Save the bank details a withdrawal defaults to. Each payout still snapshots
        // them, so changing these never restates an earlier transfer.
        $a->post('/bank', AccountController::class . ':bank');
        $a->post('/redeem',       AccountController::class.':redeem');
        $a->post('/profile',      AccountController::class.':profileUpdate');
        // The member's opt-in public page at /@handle (Social\MemberProfile): two switches.
        $a->post('/public-profile', AccountController::class.':publicProfileUpdate');
        $a->post('/photo', \AfricaGates\Controllers\AccountPhotoController::class . ':upload');
        $a->post('/photo/delete', \AfricaGates\Controllers\AccountPhotoController::class . ':remove');
        $a->post('/password',     AccountController::class.':passwordUpdate');
        // Display & reading, saved to the member so it follows them between devices
        // (REFERENCE §7.5). JSON, from a11y.js; the member is the session's, never a param.
        $a->post('/display',      \AfricaGates\Controllers\DisplayReadingController::class.':save');
        // One open of a Menu destination, for the Menu's most-used tiles (MenuShortcuts). A
        // beacon from menu-sheet.js as the link is followed; 204, never a redirect.
        $a->post('/menu-use',     \AfricaGates\Controllers\MenuUseController::class.':record');
        // The member's own points history as a file. Above the catch-all below, which would
        // otherwise swallow it — and reachable by the owner alone, because there is no id in
        // the path to change.
        $a->get('/points.csv',    AccountController::class.':pointsCsv');
        // ── THE ACCOUNT'S OWN PAGES (Phase 8) ─────────────────────────────────
        // Each a sub-page linked from the account page, never a tab inside it: a phone
        // pushes a screen with its own back button (REFERENCE §7.2 child bar). Interests is
        // also step 4 of joining (`?first=1`, SignIn.dc.html view=interests).
        $a->get('/interests',          AccountController::class.':interests');
        $a->post('/interests',         AccountController::class.':interestsSave');
        $a->get('/notifications',      AccountController::class.':notifications');
        // Private messages (Social\Messages). Ids are digits only, so /messages/to/{handle}
        // cannot be read as a conversation id, whichever order Slim tries them in.
        $a->get('/messages',                         AccountController::class.':messagesInbox');
        $a->get('/messages/to/{handle:[A-Za-z0-9_]+}',  AccountController::class.':messagesTo');
        $a->post('/messages/to/{handle:[A-Za-z0-9_]+}', AccountController::class.':messagesSend');
        $a->get('/messages/{id:[0-9]+}',             AccountController::class.':messagesThread');
        $a->post('/messages/{id:[0-9]+}',            AccountController::class.':messagesSend');
        $a->post('/messages/{id:[0-9]+}/{action:accept|block|unblock|report}', AccountController::class.':messagesAct');
        $a->get('/supporting',         AccountController::class.':supporting');
        $a->get('/supporting/certificate/{cycle:[0-9]+}', AccountController::class.':certificate');
        $a->post('/notifications/read', AccountController::class.':notificationsRead');
        $a->get('/points',             AccountController::class.':points');
        // One account, one login, roles given (owner, 29 Oct 2026; plan §7.1). No roles page
        // and nothing to join: the switcher posts here, and a console opened from the account
        // confirms again before money or configuration.
        $a->post('/switch',            \AfricaGates\Controllers\AccountSwitchController::class.':switch');
        $a->get('/confirm',            \AfricaGates\Controllers\AccountSwitchController::class.':confirmPage');
        $a->post('/confirm',           \AfricaGates\Controllers\AccountSwitchController::class.':confirm');
        // The Ads Manager (Services\Ads): campaigns, the builder, one campaign, its switch,
        // and fixing a refused ad. `/ads/new` and `/ads/ad/…` are literals registered before
        // the `{id}` placeholder they would otherwise be matched by.
        $a->get('/ads',                     \AfricaGates\Controllers\AdsController::class.':index');
        $a->post('/ads',                    \AfricaGates\Controllers\AdsController::class.':store');
        $a->post('/ads/check',              \AfricaGates\Controllers\AdsController::class.':check');
        $a->get('/ads/new',                 \AfricaGates\Controllers\AdsController::class.':create');
        $a->post('/ads/ad/{id:[0-9]+}',     \AfricaGates\Controllers\AdsController::class.':resubmit');
        $a->get('/ads/{id:[0-9]+}',         \AfricaGates\Controllers\AdsController::class.':show');
        // A campaign's results by day and place, for the advertiser's own spreadsheet.
        $a->get('/ads/{id:[0-9]+}/results.csv', \AfricaGates\Controllers\AdsController::class.':export');
        $a->post('/ads/{id:[0-9]+}/{action:pause|resume|cancel}', \AfricaGates\Controllers\AdsController::class.':status');
        // Another version of a campaign's ad (up to AdRules::ADS_PER_SET), for review.
        $a->post('/ads/{id:[0-9]+}/ads', \AfricaGates\Controllers\AdsController::class.':addVersion');
        // A paid campaign: pay for it (again, if a checkout was left), and the gateway's return.
        $a->post('/ads/{id:[0-9]+}/pay', \AfricaGates\Controllers\AdsController::class.':pay');
        $a->get('/ads/{id:[0-9]+}/paid', \AfricaGates\Controllers\AdsController::class.':paid');
        // The wallet: one balance across every pocket (MemberWallet), each movement's receipt,
        // and the three-step withdrawal. The JSON is what an open wallet polls, so money that
        // arrives while it is on screen says so. Every one reads the member from the session.
        $a->get('/wallet',             AccountController::class.':wallet');
        $a->get('/wallet.json',        AccountController::class.':walletJson');
        $a->get('/wallet/history',     AccountController::class.':walletHistory');
        $a->get('/wallet/history.csv', AccountController::class.':walletHistoryCsv');
        $a->get('/wallet/history.pdf', AccountController::class.':walletHistoryPdf');
        $a->get('/wallet/tx/{key:(?:cr|crw|rc|rp|pt|wv)-[0-9]+}', AccountController::class.':walletTx');
        $a->get('/wallet/tx/{key:(?:cr|crw|rc|rp|pt|wv)-[0-9]+}.{ext:png|pdf}', AccountController::class.':walletTxFile');
        $a->get('/wallet/withdraw',    AccountController::class.':walletWithdraw');
        $a->get('/wallet/resolve.json', AccountController::class.':walletResolve');
        $a->post('/wallet/withdraw/review', AccountController::class.':walletWithdrawReview');
        $a->post('/wallet/withdraw',   AccountController::class.':walletWithdrawConfirm');
        $a->get('/display',            AccountController::class.':display');
        // The seasonal greeting (HOLIDAY-THEMES): "not this year" for one theme, and the
        // member's own switch for all of them.
        $a->post('/holiday/{slug:[a-z-]+}/dismiss', AccountController::class.':holidayDismiss');
        $a->post('/greetings',         AccountController::class.':greetingsSave');
        $a->get('[/]',            AccountController::class.':dashboard');
    })->add(new UserAuthMiddleware());

    // ═══ VOLUNTEERS (consoles v7 handoff §6; docs/architecture/CONSOLES-V7-REVIEW.md, V1) ═══
    // A member area behind the member session: a volunteer is a member actor and never an admin
    // one (§0.4). Literals are registered before the placeholders they would match.
    // The application page is open to somebody signed out, because its first job is telling
    // them to make an account (owner, 30 Oct 2026) — the group's middleware would bounce them to
    // a sign-in screen that never says why. The page itself asks for the account.
    // The link approval emails a nominee. Open signed-out: its first job is the sign-in.
    $app->get('/nominee/start/{token:[a-f0-9]{40}}', \AfricaGates\Controllers\NomineeProfileController::class . ':start');
    $app->get('/volunteer/apply', \AfricaGates\Controllers\VolunteerController::class . ':applyForm');
    // The Volunteer academy: open signed-out so a coordinator can share it (owner, 31 Oct 2026).
    $app->get('/volunteer/academy', \AfricaGates\Controllers\VolunteerController::class . ':academy');
    $app->group('/volunteer', function (RouteCollectorProxy $v) {
        $c = \AfricaGates\Controllers\VolunteerController::class;
        $v->post('/apply',                        $c . ':apply');
        $v->post('/act',                          $c . ':act');
        $v->get('/me/export.json',                $c . ':export');
        $v->get('/me[/{page:[a-z]+}]',            $c . ':me');
        $v->get('/training/take/{slug:[a-z0-9-]+}', $c . ':module');
        $v->get('/contacts[/{rest:.*}]',          $c . ':contacts');
        $v->get('/meetings/{id:[0-9]+}.ics',      $c . ':meetingIcs');
        $v->get('/meetings/{id:[0-9]+}',          $c . ':meeting');
        $v->get('/requests/{id:[0-9]+}',          $c . ':request');
        $v->get('/{kind:cycle|event}/{id:[0-9]+}[/{page:[a-z]+}[/{tab:[a-z]+}]]', $c . ':place');
        $v->get('/{page:tasks|meetings|hours|training|record|team|requests}[/{tab:[a-z]+}]', $c . ':root');
        $v->get('[/]',                            $c . ':root');
    })->add(new UserAuthMiddleware());

    // ═══ EVENT LEADS (consoles v7 §5) ═══
    // A member area behind the account sign-in, like /volunteer: a lead is a member account
    // holding an `event.lead` grant, never a staff admin (owner, 29 Oct 2026 — organisations
    // adopting the platform bring leads who are not our staff). /admin/lead forwards here.
    // Each page is its own literal route, so the route table can name every one; a request
    // opens as ?r= on Requests and a view as ?tab=.
    $app->group('/lead', function (RouteCollectorProxy $l) {
        $c = \AfricaGates\Controllers\LeadController::class;
        $l->post('/act', $c . ':act');
        foreach (['inbox', 'requests', 'yours', 'deadlines', 'risks', 'approvals', 'analytics', 'people'] as $leadPage) {
            $l->get('/' . $leadPage, $c . ':root')->setArgument('page', $leadPage);
        }
        $l->get('/event/{id:[0-9]+}', $c . ':event');
        // Every page the event's menu draws, read from the menu itself (EventPages::NAV), plus
        // the first build's addresses that forward on (ALIASES). This was a typed list, and
        // "Team & roles" was added to the menu and never to it: the link answered 404 for
        // every lead who pressed it. LeadEventRoutesTest holds the two together.
        $leadPages = array_keys(\AfricaGates\Services\EventPlan\EventPages::ALIASES);
        foreach (\AfricaGates\Services\EventPlan\EventPages::NAV as [, $pages]) $leadPages = array_merge($leadPages, array_keys($pages));
        foreach (array_unique(array_diff($leadPages, ['today'])) as $leadPage) {
            $l->get('/event/{id:[0-9]+}/' . $leadPage, $c . ':event')->setArgument('page', $leadPage);
        }
        $l->get('', $c . ':root');
    })->add(new UserAuthMiddleware());
    // Its old addresses under /admin forward here, permanently, query and all. Outside the admin
    // group on purpose: the admin gate would bounce a lead who is not staff before the forward.
    $app->get('/admin/lead[/{rest:.*}]', function ($req, $res, array $args) {
        $q = $req->getUri()->getQuery();
        return $res->withHeader('Location', '/lead' . (($args['rest'] ?? '') !== '' ? '/' . $args['rest'] : '') . ($q !== '' ? '?' . $q : ''))->withStatus(301);
    });

    // ═══ ADMIN ═══════════════════════════════════════════════════════
    $app->group('/admin', function (RouteCollectorProxy $a) {
        // Unauthenticated
        // Forwarding addresses only: the console opens from the one account sign-in.
        $a->get('/login',           AdminAuthController::class.':toAccount');
        $a->post('/login/submit',   AdminAuthController::class.':toAccount');
        $a->get('/magic',           AdminAuthController::class.':toAccount');
        $a->post('/magic/request',  AdminAuthController::class.':toAccount');
        $a->get('/magic/consume',   AdminAuthController::class.':toAccount');
        $a->get('/logout',          AdminAuthController::class.':logout');
        $a->post('/logout',         AdminAuthController::class.':logout');

        // Authenticated
        $a->get('[/]',              AdminDashboardController::class.':index');
        $a->get('/dashboard',       AdminDashboardController::class.':index');
        $a->get('/integrity-brief', AdminDashboardController::class.':integrityBrief');

        // ── EVERY INTEGRITY SIGNAL, ON ONE PAGE ─────────────────────────────
        //
        // The signals already existed and were on four screens: vote fraud under vote
        // delivery, collusion behind the dashboard, judge anomalies inside the judges list,
        // and a brief on the dashboard summarising things a reader could not then go and
        // look at. The question they answer is asked at one moment — a result has been
        // challenged, or is about to be published — and at that moment four screens is the
        // same as none.
        // ── THE HANDBOOK ────────────────────────────────────────────────────
        //
        // Documentation for whoever is RUNNING the award, in the console they are already
        // signed in to. There is no SSH on production, so a Markdown file in `docs/` is a
        // file an administrator cannot open — and `docs/` is for whoever changes the code.
        //
        // No gate: every role may read it, and a role that cannot reach an area still
        // needs to know the area exists and why their rail is shorter than a colleague's.
        $a->get('/handbook', \AfricaGates\Admin\Controllers\HandbookController::class.':index');
        $a->get('/integrity', \AfricaGates\Admin\Controllers\IntegrityController::class.':index');
        // Marking a flagged attempt as looked at. `gates_fraud_scores.reviewed` was read by
        // the summary and written by nothing, so the queue could only ever grow.
        $a->post('/integrity/fraud-reviewed', \AfricaGates\Admin\Controllers\IntegrityController::class.':reviewFraud');

        // ── HOW ONE PROGRAMME JUDGES, AND WHO HAS BEEN JUDGING IT ───────────
        //
        // A different question from Integrity's, at a different altitude: that page asks
        // whether ONE CYCLE's result is sound, in the hours before publishing it. This
        // asks whether an award means anything — across every cycle it has run, as its
        // panel turned over. The spine of it is gates_judge_score_log, which has recorded
        // every change to every mark since it was added and which nothing read.
        $a->get('/judging-audit', \AfricaGates\Admin\Controllers\JudgingAuditController::class.':index');

        // ── THE SCORES THAT DECIDE AN AWARD ─────────────────────────────────
        //
        // NomineeScoringService::scoreCategory() crowns every winner on this platform and
        // had three callers: the promotion, a snapshot writer, and a console command on a
        // host with no shell. No screen. An operator could see who had won and not one
        // figure behind it — not the CPI, not the community/judge split, not who was
        // excluded for missing the quorum or for being off the shortlist, and not whether
        // first and second were separated at all.
        //
        // Read-only by construction: it draws the promotion's own ranking rather than
        // re-deriving it, and writes nothing. See ResultRelease.
        $a->get('/result-release', \AfricaGates\Admin\Controllers\ResultReleaseController::class.':index');
        // The one write on a screen whose whole contract is that it writes nothing. A POST
        // because as a link it could be fired by a prefetch or a reload, on the numbers an
        // award is decided by. See the method's own note.
        $a->post('/result-release/recount', \AfricaGates\Admin\Controllers\ResultReleaseController::class.':recount');
        // ── AND THE ONE THAT PUBLISHES AN EDITION ───────────────────────────
        //
        // Until this existed, the only route into `results` was the date-driven sweep, and
        // the sweep never revisits a cycle — the transitions ledger's unique key is its
        // claim. So an edition that crossed its boundary late reached `results` with its
        // announcements suppressed and its standing unsealed, correctly, and then had no
        // route to ever be sealed: the public page published live figures labelled as
        // recomputed for ever.
        //
        // A POST, and superadmin only, because it crowns people. It does NOT relax
        // `CycleService::manualTransitionError()`, which still refuses a hand-set status —
        // the operator asks for a release and the same quorum-checked promotion and seal
        // run as on the scheduled path.
        $a->post('/result-release/release', \AfricaGates\Admin\Controllers\ResultReleaseController::class.':release')
          ->add(new RoleMiddleware('superadmin'));
        // Re-walks the tamper-evidence chain and reports. A POST because it reads the whole
        // archive and a link could be fired by a prefetch. See checkRecord(): the promise
        // this answers had no route a person could take.
        //
        // No RoleMiddleware of its own, and that is currently a distinction without a
        // difference: `Permissions::PATH_SECTIONS` has no `result-release` key, so
        // `SectionGuardMiddleware` fails the whole screen CLOSED to superadmin — by design,
        // an unmapped /admin path is superadmin-only so a new route cannot ship ungated.
        // The release above adds `superadmin` explicitly on top of that.
        //
        // Worth knowing rather than fixing here: CLAUDE.md describes this page as sitting
        // under the `data` gate, which it does in `AdminNav` and does not in the path map,
        // so a `data`-role operator sees it in the rail and is redirected on arrival.
        // Mapping it is an ACCESS change and must never ride along inside a feature one.
        $a->post('/result-release/check-record', \AfricaGates\Admin\Controllers\ResultReleaseController::class.':checkRecord');

        // Recognitions (Phase 6): issued at announcement, never edited, withdrawable with a
        // published reason. Unmapped in Permissions, so superadmin only — see the controller.
        $a->get('/recognitions', \AfricaGates\Admin\Controllers\RecognitionsController::class.':index');
        $a->post('/recognitions/{id:[0-9]+}/withdraw', \AfricaGates\Admin\Controllers\RecognitionsController::class.':withdraw');

        // Certificates: printed from the sealed standing, or early while an edition is with the
        // judges. Unmapped for the same reason — before a release this page names the winners.
        $cx = \AfricaGates\Admin\Controllers\CertificatesController::class;
        $a->get('/certificates', $cx . ':index');
        $a->post('/certificates/signatories', $cx . ':signatories');
        $a->get('/certificates/sample/{tier:winner|runner_up|shortlisted|participation}.pdf', $cx . ':sample');
        $a->post('/certificates/cycle/{id:[0-9]+}/issue', $cx . ':issue');
        $a->get('/certificates/cycle/{id:[0-9]+}.zip', $cx . ':zip');
        $a->post('/certificates/nominee/{id:[0-9]+}', $cx . ':nominee');
        $a->get('/certificates/{id:[0-9]+}.pdf', $cx . ':pdf');
        $a->post('/certificates/{id:[0-9]+}/{action:resend|revoke|restore|email}', $cx . ':act');

        // ── AND THE MARKS UNDER IT ──────────────────────────────────────────
        //
        // Every screen built on gates_judge_criteria_scores showed arithmetic over the
        // marks — an index, a panel average, a lean, a criterion's range — and not one
        // showed a MARK. "What did the judges give her" is the first question anybody
        // asks about an award and the one a nominee asks when they lose, and it had no
        // screen. Linked from the judge half of the release and from the disagreement
        // rows on the audit, because those are the two places somebody is already asking.
        $a->get('/scorecard/{id:[0-9]+}', \AfricaGates\Admin\Controllers\ScorecardController::class.':show');

        // ── WHO DID WHAT, TO WHICH RECORD, FROM WHERE ───────────────────────
        //
        // gates_audit_log is written from 124 places across every admin controller —
        // the admin, the action, the target, a JSON meta naming what changed, a hashed
        // IP and the user agent. As a record it is close to complete.
        //
        // It could be READ two ways, and neither of them answers a question. The
        // dashboard shows the last twelve rows, which on a busy morning is under a
        // minute. /admin/data/audit-log dumps the raw columns: the admin is an integer,
        // the target is an integer, `meta` is not a list column, and `ip_hash` ends in
        // `_hash` so DataRegistry::isHidden() strips it from the detail page and the
        // export both — it has never been rendered anywhere at all.
        //
        // So on a host with no shell: what has this admin been doing, everything that
        // ever happened to this nominee, who changed the payment settings last month,
        // was that run from the same machine as the rest of the session — all recorded,
        // none reachable.
        //
        // Same roles as the raw dump it replaces (DataRegistry's see-all tier), so this
        // adds a reader and changes nobody's access. Read-only, and deliberately not
        // audited itself: a log that records being read fills with rows about itself.
        $a->get('/audit',                    \AfricaGates\Admin\Controllers\AuditController::class.':index')
            ->add(new RoleMiddleware('superadmin', 'admin', 'viewer'));
        $a->get('/audit/export.csv',         \AfricaGates\Admin\Controllers\AuditController::class.':export')
            ->add(new RoleMiddleware('superadmin', 'admin', 'viewer'));
        $a->get('/audit/actor/{id:[0-9]+}',  \AfricaGates\Admin\Controllers\AuditController::class.':actor')
            ->add(new RoleMiddleware('superadmin', 'admin', 'viewer'));
        // A writable-by-hand link for one record's history, so another screen can point
        // at it from a type and an id without knowing the filter's query-string shape.
        $a->get('/audit/on/{type}/{id:[0-9]+}', \AfricaGates\Admin\Controllers\AuditController::class.':target')
            ->add(new RoleMiddleware('superadmin', 'admin', 'viewer'));

        // ── WHAT VENDORS MUST SUPPLY, AND MAY SELL ──────────────────────────
        //
        // Both were constants in PHP, on a deployment with no SSH — so a craft market of
        // twenty traders could not stop demanding company registration certificates, and a
        // book fair could not add "publishing" to the trades it sells stands for.
        //
        // Admin rather than superadmin, deliberately: this is the job of the person running
        // the market, and putting it behind the same gate as the API keys would mean it is
        // never used by the person it is for.
        $vp = \AfricaGates\Admin\Controllers\VendorPolicyController::class;
        $a->get ('/vendor-policy',              $vp.':index');
        $a->post('/vendor-policy/requirements', $vp.':saveRequirements');
        $a->post('/vendor-policy/categories',   $vp.':saveCategories');

        $a->get('/profiles',        AdminProfilesController::class.':index');
        $a->post('/profiles/merge',   AdminProfilesController::class.':merge');
        $a->post('/profiles/unmerge', AdminProfilesController::class.':unmerge');
        $a->get('/profiles/{id:[0-9]+}',          AdminProfilesController::class.':edit');
        $a->post('/profiles/{id:[0-9]+}',         AdminProfilesController::class.':update');
        $a->post('/profiles/{id:[0-9]+}/{action}', AdminProfilesController::class.':action');

        $a->get('/nominations',     AdminNominationsController::class.':index');
        // Review DESK — high-volume queue walker ({id} below is digit-constrained, no conflict)
        $a->post('/nominations/ai-filter', AdminNominationsController::class.':aiFilter');
        // The review list (v2) is "Nominations" in the rail; the one-at-a-time desk is
        // its own page. `/review/next` stays the desk's fragment, which it has always fetched.
        $a->get('/nominations/review', AdminNominationsController::class.':queue');
        $a->get('/nominations/review/count', AdminNominationsController::class.':queueCount');
        $a->get('/nominations/review/export.csv', AdminNominationsController::class.':queueExport');
        $a->post('/nominations/review/bulk', AdminNominationsController::class.':bulk');
        $a->post('/nominations/review/presence', AdminNominationsController::class.':presence');
        $a->get('/nominations/desk', AdminNominationsController::class.':desk');
        $a->get('/nominations/review/next', AdminNominationsController::class.':deskFragment');
        $a->get('/nominations/{id:[0-9]+}',           AdminNominationsController::class.':review');
        $a->post('/nominations/{id:[0-9]+}/note', AdminNominationsController::class.':note');
        $a->post('/nominations/{id:[0-9]+}/suggest-reason', AdminNominationsController::class.':suggestReason');
        $a->post('/nominations/{id:[0-9]+}/ai-insight', AdminNominationsController::class.':aiInsight');
        $a->post('/nominations/{id:[0-9]+}/regenerate-form', AdminNominationsController::class.':regenerateForm');
        $a->post('/nominations/{id:[0-9]+}/{action}', AdminNominationsController::class.':action');

        // Community moderation queue (release/remove auto-quarantined posts)
        $a->get('/moderation',                                       AdminModerationController::class.':index');
        $a->post('/moderation/dm/{id:[0-9]+}/{decision:dismiss|suspend}', AdminModerationController::class.':dmDecision');
        $a->post('/moderation/official-post', AdminModerationController::class.':officialPost');
        $a->post('/moderation/work/{id:[0-9]+}/{decision:verify|decline}', AdminModerationController::class.':workDecision');
        $a->post('/moderation/{type}/{id:[0-9]+}/{decision}',        AdminModerationController::class.':action');
        // Thread operator controls: lock/unlock (readable, no replies) + pin/unpin
        $a->post('/moderation/thread/{id:[0-9]+}/flag/{flag}/{on:[01]}', AdminModerationController::class.':threadFlag');
        // SUPPORT QUEUE. Tickets have always been stored here and answered in
        // EMAIL — so a reply from an inbox never reached the member's own thread,
        // nothing was ever closed, and `is_internal` existed with no way to write
        // to it. This moves the workflow to where the record already is.
        // VOTE DELIVERY — the proof and the repair, in a browser. There is no SSH
        // on this deployment, so `votes:proof` and `votes:remint` were unreachable
        // by the only person who needed them. Same engine, same check-then-apply
        // shape as reconciliation.
        // REFUNDS. Verdict first, button second — the commonest request here is an
        // abandoned checkout whose bank hold looks exactly like a charge, and
        // paying that out is money leaving for nothing. See RefundDecision.
        $a->get('/refunds',        \AfricaGates\Admin\Controllers\RefundsController::class.':index');
        // Every edition's champions and top supporters, past ones too, with contacts
        // (owner, 7 Dec 2026). `finance`, like Contacts: giving beside an address.
        $a->get('/champions',      \AfricaGates\Admin\Controllers\ChampionsController::class.':index');
        $a->get('/champions/{id:[0-9]+}/export.csv', \AfricaGates\Admin\Controllers\ChampionsController::class.':export');
        $a->post('/refunds/issue', \AfricaGates\Admin\Controllers\RefundsController::class.':issue');
        $a->get('/vote-delivery',          \AfricaGates\Admin\Controllers\VoteDeliveryController::class.':index');
        $a->post('/vote-delivery/deliver', \AfricaGates\Admin\Controllers\VoteDeliveryController::class.':deliver');
        // VOTE RECOVERY — the same fault as vote delivery, one command further down.
        // `votes:recover` was shell-only on a deployment with no shell, AND its own
        // two-person rule required an admin panel that did not exist, so apply() —
        // which refuses anything not `approved` — could never fire by any route.
        // Every step is its own POST because the approver must be a different person
        // from the preparer; see VoteRecoveryController.
        $a->get('/vote-recovery',                              \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':index');
        $a->post('/vote-recovery/open',                        \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':open');
        $a->get('/vote-recovery/{id:[0-9]+}',                  \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':show');
        $a->post('/vote-recovery/{id:[0-9]+}/submit',          \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':submit');
        $a->post('/vote-recovery/{id:[0-9]+}/approve',         \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':approve');
        $a->post('/vote-recovery/{id:[0-9]+}/reject',          \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':reject');
        $a->post('/vote-recovery/{id:[0-9]+}/apply',           \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':apply');
        $a->post('/vote-recovery/{id:[0-9]+}/void',            \AfricaGates\Admin\Controllers\VoteRecoveryController::class.':void');
        $a->get('/support',                          \AfricaGates\Admin\Controllers\SupportController::class.':index');
        $a->get('/support/{ref:[A-Za-z0-9\-]+}',     \AfricaGates\Admin\Controllers\SupportController::class.':show');
        $a->post('/support/{ref:[A-Za-z0-9\-]+}/reply', \AfricaGates\Admin\Controllers\SupportController::class.':reply');
        $a->post('/support/{ref:[A-Za-z0-9\-]+}/status/{to}', \AfricaGates\Admin\Controllers\SupportController::class.':status');
        // The calendar — every stored deadline, event day and draw (AdminConsole v2).
        $a->get('/calendar',        \AfricaGates\Admin\Controllers\CalendarController::class.':index');
        // Contacts — everybody who took part, one row per person (AdminConsole v2).
        $a->get('/contacts',        \AfricaGates\Admin\Controllers\ContactsController::class.':index');
        // AI assistant — console copilot (all roles; superadmin unlimited)
        $a->get('/assistant',       \AfricaGates\Admin\Controllers\AssistantController::class.':index');
        $a->post('/assistant/chat', \AfricaGates\Admin\Controllers\AssistantController::class.':chat');
        // The assistant's conversations, kept per administrator (Admin\Services\AssistantThreads).
        $a->get('/assistant/threads/feed', \AfricaGates\Admin\Controllers\AssistantController::class.':threads');
        $a->get('/assistant/threads/{id:[0-9]+}', \AfricaGates\Admin\Controllers\AssistantController::class.':thread');
        $a->post('/assistant/threads/{id:[0-9]+}/delete', \AfricaGates\Admin\Controllers\AssistantController::class.':deleteThread');
        $a->post('/assistant/messages/{id:[0-9]+}/rate', \AfricaGates\Admin\Controllers\AssistantController::class.':rate');
        $a->get('/assistant/scripts', \AfricaGates\Admin\Controllers\AssistantController::class.':scripts');
        $a->post('/assistant/scripts/{key:[a-z_]+}', \AfricaGates\Admin\Controllers\AssistantController::class.':runScript');

        $a->get('/programmes',                       AdminProgrammesController::class.':index');
        $a->get('/programmes/new',                   AdminProgrammesController::class.':form');
        $a->post('/programmes/new',                  AdminProgrammesController::class.':save');
        $a->get('/programmes/{id:[0-9]+}',           AdminProgrammesController::class.':form');
        $a->post('/programmes/{id:[0-9]+}',          AdminProgrammesController::class.':save');
        // ── WHAT THIS AWARD CALLS ITS OWN PEOPLE ─────────────────────────────
        //
        // The one way into `gates_award_programmes.wording_json`. Before this the
        // column had a reader, a validator, caps and house fallbacks, and NO WRITER —
        // §18's shape, where every part of a mechanism is complete and there is no
        // door. The nomination form read it on every render and it could only ever
        // answer with the house words.
        //
        // The same gate as the rest of the programme, deliberately: this changes what
        // the form SAYS, not who may enter or where money goes, and an editor running
        // an award is exactly who knows whether it is for principals or for choirs.
        $a->get('/programmes/{id:[0-9]+}/champion-email', AdminProgrammesController::class.':championEmailPreview');
        $a->get('/programmes/{id:[0-9]+}/wording',  AdminProgrammesController::class.':wording');
        $a->post('/programmes/{id:[0-9]+}/wording', AdminProgrammesController::class.':wordingSave');

        // ── SPONSORSHIP ──────────────────────────────────────────────────────
        //
        // Superadmin on the WRITES, not on the read: naming a commercial backer beside an
        // award is a money decision, and the list itself is something anyone running the
        // programme needs to be able to see — including to notice a conflict.
        $a->get('/programmes/{id:[0-9]+}/sponsors',  AdminProgrammesController::class.':sponsors');
        $a->post('/programmes/{id:[0-9]+}/sponsors', AdminProgrammesController::class.':sponsorSave')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/sponsors/{sponsor:[0-9]+}/delete',
                 AdminProgrammesController::class.':sponsorDelete')
            ->add(new RoleMiddleware('superadmin'));
        $a->get('/programmes/{id:[0-9]+}/cycle',     AdminProgrammesController::class.':cycleEdit')->add(new RoleMiddleware('superadmin'));
        $a->get('/programmes/{id:[0-9]+}/cycle/voting-letter', AdminProgrammesController::class.':votingLetterPreview')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/cycle/voting-letter/send', AdminProgrammesController::class.':votingLetterSend')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/cycle/voting-letter/correct', AdminProgrammesController::class.':votingLetterCorrect')->add(new RoleMiddleware('superadmin'));
        // The voting letter's words, per edition: the editor, and its autosave/publish/restore.
        $a->get('/programmes/{id:[0-9]+}/cycle/letter',  AdminProgrammesController::class.':letterEditor')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/cycle/letter', AdminProgrammesController::class.':letterSave')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/cycle',    AdminProgrammesController::class.':cycleSave')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/cycle/prizes', AdminProgrammesController::class.':prizesSave')->add(new RoleMiddleware('superadmin'));
        // Extend voting ON THE RECORD (VotingExtension): a reason, a snapshot, a paid cutoff.
        $a->post('/programmes/{id:[0-9]+}/cycle/extend', AdminProgrammesController::class.':cycleExtend')->add(new RoleMiddleware('superadmin'));
        // Opening next year's edition is its OWN action. The cycle form posts the current
        // cycle's id, so "change the year and save" renames this year's edition and takes
        // its nominees, votes and scores with it — creating one is a different intention.
        $a->post('/programmes/{id:[0-9]+}/editions', AdminProgrammesController::class.':editionOpen')->add(new RoleMiddleware('superadmin'));
        $a->post('/programmes/{id:[0-9]+}/categories', AdminProgrammesController::class.':categorySave');
        $a->post('/categories/{catId:[0-9]+}/delete', AdminProgrammesController::class.':categoryDelete');

        // ── SHORTLISTS ──────────────────────────────────────────────────────
        //
        // Reading a preview and changing a threshold are `programmes` work, which an editor
        // holds. PUBLISHING is not: it cuts the field, and it carries the weight of
        // announcing a result. Hence the narrower guard on the three routes that make a
        // shortlist real, withdraw one, or hand somebody the document.
        /**
         * Challenges — the builder and its queues.
         *
         * Under the `programmes` gate, beside awards and cycles, because a challenge is
         * attached to one. Deliberately NOT a new nav section: the rail is seven
         * headings and each carries exactly one gate, so a new one would move pages
         * between gates — an access change, which must never ride along inside a
         * navigation change.
         */
        $a->get('/challenges',                                 AdminChallengesController::class.':index');
        $a->get('/challenges/new',                             AdminChallengesController::class.':form');
        $a->post('/challenges/seeds/run',                      AdminChallengesController::class.':runSeed');
        // A seed checked before it runs. The name is constrained to a seed's own shape
        // (a date, then words) so the literal `/seeds/run` above can never be read as one.
        $a->get('/challenges/seeds/{name:[0-9]{4}_[0-9]{2}_[0-9]{2}_[a-z0-9_]+}',        AdminChallengesController::class.':seedForm');
        $a->post('/challenges/seeds/{name:[0-9]{4}_[0-9]{2}_[0-9]{2}_[a-z0-9_]+}',       AdminChallengesController::class.':seedSave');
        $a->post('/challenges/seeds/{name:[0-9]{4}_[0-9]{2}_[0-9]{2}_[a-z0-9_]+}/reset', AdminChallengesController::class.':seedReset');
        $a->post('/challenges/new',                            AdminChallengesController::class.':save');
        $a->post('/challenges/new/draft',                      AdminChallengesController::class.':draft');
        $a->get('/challenges/{id:[0-9]+}',                     AdminChallengesController::class.':form');
        $a->post('/challenges/{id:[0-9]+}',                    AdminChallengesController::class.':save');
        $a->post('/challenges/{id:[0-9]+}/draft',              AdminChallengesController::class.':draft');
        $a->post('/challenges/{id:[0-9]+}/publish',            AdminChallengesController::class.':publish');
        $a->post('/challenges/{id:[0-9]+}/cancel',             AdminChallengesController::class.':cancel');
        $a->get('/challenges/{id:[0-9]+}/queues',              AdminChallengesController::class.':queues');
        $a->get('/challenges/{id:[0-9]+}/export',              AdminChallengesController::class.':export');
        $a->post('/challenges/{id:[0-9]+}/draw',               AdminChallengesController::class.':draw');
        $a->post('/challenges/{id:[0-9]+}/entry/{entry:[0-9]+}/paid',
            AdminChallengesController::class.':markPaid');
        $a->post('/challenges/{id:[0-9]+}/entry/{entry:[0-9]+}/disqualify',
            AdminChallengesController::class.':disqualify');

        $a->get('/shortlists',                                 AdminShortlistsController::class.':index');
        $a->post('/shortlists/rule',                            AdminShortlistsController::class.':saveRule');
        $a->get('/shortlists/category/{catId:[0-9]+}',          AdminShortlistsController::class.':category');
        $a->post('/shortlists/category/{catId:[0-9]+}/rule',    AdminShortlistsController::class.':saveRule');
        $a->post('/shortlists/category/{catId:[0-9]+}/inherit', AdminShortlistsController::class.':clearRule');
        $a->post('/shortlists/category/{catId:[0-9]+}/publish', AdminShortlistsController::class.':publish')
            ->add(new RoleMiddleware('superadmin', 'admin'));
        // One press for every category not yet published — see ShortlistService::publishAll().
        $a->post('/shortlists/publish-all',                     AdminShortlistsController::class.':publishAll')
            ->add(new RoleMiddleware('superadmin', 'admin'));
        $a->post('/shortlists/category/{catId:[0-9]+}/withdraw', AdminShortlistsController::class.':withdraw')
            ->add(new RoleMiddleware('superadmin', 'admin'));
        $a->get('/shortlists/category/{catId:[0-9]+}.pdf',      AdminShortlistsController::class.':pdf')
            ->add(new RoleMiddleware('superadmin', 'admin'));

        // Editorial copy for the public /awards page (programme cards stay live data).
        $a->get('/awards-page',  AdminAwardsPageController::class.':form');
        $a->post('/awards-page', AdminAwardsPageController::class.':save');

        // Media library — review & remove uploaded images/documents.
        // The cards staff write for the one pop-up (Services\Announcements), under Content.
        // Literal /new before the digits-only /{id}.
        $a->get('/announcements',                          \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':index');
        $a->get('/announcements/new',                      \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':form');
        $a->post('/announcements',                         \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':save');
        $a->get('/announcements/{id:[0-9]+}',              \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':form');
        $a->get('/announcements/{id:[0-9]+}/preview',      \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':preview');
        $a->post('/announcements/{id:[0-9]+}',             \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':save');
        $a->post('/announcements/{id:[0-9]+}/status',      \AfricaGates\Admin\Controllers\AnnouncementsAdminController::class.':status');
        $a->get('/media',                     AdminMediaController::class.':index');
        $a->get('/media/{id:[0-9]+}/view',    AdminMediaController::class.':view');
        // ── DOCUMENTS SOMEBODY UPLOADED ─────────────────────────────────────
        //
        // The vendor screen linked straight at /uploads/org-docs/…, and a CAC or SCUML
        // certificate is a PDF. public/uploads/.htaccess serves that tree under
        // `default-src 'none'; sandbox` — correctly, since those bytes are untrusted — and
        // that blocks the browser's PDF viewer. An image survived it; a document opened to
        // a blank tab, which is the reported "non-image files are not viewable" and looked
        // like a broken upload when the bytes were fine.
        //
        // Weakening the directory policy would be the wrong fix. This reads the file with
        // PHP and sends its own headers instead, so the sandbox still protects a direct hit
        // while a deliberate, authenticated, audited open works.
        $a->get('/documents/{scope:[a-z-]+}/{id:[0-9]+}',
            \AfricaGates\Admin\Controllers\DocumentsController::class.':view');
        $a->post('/media/{id:[0-9]+}/delete', AdminMediaController::class.':delete');
        // One batch of the local → Cloudinary sweep. POST because it writes; the page it
        // returns to continues itself while work remains. See MediaController::migrate().
        $a->post('/media/cloudinary',         AdminMediaController::class.':migrate');
        // Legal & policy documents (editable — no longer hardcoded)
        // ── THE PRICED STAND CATALOGUE ──────────────────────────────────────
        //
        // Its own screen and not part of an event's stands page, because it answers a
        // different question: "what do we sell" rather than "what does this hall have".
        // Editing it from inside one event would read as a change local to that event,
        // which is exactly what it is not — and the one thing that IS local, the quota,
        // stays on the event.
        $a->get('/stand-presets',                    \AfricaGates\Admin\Controllers\StandPresetsController::class.':index');
        $a->post('/stand-presets',                   \AfricaGates\Admin\Controllers\StandPresetsController::class.':save');
        $a->post('/stand-presets/{id:[0-9]+}',       \AfricaGates\Admin\Controllers\StandPresetsController::class.':save');
        $a->post('/stand-presets/{id:[0-9]+}/retire', \AfricaGates\Admin\Controllers\StandPresetsController::class.':archive');
        $a->post('/stand-presets/{id:[0-9]+}/restore', \AfricaGates\Admin\Controllers\StandPresetsController::class.':restore');
        // ── THE JUDGING RUBRIC ───────────────────────────────────────────────
        //
        // gates_judge_criteria is what the whole scoring system runs on and had no editor
        // anywhere: written by the installer and the sandbox seeder, read everywhere else.
        // You cannot publish criteria you have no way to author.
        $RB = \AfricaGates\Admin\Controllers\RubricController::class;
        $a->get ('/rubric',                        $RB.':index');
        $a->post('/rubric',                        $RB.':save');
        $a->post('/rubric/install',                $RB.':install');
        $a->post('/rubric/{id:[0-9]+}',            $RB.':save');
        $a->post('/rubric/{id:[0-9]+}/retire',     $RB.':retire');
        $a->post('/rubric/{id:[0-9]+}/restore',    $RB.':restore');
        $a->get('/legal',                          \AfricaGates\Admin\Controllers\LegalController::class.':index');
        $a->get('/legal/{slug:[a-z0-9-]+}',        \AfricaGates\Admin\Controllers\LegalController::class.':edit');
        $a->post('/legal/{slug:[a-z0-9-]+}',       \AfricaGates\Admin\Controllers\LegalController::class.':save');
        $a->post('/legal/{slug:[a-z0-9-]+}/delete',\AfricaGates\Admin\Controllers\LegalController::class.':delete');
        // Shared admin AI helpers (drafting + form-schema generation)
        $a->post('/ai/assist',      \AfricaGates\Admin\Controllers\AiAssistController::class.':assist');
        // Drafts an award's seven form phrases from what the award says about itself.
        // Writes nothing — the reply lands in the boxes on /admin/programmes/{id}/wording
        // and the operator saves it, or does not.
        $a->post('/ai/award-wording', \AfricaGates\Admin\Controllers\AiAssistController::class.':awardWording');
        $a->post('/ai/form-fields', \AfricaGates\Admin\Controllers\AiAssistController::class.':formFields');

        // Shop — product catalogue CRUD.
        $a->get('/products',                     AdminProductsController::class.':index');
        $a->get('/products/new',                 AdminProductsController::class.':form');
        $a->post('/products/new',                AdminProductsController::class.':save');
        $a->get('/products/{id:[0-9]+}',         AdminProductsController::class.':form');
        $a->post('/products/{id:[0-9]+}',        AdminProductsController::class.':save');
        $a->post('/products/{id:[0-9]+}/delete', AdminProductsController::class.':delete');
        // Archive (a product that has been ordered is never deleted) and duplicate (phase 7).
        $a->post('/products/{id:[0-9]+}/archive',   AdminProductsController::class.':archive');
        $a->post('/products/{id:[0-9]+}/duplicate', AdminProductsController::class.':duplicate');
        // Running the shop, as distinct from editing the catalogue: orders that get shipped,
        // discount codes, and what delivery costs per region.
        $a->get('/shop/orders',        AdminShopController::class.':orders');
        $a->post('/shop/orders/fulfil',AdminShopController::class.':fulfil');
        // One order, and the two acts that move money on it (shop upgrade phase 1).
        $a->get('/shop/orders/{id:[0-9]+}',         AdminShopController::class.':order');
        $a->post('/shop/orders/{id:[0-9]+}/refund', AdminShopController::class.':refund');
        $a->post('/shop/orders/{id:[0-9]+}/cancel', AdminShopController::class.':cancel');
        // Bulk moves and prints, the printable pick list / packing slips, staff notes (phase 3).
        $a->post('/shop/orders/bulk',               AdminShopController::class.':bulk');
        $a->get('/shop/orders/print',               AdminShopController::class.':printable');
        $a->post('/shop/orders/{id:[0-9]+}/note',   AdminShopController::class.':note');
        // Collection points and the pickup flow (phase 4).
        $a->post('/shop/orders/{id:[0-9]+}/ready',  AdminShopController::class.':ready');
        $a->post('/shop/orders/{id:[0-9]+}/collect',AdminShopController::class.':collect');
        $a->get('/shop/pickup',                     AdminShopController::class.':pickupPoints');
        $a->post('/shop/pickup',                    AdminShopController::class.':savePickupPoint');
        // The till: in-person sales and the cash drawer (phase 5).
        $a->get('/shop/till',          \AfricaGates\Admin\Controllers\ShopTillController::class.':index');
        $a->post('/shop/till/open',    \AfricaGates\Admin\Controllers\ShopTillController::class.':open');
        $a->post('/shop/till/sale',    \AfricaGates\Admin\Controllers\ShopTillController::class.':sale');
        $a->post('/shop/till/close',   \AfricaGates\Admin\Controllers\ShopTillController::class.':close');
        // The shop's today dashboard, reports and CSV (phase 6).
        $a->get('/shop/today',         \AfricaGates\Admin\Controllers\ShopReportsController::class.':dashboard');
        $a->get('/shop/reports',       \AfricaGates\Admin\Controllers\ShopReportsController::class.':reports');
        $a->get('/shop/reports.csv',   \AfricaGates\Admin\Controllers\ShopReportsController::class.':csv');
        // Stock: running low, the stock-take, adjustments, and each product's ledger (phase 2).
        $a->get('/shop/stock',          \AfricaGates\Admin\Controllers\ShopStockController::class.':index');
        $a->post('/shop/stock/count',   \AfricaGates\Admin\Controllers\ShopStockController::class.':count');
        $a->post('/shop/stock/adjust',  \AfricaGates\Admin\Controllers\ShopStockController::class.':adjust');
        $a->get('/shop/products/{id:[0-9]+}/stock', \AfricaGates\Admin\Controllers\ShopStockController::class.':history');
        $a->get('/shop/codes',         AdminShopController::class.':codes');
        $a->post('/shop/codes',        AdminShopController::class.':saveCode');
        $a->post('/shop/codes/{id:[0-9]+}/delete', AdminShopController::class.':deleteCode');
        $a->get('/shop/shipping',      AdminShopController::class.':shipping');
        $a->post('/shop/shipping',     AdminShopController::class.':saveShipping');

        $a->get('/nominees',        AdminNomineesController::class.':index');
        $a->get('/nominees/export.csv', AdminNomineesController::class.':export');
        $a->post('/nominees/bulk',  AdminNomineesController::class.':bulk');
        // Before `/nominees/{id}/{action}`, which would otherwise take POST …/edit and 404.
        $a->get('/nominees/{id:[0-9]+}/edit',  AdminNomineesController::class.':edit');
        $a->post('/nominees/{id:[0-9]+}/edit', AdminNomineesController::class.':update');
        $a->get('/nominees/duplicate-scan', AdminNomineesController::class.':duplicateScan');
        // Duplicates and net counts: people, not entries — nominees across the whole
        // edition, voters by inbox. A sub-page of Nominees, linked from it.
        $a->get('/nominees/duplicates',        \AfricaGates\Admin\Controllers\DuplicatesController::class.':index');
        $a->post('/nominees/duplicates/rule',  \AfricaGates\Admin\Controllers\DuplicatesController::class.':rule');
        $a->post('/nominees/duplicates/ai',    \AfricaGates\Admin\Controllers\DuplicatesController::class.':ai');
        $a->post('/nominees/duplicates/merge', \AfricaGates\Admin\Controllers\DuplicatesController::class.':merge');
        $a->post('/nominees/merge', AdminNomineesController::class.':merge');
        $a->post('/nominees/not-duplicate', AdminNomineesController::class.':notDuplicate');
        $a->post('/nominees/unmerge', AdminNomineesController::class.':unmerge');
        $a->post('/nominees/{id:[0-9]+}/link',     AdminNomineesController::class.':link');
        $a->post('/nominees/{id:[0-9]+}/photo',         AdminNomineesController::class.':photo');
        $a->post('/nominees/{id:[0-9]+}/photo/primary', AdminNomineesController::class.':photoPrimary');
        $a->post('/nominees/{id:[0-9]+}/photo/delete',  AdminNomineesController::class.':photoDelete');
        // Their documented impact (Admin\Controllers\NomineeImpactController): check an unchecked
        // line of the dossier, decide whether it goes on their public page, or add a public
        // record. None of these edits or removes reviewed evidence (RecordsPagesTest's lock):
        // checking touches only unchecked rows, and showing/hiding writes its own table.
        // Before the catch-all `/nominees/{id}/{action}` below.
        $a->post('/nominees/{id:[0-9]+}/impact', \AfricaGates\Admin\Controllers\NomineeImpactController::class.':add');
        $a->post('/nominees/{id:[0-9]+}/profile-kind', \AfricaGates\Admin\Controllers\NomineeImpactController::class.':kind');
        $a->post('/nominees/{id:[0-9]+}/impact/{eid:[0-9]+}/{action:verify|show|hide}', \AfricaGates\Admin\Controllers\NomineeImpactController::class.':act');
        $a->post('/nominees/{id:[0-9]+}/delete',   AdminNomineesController::class.':delete');
        $a->post('/nominees/{id:[0-9]+}/{action}', AdminNomineesController::class.':action');

        $a->get('/legacy',                       AdminLegacyController::class.':index');
        $a->get('/legacy/new',                   AdminLegacyController::class.':form');
        $a->post('/legacy/new',                  AdminLegacyController::class.':save');
        $a->get('/legacy/{id:[0-9]+}',           AdminLegacyController::class.':form');
        $a->post('/legacy/{id:[0-9]+}',          AdminLegacyController::class.':save');
        $a->post('/legacy/{id:[0-9]+}/delete',   AdminLegacyController::class.':delete');

        $a->get('/opportunities',                AdminOpportunitiesController::class.':index');
        $a->get('/opportunities/new',            AdminOpportunitiesController::class.':form');
        $a->post('/opportunities/new',           AdminOpportunitiesController::class.':save');
        $a->get('/opportunities/{id:[0-9]+}',    AdminOpportunitiesController::class.':form');
        $a->post('/opportunities/{id:[0-9]+}',   AdminOpportunitiesController::class.':save');
        $a->post('/opportunities/{id:[0-9]+}/delete', AdminOpportunitiesController::class.':delete');

        $a->get('/events',                       AdminEventsController::class.':index');
        $a->get('/events/new',                   AdminEventsController::class.':form');
        $a->post('/events/new',                  AdminEventsController::class.':save');
        $a->get('/events/{id:[0-9]+}',           AdminEventsController::class.':form');
        // The real ticket template with the editor's unsaved design — the design panel's preview.
        $a->get('/events/{id:[0-9]+}/ticket-preview', AdminEventsController::class.':ticketPreview');
        $a->post('/events/{id:[0-9]+}',          AdminEventsController::class.':save');
        $a->post('/events/{id:[0-9]+}/delete',   AdminEventsController::class.':delete');
        $a->post('/events/{id:[0-9]+}/duplicate', AdminEventsController::class.':duplicate');
        // Tickets, attendees and the door. Its own screen because an organiser reading a
        // door list on the morning of an event is doing a different job from one editing a
        // description, and check-in is the only thing they want on that page.
        /**
         * The invitation run. Build, read, send — three steps and never one button,
         * because what is being sent is a personal letter that cannot be recalled.
         * See Admin\Controllers\InvitesController.
         */
        $a->get('/events/{id:[0-9]+}/invites',        \AfricaGates\Admin\Controllers\InvitesController::class.':index');
        $a->post('/events/{id:[0-9]+}/invites/build', \AfricaGates\Admin\Controllers\InvitesController::class.':build');
        // An address typed by the organiser for somebody the platform has none for. The
        // nomination that named them is left alone — it is somebody else's submission and
        // the record a panel scored; the address goes on the invite instead.
        $a->post('/events/{id:[0-9]+}/invites/address', \AfricaGates\Admin\Controllers\InvitesController::class.':address');
        $a->post('/events/{id:[0-9]+}/invites/send',  \AfricaGates\Admin\Controllers\InvitesController::class.':send');
        $a->post('/events/{id:[0-9]+}/invites/test',  \AfricaGates\Admin\Controllers\InvitesController::class.':test');
        $a->post('/events/{id:[0-9]+}/invites/image', \AfricaGates\Admin\Controllers\InvitesController::class.':image');
        // The way out of a setup step the ledger calls applied over a table that is not
        // there — the one state /__setup/migrate cannot fix, on a host with no shell.
        $a->post('/events/{id:[0-9]+}/invites/repair', \AfricaGates\Admin\Controllers\InvitesController::class.':repair');
        // The countdown letters: draft with the writer, read, then save. Three steps
        // rather than one, because what is being written goes to a shortlist in the
        // organisation's name — see InvitesController::draftLetters().
        $a->post('/events/{id:[0-9]+}/invites/letters/draft',   \AfricaGates\Admin\Controllers\InvitesController::class.':draftLetters');
        $a->post('/events/{id:[0-9]+}/invites/letters/save',    \AfricaGates\Admin\Controllers\InvitesController::class.':saveLetters');
        $a->post('/events/{id:[0-9]+}/invites/letters/discard', \AfricaGates\Admin\Controllers\InvitesController::class.':discardLetters');
        // `{reference}` accepts the literal `sample`, so both of these work before the
        // list has been built — which is when an operator most wants to look.
        $a->get('/events/{id:[0-9]+}/invites/{reference}/preview', \AfricaGates\Admin\Controllers\InvitesController::class.':preview');
        $a->get('/events/{id:[0-9]+}/invites/{reference}/reminder', \AfricaGates\Admin\Controllers\InvitesController::class.':reminder');
        $a->get('/events/{id:[0-9]+}/invites/{reference}/letter.pdf', \AfricaGates\Admin\Controllers\InvitesController::class.':letter');

        $a->get('/events/{id:[0-9]+}/tickets',   AdminEventsController::class.':tickets');

        // ── MAKE THE DOOR'S GREETINGS NOW ───────────────────────────────────
        //
        // The sweep that renders them runs from scheduled maintenance, and on a deployment
        // where that has never been set up it never runs at all — so the whole feature can
        // be switched on, configured and tested, and still produce silence at the door
        // with no step an operator can take. There is no shell on this host; this is the
        // step. Bounded to one free-tier batch, beside the guest list it is about.
        $a->post('/events/{id:[0-9]+}/welcome-render', AdminEventsController::class.':welcomeRender');
        $a->post('/events/{id:[0-9]+}/check-in', AdminEventsController::class.':checkIn');
        // Door passes: minted and revoked on the event's own tickets screen, because a door
        // belongs to an event and the person who needs one is already on that page an hour
        // before the gates open. See EventScanPass.
        $a->get('/events/leads',                    AdminEventsController::class.':allLeads');
        $a->get('/events/{id:[0-9]+}/leads',        AdminEventsController::class.':leads');
        $a->post('/events/{id:[0-9]+}/leads',       AdminEventsController::class.':leadsAct');
        $a->post('/events/{id:[0-9]+}/door',        AdminEventsController::class.':issueDoorPass');
        $a->post('/events/{id:[0-9]+}/door/revoke', AdminEventsController::class.':revokeDoorPass');
        // Refunds that did not land. On the tickets screen and not on finance, because a
        // failed refund is an attendee owed money rather than an accounting entry — and the
        // person who will hear from them is the organiser already reading this page.
        $a->post('/events/{id:[0-9]+}/refunds/retry',  AdminEventsController::class.':retryRefund');
        $a->post('/events/{id:[0-9]+}/refunds/settle', AdminEventsController::class.':settleRefund');
        $a->get('/events/{id:[0-9]+}/attendees.csv', AdminEventsController::class.':exportAttendees');
        // The box-office sheet. A door team handing physical tickets to a guest list cannot
        // open forty attendee pages and press print forty times, and the spreadsheet they
        // reach for instead has no QR on it — which means the door types codes all evening.
        $a->get('/events/{id:[0-9]+}/tickets.pdf', AdminEventsController::class.':printTickets');
        // Discount codes get their own screen: a code is created and retired on a completely
        // different rhythm from an event's title and venue.
        // ── VENDOR STANDS ─────────────────────────────────────────────
        //
        // Its own screen for the same reason tickets have one: opening a call, publishing
        // quotas and allocating pitches is a different job from editing a description, and
        // the person doing it will defend every decision on this page to somebody who did
        // not get a stand.
        $ST = \AfricaGates\Admin\Controllers\StandsController::class;
        $a->get ('/events/{id:[0-9]+}/stands',                         $ST.':index');
        $a->get ('/events/{id:[0-9]+}/stands/allocation.csv',          $ST.':exportCsv');
        $a->post('/events/{id:[0-9]+}/stands/call',                    $ST.':saveCall');
        $a->post('/events/{id:[0-9]+}/stands/call/open',               $ST.':openCall');
        $a->post('/events/{id:[0-9]+}/stands/call/close',              $ST.':closeCall');
        // Closing was a one-way door, and so was every decision on an application. Reopening
        // a CALL does not unlock its published terms — only the closing date moves; and
        // reopening an APPLICATION returns it to the undecided pile without handing out a
        // place, because the quota is counted when it is offered.
        $a->post('/events/{id:[0-9]+}/stands/call/reopen',             $ST.':reopenCall');
        $a->post('/events/{id:[0-9]+}/stands/{app:[0-9]+}/reopen',     $ST.':reopenApplication');
        // The venue, and NOT under the lock. The lock stops the rules changing once you know
        // who applied; how wide the hall is, is a fact somebody may measure better next week,
        // and refusing a better measurement only guarantees the floor plan stays wrong.
        $a->post('/events/{id:[0-9]+}/stands/venue',                   $ST.':savePlan');
        $a->post('/events/{id:[0-9]+}/stands/type',                    $ST.':saveType');
        $a->post('/events/{id:[0-9]+}/stands/preset',                  $ST.':applyPreset');
        $a->post('/events/{id:[0-9]+}/stands/type/{type:[0-9]+}/delete', $ST.':deleteType');
        $a->post('/events/{id:[0-9]+}/stands/check',                   $ST.':checkAll');
        $a->post('/events/{id:[0-9]+}/stands/{app:[0-9]+}/decide',     $ST.':decide');

        $a->get('/events/{id:[0-9]+}/codes',              AdminEventsController::class.':codes');
        $a->post('/events/{id:[0-9]+}/codes',             AdminEventsController::class.':saveCode');
        $a->post('/events/{id:[0-9]+}/codes/{code:[0-9]+}/delete', AdminEventsController::class.':deleteCode');
        // Promoting off the waiting list is a button, not a cron: it emails real people about
        // a seat held for a fixed number of hours, and an organiser decides when that goes.
        $a->post('/events/{id:[0-9]+}/promote', AdminEventsController::class.':promote');
        // The other half of a waiting list: a seat only comes back if somebody can give it back.
        $a->post('/events/{id:[0-9]+}/release', AdminEventsController::class.':releaseSeat');
        // A seat or table label on one attendee — what a gala with numbered tables needs, and
        // what the ticket prints when the organiser has ticked "Seat" on the ticket design.
        $a->post('/events/{id:[0-9]+}/seat',    AdminEventsController::class.':seat');

        $a->get('/registrations',                AdminRegistrationsController::class.':index');
        $a->get('/registrations/export',         AdminRegistrationsController::class.':export');

        // Finance — every naira across donations, paid votes, shop orders and tickets.
        // Its own section in Permissions::MATRIX (superadmin + admin), deliberately
        // narrower than /admin/data; the controller re-checks rather than trusting the nav.
        $a->get('/finance',                      AdminFinanceController::class.':index');
        // Ads: every campaign, and posting one from the console (Services\Ads\AdStaff).
        $a->get('/ads',                          \AfricaGates\Admin\Controllers\AdsController::class.':index');
        $a->post('/ads',                         \AfricaGates\Admin\Controllers\AdsController::class.':store');
        $a->get('/ads/{id:[0-9]+}',              \AfricaGates\Admin\Controllers\AdsController::class.':show');
        $a->post('/ads/{id:[0-9]+}/extend',      \AfricaGates\Admin\Controllers\AdsController::class.':extend');
        $a->post('/ads/{id:[0-9]+}/{action:pause|resume|end}', \AfricaGates\Admin\Controllers\AdsController::class.':status');

        // ── REFERRAL PAYOUTS ──────────────────────────────────────────────
        //
        // Its own screen rather than a button on the finance panel: marking one paid
        // requires the bank transfer REFERENCE, which is what makes it a record of a
        // payment rather than a claim that one happened. See PayoutsController.
        $a->get('/payouts',                      \AfricaGates\Admin\Controllers\PayoutsController::class.':index');
        $a->post('/payouts/{id:[0-9]+}/pay',     \AfricaGates\Admin\Controllers\PayoutsController::class.':pay');
        $a->post('/payouts/{id:[0-9]+}/reject',  \AfricaGates\Admin\Controllers\PayoutsController::class.':reject');
        // Release a request the automatic checks held, to be paid by transfer.
        $a->post('/payouts/{id:[0-9]+}/send',    \AfricaGates\Admin\Controllers\PayoutsController::class.':send');
        // An ORGANISATION's request for money that reached our account rather than theirs
        // (OrgPayout::heldForOrg). Settled by hand with the transfer reference, or refused.
        $a->post('/payouts/org/{id:[0-9]+}/pay',    \AfricaGates\Admin\Controllers\PayoutsController::class.':orgPay');
        $a->post('/payouts/org/{id:[0-9]+}/refuse', \AfricaGates\Admin\Controllers\PayoutsController::class.':orgRefuse');
        // ── COMMUNITY RETURN ──────────────────────────────────────────────
        //
        // An edition's return rules and milestone confirmation, and the nominees'
        // withdrawals queue. See CommunityReturnController.
        $a->get('/community-return',                                   \AfricaGates\Admin\Controllers\CommunityReturnController::class.':index');
        $a->post('/community-return/{cycle:[0-9]+}/rules',             \AfricaGates\Admin\Controllers\CommunityReturnController::class.':saveRules');
        $a->post('/community-return/{cycle:[0-9]+}/confirm',           \AfricaGates\Admin\Controllers\CommunityReturnController::class.':confirm');
        $a->post('/community-return/{cycle:[0-9]+}/settle',            \AfricaGates\Admin\Controllers\CommunityReturnController::class.':settle');
        $a->post('/community-return/withdrawals/{id:[0-9]+}/approve',  \AfricaGates\Admin\Controllers\CommunityReturnController::class.':approve');
        $a->post('/community-return/withdrawals/{id:[0-9]+}/pay',      \AfricaGates\Admin\Controllers\CommunityReturnController::class.':pay');
        $a->post('/community-return/withdrawals/{id:[0-9]+}/reject',   \AfricaGates\Admin\Controllers\CommunityReturnController::class.':reject');
        $a->post('/community-return/withdrawals/{id:[0-9]+}/send',     \AfricaGates\Admin\Controllers\CommunityReturnController::class.':send');
        $a->get('/finance/export',               AdminFinanceController::class.':export');
        // Re-verify stale pending payments against the gateway. POST because it makes
        // outbound calls and, in apply mode, moves money — a GET would let a prefetch
        // or a refresh confirm payments.
        $a->post('/finance/reconcile',           AdminFinanceController::class.':reconcile');

        // Payment triage — the orders that were CHARGED and never confirmed, which
        // mint, the refund sweep and the receipt are all structurally blind to
        // because every one of them starts at status='confirmed'. Exists as a page
        // and not only as `bin/console payments:triage` because this platform's
        // operator has no shell, which made the command unrunnable by the one
        // person who needs it. GET looks; POST asks the gateway; a second POST
        // repairs, and only after the operator has seen what they are repairing.
        $a->get('/payments',                     \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':index');
        $a->post('/payments/verify',             \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':verify');
        $a->post('/payments/repair',             \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':repair');
        $a->post('/payments/deliver',            \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':deliver');
        // The same money read from the other side. Everything above starts from a
        // row of ours; this starts from Paystack's list, which is the only way a
        // charge with NO row here can ever appear on a screen.
        $a->get('/payments/ledger',              \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':ledger');
        $a->post('/payments/ledger',             \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':pullLedger');
        // Disputes. The GET loads the queue on view — unlike the ledger, which needs a
        // button because it makes twenty calls — because the whole failure mode of a
        // chargeback is that nobody looks until the 16 hours are gone. Resolving is a
        // POST and never a link: it is irreversible and it moves money.
        $a->get('/payments/disputes',            \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':disputes');
        $a->post('/payments/disputes/resolve',   \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':resolveDispute');
        $a->get('/payments/disputes/evidence',   \AfricaGates\Admin\Controllers\PaymentsTriageController::class.':disputeEvidence');


        // Member account actions (manual points adjustment — audited, admin+ gated in-controller).
        $a->get('/users', \AfricaGates\Admin\Controllers\UsersController::class.':index');
        $a->post('/users/{id:[0-9]+}/points',    \AfricaGates\Admin\Controllers\UsersController::class.':adjustPoints');

        // Generic data explorer — every collected dataset (paginated + detail pages + CSV).
        $a->get('/data/users/{id:[0-9]+}', \AfricaGates\Admin\Controllers\UsersController::class.':show');
        $a->get('/data',                         AdminDataController::class.':index');
        // Rates, ratios and funnels. The data explorer above shows rows; this shows
        // what the rows are doing over time, which is a different question.
        $a->get('/analytics',                    \AfricaGates\Admin\Controllers\AnalyticsController::class.':index');
        $a->get('/data/{dataset}/export',        AdminDataController::class.':export');
        $a->get('/data/{dataset}/{id:[0-9]+}',   AdminDataController::class.':detail');
        $a->get('/data/{dataset}',               AdminDataController::class.':browse');

        // Form builder
        $a->get('/forms',                        AdminFormsController::class.':index');
        $a->get('/forms/new',                    AdminFormsController::class.':form');
        $a->post('/forms/new',                   AdminFormsController::class.':save');
        $a->get('/forms/{id:[0-9]+}',            AdminFormsController::class.':form');
        $a->post('/forms/{id:[0-9]+}',           AdminFormsController::class.':save');
        $a->post('/forms/{id:[0-9]+}/delete',    AdminFormsController::class.':delete');
        $a->get('/forms/{id:[0-9]+}/submissions', AdminFormsController::class.':submissions');

        $a->get('/posts',                        AdminPostsController::class.':index');
        $a->get('/posts/new',                    AdminPostsController::class.':form');
        $a->post('/posts/new',                   AdminPostsController::class.':save');
        $a->get('/posts/{id:[0-9]+}',            AdminPostsController::class.':form');
        $a->post('/posts/{id:[0-9]+}',           AdminPostsController::class.':save');
        $a->post('/posts/{id:[0-9]+}/delete',    AdminPostsController::class.':delete');

        // Partner ORGANISATIONS — the ones that collect donations. Distinct from
        // /partners above, which is the partnership-enquiry inbox and shares only a word.
        $P = \AfricaGates\Admin\Controllers\PartnerOrgsController::class;
        $a->get ('/partner-orgs',                       $P.':index');
        $a->post('/partner-orgs',                       $P.':create');
        $a->get ('/partner-orgs/{id:[0-9]+}',           $P.':show');
        $a->post('/partner-orgs/{id:[0-9]+}/account',   $P.':attachAccount');
        $a->post('/partner-orgs/{id:[0-9]+}/check',     $P.':check');
        // Adopting a result the register returned, without retyping it — the retype is where
        // the register's own spelling quietly becomes somebody's approximation of it.
        $a->post('/partner-orgs/{id:[0-9]+}/registry',  $P.':adoptRegistry');
        $a->post('/partner-orgs/{id:[0-9]+}/document',  $P.':upload');
        $a->post('/partner-orgs/{id:[0-9]+}/approve',   $P.':approve');
        $a->post('/partner-orgs/{id:[0-9]+}/suspend',   $P.':suspend');
        $a->post('/partner-orgs/{id:[0-9]+}/user',      $P.':addUser');
        // Reviewing an appeal. Publishing puts the platform's name beside somebody else's
        // claim about what they will do with money, so it is an admin decision like approving
        // the organisation itself.
        $a->post('/partner-orgs/appeal/{id:[0-9]+}/publish', $P.':publishCampaign');
        $a->post('/partner-orgs/appeal/{id:[0-9]+}/close',   $P.':closeCampaign');
        // The appeal's gift shop (Services\GiftShop): put the catalogue on, take it off, or make
        // it the one /love-exchange/christmas opens. Same gate as publishing: it decides what a
        // donor is charged for.
        $a->get ('/partner-orgs/appeal/{id:[0-9]+}/shop',    $P.':giftShopEdit');
        $a->post('/partner-orgs/appeal/{id:[0-9]+}/shop',    $P.':giftShop');

        $a->get('/partners',                     AdminPartnersController::class.':index');
        $a->post('/partners/{id:[0-9]+}/{status}', AdminPartnersController::class.':setStatus');
        $a->get('/partners/export.csv',          AdminPartnersController::class.':exportCsv');

        // ── NOMINEE CAMPAIGNS ─────────────────────────────────────────
        //
        // The editable replacement for /__setup/broadcast. That endpoint stays — it is the
        // no-SSH escape hatch for the fixed template and the runbook in HANDOFF.md §5 still
        // points at it — but composing a campaign belongs on a screen a comms person opens,
        // not beside the database migrator.
        //
        // /send is a POST that sends ONE BATCH and reports what is left. It refuses unless
        // the campaign is approved; see CampaignsController::send() for why the order of
        // these routes is the safety mechanism.
        $a->group('/campaigns', function (RouteCollectorProxy $s) {
            $s->get('',                      \AfricaGates\Admin\Controllers\CampaignsController::class.':index');
            // The automated newsletter — a sub-page of campaigns, linked from its list.
            // Literal segments, so they cannot collide with the digits-only /{id} below.
            $s->get('/newsletter',                       \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':index');
            // The member pages' seasonal greeting windows (HOLIDAY-THEMES) — linked from the
            // newsletter's holiday section; literal segments, clear of /{id} below.
            $s->get('/greetings',                        \AfricaGates\Admin\Controllers\GreetingsAdminController::class.':index');
            $s->post('/greetings',                       \AfricaGates\Admin\Controllers\GreetingsAdminController::class.':add');
            $s->post('/greetings/{id:[0-9]+}/toggle',    \AfricaGates\Admin\Controllers\GreetingsAdminController::class.':toggle');
            $s->post('/greetings/{id:[0-9]+}/delete',    \AfricaGates\Admin\Controllers\GreetingsAdminController::class.':delete');
            $s->post('/newsletter/settings',             \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':settings');
            $s->post('/newsletter/compose',              \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':compose');
            $s->post('/newsletter/holidays',             \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':holidays');
            $s->get('/newsletter/{id:[0-9]+}/preview',   \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':preview');
            $s->post('/newsletter/{id:[0-9]+}/approve',  \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':approve');
            $s->post('/newsletter/{id:[0-9]+}/skip',     \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':skip');
            $s->post('/newsletter/{id:[0-9]+}/test',     \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':test');
            $s->post('/newsletter/{id:[0-9]+}/send',     \AfricaGates\Admin\Controllers\NewsletterAdminController::class.':send');
            $s->post('/new',                 \AfricaGates\Admin\Controllers\CampaignsController::class.':create');
            $s->get('/{id:[0-9]+}',          \AfricaGates\Admin\Controllers\CampaignsController::class.':show');
            $s->post('/{id:[0-9]+}',         \AfricaGates\Admin\Controllers\CampaignsController::class.':save');
            $s->post('/{id:[0-9]+}/approve', \AfricaGates\Admin\Controllers\CampaignsController::class.':approve');
            $s->post('/{id:[0-9]+}/test',    \AfricaGates\Admin\Controllers\CampaignsController::class.':test');
            $s->post('/{id:[0-9]+}/send',    \AfricaGates\Admin\Controllers\CampaignsController::class.':send');
            $s->post('/{id:[0-9]+}/stop',    \AfricaGates\Admin\Controllers\CampaignsController::class.':stop');
        });

        // ── JUDGING INTERVIEWS ────────────────────────────────────────
        //
        // Not superadmin-gated like /judges below: appointing a judge is a governance act,
        // while running an interview is programme work a moderator does. The controller
        // gates on superadmin/admin/moderator.
        //
        // `/run` is a GET that marks the sitting live — the one write behind a GET here,
        // and it is idempotent. Everything that changes a decision is a POST.
        $a->group('/interviews', function (RouteCollectorProxy $s) {
            $s->get('',                          \AfricaGates\Admin\Controllers\InterviewsController::class.':index');
            // BEFORE /{id}: the pattern is digits-only so they cannot collide, but the
            // ordering convention in this file is worth keeping.
            //
            // The browser extension, packed with THIS deployment's host baked in. The
            // screen used to say "load unpacked → the extension/ folder from the upload"
            // and nothing served that folder: it sits outside the web root, deliberately,
            // and there is no SSH on this host — so the extension could not be installed
            // at all. See InterviewExtension for why the host has to be injected.
            $s->get('/extension.zip',            \AfricaGates\Admin\Controllers\InterviewsController::class.':extension');
            $s->post('/new',                     \AfricaGates\Admin\Controllers\InterviewsController::class.':create');
            // BEFORE /{id}: "new" is not a number so they cannot collide, but the
            // ordering convention in this file is worth keeping.
            $s->get('/{id:[0-9]+}/run',          \AfricaGates\Admin\Controllers\InterviewsController::class.':run');
            $s->get('/{id:[0-9]+}',              \AfricaGates\Admin\Controllers\InterviewsController::class.':show');
            $s->post('/{id:[0-9]+}/schedule',    \AfricaGates\Admin\Controllers\InterviewsController::class.':reschedule');
            $s->post('/{id:[0-9]+}/meet',        \AfricaGates\Admin\Controllers\InterviewsController::class.':meet');
            // People in the meeting who are not on the judging panel — an interpreter, a
            // note-taker, the nominee's support person. Its own action because the guest
            // list changes for reasons unrelated to the appointment, and folding it into
            // reschedule would re-queue the reminders every time somebody adds one.
            $s->post('/{id:[0-9]+}/guests',      \AfricaGates\Admin\Controllers\InterviewsController::class.':guests');
            // Re-read the appointment out of Google. The calendar is where the meeting
            // actually lives; the row here is a copy, and an organiser who drags it there
            // changes the truth without telling us.
            $s->post('/{id:[0-9]+}/refresh',     \AfricaGates\Admin\Controllers\InterviewsController::class.':refresh');
            $s->post('/{id:[0-9]+}/invite',      \AfricaGates\Admin\Controllers\InterviewsController::class.':invite');
            $s->post('/{id:[0-9]+}/rebuild',     \AfricaGates\Admin\Controllers\InterviewsController::class.':rebuild');
            // The console's save button. Answers JSON, because it fires while a person is
            // mid-sentence and a full page reload would lose the room.
            $s->post('/{id:[0-9]+}/answer',      \AfricaGates\Admin\Controllers\InterviewsController::class.':answer');
            $s->post('/{id:[0-9]+}/close',       \AfricaGates\Admin\Controllers\InterviewsController::class.':close');
            $s->post('/{id:[0-9]+}/cancel',      \AfricaGates\Admin\Controllers\InterviewsController::class.':cancel');
            $s->post('/{id:[0-9]+}/transcript',  \AfricaGates\Admin\Controllers\InterviewsController::class.':transcript');
            $s->post('/{id:[0-9]+}/review',      \AfricaGates\Admin\Controllers\InterviewsController::class.':review');
            $s->post('/{id:[0-9]+}/withdraw',    \AfricaGates\Admin\Controllers\InterviewsController::class.':withdraw');
            // The browser extension's key, and publishing what it captured. The extension's
            // own endpoints are under /api/interview/live/… — see the note there.
            $s->post('/{id:[0-9]+}/live/rotate', \AfricaGates\Admin\Controllers\InterviewsController::class.':rotateLive');
            $s->post('/{id:[0-9]+}/live/save',   \AfricaGates\Admin\Controllers\InterviewsController::class.':saveLive');
            // The recording bot. `send` and `remove` are the ordinary controls; `voice`
            // changes what it may say in this sitting; `say` is the assisted path, where
            // a panellist decides a question the model wrote will actually be asked.
            $s->post('/{id:[0-9]+}/bot/send',    \AfricaGates\Admin\Controllers\InterviewsController::class.':botSend');
            $s->post('/{id:[0-9]+}/bot/remove',  \AfricaGates\Admin\Controllers\InterviewsController::class.':botRemove');
            // GET, and a redirect rather than a link in the page: the provider's download
            // URL is presigned and expires in thirty minutes, so it is minted per click.
            $s->get('/{id:[0-9]+}/bot/recording', \AfricaGates\Admin\Controllers\InterviewsController::class.':botRecording');
            $s->post('/{id:[0-9]+}/bot/voice',   \AfricaGates\Admin\Controllers\InterviewsController::class.':botVoice');
            $s->post('/{id:[0-9]+}/bot/say',     \AfricaGates\Admin\Controllers\InterviewsController::class.':botSay');
        });

        // ── NOMINEE QUESTIONNAIRES ────────────────────────────────────
        //
        // `moderation`, like interviews: asking a nominee about their own work is programme
        // work, not governance. The controller lets a viewer read the queue and refuses them
        // every write, so the sidebar and the guard agree.
        $a->group('/questionnaires', function (RouteCollectorProxy $s) {
            $s->get('',                            \AfricaGates\Admin\Controllers\QuestionnairesController::class.':index');
            $s->post('/open',                      \AfricaGates\Admin\Controllers\QuestionnairesController::class.':open');
            // A questionnaire to rehearse on. Before this, seeing what a nominee sees meant
            // opening one against a real person — a live token, a row in the counts, and on
            // submit evidence rows in that person's dossier — so nobody rehearsed and the
            // first person to meet a confusing question was always a nominee.
            $s->post('/test',                      \AfricaGates\Admin\Controllers\QuestionnairesController::class.':openTest');
            $s->post('/invite-all',                \AfricaGates\Admin\Controllers\QuestionnairesController::class.':inviteAll');

            // ── INVITATIONS ─────────────────────────────────────────────────
            //
            // Its own screen, not another button on the queue. The queue answers "what is
            // the state of this nominee"; this answers "who have we not reached" — and a
            // bulk send sitting on a list of three hundred rows is one somebody presses by
            // accident. `/invitations` is declared BEFORE `/{id}` for the same reason
            // `/programme/{id}` is, even though a word cannot match the numeric pattern.
            $s->get('/invitations',                \AfricaGates\Admin\Controllers\QuestionnairesController::class.':invitations');
            $s->post('/invitations/policy',        \AfricaGates\Admin\Controllers\QuestionnairesController::class.':savePolicy');
            $s->post('/invitations/send',          \AfricaGates\Admin\Controllers\QuestionnairesController::class.':send');
            // Running the disqualification rule by hand is deliberately narrower than
            // setting it: a moderator may chase nominees, but taking a nomination away is
            // not a moderation act.
            $s->post('/invitations/disqualify',    \AfricaGates\Admin\Controllers\QuestionnairesController::class.':disqualify')
                ->add(new RoleMiddleware('superadmin', 'admin'));
            $s->post('/{id:[0-9]+}/reinstate',     \AfricaGates\Admin\Controllers\QuestionnairesController::class.':reinstate')
                ->add(new RoleMiddleware('superadmin', 'admin'));
            // BEFORE /{id}: "programme" is not a number, so they cannot collide — but the
            // ordering convention in this file is worth keeping.
            $s->get('/programme/{id:[0-9]+}',      \AfricaGates\Admin\Controllers\QuestionnairesController::class.':questions');
            $s->post('/programme/{id:[0-9]+}',     \AfricaGates\Admin\Controllers\QuestionnairesController::class.':saveQuestions');
            $s->post('/programme/{id:[0-9]+}/seed',\AfricaGates\Admin\Controllers\QuestionnairesController::class.':seed');
            // The interview half of the same builder screen. Four endpoints rather than one,
            // because each section saves on its own — a screen this long that lost the
            // knowledge base every time somebody fixed a typo in an outcome would not be used
            // twice.
            $s->post('/programme/{id:[0-9]+}/style',    \AfricaGates\Admin\Controllers\QuestionnairesController::class.':saveStyle');
            $s->post('/programme/{id:[0-9]+}/knowledge',\AfricaGates\Admin\Controllers\QuestionnairesController::class.':saveKnowledge');
            $s->post('/programme/{id:[0-9]+}/outcomes', \AfricaGates\Admin\Controllers\QuestionnairesController::class.':saveOutcomes');
            $s->post('/programme/{id:[0-9]+}/outcomes/seed', \AfricaGates\Admin\Controllers\QuestionnairesController::class.':seedOutcomes');
            $s->post('/programme/{id:[0-9]+}/restore',  \AfricaGates\Admin\Controllers\QuestionnairesController::class.':restoreRow');
            // Setting the questionnaire up by talking it through: the assistant writes the brief,
            // the outcomes, rules and knowledge through tool calls, and the builder shows them.
            $s->post('/programme/{id:[0-9]+}/assistant', \AfricaGates\Admin\Controllers\QuestionnairesController::class.':assistant');
            // Rehearsal. The pane drives a real test submission through the nominee's own
            // endpoints, so there is no second implementation of the interview to keep in
            // step — these two routes only set one up and act on what it found.
            $s->get('/programme/{id:[0-9]+}/rehearse',  \AfricaGates\Admin\Controllers\QuestionnairesController::class.':rehearse');
            $s->post('/programme/{id:[0-9]+}/rehearse', \AfricaGates\Admin\Controllers\QuestionnairesController::class.':rehearseAct');
            $s->get('/{id:[0-9]+}',                \AfricaGates\Admin\Controllers\QuestionnairesController::class.':show');
            $s->post('/{id:[0-9]+}/invite',        \AfricaGates\Admin\Controllers\QuestionnairesController::class.':invite');
            $s->post('/{id:[0-9]+}/reopen',        \AfricaGates\Admin\Controllers\QuestionnairesController::class.':reopen');
            $s->post('/{id:[0-9]+}/republish',     \AfricaGates\Admin\Controllers\QuestionnairesController::class.':republish');
            // Read the attached documents. Synchronous, budgeted by the capability, and
            // cached on file content — pressing it twice on an unchanged dossier costs
            // nothing. The result is advisory notes for a reviewer, never a score.
            $s->post('/{id:[0-9]+}/analyse',       \AfricaGates\Admin\Controllers\QuestionnairesController::class.':analyse');
            // Only a test can be deleted; the service refuses anything else, so a mistyped id
            // cannot take a nominee's own account of their work with it.
            $s->post('/{id:[0-9]+}/delete-test',   \AfricaGates\Admin\Controllers\QuestionnairesController::class.':deleteTest');
        });

        // ── superadmin-only areas (RBAC, Task B6) ─────────────────────
        $a->group('/judges', function (RouteCollectorProxy $s) {
            $s->get('',                     AdminJudgesController::class.':index');
            // ── THE ROUND, AS A SCHEDULE ─────────────────────────────────────
            //
            // BEFORE /{id}, because "schedule" is not a number and the ordering convention
            // in this file is to put the word routes above the numeric ones anyway.
            //
            // Reads the sittings out of `gates_interviews` and says which judge is expected
            // where. The Google check is a POST per sitting rather than part of the render:
            // forty sittings is forty round trips to an Apps Script deployment, and a screen
            // that spends the script's quota every time somebody glances at it is a screen
            // that stops working during the round it exists for.
            $s->get('/schedule',            AdminJudgesController::class.':schedule');
            $s->post('/schedule/remind',    AdminJudgesController::class.':remind');
            $s->post('/schedule/{id:[0-9]+}/verify', AdminJudgesController::class.':verify');
            $s->get('/new',                 AdminJudgesController::class.':form');
            $s->post('/new',                AdminJudgesController::class.':save');
            $s->get('/{id:[0-9]+}',         AdminJudgesController::class.':form');
            $s->post('/{id:[0-9]+}',        AdminJudgesController::class.':save');
            $s->post('/{id:[0-9]+}/delete', AdminJudgesController::class.':delete');
            $s->post('/{id:[0-9]+}/regenerate-form', AdminJudgesController::class.':regenerateForm');
        })->add(new RoleMiddleware('superadmin'));

        $a->group('/admins', function (RouteCollectorProxy $s) {
            $s->get('',                     AdminAdminsController::class.':index');
            $s->get('/new',                 AdminAdminsController::class.':form');
            $s->post('/new',                AdminAdminsController::class.':save');
            $s->get('/{id:[0-9]+}',         AdminAdminsController::class.':form');
            $s->post('/{id:[0-9]+}',        AdminAdminsController::class.':save');
            $s->post('/{id:[0-9]+}/toggle', AdminAdminsController::class.':toggle');
        })->add(new RoleMiddleware('superadmin'));

        // ── HEALTH: READ BY superadmin, admin AND viewer (owner, 4 Oct 2026, GAPS §8d) ──
        //
        // The integrations check and email health, and only their READS: the page and the
        // read-only diagnostics (every probe is a read; the mail diagnosis stops at MAIL
        // FROM). Their published URLs stay under /settings — every mail alert ever sent
        // links /admin/settings/mail — and Permissions::SUBPATH_SECTIONS maps them to the
        // `health` gate. Everything on those pages that CHANGES configuration or costs
        // money (the transport switch, the send rules, rotating the events token, lifting
        // a suppression, sending a real test message) stays in the superadmin group below.
        $a->group('/settings', function (RouteCollectorProxy $s) {
            $s->get('/providers',      AdminSettingsController::class.':providers');
            $s->post('/providers/run', AdminSettingsController::class.':providersRun');
            $s->get('/mail',           \AfricaGates\Admin\Controllers\MailHealthController::class.':index');
            $s->post('/mail/diagnose', \AfricaGates\Admin\Controllers\MailHealthController::class.':diagnose');
        });

        // ── WHAT THE PLATFORM NOTICED ON ITS OWN ───────────────────────────────
        //
        // Derived on read from the platform's own records (Admin\Services\ConsoleAlerts):
        // an email outage, a stalled schedule, chargebacks on a clock, schema behind the
        // code. The top bar's alert pill and Home's "needs a person" read the same list.
        // The staff side of the volunteer workspace (consoles v7 §6; review slice V1). Its own
        // `volunteers` section in Permissions: superadmin and admin (owner, 31 Oct 2026).
        $a->get('/volunteers',  \AfricaGates\Admin\Controllers\VolunteersController::class.':index');
        $a->post('/volunteers', \AfricaGates\Admin\Controllers\VolunteersController::class.':act');
        // The Love Stations' queue: check, categorise, accept an offer, record the hand-over
        // (never close), and the Phase 0 switch. Declared in the module (LoveExchange\Routes).
        \AfricaGates\LoveExchange\Routes::consoleRoutes($a);
        // Where staff decide what leads and volunteers asked for (§2.6). Mapped to `finance`.
        $a->get('/requests',  \AfricaGates\Admin\Controllers\RequestsController::class.':index');
        $a->post('/requests', \AfricaGates\Admin\Controllers\RequestsController::class.':act');
        $a->get('/alerts', \AfricaGates\Admin\Controllers\AlertsController::class.':index');
        // Errors visitors saw (the `faults` alert's page). Unmapped in Permissions, so the guard
        // holds it to superadmin: an entry carries file paths and stack frames.
        $a->get('/errors', \AfricaGates\Admin\Controllers\ErrorsController::class.':index');
        // "Assign to me" — the alert's owner and its timeline (AdminConsole v2).
        $a->post('/alerts/{key:[a-z_]+}/assign', \AfricaGates\Admin\Controllers\AlertsController::class.':assign');

        // ── THE ADMIN'S OWN CONSOLE: PINNED VIEWS AND THE SIDEBAR ─────────────────
        //
        // Stored per admin, server-side (gates_admin_pins, gates_admin_prefs), so a pin
        // follows somebody to another browser. `/admin/me/` changes nothing on the
        // platform, which is why AdminAuthMiddleware lets a read-only role write here.
        $a->post('/me/pins',                     \AfricaGates\Admin\Controllers\ConsoleMeController::class.':pin');
        $a->post('/me/pins/{id:[0-9]+}/unpin',   \AfricaGates\Admin\Controllers\ConsoleMeController::class.':unpin');
        $a->post('/me/sidebar',                  \AfricaGates\Admin\Controllers\ConsoleMeController::class.':sidebar');
        $a->post('/me/feedback',                 \AfricaGates\Admin\Controllers\ConsoleMeController::class.':feedback');

        $a->group('/settings', function (RouteCollectorProxy $s) {
            $s->get('',  AdminSettingsController::class.':form');
            $s->post('', AdminSettingsController::class.':save');
            // ── ASK EVERY PROVIDER, RIGHT NOW ────────────────────────────────
            //
            // The page an operator opens when something "is not working" and no screen
            // will say which link is broken. Every probe is a READ — a balance, an account,
            // a model list — so pressing it never sends an SMS, opens a transaction or
            // synthesises audio. See ProviderProbe.
            // ── AND THE ONE THING ON THAT PAGE THAT ACTUALLY SENDS ───────────
            //
            // A gateway can pass every read this platform can perform and still deliver
            // nothing: the Africa's Talking sandbox rings a simulator, an unapproved Termii
            // sender ID is refused behind a 200, and a Twilio trial account accepts only
            // numbers verified in its console. All three read as working everywhere else.
            // A number typed by hand, capped per admin per hour, opt-out honoured.
            $s->post('/providers/send-test', AdminSettingsController::class.':providersSendTest');
            // ── IS EMAIL WORKING, AND WHY NOT ────────────────────────────────
            //
            // Where every mail alert points. The diagnosis walks the SMTP conversation
            // to MAIL FROM and stops: it never sends, so it can run by itself hourly.
            $s->post('/mail/sending',  \AfricaGates\Admin\Controllers\MailHealthController::class.':sending');
            $s->post('/mail/apps-script', \AfricaGates\Admin\Controllers\MailHealthController::class.':appsScript');
            $s->post('/mail/use-env',  \AfricaGates\Admin\Controllers\MailHealthController::class.':useEnv');
            $s->post('/mail/rules',    \AfricaGates\Admin\Controllers\MailHealthController::class.':rules');
            $s->post('/mail/events/rotate', \AfricaGates\Admin\Controllers\MailHealthController::class.':rotate');
            $s->post('/mail/suppression/{id:[0-9]+}/lift', \AfricaGates\Admin\Controllers\MailHealthController::class.':lift');
            // ── TAKE BACK A BATCH OF WORKED-OUT PRONUNCIATIONS ───────────────
            //
            // A name is asked about once, ever, so a bad run of answers is otherwise
            // permanent — and `gates_name_says.source` was added to make this possible,
            // with its migration promising the button, while no delete path existed
            // anywhere. Answers a person gave are refused by the service.
            $s->post('/voice/forget', AdminSettingsController::class.':voiceForget');
            $s->post('/smtp-test', AdminSettingsController::class.':smtpTest');
            $s->post('/test-ai',   AdminSettingsController::class.':testAi');
            $s->post('/probe-ai',  AdminSettingsController::class.':probeAi');
            // The same confidence check for the Google side. Read-only actions only — a live
            // write would leave a real event in the operator's diary and mail everybody on it.
            $s->post('/probe-sync', AdminSettingsController::class.':probeSync');
            $s->post('/run-cron',  AdminSettingsController::class.':runCron');
            // One task, not the whole pass — the answer to "I paid and my votes did
            // not appear" without waiting on a CPI recompute. Idempotent.
            $s->post('/reconcile-payments', AdminSettingsController::class.':reconcilePayments');
            // Hear one name in the door's voice before an evening rather than after it.
            // The only place in this codebase permitted to synthesise inside a request —
            // see the docblock, which says why and how narrow the exception is.
            $s->post('/voice-preview', AdminSettingsController::class.':voicePreview');
            $s->get('/voice-sample/{key}', AdminSettingsController::class.':voiceSample');
        })->add(new RoleMiddleware('superadmin'));

        // ── THE REHEARSAL SANDBOX ───────────────────────────────────────────
        //
        // Superadmin, and reachable from a browser rather than only `bin/console demo:seed`,
        // for the same reason the legal seeder is: this deploys to cPanel where there is
        // frequently no shell, and a capability that only exists behind SSH does not exist
        // for the person running the awards. Both create and destroy data.
        $a->get('/sandbox',         \AfricaGates\Admin\Controllers\SandboxController::class.':index')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/sandbox/build',  \AfricaGates\Admin\Controllers\SandboxController::class.':build')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/sandbox/remove', \AfricaGates\Admin\Controllers\SandboxController::class.':remove')
            ->add(new RoleMiddleware('superadmin'));
        // Mints a real sign-in code for the sandbox judge — the demo judge's address is at
        // demo.invalid, so the emailed code could never arrive and the whole judge portal
        // was unreachable in the sandbox. Superadmin like the rest of this screen, and the
        // seeder fixes the address internally so this can never be aimed at a real judge.
        $a->post('/sandbox/judge-code', \AfricaGates\Admin\Controllers\SandboxController::class.':judgeCode')
            ->add(new RoleMiddleware('superadmin'));

        // ── THE INTERVIEW BOT ───────────────────────────────────────────────
        //
        // Superadmin only, and in `configuration`, because this screen holds an API key
        // for a third-party service that sits in judging interviews. It reads the
        // environment as a fallback, so a deploy that already set the env vars keeps
        // working with nothing typed here.
        $a->get('/attendee',       \AfricaGates\Admin\Controllers\AttendeeController::class.':index')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/attendee',      \AfricaGates\Admin\Controllers\AttendeeController::class.':save')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/attendee/test', \AfricaGates\Admin\Controllers\AttendeeController::class.':test')
            ->add(new RoleMiddleware('superadmin'));

        // ── WHAT WE TELL THE MODELS TO DO ───────────────────────────────────
        //
        // Superadmin only — not because an edit is dangerous the way a payout is (the
        // injection fence and the advisory rule are both enforced outside anything typed
        // there), but because the blast radius is every future call to that feature and the
        // effect is invisible at the point of use. A moderator would not see the wording
        // that scored the nomination in front of them.
        //
        // `{capability}` is a dotted name — `nomination.triage` — so the placeholder has to
        // accept a dot. Constrained rather than left open: the controller refuses anything
        // not in the registry anyway, and a pattern that also matched slashes would swallow
        // the /revert and /activate routes below it.
        $ap = \AfricaGates\Admin\Controllers\AiPromptsController::class;
        $a->get ('/ai-prompts',                            $ap.':index')
            ->add(new RoleMiddleware('superadmin'));
        $a->get ('/ai-prompts/{capability:[A-Za-z0-9._-]+}', $ap.':edit')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/ai-prompts/{capability:[A-Za-z0-9._-]+}', $ap.':save')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/ai-prompts/{capability:[A-Za-z0-9._-]+}/activate', $ap.':activate')
            ->add(new RoleMiddleware('superadmin'));
        $a->post('/ai-prompts/{capability:[A-Za-z0-9._-]+}/revert',   $ap.':revert')
            ->add(new RoleMiddleware('superadmin'));

        // Outbound webhooks — integration endpoints for AI agents & platforms.
        $a->group('/webhooks', function (RouteCollectorProxy $s) {
            $s->get('',                     AdminWebhooksController::class.':index');
            $s->get('/new',                 AdminWebhooksController::class.':form');
            $s->post('/new',                AdminWebhooksController::class.':save');
            $s->get('/{id:[0-9]+}',         AdminWebhooksController::class.':form');
            $s->post('/{id:[0-9]+}',        AdminWebhooksController::class.':save');
            $s->post('/{id:[0-9]+}/delete', AdminWebhooksController::class.':delete');
            $s->post('/{id:[0-9]+}/test',   AdminWebhooksController::class.':test');
        })->add(new RoleMiddleware('superadmin'));
    // Auth runs first (outermost), then the per-section RBAC guard, then — for a console
    // opened from the member's account — a fresh code before a write in Finance or
    // Configuration (AccountReconfirmMiddleware).
    })->add(new \AfricaGates\Middleware\AccountReconfirmMiddleware('console'))
      ->add(new SectionGuardMiddleware())
      ->add(new AdminAuthMiddleware($app->getContainer()->get(\AfricaGates\Admin\Services\AuthService::class)));
};
