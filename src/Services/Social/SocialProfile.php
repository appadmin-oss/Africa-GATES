<?php
declare(strict_types=1);

namespace AfricaGates\Services\Social;

use AfricaGates\Services\Business\Showcase;
use AfricaGates\Support\NationsLive;
use AfricaGates\Services\NomineeClaimService;
use AfricaGates\Services\ProfilePage;
use AfricaGates\Services\PublicImpact;
use AfricaGates\Services\Recognitions;
use AfricaGates\Support\NomineeUrl;
use AfricaGates\Support\SchemaHas;
use AfricaGates\Services\CyclePolicy;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Everything `/@handle` shows, for a registry profile or a nominee who never registered.
 *
 * ══════════════════════════════════════════════════════════════════════════════
 * ONE PERSON, EVERY NOMINATION
 * ══════════════════════════════════════════════════════════════════════════════
 *
 * The ballot is a page per ENTRY — one category, one edition. A profile is the page per
 * PERSON (or organisation): every entry they have stood in, what they posted, what staff
 * checked and published about their impact, what verified issuers gave them, who follows
 * them. That is what makes being nominated worth something after the voting closes, and it
 * is what a search engine indexes as the person.
 *
 * Every fact comes from a table that already decides it — nothing is counted here that is
 * not already public somewhere: a vote total is on the ballot, a win is on the results
 * page, an impact item was published by a person (PublicImpact), a recognition came from a
 * verified issuer (Recognitions). Posts are threads the holder wrote in the community.
 *
 * What KIND of profile it is — and so what leads — is ProfileKind's job.
 */
final class SocialProfile
{
    public const POSTS = 20;

    /**
     * @param array{type:'profile'|'nominee', id:int, handle:string} $who from Handles::resolve()
     * @return array<string,mixed>|null null when the holder is not public
     */
    public static function build(array $who, int $viewerId = 0): ?array
    {
        return $who['type'] === 'profile'
            ? self::forProfile((int) $who['id'], $who['handle'], $viewerId)
            : self::forNominee((int) $who['id'], $who['handle'], $viewerId);
    }

    private static function forProfile(int $pid, string $handle, int $viewerId): ?array
    {
        $p = DB::table('gates_profiles')->where('id', $pid)->where('status', 'approved')->first();
        if (!$p || !empty($p->merged_into)) return null;
        $p = (array) $p;
        $entries = self::entries(fn ($q) => $q->where('n.profile_id', $pid));
        $ids = array_column($entries, 'id');

        $family = ProfileKind::family((string) ($p['profile_type'] ?? 'individual'));
        $owner  = ProfilePage::owns($viewerId, $pid);
        $holders = self::claimants($ids);
        $email = strtolower(trim((string) ($p['email'] ?? '')));
        if ($email !== '') {
            foreach (DB::table('gates_users')->whereRaw('LOWER(email) = ?', [$email])->where('email_verified', 1)->pluck('id') as $u) $holders[] = (int) $u;
        }

        $out = self::shape([
            'holder'   => ['type' => 'profile', 'id' => $pid],
            'handle'   => $handle,
            'name'     => (string) $p['display_name'],
            'family'   => $family,
            'bio'      => trim(strip_tags((string) ($p['bio'] ?? ''))),
            'tagline'  => (string) ($p['category'] ?? ''),
            'story'    => '',
            'avatar'   => (string) ($p['avatar_path'] ?? ''),
            'cover'    => (string) ($p['cover_path'] ?? ''),
            'country'  => (string) ($p['country_code'] ?? ''),
            'city'     => (string) ($p['location_city'] ?? ''),
            'org'      => '',
            'since'    => (string) ($p['registered_at'] ?? ''),
            'since_is' => 'joined',
            'verified' => in_array((string) ($p['verification_tier'] ?? ''), ['verified', 'premium'], true),
            'links'    => self::links($p),
            'owner'    => $owner,
            'edit_url' => '/registry/' . rawurlencode((string) $p['slug']) . '?edit=1',
            'follow'   => ['profile', $pid],
            'recognition' => Recognitions::forProfile($pid),
            'business' => Showcase::forProfile($pid),
            'shop'     => ShopMakers::forHolder('profile', $pid, $ids),
            'stored_archetype' => self::storedArchetype('profile', $pid),
            'inference_text' => ['name' => (string) ($p['display_name'] ?? ''), 'tagline' => trim((string) ($p['category'] ?? '') . ' ' . (string) ($p['bio'] ?? ''))],
        ], $entries, array_values(array_unique($holders)), $viewerId);
        $out['profile_row'] = $p;
        // The registry profile's own record, as the registry page drew it (ProfilePage): the
        // Cultural Power Index described by the basis it was computed on (ProfileCpiClaimTest's
        // rule — a baseline is never credited to a jury), why the profile can be trusted, and
        // the locked evidence record. Moved with the profile, not left behind at /registry.
        $pg = ProfilePage::build($p, $viewerId);
        $out['record'] = ['cpi' => $pg['cpi'], 'trust' => $pg['trust'], 'evidence' => $pg['evidence']];
        return $out;
    }

    private static function forNominee(int $nid, string $handle, int $viewerId): ?array
    {
        $entries = self::entries(fn ($q) => $q->where('n.id', $nid));
        if ($entries === []) return null;
        $n = DB::table('gates_nominees')->where('id', $nid)->first();
        if (!$n) return null;
        $n = (array) $n;
        $holders = self::claimants([$nid]);
        $owner = $viewerId > 0 && in_array($viewerId, $holders, true);

        return self::shape([
            'holder'   => ['type' => 'nominee', 'id' => $nid],
            'handle'   => $handle,
            'name'     => (string) $n['name'],
            'family'   => self::nomineeFamily($nid),
            'bio'      => trim(strip_tags((string) ($n['tagline'] ?? ''))),
            'tagline'  => (string) ($n['tagline'] ?? ''),
            'story'    => trim(strip_tags((string) ($n['story'] ?? ''))),
            'avatar'   => (string) ($n['photo_path'] ?? ''),
            'cover'    => '',
            'country'  => (string) ($n['country_code'] ?? ''),
            'city'     => '',
            // "Kora Solar Ltd · Kora Solar Ltd": a company nominated under its own name says
            // nothing by naming its organisation, so the line is dropped when they match.
            'org'      => strcasecmp(trim((string) ($n['organisation'] ?? '')), trim((string) $n['name'])) === 0 ? '' : trim((string) ($n['organisation'] ?? '')),
            'since'    => (string) ($n['nominated_at'] ?? ''),
            'since_is' => 'nominated',
            'verified' => $holders !== [],
            'links'    => [],
            'owner'    => $owner,
            'edit_url' => '',
            'follow'   => ['nominee', $nid],
            'recognition' => Recognitions::forNominee($nid),
            'business' => Showcase::forNominee($nid),
            'shop'     => ShopMakers::forHolder('nominee', $nid),
            'stored_archetype' => self::storedArchetype('nominee', $nid),
            'inference_text' => ['organisation' => trim((string) ($n['organisation'] ?? '')), 'name' => (string) $n['name'], 'tagline' => trim((string) ($n['tagline'] ?? '') . ' ' . (string) ($n['story'] ?? ''))],
        ], $entries, $holders, $viewerId) + ['record' => ['cpi' => null, 'evidence' => null, 'trust' => array_values(array_filter([
            ['title' => 'Nomination reviewed', 'detail' => 'Approved by the Africa GATES team before it could appear on a ballot'],
            $holders !== [] ? ['title' => 'Claimed', 'detail' => 'Confirmed by the nominee through their own contact details'] : null,
        ]))]];
    }

    /** The parts both holders share. @param array<string,mixed> $b */
    private static function shape(array $b, array $entries, array $holders, int $viewerId): array
    {
        $family = $b['family'];
        $text = $b['inference_text'] + [
            'category'  => implode(' · ', array_unique(array_column($entries, 'category'))),
            'programme' => implode(' · ', array_unique(array_column($entries, 'programme'))),
        ];
        $archetype = ProfileKind::infer($family, $text, $b['stored_archetype']);

        $impact = [];
        $seen = [];
        foreach ($entries as $e) {
            foreach (PublicImpact::forNominee((int) $e['id']) as $i) {
                if (isset($seen[$i['url']])) continue;
                $seen[$i['url']] = true;
                $impact[] = $i;
            }
        }

        $words = self::kindWords($entries);
        // HOW MANY PEOPLE, NOT ONLY HOW MANY VOTES. VoterReach counts the verified people
        // behind a nomination — a paid batch resolves to its one buyer, a grant to nobody —
        // which is the figure the award itself pays 70% of the community half on, so it is
        // the one a visitor should be able to see. Printed only for a single nomination:
        // summed across two, one supporter who backed both would be counted twice, and a
        // trust figure that can overstate is worse than none. Zero means unmeasured (an
        // imported tally), never "nobody", so it is not printed either.
        $people = count($entries) === 1 ? \AfricaGates\Services\VoterReach::forNominee((int) $entries[0]['id']) : 0;
        $wins = count(array_filter($entries, static fn ($e) => $e['status'] === 'winner'));
        $votes = array_sum(array_column($entries, 'votes'));
        $open = array_values(array_filter($entries, static fn ($e) => $e['voting']));
        [$followers, $following] = self::followState($b['follow'][0], (int) $b['follow'][1], $viewerId);
        $posts = self::posts($holders);
        // The verified works its holders posted (Social\Works), beside the checked evidence.
        $workIds = [];
        foreach ($holders as $h) $workIds = array_merge($workIds, Works::verifiedIds((int) $h));
        $works = $workIds === [] ? [] : ((new \AfricaGates\Services\PulseFeedService())->page(null, min(30, count($workIds)), $viewerId ?: null, null, null, ['ids' => $workIds, 'works' => true])['items'] ?? []);
        $cc = strtoupper(trim((string) $b['country']));
        $tabs = ProfileKind::tabs($archetype, $b['business'] !== null || $b['shop'] !== []);

        // Which tab the bare address opens on: the kind's order, skipping a tab with nothing
        // in it. A creative leads with their Work and an NGO with its Impact — but a profile
        // that opens on "has not posted yet" greets every first visitor with an empty page,
        // which reads as an abandoned account. About is never empty, so there is always one.
        $filled = [
            'posts'       => $posts !== [],
            'impact'      => $impact !== [] || $works !== [],
            'recognition' => $entries !== [] || !empty($b['recognition']['active']),
            'business'    => $b['business'] !== null || $b['shop'] !== [],
            'about'       => true,
        ];
        $lead = (string) array_key_first($tabs);
        foreach (array_keys($tabs) as $t) {
            if (!empty($filled[$t])) { $lead = (string) $t; break; }
        }

        return [
            'holder'    => $b['holder'],
            'handle'    => $b['handle'],
            'name'      => $b['name'],
            'family'    => $family,
            'archetype' => $archetype,
            'kind_label'=> ProfileKind::label($archetype),
            'schema_type' => ProfileKind::schemaType($archetype),
            // The Business tab is the showcase AND the shop: either is reason enough to draw it.
            'tabs'      => $tabs,
            'lead'      => $lead,
            // The head's honours: a win before a runner-up before a nomination, newest first
            // within each — the proudest thing first, whichever year it was.
            'honours'   => self::honours($entries),
            // What supporters wrote when they voted — moderated, approved, and named only where
            // the supporter chose to be. The most human thing this platform holds about a
            // nominee, and until now it lived only on a ballot sub-page nobody was sent to.
            'kind_words' => $words,
            'bio'       => $b['bio'],
            'story'     => $b['story'],
            'avatar'    => $b['avatar'],
            'cover'     => $b['cover'],
            'country_code' => $cc,
            'place'     => implode(', ', array_filter([trim((string) $b['city']), $cc !== '' ? NationsLive::name($cc) : ''])),
            'org'       => $b['org'],
            'since'     => $b['since'] !== '' && strtotime($b['since']) ? date('Y-m-d', (int) strtotime($b['since'])) : '',
            'since_is'  => $b['since_is'],
            'verified'  => $b['verified'],
            'links'     => $b['links'],
            'owner'     => $b['owner'],
            'edit_url'  => $b['edit_url'],
            'followers' => $followers,
            'following' => $following,
            'counts'    => ['entries' => count($entries), 'wins' => $wins, 'votes' => $votes, 'people' => $people, 'impact' => count($impact) + count($works), 'posts' => count($posts)],
            'entries'   => $entries,
            'vote_now'  => $open[0] ?? null,
            'impact'    => $impact,
            'works'     => $works,
            'posts'     => $posts,
            'recognition' => $b['recognition'],
            'business'  => $b['business'],
            'shop'      => array_slice($b['shop'], 0, ShopMakers::SHOWN),
            'shop_more' => count($b['shop']) > ShopMakers::SHOWN,
        ];
    }

    /**
     * The supporters' messages across every nomination this profile holds: the warmest first
     * (most cheered, then newest), three at most, plus how many there are and where the rest
     * live. VoteMessageService::wall() is the one reader of approved messages, so a rejected
     * or deleted message cannot reach the profile by a second query that forgot a clause.
     *
     * @param list<array<string,mixed>> $entries
     * @return array{items:list<array<string,mixed>>, total:int, url:string, names:list<string>}
     */
    private static function kindWords(array $entries): array
    {
        $items = [];
        $total = 0;
        $url = '';
        foreach ($entries as $e) {
            $id = (int) $e['id'];
            $n = \AfricaGates\Services\VoteMessageService::countForNominee($id);
            if ($n < 1) continue;
            $total += $n;
            if ($url === '' && str_starts_with((string) $e['url'], '/vote/')) $url = $e['url'] . '/messages';
            foreach (\AfricaGates\Services\VoteMessageService::wall($id, 6) as $m) $items[] = $m;
        }
        // WHICH THREE. Not the newest and not simply the most cheered: research on reviews
        // finds a specific, concrete account is believed and generic praise is discounted
        // (and increasingly read as fake). So a message earns its place by saying something
        // — length, a number, a supporter willing to put their name to it — and by other
        // people's cheers; "Go Kora!!" is still on the wall, just not the first thing read.
        // Near-identical texts (a campaign pasting one line) are shown once.
        $score = static function (array $m): int {
            $b = trim((string) $m['body']);
            $len = mb_strlen($b);
            // Cheers are capped: they are a popularity signal, and uncapped they let a
            // three-word line with friends behind it outrank somebody's actual account.
            return min(5, (int) $m['cheers'])
                + ($len >= 120 ? 4 : ($len >= 60 ? 3 : ($len < 25 ? -4 : 0)))
                + (preg_match('/\d/', $b) ? 1 : 0)
                + (!empty($m['named']) ? 1 : 0);
        };
        foreach ($items as &$m) $m['score'] = $score($m);
        unset($m);
        usort($items, static fn (array $a, array $b): int
            => [-$a['score'], $b['when'], -$a['id']] <=> [-$b['score'], $a['when'], -$b['id']]);
        // WHO, by name, for the "Backed by …" line — X's "Followed by people you know". Only
        // supporters who chose to be named; the rest are counted, never guessed at.
        $names = [];
        foreach ($items as $m) {
            // First names: it is a line about people, and it has to fit one line on a phone.
            $n = (string) strtok(trim((string) $m['name']), ' ');
            if (empty($m['named']) || $n === '' || in_array($n, $names, true)) continue;
            $names[] = $n;
            if (count($names) === 2) break;
        }
        $out = [];
        $seen = [];
        foreach ($items as $m) {
            $key = mb_substr((string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $m['body'])), 0, 60);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $out[] = $m;
            if (count($out) === 3) break;
        }
        return ['items' => $out, 'total' => $total, 'url' => $url, 'names' => $names];
    }

    /** @param list<array<string,mixed>> $entries @return list<array<string,mixed>> */
    private static function honours(array $entries): array
    {
        $rank = ['winner' => 0, 'runner_up' => 1];
        usort($entries, static fn (array $a, array $b): int
            => [($rank[$a['status']] ?? 2), -(int) $a['year'], (int) $a['id']] <=> [($rank[$b['status']] ?? 2), -(int) $b['year'], (int) $b['id']]);
        return $entries;
    }

    /**
     * Every public entry — what a ballot would show — newest edition first.
     *
     * @param callable(\Illuminate\Database\Query\Builder):mixed $scope
     * @return list<array{id:int,category:string,programme:string,year:int,status:string,votes:int,voting:bool,url:string}>
     */
    private static function entries(callable $scope): array
    {
        try {
            $q = DB::table('gates_nominees as n')
                ->join('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->join('gates_award_cycles as cy', 'cy.id', '=', 'c.cycle_id')
                ->join('gates_award_programmes as p', 'p.id', '=', 'cy.programme_id')
                ->where('p.is_active', 1)
                ->whereIn('n.status', Handles::PUBLIC_STATUSES)->whereNull('n.merged_into')
                ->orderByDesc('cy.year')->orderBy('n.id');
            $scope($q);
            $out = [];
            $rows = $q->get(['n.id', 'n.status', 'n.vote_count', 'c.title as category', 'p.title as programme', 'cy.year', 'cy.id as cycle_id']);
            // "Voting is open" is the policy's answer from the cycle's own windows
            // (CyclePolicy), never the stored status label, which is a cache that can lag.
            $open = [];
            $cycleIds = array_values(array_unique(array_map(static fn ($r) => (int) $r->cycle_id, $rows->all())));
            if ($cycleIds !== []) {
                foreach (DB::table('gates_award_cycles')->whereIn('id', $cycleIds)->get() as $cy) {
                    $open[(int) $cy->id] = CyclePolicy::phaseFor($cy)->isVotingOpen();
                }
            }
            foreach ($rows as $r) {
                $out[] = [
                    'id'        => (int) $r->id,
                    'category'  => (string) $r->category,
                    'programme' => (string) $r->programme,
                    'year'      => (int) $r->year,
                    'status'    => (string) $r->status,
                    'votes'     => (int) $r->vote_count,
                    'voting'    => $open[(int) $r->cycle_id] ?? false,
                    'url'       => NomineeUrl::path((int) $r->id),
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** The family a nomination declared, through the details row that remembers it. */
    private static function nomineeFamily(int $nid): string
    {
        try {
            if (SchemaHas::table('gates_nominee_details') && SchemaHas::column('gates_nominations', 'nominee_kind')) {
                $kind = DB::table('gates_nominee_details as d')
                    ->join('gates_nominations as m', 'm.id', '=', 'd.nomination_id')
                    ->where('d.nominee_id', $nid)->value('m.nominee_kind');
                if ($kind !== null) return ProfileKind::family((string) $kind);
            }
        } catch (\Throwable) {
        }
        return 'person';
    }

    /** Members who hold these nominee rows through an ACTIVE claim. @return list<int> */
    /**
     * The member accounts that hold a page — who a Message button reaches, and whose posts
     * and works the page shows. A nominee: its active claimants. A profile: the verified
     * account on its own address plus the claimants of every nomination standing as it.
     * A member: themselves. The same rules the page's `owner` flag already applies.
     *
     * @return list<int>
     */
    public static function holdersFor(string $type, int $id): array
    {
        if ($id < 1) return [];
        try {
            if ($type === 'user') return [$id];
            if ($type === 'nominee') return array_values(array_unique(self::claimants([$id])));
            if ($type === 'profile') {
                $ids = array_map('intval', DB::table('gates_nominees')->where('profile_id', $id)->pluck('id')->all());
                $out = self::claimants($ids);
                $email = strtolower(trim((string) DB::table('gates_profiles')->where('id', $id)->value('email')));
                if ($email !== '') {
                    foreach (DB::table('gates_users')->whereRaw('LOWER(email) = ?', [$email])->where('email_verified', 1)->pluck('id') as $u) $out[] = (int) $u;
                }
                return array_values(array_unique($out));
            }
        } catch (\Throwable) {}
        return [];
    }

    private static function claimants(array $nomineeIds): array
    {
        if ($nomineeIds === [] || !SchemaHas::table('gates_nominee_claims')) return [];
        try {
            return array_map('intval', DB::table('gates_nominee_claims')->whereIn('nominee_id', $nomineeIds)
                ->where('status', NomineeClaimService::ST_ACTIVE)->pluck('user_id')->all());
        } catch (\Throwable) {
            return [];
        }
    }

    /** What the holder wrote in the community, newest first. @return list<array<string,mixed>> */
    private static function posts(array $userIds): array
    {
        $userIds = array_values(array_filter(array_map('intval', $userIds)));
        if ($userIds === [] || !SchemaHas::table('gates_threads')) return [];
        try {
            $out = [];
            foreach (DB::table('gates_threads')->whereIn('author_user_id', $userIds)->where('status', 'approved')
                         ->orderByDesc('created_at')->limit(self::POSTS)
                         ->get(['slug', 'title', 'body', 'created_at', 'reply_count', 'cheer_count']) as $t) {
                $body = trim(strip_tags((string) $t->body));
                $out[] = [
                    'title'   => (string) $t->title,
                    'body'    => mb_strlen($body) > 280 ? rtrim(mb_substr($body, 0, 277)) . '…' : $body,
                    'url'     => '/community/' . rawurlencode((string) $t->slug),
                    'at'      => (string) $t->created_at,
                    'replies' => (int) $t->reply_count,
                    'cheers'  => (int) $t->cheer_count,
                ];
            }
            return $out;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array{0:int,1:bool} followers, and whether the viewer is one */
    private static function followState(string $type, int $id, int $viewerId): array
    {
        if (!SchemaHas::table('gates_follows')) return [0, false];
        try {
            $q = DB::table('gates_follows')->where('target_type', $type)->where('target_id', $id);
            $n = (int) (clone $q)->count();
            return [$n, $viewerId > 0 && (clone $q)->where('user_id', $viewerId)->exists()];
        } catch (\Throwable) {
            return [0, false];
        }
    }

    private static function storedArchetype(string $type, int $id): ?string
    {
        if (!SchemaHas::column('gates_handles', 'archetype')) return null;
        $a = DB::table('gates_handles')->where('owner_type', $type)->where('owner_id', $id)->value('archetype');
        return $a !== null && $a !== '' ? (string) $a : null;
    }

    /**
     * The holder's own accounts elsewhere, from fields they typed on their profile.
     * Checked on the way out: https only, a handle of the platform's own shape.
     *
     * @return list<array{label:string,url:string,text:string}>
     */
    private static function links(array $p): array
    {
        $out = [];
        $w = trim((string) ($p['website'] ?? ''));
        if ($w !== '' && !preg_match('~^https?://~i', $w)) $w = 'https://' . $w;
        $host = strtolower((string) parse_url($w, PHP_URL_HOST));
        if ($host !== '' && str_contains($host, '.') && preg_match('~^https://~i', $w) && !preg_match('/[\s<>"\']/', $w)) {
            $out[] = ['label' => 'Website', 'url' => $w, 'text' => preg_replace('/^www\./', '', $host)];
        }
        foreach (['twitter_handle' => ['X', 'https://x.com/'], 'instagram_handle' => ['Instagram', 'https://www.instagram.com/']] as $col => [$label, $root]) {
            $h = ltrim(trim((string) ($p[$col] ?? '')), '@');
            if (preg_match('/^[A-Za-z0-9_.]{1,30}$/', $h)) $out[] = ['label' => $label, 'url' => $root . $h, 'text' => '@' . $h];
        }
        return $out;
    }
}
