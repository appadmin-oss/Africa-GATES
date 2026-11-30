<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Host;

use AfricaGates\Admin\Support\Permissions;
use AfricaGates\LoveExchange\Port\Identity;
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
}
