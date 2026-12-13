<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Core\Queue\DelayedQueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;

/**
 * The queue message that only wakes a mail worker for its next sweep.
 *
 * mail:work sweeps (lost handoffs, abandoned mails, old mail) at start and
 * after a message, and a queue transport has no idle hook: on a queue gone
 * idle a lost or abandoned mail waited for the next mail, however long. So
 * every sweep leaves its queue one message that does nothing, held back until
 * the next sweep is due; the sweep it starts leaves the next.
 *
 * With several workers on one queue each sweep leaves one, and a worker reads
 * one that is not its own. A sweep follows only if that worker's is due, so
 * no more are on the way than the workers swept while one was held back; and
 * the one left last finds its reader due, since no worker has swept after it.
 *
 * A queue that cannot hold a message back gets none, and is swept at start
 * and after a message, as before. So is one whose publish of it failed, until
 * the next message or start: a sweep whose wake-up was not left is due again
 * a minute later.
 */
final class MailSweepWakeUp
{
    public const string TYPE = 'mail.sweep';

    /** Whether a decoded queue message is a wake-up. */
    public static function is(mixed $data): bool
    {
        return is_array($data) && ($data['type'] ?? null) === self::TYPE;
    }

    /**
     * Leave one on $queue, due in $seconds.
     *
     * @return string|null why it could not be published
     */
    public static function leave(string $transportName, string $queue, int $seconds): ?string
    {
        try {
            $transport = QueueTransportRegistry::create($transportName);
            if ($transport instanceof DelayedQueueTransportInterface) {
                $transport->publishDelayed($queue, json_encode(['type' => self::TYPE], JSON_THROW_ON_ERROR), $seconds);
            }

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }
}
