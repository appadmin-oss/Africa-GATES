<?php
declare(strict_types=1);

namespace Tests\Unit;

use AfricaGates\Services\NomineeDetails;
use Illuminate\Database\Capsule\Manager as DB;
use Tests\TestCase;

/**
 * "Send the nominee their profile link again" said "Could not locate the created nominee record."
 * for nominees that were live: it searched by the nomination's typed name and category, so any
 * rename, category move, merge, or merge-at-approval lost them. NomineeDetails::nomineeFor
 * follows the saved link instead.
 */
final class NomineeForNominationTest extends TestCase
{
    private function cat(): int
    {
        return (int) DB::table('gates_award_categories')->insertGetId(['cycle_id' => 1, 'title' => 'Faith leader', 'slug' => 'fl-' . bin2hex(random_bytes(3)), 'sort_order' => 1]);
    }

    private function nominee(int $cat, string $name, string $status = 'approved'): int
    {
        return (int) DB::table('gates_nominees')->insertGetId(['category_id' => $cat, 'name' => $name, 'status' => $status]);
    }

    private function nomination(int $cat, string $name, ?int $mergedInto = null): object
    {
        $id = (int) DB::table('gates_nominations')->insertGetId(['cycle_id' => 1, 'category_id' => $cat, 'nominee_name' => $name,
            'nominee_email' => 'n' . bin2hex(random_bytes(3)) . '@example.test', 'nominator_name' => 'A Nominator', 'nominator_email' => 'a@example.test',
            'reason' => 'Served the community.', 'status' => 'approved', 'merged_into' => $mergedInto, 'created_at' => date('Y-m-d H:i:s')]);
        return DB::table('gates_nominations')->where('id', $id)->first();
    }

    private function link(int $nomineeId, int $nominationId): void
    {
        DB::table('gates_nominee_details')->insert(['nominee_id' => $nomineeId, 'nomination_id' => $nominationId,
            'emails' => '[]', 'phones' => '[]', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    public function test_a_renamed_nominee_is_still_found(): void
    {
        $cat = $this->cat();
        $nid = $this->nominee($cat, 'Christ Evangelical and Power Ministry');
        $nom = $this->nomination($cat, 'Christ Evangelical and Power Ministry');
        $this->link($nid, (int) $nom->id);
        DB::table('gates_nominees')->where('id', $nid)->update(['name' => 'Christ Evangelical & Power Ministry Intl']);
        $this->assertSame($nid, NomineeDetails::nomineeFor($nom));
    }

    public function test_a_nominee_moved_to_another_category_is_still_found(): void
    {
        $cat = $this->cat();
        $nid = $this->nominee($cat, 'Grace Chapel');
        $nom = $this->nomination($cat, 'Grace Chapel');
        $this->link($nid, (int) $nom->id);
        DB::table('gates_nominees')->where('id', $nid)->update(['category_id' => $this->cat()]);
        $this->assertSame($nid, NomineeDetails::nomineeFor($nom));
    }

    public function test_a_merged_away_nominee_resolves_to_its_survivor(): void
    {
        $cat = $this->cat();
        $keep = $this->nominee($cat, 'Living Faith Assembly');
        $gone = $this->nominee($cat, 'Living Faith Assembley');
        $nom = $this->nomination($cat, 'Living Faith Assembley');
        $this->link($gone, (int) $nom->id);
        DB::table('gates_nominees')->where('id', $gone)->update(['merged_into' => $keep]);
        $this->assertSame($keep, NomineeDetails::nomineeFor($nom));
    }

    public function test_a_nomination_approved_as_a_merge_finds_the_earlier_entry(): void
    {
        $cat = $this->cat();
        $nid = $this->nominee($cat, 'Redeemed Gospel Church');
        $earlier = $this->nomination($cat, 'Redeemed Gospel Church');
        $this->link($nid, (int) $earlier->id);
        $later = $this->nomination($cat, 'Redeemd Gospel Chruch', (int) $earlier->id);
        $this->assertSame($nid, NomineeDetails::nomineeFor($later));
    }

    public function test_without_a_link_the_name_decides_but_never_guesses_between_two(): void
    {
        $cat = $this->cat();
        $nid = $this->nominee($cat, 'Dr. Ada Obi');
        $this->assertSame($nid, NomineeDetails::nomineeFor($this->nomination($cat, 'ada obi')));
        $this->nominee($cat, 'Ada Obi');
        $this->assertSame(0, NomineeDetails::nomineeFor($this->nomination($cat, 'Ada Obi')), 'two people of that name: refuse, as approval does');
    }

    public function test_a_removed_entry_is_not_returned(): void
    {
        $cat = $this->cat();
        $nid = $this->nominee($cat, 'Old Entry');
        $nom = $this->nomination($cat, 'Old Entry Renamed');
        $this->link($nid, (int) $nom->id);
        DB::table('gates_nominees')->where('id', $nid)->delete();
        $this->assertSame(0, NomineeDetails::nomineeFor($nom));
    }
}
