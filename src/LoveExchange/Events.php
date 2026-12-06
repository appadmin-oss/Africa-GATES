<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\Support\SchemaHas;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The append-only record of every change of state: who, when, from, to, and why. The
 * Independent Auditor reads it, the closure rule reads it, and the separation-of-duties checks
 * read it ("was this person already on this record?"), so it is written by the same call that
 * changes the state — never reconstructed afterwards.
 *
 * It sits BESIDE the host's audit log, not instead of it: the host's records a console action,
 * this records what happened to a need, whoever or whatever did it (a person's own thank-you,
 * the maintenance run), and it travels with the module.
 *
 * Some events are also put on the OUTBOX: the only way Africa GATES hears about Love Exchange
 * (an impact figure, a volunteer's hours). It reads the outbox; Love Exchange never calls into
 * the host. On another deployment the outbox becomes a signed webhook and neither side changes.
 * An outbox payload carries references and states only — NEVER a name, phone or address, since
 * it leaves the module by design.
 */
final class Events
{
    /**
     * Every action in plain words, for the people who READ the log (the Auditor, the Director).
     * The code stays beside the words on the screen, because it is what a filter or a CSV uses.
     * LexOversightTest sweeps the module for every action it writes and fails on one missing
     * here: a word list that lags the code shows a raw code exactly where nobody expected one.
     */
    public const WORDS = [
        'need.registered'     => 'Request registered',
        'need.consented'      => 'The person agreed to the nomination',
        'need.categorised'    => 'Categorised',
        'need.verified'       => 'Verified (5 tests)',
        'need.checked'        => 'Checked once (admin console)',
        'need.approved'       => 'An approval step taken',
        'need.published'      => 'Approved and published',
        'need.declined'       => 'Declined',
        'need.matched'        => 'An offer accepted',
        'need.reopened'       => 'An accepted offer fell through',
        'need.handed_over'    => 'Handed over at the station',
        'need.closed'         => 'Closed with a thank-you',
        'need.withdrawn'      => 'Withdrawn by the person',
        'receiver.registered' => 'Receiver record made',
        'receiver.merged'     => 'Receiver records merged',
        'role.granted'        => 'Role given',
        'role.revoked'        => 'Role taken away',
        'station.details'     => 'Station details changed',
        'station.added'       => 'Branch added',
        'station.updated'     => 'Branch changed',
        'station.opened'      => 'Branch switched on',
        'station.closed'      => 'Branch switched off',
        'region.added'        => 'Location added',
        'place.centred'       => 'Local Government centre set',
        'place.cleared'       => 'Local Government centre cleared',
        'application.approved' => 'Station application approved',
        'application.declined' => 'Station application declined',
        'operations.opened'   => 'Full operations switched on',
        'operations.closed'   => 'Full operations switched off',
        'launch.scheduled'    => 'Exchange opening date set',
        'targets.set'         => 'Targets changed',
        'record.viewed'       => 'Opened the record',
        'export.records'      => 'Downloaded the record register',
        'export.events'       => 'Downloaded the event log',
        'report.generated'    => 'Report generated and sealed',
        'station.applied'     => 'Somebody applied to open a Love Station',
        'report.sent'         => 'Report sent',
        'report.published'    => 'Report published on the transparency page',
        'export.report'       => 'Downloaded a report',
    ];

    /** What the host may hear about. */
    public const OUTBOX = ['need.registered', 'need.published', 'need.handed_over', 'need.closed',
                           'operations.opened', 'operations.closed'];

    /**
     * @param array<string,scalar|null> $data   kept in the event log only
     * @param array<string,scalar|null> $public safe to leave the module (outbox payload)
     */
    public static function record(string $entity, string $ref, string $action, ?string $from = null, ?string $to = null,
                                  ?string $actor = null, string $reason = '', array $data = [], array $public = []): void
    {
        if (!SchemaHas::table(Tables::EVENTS)) return;
        $now = Carbon::now()->toDateTimeString();
        DB::table(Tables::EVENTS)->insert([
            'entity' => $entity, 'ref' => $ref, 'action' => $action, 'from_state' => $from, 'to_state' => $to,
            'actor' => $actor, 'reason' => $reason !== '' ? mb_substr($reason, 0, 500) : null,
            'data_json' => $data !== [] ? json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'created_at' => $now,
        ]);
        if (in_array($action, self::OUTBOX, true) && SchemaHas::table(Tables::OUTBOX)) {
            DB::table(Tables::OUTBOX)->insert([
                'event' => $action,
                'payload_json' => json_encode(['entity' => $entity, 'ref' => $ref, 'to' => $to, 'at' => $now] + $public,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
            ]);
        }
    }

    /** @return list<object> the history of one record, oldest first */
    public static function of(string $entity, string $ref): array
    {
        if (!SchemaHas::table(Tables::EVENTS)) return [];
        return DB::table(Tables::EVENTS)->where('entity', $entity)->where('ref', $ref)->orderBy('id')->get()->all();
    }

    /** @return list<object> outbox rows not yet delivered, oldest first */
    public static function undelivered(int $limit = 100): array
    {
        if (!SchemaHas::table(Tables::OUTBOX)) return [];
        return DB::table(Tables::OUTBOX)->whereNull('delivered_at')->orderBy('id')->limit($limit)->get()->all();
    }

    /** Mark one outbox row delivered. False when somebody else already did (claimed, so no repeat). */
    public static function delivered(int $id): bool
    {
        return DB::table(Tables::OUTBOX)->where('id', $id)->whereNull('delivered_at')
            ->update(['delivered_at' => Carbon::now()->toDateTimeString()]) === 1;
    }
}
