<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Somebody asking for a Love Station to open where they live (owner, 1 Dec 2026: "a simple,
 * detailed form for now"). The form states the requirements before it asks anything; an
 * application is a record for the programme team to call back on, not a station: nothing here
 * opens one, gives anybody a role, or puts anything in public.
 *
 * The requirements are written once, here, and the form reads them, so the page cannot promise
 * one set of conditions while the record holds the person to another.
 */
final class StationApplications
{
    /** What a station needs before it can open. Shown on the form; agreed to with one tick. */
    public const REQUIREMENTS = [
        'A safe, public place to meet — a church, mosque, school, community hall or NGO office — that agrees to host the station.',
        'A fixed time each week when the station is open, like “Saturdays, 10am to 2pm”.',
        'Two coordinators who live in the community and are not from the same household: you and one other person.',
        'Somebody respected in the community who knows you and will vouch for you — a religious leader, community chairman or head teacher.',
        'Every need is checked in person before anybody sees it, and help is handed over only at the station.',
        'No cash changes hands at the station. Names and numbers stay private, and children and vulnerable people are kept safe.',
        'Both coordinators complete the Love Exchange training before the station opens.',
    ];

    /** The kinds of venue a station may be hosted at. Few enough to show as choices, not a list. */
    public const VENUES = ['church' => 'A church', 'mosque' => 'A mosque', 'school' => 'A school', 'hall' => 'A community hall',
                           'ngo' => 'An NGO office', 'other' => 'Somewhere else'];

    /** @param array<string,mixed> $in @return array<string,string> field => how to fix it */
    public static function validate(array $in): array
    {
        $v = self::values($in);
        $e = [];
        if (mb_strlen($v['name']) < 2) $e['name'] = 'Enter your name.';
        if ($v['phone'] === '') $e['phone'] = 'Enter a phone number the programme team can call, like 0803 123 4567.';
        if ($v['email'] !== '' && !filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $e['email'] = 'Check the email address, or leave it empty.';
        if (!isset(Places::COUNTRIES[$v['country']])) $e['country'] = 'Love Exchange runs in Nigeria for now. Choose Nigeria.';
        if (!isset(Places::STATES[$v['state']])) $e['state'] = 'Choose the state.';
        if (mb_strlen($v['lga']) < 2) $e['lga'] = 'Enter the Local Government, like Alimosho.';
        if (mb_strlen($v['community']) < 2) $e['community'] = 'Enter the community or area, like Ayobo.';
        if (!isset(self::VENUES[$v['venue_type']])) $e['venue_type'] = 'Choose what kind of place would host the station.';
        if (mb_strlen($v['venue_name']) < 3) $e['venue_name'] = 'Enter the name of the place, like “St Peter’s Church, Ayobo”.';
        if (mb_strlen($v['venue_address']) < 8) $e['venue_address'] = 'Enter the address of the place, so the team can visit it.';
        if (mb_strlen($v['venue_hours']) < 4) $e['venue_hours'] = 'Say when the station would open each week, like “Saturdays, 10am to 2pm”.';
        if (mb_strlen($v['coordinator2_name']) < 2) $e['coordinator2_name'] = 'Enter the second coordinator’s name.';
        if ($v['coordinator2_phone'] === '') $e['coordinator2_phone'] = 'Enter the second coordinator’s phone number.';
        elseif ($v['coordinator2_phone'] === $v['phone']) $e['coordinator2_phone'] = 'The second coordinator needs their own phone number, not yours.';
        if (mb_strlen($v['reference_name']) < 3) $e['reference_name'] = 'Enter who will vouch for you, and who they are, like “Pastor Ade, Ayobo Baptist Church”.';
        if ($v['reference_phone'] === '') $e['reference_phone'] = 'Enter their phone number.';
        if (mb_strlen($v['why']) < 40) $e['why'] = 'Tell us a little more — at least a couple of sentences about the need where you live.';
        elseif (mb_strlen($v['why']) > 2000) $e['why'] = 'Keep it under 2,000 characters.';
        if (empty($in['agree'])) $e['agree'] = 'Tick to confirm you can meet the requirements and will keep the rules.';
        return $e;
    }

    /**
     * Store an application. @return array{ok:true, ref:string}|array{ok:false, errors:array<string,string>}
     */
    public static function submit(array $in, ?string $ipHash = null): array
    {
        $e = self::validate($in);
        if ($e) return ['ok' => false, 'errors' => $e];
        if (!SchemaHas::table(Tables::STATION_APPS)) return ['ok' => false, 'errors' => ['form' => 'Applications open shortly. Please try again later.']];
        $v = self::values($in);
        $ref = Needs::newRef(Tables::STATION_APPS, 'LS');
        $now = Carbon::now()->toDateTimeString();
        DB::table(Tables::STATION_APPS)->insert([
            'ref' => $ref, 'name' => mb_substr($v['name'], 0, 120), 'phone' => $v['phone'], 'email' => $v['email'] !== '' ? $v['email'] : null,
            'country' => $v['country'], 'state' => $v['state'], 'lga' => mb_substr($v['lga'], 0, 80), 'community' => mb_substr($v['community'], 0, 120),
            'venue_type' => $v['venue_type'], 'venue_name' => mb_substr($v['venue_name'], 0, 160), 'venue_address' => mb_substr($v['venue_address'], 0, 300),
            'venue_hours' => mb_substr($v['venue_hours'], 0, 200), 'coordinator2_name' => mb_substr($v['coordinator2_name'], 0, 120),
            'coordinator2_phone' => $v['coordinator2_phone'], 'reference_name' => mb_substr($v['reference_name'], 0, 160),
            'reference_phone' => $v['reference_phone'], 'organisation' => $v['organisation'] !== '' ? mb_substr($v['organisation'], 0, 160) : null,
            'why' => $v['why'], 'agreed_at' => $now, 'status' => 'received', 'ip_hash' => $ipHash, 'created_at' => $now,
        ]);
        // The log carries where and what kind of place, never who: the application holds the names.
        Events::record('station_application', $ref, 'station.applied', null, 'received', 'applicant', '',
            [], ['state' => $v['state'], 'lga' => $v['lga'], 'venue' => $v['venue_type']]);
        return ['ok' => true, 'ref' => $ref];
    }

    /** The newest applications, for the programme team. @return list<object> */
    public static function recent(int $limit = 100): array
    {
        if (!SchemaHas::table(Tables::STATION_APPS)) return [];
        return DB::table(Tables::STATION_APPS)->orderByDesc('id')->limit($limit)->get()->all();
    }

    /** @param array<string,mixed> $in @return array<string,string> */
    private static function values(array $in): array
    {
        $t = static fn (string $k) => Needs::line($in[$k] ?? '');
        return [
            'name' => $t('name'), 'phone' => Needs::phone((string) ($in['phone'] ?? '')), 'email' => strtolower($t('email')),
            'organisation' => $t('organisation'), 'country' => $t('country') ?: 'NG', 'state' => $t('state'), 'lga' => $t('lga'),
            'community' => $t('community'), 'venue_type' => $t('venue_type'), 'venue_name' => $t('venue_name'),
            'venue_address' => $t('venue_address'), 'venue_hours' => $t('venue_hours'), 'coordinator2_name' => $t('coordinator2_name'),
            'coordinator2_phone' => Needs::phone((string) ($in['coordinator2_phone'] ?? '')), 'reference_name' => $t('reference_name'),
            'reference_phone' => Needs::phone((string) ($in['reference_phone'] ?? '')), 'why' => trim((string) ($in['why'] ?? '')),
        ];
    }
}
