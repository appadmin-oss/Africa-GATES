<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\Env;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Read-only activity aggregation for the member dashboard: votes cast,
 * nominations made, share links minted, community participation, profile
 * completeness and the onboarding checklist.
 *
 * Identity convention: votes and community content store sha256 of the
 * lowercased trimmed email (never the raw address), so a member's history is
 * resolved by hashing THEIR OWN email from their session. Everything here is
 * SELECT-only — the audited vote path is not touched.
 */
class MemberActivityService
{
    public static function emailHash(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    /**
     * Votes this member has cast (standard votes only — bonus/redeemed votes
     * use synthetic hashes and show in the points ledger instead).
     *
     * @return list<array{nominee:string,category:string,voted_at:string,nominee_id:int}>
     */
    public static function votesFor(string $email, int $limit = 20): array
    {
        try {
            $rows = DB::table('gates_votes as v')
                ->leftJoin('gates_nominees as n', 'n.id', '=', 'v.nominee_id')
                ->leftJoin('gates_award_categories as c', 'c.id', '=', 'v.category_id')
                ->where('v.voter_email_hash', self::emailHash($email))
                ->where('v.vote_type', 'standard')
                ->orderByDesc('v.voted_at')
                ->limit(max(1, $limit))
                ->get(['v.nominee_id', 'v.voted_at', 'n.name as nominee', 'c.title as category']);
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn($r) => [
            'nominee_id' => (int) $r->nominee_id,
            'nominee'    => (string) ($r->nominee ?? 'Nominee #' . $r->nominee_id),
            'category'   => (string) ($r->category ?? ''),
            'voted_at'   => (string) $r->voted_at,
        ], $rows->all());
    }

    /**
     * Nominations this member has submitted, newest first.
     *
     * @return list<array{nominee:string,status:string,reference:string,created_at:string}>
     */
    public static function nominationsFor(string $email, int $limit = 20): array
    {
        try {
            $rows = DB::table('gates_nominations')
                ->whereRaw('LOWER(nominator_email) = ?', [strtolower(trim($email))])
                ->orderByDesc('created_at')
                ->limit(max(1, $limit))
                ->get(['id', 'nominee_name', 'status', 'reference', 'created_at']);
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn($r) => [
            'nominee'    => (string) $r->nominee_name,
            'status'     => (string) $r->status,
            'reference'  => (string) ($r->reference ?? ('NOM-' . $r->id)),
            'created_at' => (string) $r->created_at,
        ], $rows->all());
    }

    /**
     * The three figures on the member's own profile head, the way a Meta profile counts
     * posts and followers: votes cast, nominees backed (distinct people — ten votes for one
     * teacher is one person backed), and nominations made. Counted, never the length of a
     * list capped at fifteen, which would make a member stop at 15 for ever.
     *
     * @return array{votes:int, backed:int, nominations:int}
     */
    public static function profileStats(string $email): array
    {
        $out = ['votes' => 0, 'backed' => 0, 'nominations' => 0];
        try {
            $v = DB::table('gates_votes')->where('voter_email_hash', self::emailHash($email))->where('vote_type', 'standard');
            $out['votes'] = (int) (clone $v)->count();
            $out['backed'] = (int) (clone $v)->distinct()->count('nominee_id');
            $out['nominations'] = (int) DB::table('gates_nominations')->whereRaw('LOWER(nominator_email) = ?', [strtolower(trim($email))])->count();
        } catch (\Throwable) {
            // A missing table on an old install reads as nothing done, not a broken page.
        }
        return $out;
    }

    /**
     * What this member has posted to the Pulse, newest first.
     *
     * Two readers, two scopes, one method: the member's own account page shows a post that
     * a moderator is still checking (`quarantined`) with that said beside it — a post that
     * vanished after "Posted — held for review" reads as a post that failed — while their
     * public page shows only what the Pulse itself shows, `approved` and `locked`. Rejected
     * and deleted posts appear on neither. Keyed on `author_user_id`, never the name or
     * the email hash: a name is not unique and a hash is not this account.
     *
     * @return list<array{id:int,slug:string,title:string,body:string,status:string,held:bool,replies:int,cheers:int,media:?string,at:string}>
     */
    public static function posts(int $userId, bool $publicOnly = false, int $limit = 6): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            $rows = DB::table('gates_threads')
                ->where('author_user_id', $userId)
                ->whereIn('status', $publicOnly ? ['approved', 'locked'] : ['approved', 'locked', 'quarantined'])
                ->orderByDesc('created_at')->orderByDesc('id')
                ->limit(max(1, min(20, $limit)))
                ->get();
        } catch (\Throwable) {
            return [];
        }
        $media = \AfricaGates\Support\SchemaHas::column('gates_threads', 'media_type');
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'      => (int) $r->id,
                'slug'    => (string) $r->slug,
                'title'   => (string) $r->title,
                'body'    => (string) ($r->body ?? ''),
                'status'  => (string) $r->status,
                'held'    => $r->status === 'quarantined',
                'replies' => (int) ($r->reply_count ?? 0),
                'cheers'  => (int) ($r->cheer_count ?? 0),
                'media'   => $media ? (($r->media_type ?? null) ?: null) : null,
                'at'      => (string) $r->created_at,
            ];
        }
        return $out;
    }

    /**
     * Nominees this member voted for who went on to be promoted.
     *
     * ══════════════════════════════════════════════════════════════════════════
     * WHY THIS IS SAFE TO SHOW, WHICH IS THE ONLY INTERESTING QUESTION
     * ══════════════════════════════════════════════════════════════════════════
     *
     * `gates_nominees.status` becomes 'winner' or 'runner_up' inside
     * {@see CycleMaterialiser}'s promotion — the same transaction that crowns the cycle
     * and seals the standing. So the status cannot say "winner" about an award nobody
     * has been told about, which is the rule this platform breaks hardest when it breaks
     * it: "a judged-but-unreleased category is a decided award nobody has announced, and
     * serving it publicly is announcing it."
     *
     * That is the same condition the public nominee page already trusts to draw its
     * laurel block, and it is named here rather than re-derived, because two readers of
     * "has this been announced" is how the halves of a release come to disagree.
     *
     * ── WHY NOT `vote_type = 'standard'` LIKE {@see votesFor} ────────────────
     * That filter is right for a list of the votes somebody CAST. This asks a different
     * question — whose side were they on — and a supporter who paid for a vote was on
     * that side too. It costs nothing: three of the five services that mint a vote write
     * a randomised synthetic `voter_email_hash` (`bonus:`, `points:`, `paidvote:`), so a
     * grant made on somebody's behalf cannot match this address by accident.
     *
     * NO URL. `gates_nominees` has no slug column — the public page's path is built from
     * the programme and a slug derived elsewhere — and the first version of this selected
     * `n.slug` anyway. It would have thrown on every call, been swallowed by the catch
     * below, and shown an empty panel for ever: the exact shape of failure that catch is
     * there to avoid turning into a broken page, and the reason a swallowed error needs
     * the query above it to be right.
     *
     * @return list<array{nominee:string, category:string, kind:string, id:int}>
     */
    public static function backedWinners(string $email, int $limit = 6): array
    {
        try {
            $rows = DB::table('gates_votes as v')
                ->join('gates_nominees as n', 'n.id', '=', 'v.nominee_id')
                ->leftJoin('gates_award_categories as c', 'c.id', '=', 'n.category_id')
                ->where('v.voter_email_hash', self::emailHash($email))
                ->whereIn('n.status', ['winner', 'runner_up'])
                // One row per nominee however many times they were backed: a member who
                // voted in two categories has two celebrations, not two lines about one.
                // Every selected column is grouped, because MySQL runs with
                // ONLY_FULL_GROUP_BY and SQLite does not — a column selected and not
                // grouped is a silent arbitrary pick in dev and a hard error in
                // production, which is the divergence this codebase pays for most.
                ->groupBy('n.id', 'n.name', 'n.status', 'c.title')
                ->orderByDesc('n.id')
                ->limit(max(1, $limit))
                ->get(['n.id', 'n.name as nominee', 'n.status', 'c.title as category']);
        } catch (\Throwable) {
            // A missing column or table is "nothing to celebrate", never a broken
            // dashboard: this is an ornament on a records screen.
            return [];
        }

        return array_map(static fn ($r) => [
            'nominee'  => (string) ($r->nominee ?? ''),
            'category' => (string) ($r->category ?? ''),
            'kind'     => (string) $r->status,
            'id'       => (int) $r->id,
        ], $rows->all());
    }

    /**
     * Shop orders this member has placed.
     *
     * ── WHY THIS WAS MISSING, AND WHY IT MATTERS NOW ─────────────────────────
     *
     * The dashboard showed votes, nominations, points and community activity — an accurate
     * picture of everything a member had CONTRIBUTED, and nothing at all about what they had
     * BOUGHT. That was defensible when the shop took a name and an address and emailed a
     * receipt. It is not defensible now that an order has a delivery state: the only route to
     * "has it shipped" was the reference link in an email, so a member who lost that email had
     * no way in and a support inbox answered it by hand.
     *
     * ── MATCHED BY EMAIL, WHICH IS THE HONEST JOIN ───────────────────────────
     *
     * `gates_orders` has no `user_id`, because checkout does not require an account and adding
     * one would put a registration between somebody and a t-shirt. The email on the order is
     * the only link and it is the right one: it is the address the receipt went to, so it is
     * the address the buyer proved they could read.
     *
     * Compared case-insensitively — an order typed `Ada@Example.com` at a checkout and an
     * account registered `ada@example.com` are the same person, and an exact match would
     * silently show them nothing.
     *
     * @return list<array<string,mixed>>
     */
    public static function ordersFor(string $email, int $limit = 20): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') return [];

        try {
            $rows = DB::table('gates_orders')
                ->whereRaw('LOWER(email) = ?', [$email])
                // `pending` is shown: it is the order a member is most likely to be asking
                // about, and hiding it leaves somebody who was charged looking at an empty
                // list. `failed` is hidden — nothing was taken and nothing is coming.
                ->whereIn('status', ['paid', 'pending'])
                ->orderByDesc('id')->limit($limit)->get();
        } catch (\Throwable) {
            return [];
        }

        return $rows->map(static function ($o): array {
            $lines = json_decode((string) ($o->items_json ?? '[]'), true) ?: [];
            return [
                'reference' => (string) $o->reference,
                'status'    => (string) $o->status,
                'total'     => (int) ($o->subtotal_naira ?? 0),
                'items'     => (int) array_sum(array_column($lines, 'qty')),
                // Named, not just referenced. "Order AFG-SHP-9f2c…" tells a member nothing
                // about which of their three orders they are looking at.
                'what'      => (string) ($lines[0]['name'] ?? 'Your order')
                             . (count($lines) > 1 ? ' + ' . (count($lines) - 1) . ' more' : ''),
                'fulfilment'=> ((string) ($o->fulfilment ?? '')) ?: 'unfulfilled',
                'tracking'  => (string) ($o->tracking_note ?? ''),
                'placed'    => (string) ($o->created_at ?? ''),
                'url'       => '/shop/order/' . rawurlencode((string) $o->reference),
            ];
        })->all();
    }

    /**
     * Event tickets this member holds.
     *
     * Same join and the same reason as {@see ordersFor()}: registration does not require an
     * account either. A `pending` registration is included and labelled, because an offer from
     * a waiting list IS pending — it is a seat held for a fixed number of hours, and it is the
     * most time-critical thing this platform can put in front of anybody.
     *
     * @return list<array<string,mixed>>
     */
    public static function ticketsFor(string $email, int $limit = 20): array
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') return [];

        try {
            $rows = DB::table('gates_event_registrations as r')
                ->leftJoin('gates_site_events as e', 'e.id', '=', 'r.event_id')
                ->whereRaw('LOWER(r.email) = ?', [$email])
                ->whereIn('r.status', ['confirmed', 'pending', 'waitlisted'])
                ->orderByDesc('r.id')->limit($limit)
                ->select('r.*', 'e.title as event_title', 'e.slug as event_slug',
                         'e.event_date', 'e.location')
                ->get();
        } catch (\Throwable) {
            return [];
        }

        return $rows->map(static function ($r): array {
            $offered = ($r->offered_at ?? null) !== null;
            $status  = (string) $r->status;
            return [
                'event'     => (string) ($r->event_title ?? 'An event'),
                'slug'      => (string) ($r->event_slug ?? ''),
                'when'      => (string) ($r->event_date ?? ''),
                'where'     => (string) ($r->location ?? ''),
                'tier'      => (string) ($r->tier ?? ''),
                'seats'     => (int) ($r->quantity ?? 1),
                'code'      => (string) ($r->ticket_code ?? ''),
                'status'    => $status,
                // Four states a reader must be able to tell apart, and one of them has a clock
                // on it: a held offer expires and the seat passes to the next person waiting.
                'state'     => $status === 'confirmed' ? 'confirmed'
                             : ($status === 'waitlisted' ? 'waiting'
                             : ($offered ? 'offered' : 'unpaid')),
                'expires'   => (string) ($r->offer_expires_at ?? ''),
                'reference' => (string) ($r->reference ?? ''),
                // ── THE FLIER, FROM THE ACCOUNT AREA ────────────────────────
                //
                // The handoff's third entry point: regenerate, switch format, re-share. It
                // links at the event page's own generator rather than a second copy of one —
                // "switch format" and "re-share" are exactly what that component does, and
                // building a smaller version of it here would be two generators to keep in
                // step.
                //
                // Confirmed only. A held or waitlisted seat is not a ticket, and a flier
                // reading "Ticket confirmed" over a payment that has not landed is a claim
                // the door would refuse.
                //
                // The token rides in the FRAGMENT, not the query string. A fragment is never
                // sent to a server, so it stays out of access logs, out of the Referer header
                // and out of anything an intermediary keeps — which for a credential that
                // renders somebody's name onto an image is worth the one line of JavaScript
                // it costs to read.
                'flier'     => $status === 'confirmed' && trim((string) ($r->event_slug ?? '')) !== ''
                    ? '/events/' . rawurlencode((string) $r->event_slug) . '#flier='
                      . rawurlencode(\AfricaGates\Services\EventFlierToken::mint(
                          (int) ($r->event_id ?? 0),
                          (string) ($r->name ?? ''),
                          (int) ($r->id ?? 0)
                      ))
                    : '',
                // A waitlisted row has no reference to link to, so it points at the event.
                'url'       => trim((string) ($r->reference ?? '')) !== ''
                    ? '/events/ticket/' . rawurlencode((string) $r->reference)
                    : (trim((string) ($r->event_slug ?? '')) !== ''
                        ? '/events/' . rawurlencode((string) $r->event_slug) : '/events'),
            ];
        })->all();
    }

    /**
     * Share links this member created (live ones first), with open counts.
     *
     * @return list<array{nominee:string,url:string,hits:int,expires_at:string,expired:bool}>
     */
    public static function shareLinksFor(int $userId, int $limit = 10): array
    {
        if ($userId < 1) return [];
        try {
            $rows = DB::table('gates_nomination_links')
                ->where('created_by', $userId)
                ->orderByDesc('created_at')
                ->limit(max(1, $limit))
                ->get(['token', 'payload', 'hits', 'expires_at']);
        } catch (\Throwable) {
            return [];
        }
        $base = rtrim((string) Env::get('APP_URL', ''), '/');
        return array_map(static function ($r) use ($base) {
            $p = json_decode((string) $r->payload, true);
            return [
                'nominee'    => (string) (is_array($p) ? ($p['nominee_name'] ?? '') : ''),
                'url'        => $base . '/nominate?share=' . $r->token,
                'hits'       => (int) $r->hits,
                'expires_at' => (string) ($r->expires_at ?? ''),
                'expired'    => $r->expires_at !== null && strtotime((string) $r->expires_at) < time(),
            ];
        }, $rows->all());
    }

    /** @return array{threads:int,comments:int} */
    public static function communityCountsFor(string $email): array
    {
        $h = self::emailHash($email);
        try {
            return [
                'threads'  => (int) DB::table('gates_threads')->where('author_email_hash', $h)->whereIn('status', ['approved', 'quarantined', 'locked'])->count(),
                'comments' => (int) DB::table('gates_comments')->where('author_email_hash', $h)->whereIn('status', ['approved', 'quarantined'])->count(),
            ];
        } catch (\Throwable) {
            return ['threads' => 0, 'comments' => 0];
        }
    }

    /**
     * Profile completeness, one fifth each: a verified email, a full name, a phone, what they do
     * and where they are based. A password is not in it (owner, 30 Oct 2026): sign-in is by code,
     * so asking for one to "complete" a profile contradicts the page that says none is needed.
     *
     * @return array{pct:int,missing:list<string>}
     */
    public static function completeness(object|array $user): array
    {
        $u = (object) $user;
        $have = [
            'verify'   => (int) ($u->email_verified ?? 0) === 1,
            'name'     => (bool) preg_match('/\S+\s+\S+/u', trim((string) ($u->name ?? ''))),
            'phone'    => trim((string) ($u->phone ?? '')) !== '',
            'headline' => trim((string) ($u->headline ?? '')) !== '',
            'based_in' => trim((string) ($u->based_in ?? '')) !== '',
        ];
        return ['pct' => 20 * count(array_filter($have)), 'missing' => array_keys(array_filter($have, static fn ($v) => !$v))];
    }

    /**
     * Onboarding checklist for the dashboard — each step links somewhere
     * actionable so a fresh account always has something to DO next.
     *
     * @return list<array{key:string,label:string,done:bool,href:string}>
     */
    public static function checklist(object|array $user, array $votes, array $nominations, array $communityCounts): array
    {
        $u = (object) $user;
        $comp = self::completeness($u);
        return [
            ['key' => 'verify',   'label' => 'Verify your email',                 'done' => (int) ($u->email_verified ?? 0) === 1, 'href' => '/account/verify'],
            ['key' => 'profile',  'label' => 'Complete your profile',             'done' => $comp['pct'] === 100,                   'href' => '/account?tab=profile'],
            ['key' => 'vote',     'label' => 'Cast your first verified vote',     'done' => $votes !== [],                          'href' => '/vote'],
            ['key' => 'nominate', 'label' => 'Nominate someone extraordinary',    'done' => $nominations !== [],                    'href' => '/nominate'],
            ['key' => 'community','label' => 'Join a community conversation',     'done' => ($communityCounts['threads'] ?? 0) + ($communityCounts['comments'] ?? 0) > 0, 'href' => '/community'],
        ];
    }
}
