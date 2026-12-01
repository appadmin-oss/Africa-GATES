<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The PERSON behind requests, apart from any one request (plan §1A): one receiver, many needs.
 * A need keeps the name and phone exactly as they were given on that request; the receiver is
 * who the station knows, under one LEX-RCV id for as long as they are known.
 *
 * A receiver is found by PHONE, because the phone is what a station is given at a desk, on a
 * call and on a nomination, and what a person reliably repeats. The key is {@see phoneKey()},
 * and it is the ONLY spelling of it: 2027_06_16_lx_module.php backfilled receivers for the
 * needs that existed before this class, and it calls this function rather than carrying a
 * copy, so a need registered tomorrow finds the receiver the migration made yesterday. Two
 * spellings would split one person into two receivers with nothing on any screen to say so.
 */
final class Receivers
{
    /**
     * The last ten digits, hashed. Ten because the same Nigerian number arrives as
     * 0803 123 4567, +234 803 123 4567 and 2348031234567, and those agree on their last ten
     * digits and on nothing longer. Hashed so the index is not a phone book.
     */
    public static function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        return hash('sha256', 'lx-phone|' . substr($digits, -10));
    }

    /**
     * The receiver this phone belongs to, made if there is none. Runs inside the caller's
     * transaction where there is one (Needs::storeAsk), so a need is never stored against a
     * receiver that was rolled back.
     *
     * An existing receiver's name is NOT overwritten: the station knows them by it, and a
     * second request typed differently ("Mrs Ade", "Adebola Ade") is recorded on that need as
     * typed. An email is added only where the receiver had none.
     */
    public static function findOrCreate(int $stationId, string $name, string $phone, string $email, string $channel,
                                        ?string $registeredBy): int
    {
        $key = self::phoneKey($phone);
        $now = Carbon::now()->toDateTimeString();
        $row = DB::table(Tables::RECEIVERS)->where('phone_key', $key)->orderBy('id')->first();
        // A receiver staff merged into another is found as the one it became.
        for ($hop = 0; $row && ($row->merged_into ?? null) !== null && $hop < 5; $hop++) {
            $row = DB::table(Tables::RECEIVERS)->where('id', (int) $row->merged_into)->first();
        }
        if ($row) {
            if ($email !== '' && ($row->email === null || $row->email === '')) {
                DB::table(Tables::RECEIVERS)->where('id', (int) $row->id)->update(['email' => $email, 'updated_at' => $now]);
            }
            return (int) $row->id;
        }
        $lex = Ids::next(Ids::RECEIVER);
        $id = (int) DB::table(Tables::RECEIVERS)->insertGetId([
            'lex_id' => $lex, 'station_id' => $stationId > 0 ? $stationId : null,
            'name' => mb_substr($name, 0, 120), 'phone' => mb_substr($phone, 0, 40), 'phone_key' => $key,
            'email' => $email !== '' ? mb_substr($email, 0, 190) : null,
            'channel' => mb_substr($channel !== '' ? $channel : 'self', 0, 20),
            'registered_by' => $registeredBy !== null ? mb_substr($registeredBy, 0, 64) : null,
            'created_at' => $now,
        ]);
        Events::record('receiver', $lex, 'receiver.registered', null, 'known', $registeredBy ?? 'receiver', '', ['channel' => $channel]);
        return $id;
    }

    /** A name as a match key: letters and digits only, words sorted, so "Okafor Adaeze" meets "Adaeze  Okafor". */
    public static function nameKey(string $name): string
    {
        $words = preg_split('/\s+/u', trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $name)))) ?: [];
        $words = array_values(array_filter($words, static fn ($w) => $w !== ''));
        sort($words);
        return implode(' ', $words);
    }

    /**
     * Receivers at this station who may be one person: the same name, different records (the same
     * phone is already one receiver). Staff decide — the system never joins two people silently.
     *
     * @return list<list<object>> groups of two or more, oldest first
     */
    public static function duplicates(int $stationId): array
    {
        $by = [];
        foreach (DB::table(Tables::RECEIVERS)->where('station_id', $stationId)->whereNull('merged_into')->orderBy('id')->get() as $r) {
            $k = self::nameKey((string) $r->name);
            if ($k !== '') $by[$k][] = $r;
        }
        return array_values(array_filter($by, static fn ($g) => count($g) > 1));
    }

    /**
     * Merge $dropId into $keepId: every need moves to the kept receiver, and the dropped row is
     * KEPT, marked merged_into, so its LEX-RCV id still resolves and the history still reads.
     *
     * @return array{0:bool,1:string}
     */
    public static function merge(int $keepId, int $dropId, int $stationId, string $actor): array
    {
        if ($keepId === $dropId) return [false, 'Choose two different records.'];
        $keep = DB::table(Tables::RECEIVERS)->where('id', $keepId)->first();
        $drop = DB::table(Tables::RECEIVERS)->where('id', $dropId)->first();
        if (!$keep || !$drop || $keep->merged_into !== null || $drop->merged_into !== null) return [false, 'One of those records has already been merged.'];
        if ((int) $keep->station_id !== $stationId || (int) $drop->station_id !== $stationId) return [false, 'Both records must belong to this station.'];
        $now = Carbon::now()->toDateTimeString();
        $moved = DB::transaction(static function () use ($keep, $drop, $now, $actor): int {
            $n = DB::table(Tables::NEEDS)->where('receiver_id', (int) $drop->id)->update(['receiver_id' => (int) $keep->id]);
            DB::table(Tables::RECEIVERS)->where('id', (int) $drop->id)->update(['merged_into' => (int) $keep->id, 'merged_at' => $now, 'merged_by' => $actor]);
            if (($keep->email ?? null) === null && ($drop->email ?? null) !== null) {
                DB::table(Tables::RECEIVERS)->where('id', (int) $keep->id)->update(['email' => $drop->email, 'updated_at' => $now]);
            }
            Events::record('receiver', (string) $drop->lex_id, 'receiver.merged', 'known', 'merged', $actor, '', ['into' => (string) $keep->lex_id, 'needs' => $n]);
            return $n;
        });
        return [true, $drop->lex_id . ' merged into ' . $keep->lex_id . ($moved > 0 ? ' (' . $moved . ' request' . ($moved === 1 ? '' : 's') . ' moved).' : '.')];
    }
}
