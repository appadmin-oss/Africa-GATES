<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Port;

/**
 * How Love Exchange sends mail and alerts its staff. The module never names the host's mailer,
 * its opt-out list or its alert address: on its own domain or its own deployment those are
 * somebody else's, and a mail call reaching into the host is the first thing that would break.
 */
interface Mailer
{
    /** One branded message. False when nothing was sent (no transport, refused, failed). */
    public function send(string $to, string $subject, string $html, string $plain, string $unsubscribeUrl = ''): bool;

    /** Tell the people who run the stations. Never throws; a missed alert must not lose a request. */
    public function alertStaff(string $subject, string $body): void;

    /** The host's one spelling of an address, so a waiting list and an opt-out list agree. */
    public function normalise(string $email): string;

    /** The host's one hash of an address (the opt-out list is keyed by it). */
    public function addressHash(string $email): string;

    /** The host's "stop all mail" link for an address. */
    public function optOutUrl(string $site, string $email): string;
}
