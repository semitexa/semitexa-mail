<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Contract;

use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * Knowing whose a `sending` mail still is. A claim is taken by time alone: a
 * row untouched for the takeover window is another worker's to take, though
 * its holder may only be slow. So the holder marks the row changed while it
 * works, and writes its outcome only while the row is still its own.
 *
 * The claim is told apart by the row's `last_attempt_at`, which every claim
 * writes: a takeover comes a whole takeover window after the holder's last
 * write, so its time is never the holder's. Kept apart from
 * MailRepositoryInterface so a project's own repository does not break;
 * without it the worker renews nothing and saves its outcome as before.
 */
interface MailClaimOwnershipInterface
{
    /**
     * Mark $message changed now, in one write, only while it is `sending`
     * with the `last_attempt_at` $message carries. False once another worker
     * took it over, or ended it.
     */
    public function renewClaim(MailMessage $message): bool;

    /**
     * Write $entity's status, error and provider id, in one write, only while
     * the row has the status $heldAs and the `last_attempt_at` $entity
     * carries. False when it does not: the mail is another worker's now, or
     * sent, and nothing was written.
     */
    public function saveOutcomeWhileHeld(MailMessage $entity, string $heldAs = 'sending'): bool;
}
