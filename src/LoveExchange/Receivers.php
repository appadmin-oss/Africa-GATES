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
        $row = DB::table(Tables::RECEIVERS)->where('phone_key', $key)->orderBy('id')->first(['id', 'email']);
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
}
