<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange;

use AfricaGates\LoveExchange\Host\GatesMailer;
use AfricaGates\LoveExchange\Host\GatesSettings;
use AfricaGates\LoveExchange\Port\Mailer;
use AfricaGates\LoveExchange\Port\Settings;

/**
 * The one place the module's static services find the host. Controllers get their ports by
 * constructor (config/container.php); the domain classes, which are static like the rest of
 * this codebase, ask here. Moving Love Exchange onto another platform replaces what is
 * registered here and in the container, and nothing else (plan §1B).
 */
final class Module
{
    private static ?Settings $settings = null;
    private static ?Mailer $mailer = null;

    /**
     * The mailer the static services use. With nothing registered it is the host's mailer with
     * NO transport: addresses are still normalised and hashed the host's way, and nothing sends.
     * Registered with a transport by config/container.php.
     */
    public static function mailer(): Mailer
    {
        return self::$mailer ??= new GatesMailer(null);
    }

    public static function useMailer(?Mailer $m): void
    {
        self::$mailer = $m;
    }

    public static function settings(): Settings
    {
        return self::$settings ??= new GatesSettings();
    }

    public static function useSettings(?Settings $s): void
    {
        self::$settings = $s;
    }
}
