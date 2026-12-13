<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Enum\MailErrorCode;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * The try a takeover replaces. The worker that held the mail wrote no outcome
 * and no attempt, so its try showed nowhere: a mail delivered twice, or one
 * that kills its worker every time, had nothing to say so. The takeover
 * records it as an attempt. It is history only: the takeover's retries are
 * not counted from it.
 */
final class MailTakeover
{
    /** provider_status of the attempt that stands for a try nobody finished. */
    public const string ABANDONED = 'abandoned';

    /** Record the try $taken was left in. */
    public static function record(MailMessage $taken, MailAttemptRepositoryInterface $attempts): void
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
        }
    }
}
