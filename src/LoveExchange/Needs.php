<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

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
final class Needs
{
    /**
     * The seven categories of human need (owner, 1 Dec 2026), from what keeps somebody alive to
     * what lets them stand on their own. A person asking chooses a SPECIFIC need ({@see ITEMS});
     * the category follows from it, so the two can never disagree. The row's `kind` column holds
     * the category key; `item` holds the specific need.
     *
     * There is deliberately no "money" or "cash" category: a financial request is always tied to a
     * specific, verifiable need and paid directly to whoever provides it ({@see PAID_ITEMS}).
     */
    public const KINDS = [
        'food'       => 'Food and nutrition',
        'clothing'   => 'Clothing and personal care',
        'education'  => 'Education and development',
        'health'     => 'Health and wellbeing',
        'shelter'    => 'Shelter and household',
        'livelihood' => 'Livelihood and empowerment',
        'services'   => 'Services and human support',
    ];

    /** The specific needs in each category. Keys are unique across categories. */
    public const ITEMS = [
        'food' => ['groceries' => 'Foodstuffs and groceries', 'baby_food' => 'Baby food and milk',
                   'festive_meal' => 'Christmas meals', 'water' => 'Clean drinking water'],
        'clothing' => ['clothes' => 'Clothes, shoes and sandals', 'toiletries' => 'Toiletries and sanitary pads',
                       'diapers' => 'Diapers', 'festive_clothing' => 'Christmas clothing'],
        'education' => ['school_fees' => 'School fees', 'uniform' => 'School uniforms and bags', 'books' => 'Books and stationery',
                        'scholarship' => 'Scholarships and training', 'device' => 'Laptops and learning devices'],
        'health' => ['medical_bills' => 'Medical bills', 'medication' => 'Prescribed medication', 'eyeglasses' => 'Eyeglasses',
                     'mobility' => 'Wheelchairs and assistive devices', 'care' => 'Counselling and healthcare services'],
        'shelter' => ['rent' => 'Accommodation and rent support', 'furniture' => 'Mattresses and furniture',
                      'utensils' => 'Cooking utensils', 'appliances' => 'Household appliances',
                      'utilities' => 'Electricity and basic utilities'],
        'livelihood' => ['sewing' => 'Sewing machines', 'baking' => 'Baking equipment', 'tools' => 'Artisan tools',
                         'startup' => 'Business equipment and startup support', 'employment' => 'Employment opportunities'],
        'services' => ['mentorship' => 'Mentorship', 'professional' => 'Free professional services',
                       'transport' => 'Transportation assistance', 'elder_care' => 'Care for the elderly',
                       'repairs' => 'Home repairs', 'companionship' => 'Companionship and emotional support'],
    ];

    /**
     * Needs met by PAYING somebody — a school, a hospital, a pharmacy, a landlord, a utility, a
     * transport operator. Never cash to the person: paid directly to the provider, so each is a
     * larger need (two checks) and takes the Safeguarding step. While full operations are off they
     * are not offered, because nothing can be paid yet ({@see Operations}).
     */
    public const PAID_ITEMS = ['school_fees', 'scholarship', 'medical_bills', 'medication', 'rent', 'utilities', 'transport'];

    /** The category a specific need belongs to, or null. */
    public static function kindOf(string $item): ?string
    {
        foreach (self::ITEMS as $kind => $items) if (isset($items[$item])) return $kind;
        return null;
    }

    /** A specific need's words; a row written before items existed falls back to its category. */
    public static function itemLabel(?string $item, ?string $kind = null): string
    {
        $k = $item !== null && $item !== '' ? self::kindOf($item) : null;
        if ($k !== null) return self::ITEMS[$k][$item];
        return self::KINDS[$kind ?? ''] ?? (string) ($kind ?? '');
    }

    /** @return list<string> the item column, where this database has it */
    private static function itemCol(): array
    {
        return SchemaHas::column(Tables::NEEDS, 'item') ? ['n.item'] : [];
    }

    public static function isPaid(object|array $need): bool
    {
        $item = is_array($need) ? ($need['item'] ?? null) : ($need->item ?? null);
        return in_array((string) $item, self::PAID_ITEMS, true);
    }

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

    /**
     * The same states as STATUS_WORDS, in STAFF's voice. STATUS_WORDS is what the person who
     * asked reads on their own link ("Waiting for your Love Station to meet you"); a coordinator
     * scanning a queue or a dashboard needs the stage of the work, not a sentence addressed to
     * somebody else. One state, two readers, two vocabularies — never one borrowed for the other.
     */
    public const STAGE_WORDS = [
        self::ST_SUBMITTED => 'Waiting for verification',
        self::ST_FIRST     => 'Verified, waiting for approval',
        self::ST_CHECKED   => 'Approved and published',
        self::ST_MATCHED   => 'Matched with a giver',
        self::ST_HANDED    => 'Handed over, waiting for a thank-you',
        self::ST_CLOSED    => 'Closed with a thank-you',
        self::ST_DECLINED  => 'Declined',
        self::ST_WITHDRAWN => 'Withdrawn by the person',
    ];

    /**
     * The specific needs a person may ask for today, by category: a need that is met by paying a
     * provider only once full operations are on ({@see PAID_ITEMS}, {@see Operations}). A choice the
     * form offers but the server refuses is a trap for somebody asking for help.
     *
     * @return array<string, array<string,string>> category => item => words
     */
    public static function items(): array
    {
        if (Operations::open()) return self::ITEMS;
        $out = [];
        foreach (self::ITEMS as $k => $items) $out[$k] = array_diff_key($items, array_flip(self::PAID_ITEMS));
        return $out;
    }

    /**
     * The classification of a request by its NATURE (owner, 1 Dec 2026), set by station staff at
     * the check. Stored in the `category` column. CLASS_PURPOSE says what each one is for, and is
     * shown beside the choice so two coordinators classify alike.
     */
    public const CATEGORIES = ['survival' => 'Survival', 'essential' => 'Essential', 'developmental' => 'Developmental',
                               'transformational' => 'Transformational', 'desirable' => 'Desirable'];
    public const CLASS_PURPOSE = ['survival' => 'Sustaining life', 'essential' => 'Restoring human dignity',
                                  'developmental' => 'Improving human capacity', 'transformational' => 'Creating sustainable independence',
                                  'desirable' => 'Bringing happiness and comfort'];
    /** Emergency is an urgency, not a category: an emergency can happen in any of the seven. */
    public const URGENCIES  = ['emergency' => 'Emergency', 'urgent' => 'Urgent', 'normal' => 'Normal'];

    public static function ready(): bool
    {
        return SchemaHas::table(Tables::NEEDS);
    }

    // ── stations ─────────────────────────────────────────────────────────────────────

    /** @return list<object> active stations, in the page's order */
    public static function stations(): array
    {
        if (!SchemaHas::table(Tables::STATIONS)) return [];
        return DB::table(Tables::STATIONS)->where('active', 1)->orderBy('sort_order')->orderBy('name')->get()->all();
    }

    private static function station(int $id): ?object
    {
        return DB::table(Tables::STATIONS)->where('id', $id)->where('active', 1)->first() ?: null;
    }

    // ── Ask ──────────────────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $in station_id, item, summary, detail, name, phone, email, agree
     * @return array{ok:true, ref:string, token:string}|array{ok:false, errors:array<string,string>}
     */
    public static function ask(array $in, ?string $ipHash = null): array
    {
        $e = self::validateAsk($in);
        if ($e) return ['ok' => false, 'errors' => $e];
        $v = self::askValues($in);
        return self::storeAsk($v, $ipHash);
    }

    /** How a request came in (plan §3.1). VARCHAR on the row, the words held here. */
    public const CHANNELS = [
        'self'      => 'Asked by the person',
        'assisted'  => 'Registered with them by station staff',
        'nominated' => 'Nominated by a neighbour',
    ];

    /**
     * A request registered by station staff (the /stations console): ASSISTED, with the person
     * beside them or on the phone, or a NOMINATION, made by a neighbour on someone's behalf.
     *
     * Assisted: the person gives consent in their own words, and staff write them down — a tick
     * box ticked by somebody else is not anybody's consent. Nominated: the nominator is
     * recorded, and the need waits at intake ({@see consent()}) until the person themselves
     * agrees; it cannot be checked before that.
     *
     * @param array<string,mixed> $in the ask fields, plus consent_words (assisted) or nominated_by (nominated)
     * @return array{ok:true, ref:string, token:string, lex_id:string}|array{ok:false, errors:array<string,string>}
     */
    public static function register(array $in, string $channel, string $actor): array
    {
        if (!in_array($channel, ['assisted', 'nominated'], true)) return ['ok' => false, 'errors' => ['channel' => 'Choose whether you are registering it with the person or from a nomination.']];
        $e = self::validateAsk(['agree' => '1'] + $in);
        $words = self::line($in['consent_words'] ?? '');
        $by = self::line($in['nominated_by'] ?? '');
        if ($channel === 'assisted' && mb_strlen($words) < 8) $e['consent_words'] = 'Write down, in their words, what the person agreed to — for example “Yes, the station may call me about the uniform”.';
        if ($channel === 'nominated' && mb_strlen($by) < 3) $e['nominated_by'] = 'Who nominated them — a name and a phone number, so the station can go back to them.';
        if ($e) return ['ok' => false, 'errors' => $e];
        $r = self::storeAsk(self::askValues($in), null, $channel, $actor, $channel === 'nominated' ? mb_substr($by, 0, 200) : null,
            $channel === 'assisted' ? $words : null);
        return $r;
    }

    /**
     * The person a NOMINATION is for has said yes, in their own words. Until this, nothing beyond
     * intake happens to it (no check, no publication).
     *
     * @return array{0:bool,1:string}
     */
    public static function consent(int $needId, string $words, string $actor): array
    {
        $words = self::line($words);
        if (mb_strlen($words) < 8) return [false, 'Write down what they agreed to, in their words.'];
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        if (($n->consent_at ?? null) !== null) return [true, 'They had already agreed.'];
        $now = Carbon::now()->toDateTimeString();
        $done = DB::table(Tables::NEEDS)->where('id', $needId)->whereNull('consent_at')->update(['consent_at' => $now, 'updated_at' => $now]) > 0;
        if (!$done) return [true, 'They had already agreed.'];
        if (($n->receiver_id ?? null) !== null) {
            DB::table(Tables::RECEIVERS)->where('id', (int) $n->receiver_id)->whereNull('consent_contact_at')->update(['consent_contact_at' => $now]);
        }
        self::event($n, 'need.consented', (string) $n->status, (string) $n->status, $actor, $words);
        return [true, 'Their consent is recorded. The request can be checked now.'];
    }

    /** @param array<string,mixed> $in @return array<string,string> field => how to fix it; empty when it would be accepted */
    public static function validateAsk(array $in): array
    {
        $v = self::askValues($in);
        $e = [];
        if (!self::station($v['station_id'])) $e['station_id'] = 'Choose the Love Station nearest you.';
        if (self::kindOf($v['item']) === null) $e['item'] = 'Choose what you need.';
        elseif (!isset(self::items()[$v['kind']][$v['item']])) $e['item'] = 'Needs that are paid for — fees, bills, rent — open when the Love Stations can pay the provider directly. Choose another need, or talk to your station.';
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
            'item'       => (string) ($in['item'] ?? ''),
            'kind'       => self::kindOf((string) ($in['item'] ?? '')) ?? '',
            // Where the person is (LoveExchange\Places). Optional here: staff registering beside the
            // person choose the station directly; the public form asks for all three.
            'country'    => self::line($in['country'] ?? ''),
            'state'      => self::line($in['state'] ?? ''),
            'lga'        => self::line($in['lga'] ?? ''),
            'summary'    => self::line($in['summary'] ?? ''),
            'detail'     => trim((string) ($in['detail'] ?? '')),
            'name'       => self::line($in['name'] ?? ''),
            'phone'      => self::phone((string) ($in['phone'] ?? '')),
            'email'      => strtolower(trim((string) ($in['email'] ?? ''))),
        ];
    }

    /**
     * @param array<string,mixed> $v
     * @param ?string $consentWords what an assisted person agreed to, in their words (kept in the event log)
     * @return array{ok:true, ref:string, token:string, lex_id:string}
     */
    private static function storeAsk(array $v, ?string $ipHash, string $channel = 'self', ?string $registeredBy = null,
                                     ?string $nominatedBy = null, ?string $consentWords = null): array
    {
        $token = bin2hex(random_bytes(24));
        $ref   = self::newRef(Tables::NEEDS, 'LX');
        $now   = Carbon::now()->toDateTimeString();
        // A person asking for themselves, or with staff beside them, has agreed by asking; a
        // nomination has not, and waits for consent() (column added by 2027_06_17).
        $consent = SchemaHas::column(Tables::NEEDS, 'consent_at') ? ['consent_at' => $channel === 'nominated' ? null : $now] : [];
        $lex   = DB::transaction(static function () use ($v, $ipHash, $token, $ref, $now, $channel, $registeredBy, $nominatedBy, $consentWords, $consent): string {
            $receiver = Receivers::findOrCreate($v['station_id'], $v['name'], $v['phone'], $v['email'], $channel, $registeredBy);
            if ($nominatedBy !== null) {
                DB::table(Tables::RECEIVERS)->where('id', $receiver)->whereNull('nominated_by')->update(['nominated_by' => $nominatedBy]);
            }
            $lex = Ids::next(Ids::NEED);
            $place = SchemaHas::column(Tables::NEEDS, 'item') ? ['item' => $v['item'],
                'country' => $v['country'] !== '' ? mb_substr($v['country'], 0, 2) : null,
                'state' => $v['state'] !== '' ? mb_substr($v['state'], 0, 60) : null,
                'lga' => $v['lga'] !== '' ? mb_substr($v['lga'], 0, 80) : null] : [];
            DB::table(Tables::NEEDS)->insert($place + $consent + [
                'ref' => $ref, 'lex_id' => $lex, 'receiver_id' => $receiver, 'channel' => $channel, 'registered_by' => $registeredBy,
                'station_id' => $v['station_id'], 'kind' => $v['kind'],
                'summary' => $v['summary'], 'detail' => $v['detail'] !== '' ? $v['detail'] : null,
                'name' => $v['name'], 'phone' => $v['phone'], 'email' => $v['email'] !== '' ? $v['email'] : null,
                'larger' => self::isPaid($v) ? 1 : 0, 'status' => self::ST_SUBMITTED,
                'owner_token_hash' => hash('sha256', $token), 'ip_hash' => $ipHash,
                'created_at' => $now,
            ]);
            Events::record('need', $lex, 'need.registered', null, self::ST_SUBMITTED, $registeredBy ?? 'receiver',
                (string) ($consentWords ?? ''), array_filter(['channel' => $channel, 'nominated_by' => $nominatedBy]),
                ['station' => self::stationCode($v['station_id']), 'kind' => $v['kind'], 'item' => $v['item'], 'channel' => $channel]);
            return $lex;
        });
        return ['ok' => true, 'ref' => $ref, 'token' => $token, 'lex_id' => $lex];
    }

    /** The need behind a private link, or null. */
    public static function mine(string $token): ?object
    {
        if (!self::ready() || !preg_match('/^[a-f0-9]{48}$/', $token)) return null;
        return DB::table(Tables::NEEDS)->where('owner_token_hash', hash('sha256', $token))->first() ?: null;
    }

    // ── Check (station) ──────────────────────────────────────────────────────────────

    /**
     * A coordinator checked the need in person. Publishes it — or, for a larger need, waits for
     * a second coordinator.
     *
     * @return array{0:bool,1:string}
     */
    public static function check(int $needId, int|string $who, bool $larger = false): array
    {
        // WHO checked is a SUBJECT: `gates:admin:7` from the admin console (an int is that), or
        // `gates:user:41` from the /stations console. Separation compares subjects, because
        // admin 7 and member 7 are different people with the same number.
        [$subject, $hostId] = is_int($who) ? ['gates:admin:' . $who, $who] : [$who, null];
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        if (property_exists($n, 'consent_at') && $n->consent_at === null && in_array($n->status, [self::ST_SUBMITTED, self::ST_FIRST], true)) {
            return [false, 'The person this is for has not agreed to it yet. Record their consent first.'];
        }
        $now = Carbon::now()->toDateTimeString();
        $isLarger = (bool) $n->larger || $larger;
        $subj = SchemaHas::column(Tables::NEEDS, 'first_check_subject');
        // Whoever REGISTERED it may check it, never approve it alone: a second person always does.
        $registeredIt = ($n->registered_by ?? null) !== null && (string) $n->registered_by === $subject;

        if ($n->status === self::ST_SUBMITTED) {
            $next = ($isLarger || $registeredIt) ? self::ST_FIRST : self::ST_CHECKED;
            $set = ['status' => $next, 'larger' => $isLarger ? 1 : 0, 'first_check_by' => $hostId, 'first_check_at' => $now, 'updated_at' => $now]
                + ($subj ? ['first_check_subject' => $subject] : []);
            if ($next === self::ST_CHECKED) $set += self::publication($n, $now);
            $done = DB::table(Tables::NEEDS)->where('id', $needId)->where('status', self::ST_SUBMITTED)->update($set) > 0;
            if (!$done) return [false, 'Somebody changed it a moment ago — reload the queue.'];
            self::event($n, $next === self::ST_CHECKED ? 'need.published' : 'need.checked', $n->status, $next, $subject,
                '', $next === self::ST_CHECKED ? ['public_ref' => $set['public_ref'] ?? null] : []);
            if ($next === self::ST_CHECKED) return [true, self::publishedWords()];
            return [true, $isLarger ? 'Checked once. A larger need waits for a second coordinator.'
                                    : 'Checked once. You registered it, so a second person approves it.'];
        }
        if ($n->status === self::ST_FIRST) {
            // Two PEOPLE, not two clicks: the second check is worth nothing from the first checker.
            $first = $n->first_check_subject ?? null;
            if ($first === null && $n->first_check_by !== null) $first = 'gates:admin:' . (int) $n->first_check_by;
            if ($first === $subject) return [false, 'A second coordinator has to check a larger need — not the one who checked it first.'];
            if ($registeredIt) return [false, 'You registered this request, so somebody else approves it.'];
            $pub = self::publication($n, $now);
            $done = DB::table(Tables::NEEDS)->where('id', $needId)->where('status', self::ST_FIRST)
                ->update(['status' => self::ST_CHECKED, 'second_check_by' => $hostId, 'second_check_at' => $now, 'updated_at' => $now]
                    + ($subj ? ['second_check_subject' => $subject] : []) + $pub) > 0;
            if (!$done) return [false, 'Somebody changed it a moment ago — reload the queue.'];
            self::event($n, 'need.published', self::ST_FIRST, self::ST_CHECKED, $subject, '', ['public_ref' => $pub['public_ref'] ?? null]);
            return [true, 'Second check done. ' . self::publishedWords()];
        }
        return [false, 'Only a request waiting for its check can be checked.'];
    }

    /**
     * Every step Rules::stepsFor() asked for is approved: publish. Called by Rules::approve()
     * inside its transaction and nowhere else — "who may publish: the system, and only once
     * every required step is approved" (plan §3.4). False when the need moved meanwhile.
     */
    public static function publishApproved(int $needId, string $actor): bool
    {
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n || $n->status !== self::ST_FIRST) return false;
        $now = Carbon::now()->toDateTimeString();
        $pub = self::publication($n, $now);
        $done = DB::table(Tables::NEEDS)->where('id', $needId)->where('status', self::ST_FIRST)
            ->update(['status' => self::ST_CHECKED, 'second_check_subject' => $actor, 'second_check_at' => $now, 'updated_at' => $now] + $pub) > 0;
        if ($done) self::event($n, 'need.published', self::ST_FIRST, self::ST_CHECKED, $actor, '', ['public_ref' => $pub['public_ref'] ?? null]);
        return $done;
    }

    /** @return array{0:bool,1:string} */
    public static function decline(int $needId, string $reason, ?string $actor = null): array
    {
        $reason = self::line($reason);
        if (mb_strlen($reason) < 4) return [false, 'Say why — the person who asked reads it.'];
        $done = DB::table(Tables::NEEDS)->where('id', $needId)
            ->whereIn('status', [self::ST_SUBMITTED, self::ST_FIRST, self::ST_CHECKED])
            ->update(['status' => self::ST_DECLINED, 'decline_reason' => mb_substr($reason, 0, 300), 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        if ($done) self::event((object) ['id' => $needId], 'need.declined', null, self::ST_DECLINED, $actor, $reason);
        return $done ? [true, 'Declined. The person sees your reason on their link.'] : [false, 'Only an open request can be declined.'];
    }

    // ── Give ─────────────────────────────────────────────────────────────────────────

    /** @return list<object> checked needs open for offers, public fields only */
    public static function openNeeds(?string $stationSlug = null, ?string $kind = null): array
    {
        if (!self::ready() || !Operations::open()) return [];
        $q = DB::table(Tables::NEEDS . ' as n')->join(Tables::STATIONS . ' as s', 's.id', '=', 'n.station_id')
            ->where('n.status', self::ST_CHECKED);
        if ($stationSlug !== null && $stationSlug !== '') $q->where('s.slug', $stationSlug);
        if ($kind !== null && isset(self::KINDS[$kind])) $q->where('n.kind', $kind);
        return $q->orderByDesc('n.published_at')->orderByDesc('n.id')->limit(200)
            ->select(array_merge(['n.ref', 'n.public_ref', 'n.kind', 'n.category', 'n.summary', 'n.published_at', 's.name as station', 's.slug as station_slug', 's.area'], self::itemCol()))
            ->selectSub(self::offerCount(), 'offers')->get()
            ->each(static function (object $r): void { $r->item_label = self::itemLabel($r->item ?? null, $r->kind); })->all();
    }

    /**
     * How many neighbours have offered on a need, as a COUNT: the public sees that somebody has
     * stepped forward (the social proof a giving page runs on: "2 neighbours have offered", "be the
     * first"), never who. An offer the station released does not count — it is no longer coming.
     */
    public const OFFER_LIVE = ['offered', 'accepted', 'handed_over'];

    private static function offerCount(): \Illuminate\Database\Query\Builder
    {
        return DB::table(Tables::OFFERS)->selectRaw('count(*)')->whereColumn('need_id', 'n.id')->whereIn('status', self::OFFER_LIVE);
    }

    /** One need for the public: checked or later, public fields only. */
    public static function publicNeed(string $ref): ?object
    {
        if (!self::ready() || !Operations::open()) return null;
        $n = DB::table(Tables::NEEDS . ' as n')->join(Tables::STATIONS . ' as s', 's.id', '=', 'n.station_id')
            ->where('n.ref', $ref)->whereIn('n.status', self::PUBLIC)
            ->select(array_merge(['n.ref', 'n.public_ref', 'n.kind', 'n.category', 'n.summary', 'n.status', 'n.published_at', 'n.closed_at', 'n.thank_note', 's.name as station', 's.slug as station_slug', 's.area'], self::itemCol()))
            ->selectSub(self::offerCount(), 'offers')->first();
        if (!$n) return null;
        $n->item_label = self::itemLabel($n->item ?? null, $n->kind);
        return $n;
    }

    /**
     * A neighbour offers to meet a need.
     *
     * @param array<string,mixed> $in name, phone, email, what, agree
     * @return array{ok:true, ref:string}|array{ok:false, errors:array<string,string>}
     */
    public static function offer(string $needRef, array $in, ?string $ipHash = null): array
    {
        if (!Operations::open()) return ['ok' => false, 'errors' => ['need' => Operations::CLOSED_WORDS]];
        $n = DB::table(Tables::NEEDS)->where('ref', $needRef)->first();
        if (!$n || $n->status !== self::ST_CHECKED) {
            return ['ok' => false, 'errors' => ['need' => 'This need is no longer open — a neighbour may already be giving. See what else is needed.']];
        }
        $e = self::validateOffer($in);
        if ($e) return ['ok' => false, 'errors' => $e];
        $v = self::offerValues($in);

        $ref = self::newRef(Tables::OFFERS, 'LG');
        DB::table(Tables::OFFERS)->insert([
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
    public static function accept(int $offerId, int|string $who): array
    {
        [$actor, $adminId] = is_int($who) ? [self::staff($who), $who] : [$who, null];
        $o = DB::table(Tables::OFFERS)->where('id', $offerId)->first();
        if (!$o || $o->status !== 'offered') return [false, 'Only a new offer can be accepted.'];
        if (!Operations::open()) return [false, 'Offers are accepted once full operations are on.'];
        $now = Carbon::now()->toDateTimeString();
        $claimed = DB::table(Tables::NEEDS)->where('id', $o->need_id)->where('status', self::ST_CHECKED)
            ->update(['status' => self::ST_MATCHED, 'updated_at' => $now]) > 0;
        if (!$claimed) return [false, 'This need is not open any more — another offer may have been accepted.'];
        DB::table(Tables::OFFERS)->where('id', $offerId)->update(['status' => 'accepted', 'accepted_at' => $now, 'decided_by' => $adminId]
            + (SchemaHas::column(Tables::OFFERS, 'decided_subject') ? ['decided_subject' => $actor] : []));
        self::event((object) ['id' => (int) $o->need_id], 'need.matched', self::ST_CHECKED, self::ST_MATCHED, $actor, '', ['offer' => (string) $o->ref]);
        return [true, 'Accepted. Call the giver and the person who asked to arrange the hand-over at the station.'];
    }

    /** An accepted offer fell through: back to the queue, and the need opens again. @return array{0:bool,1:string} */
    public static function release(int $offerId, int|string $who): array
    {
        [$actor, $adminId] = is_int($who) ? [self::staff($who), $who] : [$who, null];
        $o = DB::table(Tables::OFFERS)->where('id', $offerId)->first();
        if (!$o || $o->status !== 'accepted') return [false, 'Only an accepted offer can be released.'];
        $now = Carbon::now()->toDateTimeString();
        $reopened = DB::table(Tables::NEEDS)->where('id', $o->need_id)->where('status', self::ST_MATCHED)
            ->update(['status' => self::ST_CHECKED, 'updated_at' => $now]) > 0;
        if (!$reopened) return [false, 'The need has moved on — it is no longer waiting for this gift.'];
        DB::table(Tables::OFFERS)->where('id', $offerId)->update(['status' => 'released', 'decided_by' => $adminId]
            + (SchemaHas::column(Tables::OFFERS, 'decided_subject') ? ['decided_subject' => $actor] : []));
        self::event((object) ['id' => (int) $o->need_id], 'need.reopened', self::ST_MATCHED, self::ST_CHECKED, $actor, '', ['offer' => (string) $o->ref]);
        return [true, 'Released. The need is open to offers again.'];
    }

    /** The gift changed hands at the station. @return array{0:bool,1:string} */
    public static function handOver(int $needId, ?string $actor = null): array
    {
        $now = Carbon::now()->toDateTimeString();
        $done = DB::table(Tables::NEEDS)->where('id', $needId)->where('status', self::ST_MATCHED)
            ->update(['status' => self::ST_HANDED, 'handed_over_at' => $now, 'updated_at' => $now]) > 0;
        if (!$done) return [false, 'Only a matched need can be handed over.'];
        DB::table(Tables::OFFERS)->where('need_id', $needId)->where('status', 'accepted')->update(['status' => 'handed_over', 'handed_over_at' => $now]);
        self::event((object) ['id' => $needId], 'need.handed_over', self::ST_MATCHED, self::ST_HANDED, $actor);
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
        $done = DB::table(Tables::NEEDS)->where('id', $n->id)->whereIn('status', [self::ST_MATCHED, self::ST_HANDED])
            ->update(['status' => self::ST_CLOSED, 'closed_at' => $now, 'updated_at' => $now,
                      'handed_over_at' => $n->handed_over_at ?? $now,
                      'thank_note' => $note !== '' ? mb_substr($note, 0, 500) : null]) > 0;
        if ($done) {
            DB::table(Tables::OFFERS)->where('need_id', $n->id)->where('status', 'accepted')->update(['status' => 'handed_over', 'handed_over_at' => $now]);
            self::event($n, 'need.closed', (string) $n->status, self::ST_CLOSED, 'receiver');
        }
        return $done ? [true, 'Closed. Your thank-you goes to the neighbour who gave.'] : [false, 'It changed a moment ago — reload the page.'];
    }

    /** The person who asked no longer needs it. @return array{0:bool,1:string} */
    public static function withdraw(string $token): array
    {
        $n = self::mine($token);
        if (!$n) return [false, 'This link does not match a request.'];
        $done = DB::table(Tables::NEEDS)->where('id', $n->id)
            ->whereIn('status', [self::ST_SUBMITTED, self::ST_FIRST, self::ST_CHECKED])
            ->update(['status' => self::ST_WITHDRAWN, 'updated_at' => Carbon::now()->toDateTimeString()]) > 0;
        if ($done) self::event($n, 'need.withdrawn', (string) $n->status, self::ST_WITHDRAWN, 'receiver');
        return $done ? [true, 'Withdrawn. Nobody will offer for it now.'] : [false, 'A neighbour is already giving — talk to your station instead.'];
    }

    // "I exchange" — its opening date and its waiting list — is Launch's.

    // ── Categorise (stage 2: the station, at or after the check) ─────────────────────

    /**
     * What the need is for, how urgent it is, and what it is estimated to cost. Category and
     * urgency are SEPARATE (the framework's rule): an urgent need for a school fee is still
     * Learning, and sorting by one must never hide the other.
     *
     * The estimate is in MINOR units of the region's currency (kobo for NGN) — an integer, never
     * a float: CLAUDE.md records what a float does to a TINYINT, and money deserves better.
     *
     * @return array{0:bool,1:string}
     */
    public static function categorise(int $needId, string $category, string $urgency, ?int $valueMinor, ?string $actor = null, ?bool $highRisk = null): array
    {
        if (!isset(self::CATEGORIES[$category])) return [false, 'Choose the classification: Survival, Essential, Developmental, Transformational or Desirable.'];
        if (!isset(self::URGENCIES[$urgency])) return [false, 'Choose how urgent it is.'];
        if ($valueMinor !== null && ($valueMinor < 0 || $valueMinor > 100_000_000_00)) return [false, 'Enter the estimated cost in naira, or leave it empty.'];
        $n = DB::table(Tables::NEEDS)->where('id', $needId)->first();
        if (!$n) return [false, 'That request no longer exists.'];
        if (in_array($n->status, [self::ST_CLOSED, self::ST_DECLINED, self::ST_WITHDRAWN], true)) return [false, 'A finished request is not re-categorised.'];
        $currency = (string) (DB::table(Tables::STATIONS . ' as s')->join(Tables::REGIONS . ' as r', 'r.id', '=', 's.region_id')
            ->where('s.id', (int) $n->station_id)->value('r.currency') ?: 'NGN');
        // Once any step is approved, the value and risk that decided WHO approves are fixed —
        // during approval and after it: raising them would leave a need approved below its threshold.
        if (SchemaHas::table(Tables::APPROVALS) && DB::table(Tables::APPROVALS)->where('need_id', $needId)->exists()
            && ((int) ($n->value_minor ?? 0) !== (int) ($valueMinor ?? 0) || ($highRisk !== null && (bool) ($n->high_risk ?? 0) !== $highRisk))) {
            return [false, 'Approval has started, so the estimate and the risk are fixed. Decline it and register it again if they were wrong.'];
        }
        DB::table(Tables::NEEDS)->where('id', $needId)->update(['category' => $category, 'urgency' => $urgency,
            'value_minor' => $valueMinor, 'currency' => $valueMinor === null ? null : $currency,
            'updated_at' => Carbon::now()->toDateTimeString()]
            + ($highRisk !== null && SchemaHas::column(Tables::NEEDS, 'high_risk') ? ['high_risk' => $highRisk ? 1 : 0] : []));
        self::event($n, 'need.categorised', (string) $n->status, (string) $n->status, $actor, '',
            ['category' => $category, 'urgency' => $urgency, 'value_minor' => $valueMinor, 'high_risk' => $highRisk === null ? null : (int) $highRisk]);
        return [true, 'Categorised.'];
    }

    /** The columns that publish a checked need: the time, and its anonymised public reference. @return array<string,string> */
    private static function publication(object $n, string $now): array
    {
        $set = ['published_at' => $now];
        $code = self::stationCode((int) $n->station_id);
        if (($n->public_ref ?? null) === null && $code !== '') $set['public_ref'] = Ids::publicRef($code);
        return $set;
    }

    private static function publishedWords(): string
    {
        return Operations::open() ? 'Checked and published. Neighbours can now offer.'
            : 'Checked. It goes public when full operations start.';
    }

    private static function stationCode(int $stationId): string
    {
        return (string) DB::table(Tables::STATIONS)->where('id', $stationId)->value('code');
    }

    /** A console action's actor in the event log. The /stations console will pass a subject. */
    private static function staff(int $adminId): string
    {
        return 'staff:' . $adminId;
    }

    /** @param array<string,scalar|null> $data */
    private static function event(object $n, string $action, ?string $from, ?string $to, ?string $actor, string $reason = '', array $data = []): void
    {
        $row = isset($n->lex_id) ? $n : DB::table(Tables::NEEDS)->where('id', (int) $n->id)->first(['lex_id', 'ref', 'station_id', 'kind']);
        if (!$row) return;
        $ref = (string) ($row->lex_id ?: $row->ref);
        Events::record('need', $ref, $action, $from, $to, $actor, $reason, $data,
            ['station' => self::stationCode((int) $row->station_id), 'kind' => (string) $row->kind]);
    }

    // ── the console's reads ──────────────────────────────────────────────────────────

    /** @return array<string,int> */
    /** @param ?list<int> $stationIds only these stations (the /stations console); null for all */
    public static function counts(?array $stationIds = null): array
    {
        if (!self::ready()) return [];
        $out = [];
        $q = DB::table(Tables::NEEDS)->selectRaw('status, COUNT(*) AS n');
        if ($stationIds !== null) $q->whereIn('station_id', $stationIds === [] ? [0] : $stationIds);
        foreach ($q->groupBy('status')->get() as $r) $out[(string) $r->status] = (int) $r->n;
        return $out;
    }

    /**
     * @param ?list<int> $stationIds only these stations (the /stations console); null for all.
     *   An EMPTY list is nothing at all, never everything: a person whose roles cover no station
     *   must not see the whole programme because a filter had nothing in it.
     * @return list<object> needs in the given statuses, with their station and offers
     */
    public static function queue(array $statuses, ?array $stationIds = null): array
    {
        if (!self::ready()) return [];
        $q = DB::table(Tables::NEEDS . ' as n')->join(Tables::STATIONS . ' as s', 's.id', '=', 'n.station_id')
            ->whereIn('n.status', $statuses);
        if ($stationIds !== null) $q->whereIn('n.station_id', $stationIds === [] ? [0] : $stationIds);
        $rows = $q->orderBy('n.created_at')->limit(300)
            ->get(['n.*', 's.name as station', 's.code as station_code'])->all();
        $offers = [];
        if ($rows) {
            foreach (DB::table(Tables::OFFERS)->whereIn('need_id', array_map(static fn ($r) => (int) $r->id, $rows))
                         ->orderBy('created_at')->get() as $o) $offers[(int) $o->need_id][] = $o;
        }
        foreach ($rows as $r) {
            $r->offers = $offers[(int) $r->id] ?? [];
            $r->kind_label = self::itemLabel($r->item ?? null, $r->kind);
            $r->status_words = self::STAGE_WORDS[$r->status] ?? $r->status;   // the queue is read by staff
            $r->category_label = self::CATEGORIES[$r->category ?? ''] ?? null;
            $r->urgency_label = self::URGENCIES[$r->urgency ?? ''] ?? null;
            $r->channel_label = self::CHANNELS[$r->channel ?? 'self'] ?? null;
            $r->awaiting_consent = property_exists($r, 'consent_at') && $r->consent_at === null;
        }
        return $rows;
    }

    // ── helpers ──────────────────────────────────────────────────────────────────────

    public static function line(mixed $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $s));
    }

    /** A phone number a station can dial: digits with an optional leading +, 7–15 digits. */
    public static function phone(string $s): string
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
    public static function newRef(string $table, string $prefix): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $r = $prefix . '-';
            for ($i = 0; $i < 6; $i++) $r .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        } while (DB::table($table)->where('ref', $r)->exists());
        return $r;
    }
}
