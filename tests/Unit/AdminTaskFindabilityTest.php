<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Admin\Support\AdminNav;
use AfricaGates\Admin\Support\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * Can somebody FIND the page for a real task, from the rail, in at most two clicks?
 *
 * A stand-in for a tree test (NN/g): fifteen tasks the console exists for, each with the page
 * that answers it and the group a person doing that job would look in. For every role the
 * guard lets open the page, it must be a rail item, or a child of a rail item that role can
 * see (one click to the parent, one on its "also here" strip) — and it must live in the group
 * named. It cannot replace watching people use the rail; it does stop a regrouping from
 * quietly burying a task, which is how Nominees once ended up as the fourth link in another
 * page's strip.
 */
final class AdminTaskFindabilityTest extends TestCase
{
    /** task => [href, group a person would look in] */
    private const TASKS = [
        'Approve a waiting nomination'            => ['/admin/nominations/review', 'Awards'],
        'Find a nominee and edit their details'   => ['/admin/nominees', 'Awards'],
        'Read a nominee\'s questionnaire'         => ['/admin/questionnaires', 'Awards'],
        'Publish a category\'s shortlist'         => ['/admin/shortlists', 'Awards'],
        'See which judges still owe scores'       => ['/admin/judges', 'Awards'],
        'Release an edition\'s results'           => ['/admin/result-release', 'Awards'],
        'Set up an event and its tickets'         => ['/admin/events', 'Engage'],
        'Check volunteers\' hours'                => ['/admin/volunteers', 'Engage'],
        'Answer a partner enquiry'                => ['/admin/partners', 'Audience'],
        'Send the newsletter'                     => ['/admin/campaigns/newsletter', 'Audience'],
        'Moderate waiting comments'               => ['/admin/moderation', 'Content'],
        'Pack today\'s shop orders'               => ['/admin/shop/orders/print', 'Shop'],
        'Refund a payment'                        => ['/admin/refunds', 'Money'],
        'Find what failed for a visitor\'s error' => ['/admin/errors', 'System'],
        'Check whether email is being delivered'  => ['/admin/settings/mail', 'System'],
    ];

    public function test_every_task_is_two_clicks_from_the_rail_in_the_group_a_person_would_try(): void
    {
        $lost = [];
        foreach (self::TASKS as $task => [$href, $group]) {
            $home = null;
            foreach (AdminNav::groups() as $g) foreach ($g['items'] as $i) {
                if ($i['href'] === $href || in_array($href, array_column($i['children'] ?? [], 'href'), true)) $home = $g['label'];
            }
            if ($home !== $group) $lost[] = "$task: in " . ($home ?? 'no group') . ", expected $group";

            foreach (array_keys(Permissions::ROLES) as $role) {
                if (!Permissions::canOpen($role, $href)) continue;
                $found = false;
                foreach (AdminNav::forRole($role)['groups'] as $g) foreach ($g['items'] as $i) {
                    if ($i['href'] === $href || in_array($href, array_column($i['children'] ?? [], 'href'), true)) $found = true;
                }
                if (!$found) $lost[] = "$task: $role can open it but cannot reach it from the rail";
            }
        }
        $this->assertSame([], $lost);
    }
}
