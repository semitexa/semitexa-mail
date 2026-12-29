<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Contract;

use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailTransportResult;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;

/**
 * A transport that keeps the worker's hold on the mail during a long delivery
 * and stops when the hold is lost. Kept apart from MailTransportInterface so
 * a project's own transport does not break; without it the worker checks its
 * hold once, just before deliver(), and a delivery longer than the takeover
 * window can still be sent a second time by the worker that took it over.
 */
interface MailClaimedDeliveryInterface extends MailTransportInterface
{
    /**
     * deliver(), calling $claim->renew() while it works, and renew(true)
     * just before the step after which the provider has the mail: on false
     * that step is not taken, and the result is not Accepted.
     */
    public function deliverWhileHeld(PreparedMailMessage $message, #[\SensitiveParameter] MailerConfig $config, MailDeliveryClaimInterface $claim): MailTransportResult;
}
