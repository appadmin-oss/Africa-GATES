<?php
declare(strict_types=1);

namespace AfricaGates\Controllers;

use AfricaGates\Services\CommunityService;
use AfricaGates\Services\Social\Handles;
use AfricaGates\Services\Social\SocialProfile;
use AfricaGates\Support\{Assets, Schema, SiteUrl};
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

/**
 * `/@handle` — a nominee's profile, the way an account is a page on X (Social\SocialProfile).
 *
 * One page per person or organisation, laid out by what they are (Social\ProfileKind): tabs
 * as `?tab=`, swapped from memory by site-nav (`data-tabs`). A handle that has moved — a
 * nominee since linked to a registry profile, or merged — is a 301 to where they are now, so
 * an address that was shared keeps working.
 */
final class HandleController
{
    public function __construct(private readonly Twig $view, private readonly ?CommunityService $community = null) {}

    public function show(Request $req, Response $res, array $args): Response
    {
        $raw = (string) ($args['handle'] ?? '');
        $who = Handles::resolve($raw);
        if ($who === null) throw new HttpNotFoundException($req);
        $tab = (string) ($req->getQueryParams()['tab'] ?? '');
        if ($who['handle'] !== $raw) {   // moved, or typed in capitals
            return $res->withHeader('Location', '/@' . $who['handle'] . ($tab !== '' && preg_match('/^[a-z]+$/', $tab) ? '?tab=' . $tab : ''))->withStatus(301);
        }

        if ($who['type'] === 'user') return $this->member($req, $res, (int) $who['id']);

        $sp = SocialProfile::build($who, (int) ($_SESSION['user_id'] ?? 0));
        if ($sp === null) throw new HttpNotFoundException($req);
        if (!isset($sp['tabs'][$tab])) $tab = (string) $sp['lead'];

        $base = SiteUrl::base($req);
        $path = '/@' . $sp['handle'];
        $image = (string) (Assets::absoluteOg($sp['avatar'] !== '' ? $sp['avatar'] : null) ?? '');
        $lead = $sp['bio'] !== '' ? $sp['bio'] : ($sp['story'] !== '' ? $sp['story'] : '');
        $meta = $sp['name'] . ' (@' . $sp['handle'] . ') · ' . $sp['kind_label'] . ' on Africa GATES'
              . ($lead !== '' ? '. ' . $lead : '. Nominations, documented impact and recognition, checked by the Africa GATES team.');
        if (mb_strlen($meta) > 160) $meta = rtrim(mb_substr($meta, 0, 157)) . '…';

        return $this->view->render($res, 'pages/handle.twig', [
            'page_title'       => $sp['name'] . ' (@' . $sp['handle'] . ') — Africa GATES',
            'meta_description' => $meta,
            'og_title'         => $sp['name'] . ' (@' . $sp['handle'] . ')',
            'og_type'          => 'profile',
            // The Works tab draws a verified work with the Pulse's own card (Social\Works).
            'viewer_signed'    => (int) ($_SESSION['user_id'] ?? 0) > 0,
            'og_username'      => $sp['handle'],
            'og_image_alt'     => $sp['name'],
            'gates_page'       => 'registry',
            // One canonical per person: tabs are views of it, not other pages.
            'canonical_path'   => $path,
            'sp'               => $sp,
            'breadcrumbs'      => [
                ['label' => 'Africa GATES', 'url' => '/'],
                $sp['family'] === 'person' ? ['label' => 'People', 'url' => '/discover?tab=people'] : ['label' => 'Organisations', 'url' => '/discover?tab=orgs'],
                ['label' => $sp['name']],
            ],
            'tab'              => $tab,
            'schema'           => Schema::socialProfile($sp, $base, $base . $path, $image),
            // "Work with me" on a registered profile's Business tab (Services\Business\Enquiries);
            // it posts to the registry address, which answers back here.
            'enquire_url'      => $who['type'] === 'profile' && $sp['business'] !== null && !$sp['owner'] && \AfricaGates\Services\Business\Enquiries::ready()
                                    ? '/registry/' . rawurlencode((string) $sp['profile_row']['slug']) . '/enquire' : '',
            'enquiry'          => $who['type'] === 'profile' ? BusinessController::takeState('profile', (int) $who['id']) : null,
        ] + ($image !== '' ? ['og_image' => $image] : []));
    }

    /** POST /@{handle}/follow — toggles; a plain form, so it works without script. */
    public function follow(Request $req, Response $res, array $args): Response
    {
        $who = Handles::resolve((string) ($args['handle'] ?? ''));
        // Following is for nominees and organisations; a member's page has no follow.
        if ($who === null || $who['type'] === 'user') throw new HttpNotFoundException($req);
        $back = '/@' . $who['handle'];
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid < 1) return $res->withHeader('Location', '/account/login?next=' . rawurlencode($back))->withStatus(303);
        $r = ($this->community ?? new CommunityService())->toggleFollow($uid, $who['type'], (int) $who['id']);
        if (empty($r['ok'])) $_SESSION['flash_error'] = (string) ($r['message'] ?? 'That did not work. Please try again.');
        return $res->withHeader('Location', $back)->withStatus(303);
    }

    /**
     * A member's own page (Social\MemberProfile) — there only because they switched it on.
     * NOINDEX: agreeing that people who have the link may see you is not agreeing to be a
     * search result; a nominee is public by the act of standing, a member is not.
     */
    private function member(Request $req, Response $res, int $userId): Response
    {
        $mp = \AfricaGates\Services\Social\MemberProfile::build($userId, (int) ($_SESSION['user_id'] ?? 0));
        if ($mp === null) throw new HttpNotFoundException($req);
        return $this->view->render($res, 'pages/handle-member.twig', [
            'page_title'       => $mp['name'] . ' (@' . $mp['handle'] . ') — Africa GATES',
            'meta_description' => $mp['name'] . ' on Africa GATES' . ($mp['headline'] !== '' ? ' · ' . $mp['headline'] : '') . '.',
            'meta_robots'      => 'noindex',
            'canonical_path'   => '/@' . $mp['handle'],
            'gates_page'       => 'registry',
            'mp'               => $mp,
            // The Pulse card draws Save and a live reaction only for a signed-in viewer.
            'viewer_signed'    => (int) ($_SESSION['user_id'] ?? 0) > 0,
            // X's profile tabs: Posts, and Works once a person has verified one.
            'tab'              => (($req->getQueryParams()['tab'] ?? '') === 'works') ? 'works' : 'posts',
        ]);
    }
}
