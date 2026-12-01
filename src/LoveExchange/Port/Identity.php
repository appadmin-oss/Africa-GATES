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

    /**
     * Was this sign-in proved by something stronger than a password alone — a passkey, or a
     * code emailed to the address the role is given to — recently enough to trust? Privileged
     * station roles (Roles::PRIVILEGED) need it (plan §2.2).
     */
    public function strong(): bool;

    /**
     * Start proving it: send whatever the host sends (an emailed code) and return the page that
     * asks for it, which comes back to $next once proved.
     */
    public function stepUp(string $next): string;

    /**
     * Who these subjects are, for a record somebody READS: the event log and the Auditor's
     * view name people, never `gates:user:41` (CODEBASE-INDEX §23 — an audit trail that
     * shows numbers answers no question anybody brings to it). One lookup per kind of
     * subject, never one per row. A subject the host no longer knows comes back as itself,
     * which is the record working, not failing.
     *
     * @param list<string> $subjects
     * @return array<string, array{name:string, email:?string, kind:string}>
     */
    public function people(array $subjects): array;
}
