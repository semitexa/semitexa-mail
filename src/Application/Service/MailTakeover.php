<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Enum\MailErrorCode;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Model\QueuedMailMessage;

/**
 * What a takeover owes the try it replaces. The worker that held the mail
 * wrote no outcome and no attempt, so its try showed nowhere, and the sweep's
 * takeover (which has no queue message to read a count from) began a fresh
 * retry budget each time: a mail whose worker died again and again was tried
 * without end. The abandoned try is recorded as an attempt, and every one
 * recorded is a try the takeover has used.
 *
 * Only the abandoned tries are counted, not every attempt: mail_attempts
 * spans resends, and a resent mail would begin with its old run's tries.
 */
final class MailTakeover
{
    /** provider_status of the attempt that stands for a try nobody finished. */
    public const string ABANDONED = 'abandoned';

    /** Record the try $taken was left in, and take the abandoned tries off $message's retries. */
    public static function account(QueuedMailMessage $message, MailMessage $taken, MailAttemptRepositoryInterface $attempts): void
    {
        $abandoned = 1;
        try {
            $earlier = $attempts->findByMessageId($taken->getId());
            foreach ($earlier as $attempt) {
                $abandoned += $attempt->getProviderStatus() === self::ABANDONED ? 1 : 0;
            }
            $now = new \DateTimeImmutable();
            $attempts->save(new MailAttempt(
                id: '',
                tenantId: $taken->getTenantId(),
                mailMessageId: $taken->getId(),
                attemptNo: count($earlier) + 1,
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
        }
        $message->attempts = max($message->attempts, min($abandoned, $message->maxRetries));
    }
}
