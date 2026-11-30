<?php
declare(strict_types=1);

namespace AfricaGates\LoveExchange\Port;

/**
 * Who is asking. A person is an OPAQUE SUBJECT id issued here, never the host's row id, so the
 * module's records survive a move to another sign-in without renumbering anybody.
 */
interface Identity
{
    /**
     * The signed-in staff member on a console page, or null.
     *
     * @return array{subject:string, id:int, email:string, can_write:bool, owner:bool}|null
     *   `id` is the host's own number, used ONLY for the host's audit log; `owner` is the one
     *   person who may grant an exception to a readiness control. `email` is the address a
     *   Love Exchange role is given to ({@see \AfricaGates\LoveExchange\Roles}).
     */
    public function staff(): ?array;

    /** @return array{subject:string, email:string, verified:bool}|null the signed-in member */
    public function member(): ?array;
}
