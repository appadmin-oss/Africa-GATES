<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * The framework's identifiers. These — never an auto-increment id — are what receipts, forms,
 * reports and the public see, so a record keeps its name through an export into a database
 * that numbers its rows differently.
 *
 *   LEX-RCV-00001        a receiver        LEX-GVR-00001        a giver
 *   LEX-ND-2026-00001    a need            LEX-DON-2026-00001   a donation
 *   LEX-ITM-2026-00001   an item           LEX-INC-2026-00001   an incident
 *   LEX-ST-AYB           a station         LEX-2026-AYB-001     a need as the PUBLIC sees it
 *
 * Numbers come from lx_sequences, CLAIMED: the counter is incremented and read back inside one
 * transaction, so the row lock serialises two requests. MAX()+1 would hand both the same
 * number — the shape of fault OtpAttempt::claim() fixed for guesses — and the UNIQUE key on
 * every id column is the backstop, not the mechanism. A sequence never goes backwards; a
 * withdrawn need keeps its number, because a number that was read out on a phone is spent.
 */
final class Ids
{
    public const RECEIVER = 'RCV';
    public const GIVER    = 'GVR';
    public const NEED     = 'ND';
    public const DONATION = 'DON';
    public const ITEM     = 'ITM';
    public const INCIDENT = 'INC';

    /** Kinds that restart each year (the framework writes the year into them). */
    private const YEARLY = [self::NEED, self::DONATION, self::ITEM, self::INCIDENT];
    private const KINDS = [self::RECEIVER, self::GIVER, self::NEED, self::DONATION, self::ITEM, self::INCIDENT];

    public static function next(string $kind, ?int $year = null): string
    {
        if (!in_array($kind, self::KINDS, true)) throw new \InvalidArgumentException("Unknown LEX id kind $kind");
        if (in_array($kind, self::YEARLY, true)) {
            $year ??= (int) Carbon::now()->format('Y');
            return sprintf('LEX-%s-%d-%05d', $kind, $year, self::claim($kind, $year));
        }
        return sprintf('LEX-%s-%05d', $kind, self::claim($kind, 0));
    }

    /** The anonymised public reference: LEX-2026-AYB-001, numbered per station per year. */
    public static function publicRef(string $stationCode, ?int $year = null): string
    {
        $code = self::code($stationCode);
        $year ??= (int) Carbon::now()->format('Y');
        return sprintf('LEX-%d-%s-%03d', $year, $code, self::claim('PUB-' . $code, $year));
    }

    public static function station(string $code): string
    {
        return 'LEX-ST-' . self::code($code);
    }

    private static function code(string $code): string
    {
        $c = strtoupper(trim($code));
        if (!preg_match('/^[A-Z]{3,5}$/', $c)) throw new \InvalidArgumentException("A station code is 3–5 letters, not $code");
        return $c;
    }

    private static function claim(string $scope, int $year): int
    {
        return (int) DB::transaction(static function () use ($scope, $year): int {
            DB::table(Tables::SEQUENCES)->insertOrIgnore(['scope' => $scope, 'year' => $year, 'n' => 0]);
            DB::table(Tables::SEQUENCES)->where('scope', $scope)->where('year', $year)->update(['n' => DB::raw('n + 1')]);
            return (int) DB::table(Tables::SEQUENCES)->where('scope', $scope)->where('year', $year)->value('n');
        });
    }
}
