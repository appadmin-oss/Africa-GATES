<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

/**
 * Campaign or full operations — plan §0, and the framework's rule that launching the campaign
 * is not authorising operations.
 *
 * While CLOSED (the default, and what an install with no setting gets):
 *   · people may register a need, and stations may check and categorise it;
 *   · nothing is published, no neighbour can offer, no offer is accepted;
 *   · nobody may ask for MONEY — there is no ledger yet, and "money is always receipted" is a
 *     promise the page makes.
 * OPEN is everything the 27 Nov build did.
 *
 * Until the readiness register and station levels exist (plan §5, Phase 6), switching on is a
 * WRITTEN EXCEPTION: only the platform owner may do it, a reason is required, and the event log
 * keeps both. The org standard allows an exception only in writing, and a switch with no way
 * round it would push people to run the stations outside the system.
 */
final class Operations
{
    public const SETTING = 'lx_operations_open';

    /** Said wherever a closed door would otherwise be a blank page. */
    public const CLOSED_WORDS = 'Requests are being received and checked now. Needs go live here when the Love Stations are ready.';

    public static function open(): bool
    {
        return Module::settings()->get(self::SETTING, '0') === '1';
    }

    /**
     * @param array{subject:string, owner:bool} $staff
     * @return array{0:bool,1:string}
     */
    public static function set(bool $open, array $staff, string $reason): array
    {
        if (empty($staff['owner'])) return [false, 'Only the platform owner can switch full operations on or off.'];
        $reason = trim($reason);
        if ($open && mb_strlen($reason) < 10) {
            return [false, 'Say why in a sentence. Until every readiness control is confirmed, switching on is a written exception.'];
        }
        if (self::open() === $open) return [true, $open ? 'Full operations are already on.' : 'Full operations are already off.'];
        Module::settings()->set(self::SETTING, $open ? '1' : '0');
        Events::record('programme', 'love-exchange', $open ? 'operations.opened' : 'operations.closed',
            $open ? 'campaign' : 'operations', $open ? 'operations' : 'campaign', (string) $staff['subject'], $reason);
        return [true, $open ? 'Full operations are on: checked needs are public and neighbours can offer.'
                            : 'Full operations are off: requests are still received and checked, nothing is published.'];
    }
}
