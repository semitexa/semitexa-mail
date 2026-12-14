<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface;
use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Enum\MailErrorCode;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * The try a takeover replaces. The worker that held the mail wrote no outcome
 * and no attempt, so its try showed nowhere: a mail delivered twice, or one
 * that kills its worker every time, had nothing to say so. The takeover
 * records it as an attempt. The takeover's retries are not counted from it,
 * since mail_attempts spans resends; but a mail whose last GIVE_UP_AFTER
 * attempts are all takeovers, with no finished try between them, killed
 * every worker that took it, and is failed rather than taken over forever.
 * A resend of it starts a new streak once one try finishes; one that dies
 * again before any try finishes continues the old streak, and a takeover
 * that ended in a config error wrote no attempt to break it. A finished try
 * whose attempt row could not be saved breaks no streak either: its failure
 * is only logged, so after two takeovers one more death fails the mail. The
 * lost-handoff sweep leaves a `sending` row to the takeover, so the first
 * death of a mail with no attempt yet is counted too.
 */
final class MailTakeover
{
    /** provider_status of the attempt that stands for a try nobody finished. */
    public const string ABANDONED = 'abandoned';

    /** Takeovers in a row, with no finished try between them, after which the mail is not tried again. */
    public const int GIVE_UP_AFTER = 3;

    /**
     * Record the try $taken was left in.
     *
     * @return string|null why the mail is not tried again, or null to go on.
     *                     Either read failing answers null: a lost record only delays the stop
     */
    public static function record(MailMessage $taken, MailAttemptRepositoryInterface $attempts): ?string
    {
        try {
            $now = new \DateTimeImmutable();
            $attempts->save(new MailAttempt(
                id: '',
                tenantId: $taken->getTenantId(),
                mailMessageId: $taken->getId(),
                attemptNo: $attempts->countByMessageId($taken->getId()) + 1,
                driver: $taken->getDriver(),
                status: MailTransportStatus::Failed->value,
                // When the try began is not known any more.
                startedAt: $now,
                finishedAt: $now,
                providerStatus: self::ABANDONED,
                errorCode: MailErrorCode::UnknownTransportError->value,
                errorMessage: 'The worker that took this mail wrote no outcome for ' . MailService::ABANDONED_AFTER_SECONDS
                    . ' s (it died, or stalled): another worker took the mail over. It may have been delivered by the first.',
            ));
        } catch (\Throwable) {
            // The record is history; the takeover goes on without it.
            return null;
        }
        try {
            $inARow = 0;
            foreach (array_reverse($attempts->findByMessageId($taken->getId())) as $attempt) {
                if ($attempt->getProviderStatus() !== self::ABANDONED) {
                    break;
                }
                $inARow++;
            }
        } catch (\Throwable) {
            return null;
        }

        return $inARow >= self::GIVE_UP_AFTER
            ? "{$inARow} workers in a row took this mail and wrote no outcome (each died or stalled): it is not tried again. It may have been delivered."
            : null;
    }

    /**
     * A same-key send() that took $held from a dead worker, and holds it now
     * (taken for delivery), records that worker's try: it counts toward the
     * worker's stop. send() writes no outcome on it; it holds no token a live
     * worker's claim could be checked against (semitexa-mail#38).
     */
    public static function recordTakenBySend(MailMessage $held, MailRepositoryInterface $rows, MailAttemptRepositoryInterface $attempts): void
    {
        if ($rows instanceof MailAbandonedSendingInterface) {
            self::record($held, $attempts);
        }
    }
}
