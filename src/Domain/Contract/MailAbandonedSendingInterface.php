<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Contract;

use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * The mails a worker took and then died on: `sending`, and not changed for
 * longer than the takeover window. Their queue message may be gone too (its
 * redeliveries spent, or dropped beside the worker that then died), so the
 * worker's sweep lists them and takes each over itself. Kept apart from
 * MailHandoffRecoveryInterface so a project's own repository does not break;
 * without it mail:work finds no such mail, and a redelivery it cannot hold
 * back is delivered beside the worker holding the row, as before.
 */
interface MailAbandonedSendingInterface extends MailHandoffRecoveryInterface
{
    /**
     * Mails `sending` and last changed before $abandonedBefore, tried or not,
     * across every tenant, the longest untouched first (so one taken over
     * that fails again goes to the back): up to $limit, at most 500.
     *
     * @return list<MailMessage>
     */
    public function abandonedSending(\DateTimeImmutable $abandonedBefore, int $limit): array;

    /**
     * Take $message over, in one write, only while it is still `sending` and
     * last changed before $abandonedBefore: it stays `sending`, marked changed
     * now, so it is the caller's. True for exactly one of two concurrent
     * callers; false once another took it over, or its worker wrote an outcome
     * after all (`sent`, `failed`, or `deferred` with a retry on the way).
     */
    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool;
}
