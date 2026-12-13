<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
use Semitexa\Mail\Domain\Contract\MailDeliveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailOutcomeGuardInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * One worker's hold on the mail it moved to `sending`. Another worker takes a
 * `sending` row over once it has gone unchanged for
 * MailService::ABANDONED_AFTER_SECONDS, and a holder that was only slow (a
 * large attachment from storage, a server that answers a byte at a time) then
 * sent the mail too. The holder renews its hold while it works, checks it
 * before the step that completes a delivery, and writes its outcome only
 * while the row is still its own.
 *
 * With a project's own repository (no MailClaimOwnershipInterface) nothing is
 * renewed, the hold always reads as kept, and the outcome is saved as before.
 */
final class MailClaim implements MailDeliveryClaimInterface
{
    /** The row is written at most this often: far inside the takeover window. */
    public const int RENEW_EVERY_SECONDS = 30;

    private float $renewedAt;

    private bool $lost = false;

    private function __construct(
        private readonly MailRepositoryInterface $repository,
        private readonly MailMessage $message,
        private readonly int $renewEvery,
    ) {
        $this->renewedAt = microtime(true);
    }

    /**
     * After the claim: $message, already `sending` with its `last_attempt_at`,
     * is written so, unless the row is `sent` by now. Null when it is.
     */
    public static function take(MailRepositoryInterface $repository, MailMessage $message, int $renewEvery = self::RENEW_EVERY_SECONDS): ?self
    {
        if ($repository instanceof MailOutcomeGuardInterface) {
            return $repository->saveOutcomeUnlessSent($message) ? new self($repository, $message, $renewEvery) : null;
        }
        $repository->save($message);

        return new self($repository, $message, $renewEvery);
    }

    public function renew(bool $now = false): bool
    {
        if ($this->lost) {
            return false;
        }
        if (!$this->repository instanceof MailClaimOwnershipInterface) {
            return true;
        }
        $startedAt = microtime(true);
        if (!$now && $startedAt - $this->renewedAt < $this->renewEvery) {
            return true;
        }
        try {
            $held = $this->repository->renewClaim($this->message);
        } catch (\Throwable) {
            // Not confirmed is not kept: the caller stops, and the mail is retried.
            return false;
        }
        if (!$held) {
            $this->lost = true;

            return false;
        }
        // The row carries the time the write began: one that waited long (a
        // lock) confirmed a hold that is already part spent.
        if (microtime(true) - $startedAt > self::RENEW_EVERY_SECONDS) {
            return false;
        }
        $this->renewedAt = $startedAt;

        return true;
    }

    /**
     * Write an outcome that is not `sent`, only while the mail is still this
     * worker's: $heldAs is the status this worker last wrote. False when the
     * row is `sent`, or another worker's: nothing was written, and nothing
     * more (a retry) may follow from this worker.
     */
    public function saveOutcome(MailMessage $outcome, string $heldAs = 'sending'): bool
    {
        if ($this->repository instanceof MailClaimOwnershipInterface) {
            return $this->repository->saveOutcomeWhileHeld($outcome, $heldAs);
        }
        if ($this->repository instanceof MailOutcomeGuardInterface) {
            return $this->repository->saveOutcomeUnlessSent($outcome);
        }
        $this->repository->save($outcome);

        return true;
    }
}
