<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Contract;

use Semitexa\Mail\Domain\Model\MailMessage;

/**
 * Mails a worker took for a retry and then died on: `sending`, tried before,
 * untouched for longer than the takeover window. The lost-handoff sweep skips
 * them (a mail with an attempt is its retries'), and when their queue message
 * ran out of attempts too nothing else finds them. Kept apart from
 * MailHandoffRecoveryInterface so a project's own repository does not break;
 * without it the sweep publishes no takeover copy for such a mail.
 */
interface MailAbandonedSendingInterface
{
    /**
     * Mails `sending` with at least one attempt, last changed before
     * $abandonedBefore, across every tenant, the longest untouched first: up
     * to $limit, at most 500. One for the `null` driver goes nowhere, so it
     * is not here.
     *
     * @return list<MailMessage>
     */
    public function abandonedTriedSending(\DateTimeImmutable $abandonedBefore, int $limit): array;
}
