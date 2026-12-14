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
 * The holder is told by a token. The worker makes a fresh one for each claim,
 * and claimHeld() writes it on the row in the claim's own conditional write,
 * never apart from one. Every other write that gives the row to somebody
 * else, or to nobody (a claim without a token, a resend, a whole-row save),
 * replaces or clears it, so a token matches only for the claim that wrote it.
 *
 * Kept apart from MailRepositoryInterface so a project's own repository does
 * not break; without it the worker claims as before, renews nothing, and
 * saves its outcome as before. It extends MailAbandonedSendingInterface: a
 * worker that stops because it could not confirm its hold leaves the row
 * `sending`, and only the sweep's takeover picks it up again (review, mail#36).
 */
interface MailClaimOwnershipInterface extends MailAbandonedSendingInterface
{
    /** As MailSendingClaimInterface::claimForSending() takes a mail. */
    public const string AS_SENDING = 'sending';

    /** As MailAbandonedSendingInterface::claimAbandonedSending() takes one: only a row still `sending`, past the window. */
    public const string AS_TAKEOVER = 'takeover';

    /** As MailRecoveryClaimInterface::claimRecoveryForSending() takes one: only a mail nothing has tried (a dead worker's `abandoned` record is no try). */
    public const string AS_RECOVERY = 'recovery';

    /**
     * Mark $message `sending` and the caller's, in one write: under the
     * conditions of the claim $as names, with $token written on the row by
     * that same write. True for exactly one of two concurrent callers.
     *
     * @param self::AS_* $as
     */
    public function claimHeld(MailMessage $message, \DateTimeImmutable $abandonedBefore, string $token, string $as = self::AS_SENDING): bool;

    /**
     * Mark $message changed now, in one write, only while it is `sending`
     * with $token on the row. False once another worker took it over, or
     * ended it.
     */
    public function renewClaim(MailMessage $message, string $token): bool;

    /**
     * Write $entity's status, error and provider id, in one write, only while
     * the row has the status $heldAs and $token. False when it does not: the
     * mail is another worker's now, or sent, and nothing was written.
     */
    public function saveOutcomeWhileHeld(MailMessage $entity, string $token, string $heldAs = 'sending'): bool;
}
