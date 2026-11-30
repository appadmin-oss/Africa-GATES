<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\LoveExchange\Port\Mailer;
use AfricaGates\Services\EmailOptOut;
use AfricaGates\Services\Notifier;
use AfricaGates\Services\OtpService;

/** Love Exchange's mail through Africa GATES' one road (OtpService, so SendPolicy applies). */
final class GatesMailer implements Mailer
{
    public function __construct(private readonly ?OtpService $otp) {}

    public function send(string $to, string $subject, string $html, string $plain, string $unsubscribeUrl = ''): bool
    {
        if ($this->otp === null) return false;
        try {
            $r = $this->otp->sendBranded($to, $subject, $html, $plain, 'Love Exchange', '', $unsubscribeUrl);
            return (bool) ($r['success'] ?? false);
        } catch (\Throwable) {
            return false;
        }
    }

    public function alertStaff(string $subject, string $body): void
    {
        try { Notifier::adminAlert($this->otp, $subject, $body); } catch (\Throwable) {}
    }

    public function normalise(string $email): string
    {
        return EmailOptOut::normalise($email);
    }

    public function addressHash(string $email): string
    {
        return EmailOptOut::hash($email);
    }

    public function optOutUrl(string $site, string $email): string
    {
        return EmailOptOut::url($site, $email);
    }
}
