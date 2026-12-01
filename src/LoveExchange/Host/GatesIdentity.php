<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\Admin\Support\Permissions;
use AfricaGates\LoveExchange\Port\Identity;
use AfricaGates\Services\Account\Roles as AccountRoles;
use AfricaGates\Services\UserAccountService;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * Subjects are `gates:admin:<id>` and `gates:user:<id>`: opaque to the module, stable, and
 * mapped one-to-one by an export (§1B), so no record of the module ever holds a bare host id.
 */
final class GatesIdentity implements Identity
{
    public function __construct(private readonly ?UserAccountService $accounts = null) {}

    public function staff(): ?array
    {
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return null;
        $role = (string) ($_SESSION['admin_role'] ?? '');
        try {
            $email = strtolower((string) DB::table('gates_admins')->where('id', $id)->value('email'));
        } catch (\Throwable) {
            $email = '';
        }
        return ['subject' => 'gates:admin:' . $id, 'id' => $id, 'email' => $email,
                'can_write' => Permissions::canWrite($role), 'owner' => $role === 'superadmin'];
    }

    public function member(): ?array
    {
        $u = $this->accounts?->current();
        if ($u === null || !filter_var((string) ($u->email ?? ''), FILTER_VALIDATE_EMAIL)) return null;
        return ['subject' => 'gates:user:' . (int) $u->id, 'email' => strtolower((string) $u->email),
                'verified' => $this->accounts->isVerified($u)];
    }

    /**
     * Proved by a passkey or an emailed code at sign-in, or confirmed by a code within the last
     * AccountRoles::CONFIRM_MINUTES. A password alone, or a code texted to a phone, is not
     * enough for a privileged station role — the same bar the platform's own consoles keep.
     */
    public function strong(): bool
    {
        return in_array((string) ($_SESSION['acct_proof'] ?? ''), ['passkey', 'email'], true) || AccountRoles::confirmed();
    }

    public function stepUp(string $next): string
    {
        $u = $this->accounts?->current();
        // One code per OTP window, not one per page load: AccountRoles::sendCode has no cooldown
        // of its own, and a person reloading /stations would otherwise be mailed a code each time
        // (each one cancelling the last). The confirm page has its own "send a new code".
        $recent = (int) ($_SESSION['lx_stepup_sent_at'] ?? 0) > time() - AccountRoles::OTP_MINUTES * 60;
        if ($u !== null && !$recent) {
            $_SESSION['lx_stepup_sent_at'] = time();
            $s = AccountRoles::sendCode($u);
            $_SESSION[$s['ok'] ? 'acct_confirm_note' : 'acct_confirm_error'] = $s['ok']
                ? 'Love Exchange station roles ask for a second step. Enter the code we just emailed you.' : (string) $s['error'];
        }
        return '/account/confirm?for=stations&next=' . rawurlencode($next);
    }
}
