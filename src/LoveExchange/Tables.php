<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

/**
 * Every table Love Exchange owns, named once. No query in the module spells a table by hand,
 * and none of these is joined from outside it (LexBoundaryTest holds both), so the set can be
 * exported whole and moved — plan §1B.
 *
 * They are `lx_`, not `gates_lx_`: renamed on 30 Nov 2026 while they held days of data rather
 * than in a year when they hold everything (2027_06_16_lx_module.php).
 */
final class Tables
{
    public const PROGRAMMES = 'lx_programmes';
    public const REGIONS    = 'lx_regions';
    public const STATIONS   = 'lx_stations';
    public const RECEIVERS  = 'lx_receivers';
    public const NEEDS      = 'lx_needs';
    public const OFFERS     = 'lx_offers';
    public const WAITLIST   = 'lx_waitlist';
    public const ROLES      = 'lx_roles';
    public const SEQUENCES  = 'lx_sequences';
    public const EVENTS     = 'lx_events';
    public const OUTBOX     = 'lx_outbox';
    public const VERIFICATIONS = 'lx_verifications';
    public const APPROVALS     = 'lx_approvals';
    public const REPORTS       = 'lx_reports';
    public const STATION_APPS  = 'lx_station_applications';
    public const PLACE_CENTRES = 'lx_place_centres';

    /** Export and import order: every parent before its children. */
    public const ALL = [self::PROGRAMMES, self::REGIONS, self::STATIONS, self::RECEIVERS, self::NEEDS, self::OFFERS,
                        self::WAITLIST, self::ROLES, self::SEQUENCES, self::EVENTS, self::OUTBOX,
                        self::VERIFICATIONS, self::APPROVALS, self::REPORTS, self::STATION_APPS, self::PLACE_CENTRES];
}
