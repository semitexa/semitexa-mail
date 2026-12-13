<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Contract;

/** The worker's hold on the mail it is delivering, as a transport sees it. */
interface MailDeliveryClaimInterface
{
    /**
     * Keep the hold, and say whether it is still there. Cheap to call often:
     * the row is written only every few seconds, and at once with $now, which
     * is for the last moment the delivery can still be stopped. False when the
     * mail was taken over, or the hold could not be confirmed: send nothing
     * more that would complete the delivery.
     */
    public function renew(bool $now = false): bool;
}
