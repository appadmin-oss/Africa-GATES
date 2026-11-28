<?php
declare(strict_types=1);

namespace AfricaGates\Services;

use AfricaGates\Support\SchemaHas;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Love Exchange: give what you have, receive what you need (docs/handoff/PHASE-LOVE-EXCHANGE.md).
 *
 * The four beats on the page are the state machine here, and each promise the page makes is
 * a rule in this file rather than a sentence in a template:
 *
 *   Ask    ask() — a request is PRIVATE. Its name, phone, email and detail are read by the
 *          station only; the public sees the station, the kind and the person's own one-line
 *          summary, and only once it has been checked.
 *   Check  check() — a coordinator checks it in person. A LARGER need (money, or one the
 *          coordinator marks larger) needs a SECOND check by a DIFFERENT person before it is
 *          published; the same coordinator pressing twice is refused.
 *   Give   offer() → accept() → handOver() — a neighbour offers, the station accepts one
 *          offer, and the gift changes hands AT THE STATION (handOver records it).
 *   Thank  thank() — only the person who asked closes the need, through the private link
 *          given to them when they asked. No staff action closes it.
 *
 * The private link is a random token shown once; only its SHA-256 is stored, so the database
 * alone cannot be used to close somebody's need.
 *
 * Statuses: submitted → (first_checked →) checked → matched → handed_over → closed;
 * declined and withdrawn end it early. VARCHAR, so a new state never truncates on MySQL.
 */
final class LoveExchange
{
    /** What can be given. Money is one gift among many, and always a larger need. */
    public const KINDS = [
        'time'  => 'An hour of someone’s time',
        'skill' => 'A skill',
        'item'  => 'Something to use or keep',
        'food'  => 'Food or a shared pot',
        'visit' => 'A visit',
        'word'  => 'A word of courage',
        'money' => 'Money',
    ];

    public const ST_SUBMITTED = 'submitted';
    public const ST_FIRST     = 'first_checked';
    public const ST_CHECKED   = 'checked';
    public const ST_MATCHED   = 'matched';
    public const ST_HANDED    = 'handed_over';
    public const ST_CLOSED    = 'closed';
    public const ST_DECLINED  = 'declined';
    public const ST_WITHDRAWN = 'withdrawn';

    /** What the public may see: checked and on its way, never before. */
    public const PUBLIC = [self::ST_CHECKED, self::ST_MATCHED, self::ST_HANDED, self::ST_CLOSED];

    /** In words, for the person who asked and for the console. */
    public const STATUS_WORDS = [
        self::ST_SUBMITTED => 'Waiting for your Love Station to meet you',
        self::ST_FIRST     => 'Checked once — a second coordinator checks larger needs',
        self::ST_CHECKED   => 'Checked — neighbours can now offer',
        self::ST_MATCHED   => 'A neighbour is giving — your station will tell you when to come',
        self::ST_HANDED    => 'Handed over at the station',
        self::ST_CLOSED    => 'Closed with your thank-you',
        self::ST_DECLINED  => 'Not taken on',
        self::ST_WITHDRAWN => 'Withdrawn by you',
    ];

    public static function ready(): bool
    {
        return SchemaHas::table('gates_lx_needs');
    }

    // ── stations ─────────────────────────────────────────────────────────────────────

    /** @return list<object> active stations, in the page's order */
    public static function stations(): array
    {
        if (!SchemaHas::table('gates_lx_stations')) return [];
        return DB::table('gates_lx_stations')->where('active', 1)->orderBy('sort_order')->orderBy('name')->get()->all();
    }

    private static function station(int $id): ?object
    {
        return DB::table('gates_lx_stations')->where('id', $id)->where('active', 1)->first() ?: null;
    }

    // ── Ask ──────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $in station_id, kind, summary, detail, name, phone, email, agree
     * @return array{ok:true, ref:string, token:string}|array{ok:false, errors:array<string,string>}
     */
    public static function ask(array $in, ?string $ipHash = null): array
    {
        $e = self::validateAsk($in);
        if ($e) return ['ok' => false, 'errors' => $e];
        $v = self::askValues($in);
        return self::storeAsk($v, $ipHash);
    }

    /** @param array<string,mixed> $in @return array<string,string> field => how to fix it; empty when it would be accepted */
    public static function validateAsk(array $in): array
    {
        $v = self::askValues($in);
        $e = [];
        if (!self::station($v['station_id'])) $e['station_id'] = 'Choose the Love Station nearest you.';
        if (!isset(self::KINDS[$v['kind']])) $e['kind'] = 'Choose what kind of help you need.';
        if (mb_strlen($v['summary']) < 8) $e['summary'] = 'Say in a few words what you need, like “School uniform for a 9-year-old”.';
        elseif (mb_strlen($v['summary']) > 160) $e['summary'] = 'Keep the short description under 160 characters.';
        elseif (self::identifies($v['summary'], $v['name'], $v['phone'])) $e['summary'] = 'Leave your name and number out of the short description — everybody can read it.';
        if (mb_strlen($v['detail']) > 2000) $e['detail'] = 'Keep the details under 2,000 characters.';
        if (mb_strlen($v['name']) < 2 || mb_strlen($v['name']) > 120) $e['name'] = 'Enter your name, so your station knows who to meet.';
        if ($v['phone'] === '') $e['phone'] = 'Enter a phone number your station can call, like 0803 123 4567.';
        if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Check the email address, or leave it empty.';
        if (empty($in['agree'])) $e['agree'] = 'Tick to agree that your Love Station may contact you about this.';
        return $e;
    }

    /** @param array<string,mixed> $in @return array<string,mixed> */
    private static function askValues(array $in): array
    {
        return [
            'station_id' => (int) ($in['station_id'] ?? 0),
            'kind'       => (string) ($in['kind'] ?? ''),
            'summary'    => self::line($in['summary'] ?? ''),
            'detail'     => trim((string) ($in['detail'] ?? '')),
            'name'       => self::line($in['name'] ?? ''),
            'phone'      => self::phone((string) ($in['phone'] ?? '')),
            'email'      => strtolower(trim((string) ($in['email'] ?? ''))),
        ];
    }

    /** @param array<string,mixed> $v @return array{ok:true, ref:string, token:string} */
    private static function storeAsk(array $v, ?string $ipHash): array
    {
        $token = bin2hex(random_bytes(24));
        $ref   = self::newRef('gates_lx_needs', 'LX');
        DB::table('gates_lx_needs')->insert([
            'ref' => $ref, 'station_id' => $v['station_id'], 'kind' => $v['kind'],
            'summary' => $v['summary'], 'detail' => $v['detail'] !== '' ? $v['detail'] : null,
            'name' => $v['name'], 'phone' => $v['phone'], 'email' => $v['email'] !== '' ? $v['email'] : null,
            'larger' => $v['kind'] === 'money' ? 1 : 0, 'status' => self::ST_SUBMITTED,
            'owner_token_hash' => hash('sha256', $token), 'ip_hash' => $ipHash,
            'created_at' => Carbon::now()->toDateTimeString(),
        ]);
        return ['ok' => true, 'ref' => $ref, 'token' => $token];
    }

    /** The need behind a private link, or null. */
    public static function mine(string $token): ?object
    {
        if (!self::ready() || !preg_match('/^[a-f0-9]{48}$/', $token)) return null;
        return DB::table('gates_lx_needs')->where('owner_token_hash', hash('sha256', $token))->first() ?: null;
    }

    // ── Check (station) ──────────────────────────────────────────────────────────────

    /**
     * A coordinator checked the need in person. Publishes it — or, for a larger need, waits for
     * a second coordinator.
     *
     * @return array{0:bool,1:string}
     */
    public static function check(int $needId, int $adminId, bool $larger = false): array
    {
        $n = DB::table('gates_lx_needs')->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        $now = Carbon::now()->toDateTimeString();
        $isLarger = (bool) $n->larger || $larger;

        if ($n->status === self::ST_SUBMITTED) {
            $next = $isLarger ? self::ST_FIRST : self::ST_CHECKED;
            $set = ['status' => $next, 'larger' => $isLarger ? 1 : 0, 'first_check_by' => $adminId, 'first_check_at' => $now, 'updated_at' => $now];
            if ($next === self::ST_CHECKED) $set['published_at'] = $now;
            $done = DB::table('gates_lx_needs')->where('id', $needId)->where('status', self::ST_SUBMITTED)->update($set) > 0;
            if (!$done) return [false, 'Somebody changed it a moment ago — reload the queue.'];
            return [true, $isLarger ? 'Checked once. A larger need waits for a second coordinator.' : 'Checked and published. Neighbours can now offer.'];
        }
        if ($n->status === self::ST_FIRST) {
            // Two PEOPLE, not two clicks: the second check is worth nothing from the first checker.
            if ((int) $n->first_check_by === $adminId) return [false, 'A second coordinator has to check a larger need — not the one who checked it first.'];
            $done = DB::table('gates_lx_needs')->where('id', $needId)->where('status', self::ST_FIRST)
                ->update(['status' => self::ST_CHECKED, 'second_check_by' => $adminId, 'second_check_at' => $now, 'published_at' => $now, 'updated_at' => $now]) > 0;
            return $done ? [true, 'Second check done. Published.'] : [false, 'Somebody changed it a moment ago — reload the queue.'];
        }
        return [false, 'Only a request waiting for its check can be checked.'];
    }

    /** @return array{0:bool,1:string} */
    public static function decline(int $needId, string $reason): array
    {
        $reason = self::line($reason);
        if (mb_strlen($reason) < 4) return [false, 'Say why — the person who asked reads it.'];
        $done = DB::table('gates_lx_needs')->where('id', $needId)
            ->whereIn('status', [self::ST_SUBMITTED, self::ST_FIRST, self::ST_CHECKED])
            ->update(['status' => self::ST_DECLINED, 'decline_reason' => mb_substr($reason, 0, 300), 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        return $done ? [true, 'Declined. The person sees your reason on their link.'] : [false, 'Only an open request can be declined.'];
    }

    // ── Give ─────────────────────────────────────────────────────────────────────────

    /** @return list<object> checked needs open for offers, public fields only */
    public static function openNeeds(?string $stationSlug = null, ?string $kind = null): array
    {
        if (!self::ready()) return [];
        $q = DB::table('gates_lx_needs as n')->join('gates_lx_stations as s', 's.id', '=', 'n.station_id')
            ->where('n.status', self::ST_CHECKED);
        if ($stationSlug !== null && $stationSlug !== '') $q->where('s.slug', $stationSlug);
        if ($kind !== null && isset(self::KINDS[$kind])) $q->where('n.kind', $kind);
        return $q->orderByDesc('n.published_at')->orderByDesc('n.id')->limit(200)
            ->get(['n.ref', 'n.kind', 'n.summary', 'n.published_at', 's.name as station', 's.slug as station_slug', 's.area'])->all();
    }

    /** One need for the public: checked or later, public fields only. */
    public static function publicNeed(string $ref): ?object
    {
        if (!self::ready()) return null;
        return DB::table('gates_lx_needs as n')->join('gates_lx_stations as s', 's.id', '=', 'n.station_id')
            ->where('n.ref', $ref)->whereIn('n.status', self::PUBLIC)
            ->first(['n.ref', 'n.kind', 'n.summary', 'n.status', 'n.published_at', 'n.closed_at', 'n.thank_note', 's.name as station', 's.area']) ?: null;
    }

    /**
     * A neighbour offers to meet a need.
     *
     * @param array<string,mixed> $in name, phone, email, what, agree
     * @return array{ok:true, ref:string}|array{ok:false, errors:array<string,string>}
     */
    public static function offer(string $needRef, array $in, ?string $ipHash = null): array
    {
        $n = DB::table('gates_lx_needs')->where('ref', $needRef)->first();
        if (!$n || $n->status !== self::ST_CHECKED) {
            return ['ok' => false, 'errors' => ['need' => 'This need is no longer open — a neighbour may already be giving. See what else is needed.']];
        }
        $e = self::validateOffer($in);
        if ($e) return ['ok' => false, 'errors' => $e];
        $v = self::offerValues($in);

        $ref = self::newRef('gates_lx_offers', 'LG');
        DB::table('gates_lx_offers')->insert([
            'need_id' => (int) $n->id, 'ref' => $ref, 'name' => $v['name'], 'phone' => $v['phone'],
            'email' => $v['email'] !== '' ? $v['email'] : null, 'what' => $v['what'],
            'status' => 'offered', 'ip_hash' => $ipHash, 'created_at' => Carbon::now()->toDateTimeString(),
        ]);
        return ['ok' => true, 'ref' => $ref];
    }

    /** @param array<string,mixed> $in @return array<string,string> field => how to fix it; empty when it would be accepted */
    public static function validateOffer(array $in): array
    {
        $v = self::offerValues($in);
        $e = [];
        if (mb_strlen($v['name']) < 2 || mb_strlen($v['name']) > 120) $e['name'] = 'Enter your name, so the station knows who is coming.';
        if ($v['phone'] === '') $e['phone'] = 'Enter a phone number the station can call to arrange the hand-over.';
        if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Check the email address, or leave it empty.';
        if (mb_strlen($v['what']) < 3) $e['what'] = 'Say what you can give, like “Two uniforms, size 9–10”.';
        elseif (mb_strlen($v['what']) > 500) $e['what'] = 'Keep it under 500 characters.';
        if (empty($in['agree'])) $e['agree'] = 'Tick to agree to hand it over at the Love Station, not at anyone’s door.';
        return $e;
    }

    /** @param array<string,mixed> $in @return array{name:string, phone:string, email:string, what:string} */
    private static function offerValues(array $in): array
    {
        return [
            'name'  => self::line($in['name'] ?? ''),
            'phone' => self::phone((string) ($in['phone'] ?? '')),
            'email' => strtolower(trim((string) ($in['email'] ?? ''))),
            'what'  => self::line($in['what'] ?? ''),
        ];
    }

        /** The station accepts one offer: the need is matched and stops taking offers. @return array{0:bool,1:string} */
    public static function accept(int $offerId, int $adminId): array
    {
        $o = DB::table('gates_lx_offers')->where('id', $offerId)->first();
        if (!$o || $o->status !== 'offered') return [false, 'Only a new offer can be accepted.'];
        $now = Carbon::now()->toDateTimeString();
        $claimed = DB::table('gates_lx_needs')->where('id', $o->need_id)->where('status', self::ST_CHECKED)
            ->update(['status' => self::ST_MATCHED, 'updated_at' => $now]) > 0;
        if (!$claimed) return [false, 'This need is not open any more — another offer may have been accepted.'];
        DB::table('gates_lx_offers')->where('id', $offerId)->update(['status' => 'accepted', 'accepted_at' => $now, 'decided_by' => $adminId]);
        return [true, 'Accepted. Call the giver and the person who asked to arrange the hand-over at the station.'];
    }

    /** An accepted offer fell through: back to the queue, and the need opens again. @return array{0:bool,1:string} */
    public static function release(int $offerId, int $adminId): array
    {
        $o = DB::table('gates_lx_offers')->where('id', $offerId)->first();
        if (!$o || $o->status !== 'accepted') return [false, 'Only an accepted offer can be released.'];
        $now = Carbon::now()->toDateTimeString();
        $reopened = DB::table('gates_lx_needs')->where('id', $o->need_id)->where('status', self::ST_MATCHED)
            ->update(['status' => self::ST_CHECKED, 'updated_at' => $now]) > 0;
        if (!$reopened) return [false, 'The need has moved on — it is no longer waiting for this gift.'];
        DB::table('gates_lx_offers')->where('id', $offerId)->update(['status' => 'released', 'decided_by' => $adminId]);
        return [true, 'Released. The need is open to offers again.'];
    }

    /** The gift changed hands at the station. @return array{0:bool,1:string} */
    public static function handOver(int $needId): array
    {
        $now = Carbon::now()->toDateTimeString();
        $done = DB::table('gates_lx_needs')->where('id', $needId)->where('status', self::ST_MATCHED)
            ->update(['status' => self::ST_HANDED, 'handed_over_at' => $now, 'updated_at' => $now]) > 0;
        if (!$done) return [false, 'Only a matched need can be handed over.'];
        DB::table('gates_lx_offers')->where('need_id', $needId)->where('status', 'accepted')->update(['status' => 'handed_over', 'handed_over_at' => $now]);
        return [true, 'Recorded as handed over. The need closes when the person who asked says thank you.'];
    }

    // ── Thank (the person who asked, and only them) ──────────────────────────────────

    /** @return array{0:bool,1:string} */
    public static function thank(string $token, string $note = ''): array
    {
        $n = self::mine($token);
        if (!$n) return [false, 'This link does not match a request.'];
        if (!in_array($n->status, [self::ST_MATCHED, self::ST_HANDED], true)) {
            return [false, $n->status === self::ST_CLOSED ? 'You already closed this one. Thank you.' : 'Nothing has been handed over yet — your station will call you first.'];
        }
        $note = self::line($note);
        $now = Carbon::now()->toDateTimeString();
        $done = DB::table('gates_lx_needs')->where('id', $n->id)->whereIn('status', [self::ST_MATCHED, self::ST_HANDED])
            ->update(['status' => self::ST_CLOSED, 'closed_at' => $now, 'updated_at' => $now,
                      'handed_over_at' => $n->handed_over_at ?? $now,
                      'thank_note' => $note !== '' ? mb_substr($note, 0, 500) : null]) > 0;
        if ($done) DB::table('gates_lx_offers')->where('need_id', $n->id)->where('status', 'accepted')->update(['status' => 'handed_over', 'handed_over_at' => $now]);
        return $done ? [true, 'Closed. Your thank-you goes to the neighbour who gave.'] : [false, 'It changed a moment ago — reload the page.'];
    }

    /** The person who asked no longer needs it. @return array{0:bool,1:string} */
    public static function withdraw(string $token): array
    {
        $n = self::mine($token);
        if (!$n) return [false, 'This link does not match a request.'];
        $done = DB::table('gates_lx_needs')->where('id', $n->id)
            ->whereIn('status', [self::ST_SUBMITTED, self::ST_FIRST, self::ST_CHECKED])
            ->update(['status' => self::ST_WITHDRAWN, 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        return $done ? [true, 'Withdrawn. Nobody will offer for it now.'] : [false, 'A neighbour is already giving — talk to your station instead.'];
    }

    // "I exchange" — its opening date and its waiting list — is ExchangeLaunch's.

    // ── the console's reads ──────────────────────────────────────────────────────────

    /** @return array<string,int> */
    public static function counts(): array
    {
        if (!self::ready()) return [];
        $out = [];
        foreach (DB::table('gates_lx_needs')->selectRaw('status, COUNT(*) AS n')->groupBy('status')->get() as $r) $out[(string) $r->status] = (int) $r->n;
        return $out;
    }

    /** @return list<object> needs in the given statuses, with their station and offers */
    public static function queue(array $statuses): array
    {
        if (!self::ready()) return [];
        $rows = DB::table('gates_lx_needs as n')->join('gates_lx_stations as s', 's.id', '=', 'n.station_id')
            ->whereIn('n.status', $statuses)->orderBy('n.created_at')->limit(300)
            ->get(['n.*', 's.name as station'])->all();
        $offers = [];
        if ($rows) {
            foreach (DB::table('gates_lx_offers')->whereIn('need_id', array_map(static fn ($r) => (int) $r->id, $rows))
                         ->orderBy('created_at')->get() as $o) $offers[(int) $o->need_id][] = $o;
        }
        foreach ($rows as $r) {
            $r->offers = $offers[(int) $r->id] ?? [];
            $r->kind_label = self::KINDS[$r->kind] ?? $r->kind;
            $r->status_words = self::STATUS_WORDS[$r->status] ?? $r->status;
        }
        return $rows;
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────

    private static function line(mixed $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $s));
    }

    /** A phone number a station can dial: digits with an optional leading +, 7–15 digits. */
    private static function phone(string $s): string
    {
        $p = preg_replace('/[^\d+]/', '', $s) ?? '';
        $p = ($p !== '' && $p[0] === '+') ? '+' . str_replace('+', '', substr($p, 1)) : str_replace('+', '', $p);
        $digits = strlen(ltrim($p, '+'));
        return ($digits >= 7 && $digits <= 15) ? $p : '';
    }

    /** Does the public summary carry the person's own name or number? */
    private static function identifies(string $summary, string $name, string $phone): bool
    {
        $s = mb_strtolower($summary);
        foreach (preg_split('/\s+/u', mb_strtolower($name)) ?: [] as $part) {
            if (mb_strlen($part) >= 3 && preg_match('/\b' . preg_quote($part, '/') . '\b/u', $s)) return true;
        }
        $digits = preg_replace('/\D/', '', $summary) ?? '';
        $mine = substr(preg_replace('/\D/', '', $phone) ?? '', -7);
        return $mine !== '' && strlen($digits) >= 7 && str_contains($digits, $mine);
    }

    /** A short reference a person can read out on the phone: LX-7K3Q9M (no 0/O, 1/I). */
    private static function newRef(string $table, string $prefix): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $r = $prefix . '-';
            for ($i = 0; $i < 6; $i++) $r .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        } while (DB::table($table)->where('ref', $r)->exists());
        return $r;
    }
}
