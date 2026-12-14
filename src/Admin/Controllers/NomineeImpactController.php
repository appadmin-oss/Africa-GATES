<?php
declare(strict_types=1);

namespace AfricaGates\Admin\Controllers;

use AfricaGates\Admin\Services\AuditService;
use AfricaGates\Services\PublicImpact;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The "Documented impact" card on a nominee's edit page (Services\PublicImpact).
 *
 * Before this there was no screen at all that could mark a line of a dossier verified:
 * `verified` was written by the demo seeder and nothing else, so the ballot's "N reviewed"
 * block could never appear for a real nominee. These two actions are the whole of it —
 * check a row, and decide whether it goes on their public page — plus adding a public
 * record staff found themselves. Every change is audited against the nominee, so the
 * edit page's own History card shows it.
 *
 * The routes live under /admin/nominees, so the section guard gives them exactly the
 * nominees page's access: nothing here widens who can do what.
 */
final class NomineeImpactController
{
    public function __construct(private readonly ?AuditService $audit = null) {}

    /** POST /admin/nominees/{id}/impact/{eid}/{action:verify|show|hide} */
    public function act(Request $req, Response $res, array $args): Response
    {
        $id     = (int) ($args['id'] ?? 0);
        $eid    = (int) ($args['eid'] ?? 0);
        $action = (string) ($args['action'] ?? '');
        $admin  = (int) ($_SESSION['admin_id'] ?? 0);

        $why = PublicImpact::apply($id, $eid, $action, $admin);
        if ($why === null) {
            $this->audit?->record($admin, 'nominee.impact.' . $action, 'nominee', $id, ['evidence_id' => $eid]);
            $_SESSION['flash_ok'] = match ($action) {
                'verify'   => 'Marked as checked.',
                'show'     => 'Now shown on their public page.',
                default    => 'Taken off their public page.',
            };
        } else {
            $_SESSION['flash_error'] = $why;
        }
        return $res->withHeader('Location', "/admin/nominees/$id/edit#impact")->withStatus(303);
    }

    /**
     * POST /admin/nominees/{id}/profile-kind — correct what kind of profile their /@handle is
     * (Social\ProfileKind). Blank goes back to reading it from the nomination. It is saved on
     * the HOLDER, so a registered profile's correction covers every entry it stood in.
     */
    public function kind(Request $req, Response $res, array $args): Response
    {
        $id    = (int) ($args['id'] ?? 0);
        $admin = (int) ($_SESSION['admin_id'] ?? 0);
        $pick  = trim((string) (((array) $req->getParsedBody())['archetype'] ?? ''));
        $handle = \AfricaGates\Services\Social\Handles::forNominee($id);
        $who = $handle !== null ? \AfricaGates\Services\Social\Handles::resolve($handle) : null;
        $sp = $who !== null ? \AfricaGates\Services\Social\SocialProfile::build($who) : null;
        $why = $sp === null ? 'This nominee has no public profile yet.'
             : \AfricaGates\Services\Social\Handles::setArchetype($who['type'], (int) $who['id'], $pick !== '' ? $pick : null, (string) $sp['family']);
        if ($why === null) {
            $this->audit?->record($admin, 'nominee.profile_kind', 'nominee', $id, ['archetype' => $pick !== '' ? $pick : null]);
            $_SESSION['flash_ok'] = $pick !== '' ? 'Profile type saved.' : 'Profile type will be worked out from the nomination again.';
        } else {
            $_SESSION['flash_error'] = $why;
        }
        return $res->withHeader('Location', "/admin/nominees/$id/edit#public-profile")->withStatus(303);
    }

    /** POST /admin/nominees/{id}/impact — add a public record staff found. */
    public function add(Request $req, Response $res, array $args): Response
    {
        $id    = (int) ($args['id'] ?? 0);
        $admin = (int) ($_SESSION['admin_id'] ?? 0);
        [$newId, $why] = PublicImpact::add($id, (array) $req->getParsedBody(), $admin);
        if ($newId !== null) {
            $this->audit?->record($admin, 'nominee.impact.add', 'nominee', $id, ['evidence_id' => $newId]);
            $_SESSION['flash_ok'] = 'Added to their record.';
        } else {
            $_SESSION['flash_error'] = $why;
        }
        return $res->withHeader('Location', "/admin/nominees/$id/edit#impact")->withStatus(303);
    }
}
