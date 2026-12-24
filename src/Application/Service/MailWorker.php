<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Core\Environment;
use Semitexa\Core\Queue\DelayedQueueTransportInterface;
use Semitexa\Core\Queue\QueueConfig;
use Semitexa\Core\Queue\QueueStatsRecorder;
use Semitexa\Core\Queue\QueueStopSignals;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Model\SensitiveMailBodies;
use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface;
use Semitexa\Mail\Domain\Contract\MailHandoffRecoveryInterface;
use Semitexa\Mail\Domain\Contract\MailRetentionInterface;
use Semitexa\Mail\Domain\Contract\MailClaimedDeliveryInterface;
use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
use Semitexa\Mail\Domain\Contract\MailRecoveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailSendingClaimInterface;
use Semitexa\Mail\Domain\Contract\MailerConfigResolverInterface;
use Semitexa\Mail\Domain\Model\QueuedMailMessage;
use Semitexa\Mail\Application\Service\MailTransportRegistry;
use Semitexa\Mail\Domain\Model\AttachmentReference;
use Semitexa\Mail\Domain\Enum\MailErrorCode;
use Semitexa\Mail\Domain\Enum\MailMessageStatus;
use Semitexa\Mail\Domain\Model\MailRecipient;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;
use Symfony\Component\Console\Output\OutputInterface;

final class MailWorker
{
    /** The lost-handoff sweep runs at most this often. */
    public const int LOST_HANDOFF_SWEEP_SECONDS = 300;

    /** One lost-handoff sweep publishes at most this many mails; the rest wait for the next. */
    public const int LOST_HANDOFF_SWEEP_LIMIT = 100;

    private ?string $currentTransport = null;
    private ?string $currentQueue     = null;
    private ?OutputInterface $output  = null;
    private int $nextSweepAt = 0;
    private int $nextHandoffSweepAt = 0;
    /** What the message being processed came to, for queue:stats: null counts nothing. */
    private ?string $outcome = null;
    /** When the attempt's own work ended: before a retry's delay, which is not run time. */
    private ?float $attemptEndedAt = null;
    private ?QueueStatsRecorder $stats = null;
    private bool $statsResolved = false;

    public function __construct(
        private readonly MailRepositoryInterface $mailRepository,
        private readonly MailAttemptRepositoryInterface $attemptRepository,
        private readonly MailerConfigResolverInterface $configResolver,
        private readonly AttachmentResolver $attachmentResolver,
        private readonly ?MailRetentionInterface $retention = null,
        private readonly ?MailHandoffRecoveryInterface $handoffRecovery = null,
    ) {}

    /** For tests: record into this, for $queue, instead of the configured store. */
    public function withStats(?QueueStatsRecorder $stats, string $queue): self
    {
        $this->stats = $stats;
        $this->statsResolved = true;
        $this->currentQueue = $queue;

        return $this;
    }

    public function setOutput(?OutputInterface $output): void
    {
        $this->output = $output;
    }

    public function run(?string $transportName, ?string $queueName = null): void
    {
        $this->currentTransport = $transportName ?: QueueConfig::defaultTransport();
        // MAIL_QUEUE, as send() publishes to; it read the literal 'mail'.
        if ($queueName === null || $queueName === '') {
            try {
                $queueName = $this->configResolver->resolve()->queue;
            } catch (\Throwable $e) {
                $this->log("No mailer config without a tenant ({$e->getMessage()}); reading the 'mail' queue.", 'warning');
                $queueName = 'mail';
            }
        }
        $this->currentQueue     = $queueName;

        $transport = QueueTransportRegistry::create($this->currentTransport);
        QueueStopSignals::install($transport, fn (string $message) => $this->log($message));

        $this->log("Mail worker started (transport={$this->currentTransport}, queue={$this->currentQueue})");

        // Before the first message: a worker back after an outage publishes what was lost meanwhile.
        $this->sweepLostHandoffs();

        $transport->consume($this->currentQueue, function (string $payload): void {
            $this->processPayload($payload);
        });
    }

    public function processPayload(string $payload): void
    {
        try {
            $this->processPayloadNow($payload);
        } finally {
            // After the message: a reset or one-time code must not wait behind the cleanup.
            $this->sweepOldMail();
            $this->sweepLostHandoffs();
        }
    }

    private function processPayloadNow(string $payload): void
    {
        try {
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->log("Failed to decode mail queue message: {$e->getMessage()}", 'error');
            return;
        }

        // Only here to wake the worker: the sweeps run after it, in processPayload().
        if (MailSweepWakeUp::is($data)) {
            return;
        }

        if (($data['type'] ?? '') !== QueuedMailMessage::TYPE) {
            $type = is_array($data) && is_scalar($data['type'] ?? null) ? (string) $data['type'] : '(none)';
            $this->log("Unexpected message type '{$type}' on mail queue — skipping.", 'warning');
            return;
        }

        try {
            $message = QueuedMailMessage::fromJson($payload);
        } catch (\Throwable $e) {
            $this->log("Failed to parse QueuedMailMessage: {$e->getMessage()}", 'error');
            return;
        }

        $this->outcome = null;
        $this->attemptEndedAt = null;
        $startedAt = microtime(true);
        try {
            $this->processMessage($message);
        } finally {
            $this->recordStats($message, $startedAt);
        }
    }

    /**
     * Sent, retried or failed for good, into the same per-queue counters
     * queue:work writes, so queue:stats and the Queues app count mail too. A
     * skipped message (already sent, its row gone, an outcome another worker
     * wrote first) counts nothing. No wait: queuedAt has whole seconds, which
     * would put every wait in the 1 s bucket.
     */
    private function recordStats(QueuedMailMessage $message, float $startedAt): void
    {
        if ($this->outcome === null || $this->currentQueue === null) {
            return;
        }
        if (!$this->statsResolved) {
            $this->statsResolved = true;
            $this->stats = QueueStatsRecorder::fromEnvironment();
        }
        $this->stats?->record(
            $this->currentQueue,
            $this->outcome === 'dead_lettered' ? 'dead_lettered' : 'processed',
            $this->outcome === 'retried',
            null,
            (int) round((($this->attemptEndedAt ?? microtime(true)) - $startedAt) * 1000),
        );
    }

    /**
     * With MAIL_RETENTION_DAYS set, sent and failed mail older than that goes,
     * with its attempts, at most once an hour: nothing deleted a row, inline
     * attachments included. 0 (the default) keeps everything.
     */
    private function sweepOldMail(): void
    {
        $days = (int) Environment::getEnvValue('MAIL_RETENTION_DAYS', '0');
        if ($this->retention === null || $days <= 0 || time() < $this->nextSweepAt) {
            return;
        }
        $this->nextSweepAt = time() + 3600;

        try {
            $cutoff = (new \DateTimeImmutable())->modify("-{$days} days");
            $deleted = 0;
            // At most 20 batches and about two seconds: the rest waits an hour.
            $until = microtime(true) + 2.0;
            for ($batch = 0; $batch < 20 && microtime(true) < $until; $batch++) {
                $n = $this->retention->deleteFinishedBefore($cutoff, 500);
                $deleted += $n;
                if ($n < 500) {
                    break;
                }
            }
            if ($deleted > 0) {
                $this->log("Deleted {$deleted} sent or failed mail(s) older than {$days} days.");
            }
        } catch (\Throwable $e) {
            $this->log("Mail retention sweep failed: {$e->getMessage()}", 'warning');
        }
    }

    /** The repository's list and claim of abandoned `sending` mails; null for a project's own repository without them. */
    private function abandoned(): ?MailAbandonedSendingInterface
    {
        return $this->handoffRecovery instanceof MailAbandonedSendingInterface ? $this->handoffRecovery : null;
    }

    /**
     * A publish can vanish after it returned: the mail sits `queued` or
     * `pending` with no attempt, and nothing sent it again. So can the only
     * worker that read it: the mail sits `sending` with no attempt, which the
     * recovery lists once that worker is presumed dead. At most every
     * LOST_HANDOFF_SWEEP_SECONDS, a mail untouched for
     * MAIL_LOST_HANDOFF_MINUTES (15; 0 turns the sweep off) is published
     * once more, to the queue its first send used, as a recovery copy. The
     * claim lets one worker take each mail and marks it touched, so it is
     * left alone for another window. The first message may only be late (a
     * backlog in a durable broker): the copy is marked, and delivers only
     * while the mail is still untried.
     *
     * Then the mails a dead worker left `sending`, whose queue message may be
     * gone as well (redelivered until the queue gave up, or dropped beside
     * that worker while it lived): past the takeover window each is taken
     * over and sent here, as a takeover copy read from the queue would be.
     * The claim lets one worker have it and marks it changed.
     */
    private function sweepLostHandoffs(): void
    {
        $minutes = (int) Environment::getEnvValue('MAIL_LOST_HANDOFF_MINUTES', '15');
        if ($this->handoffRecovery === null || time() < $this->nextHandoffSweepAt) {
            return;
        }
        $this->nextHandoffSweepAt = time() + self::LOST_HANDOFF_SWEEP_SECONDS;
        // A little past the interval: read before a sweep is due, it starts none, and nothing follows it.
        $unwoken = $this->currentQueue === null ? null
            : MailSweepWakeUp::leave($this->currentTransport ?? QueueConfig::defaultTransport(), $this->currentQueue, self::LOST_HANDOFF_SWEEP_SECONDS + 5);
        if ($unwoken !== null) {
            // Due at once: the next message, a wake-up already on its way too, sweeps and leaves the next.
            $this->nextHandoffSweepAt = 0;
            $this->log("Could not schedule the next mail sweep: {$unwoken}", 'warning');
        }

        try {
            // Without async events a send delivers in its own process and
            // publishes nothing: a copy published here would reach no worker.
            if (QueueConfig::isProcessLocal(QueueConfig::defaultTransport())) {
                return;
            }
            $cutoff = (new \DateTimeImmutable())->modify("-{$minutes} minutes");
            $published = 0;
            // About two seconds: the rest waits for the next sweep.
            $until = microtime(true) + 2.0;
            // Without the recovery claim no worker could take a copy: none is published.
            $recover = $minutes > 0 && $this->mailRepository instanceof MailRecoveryClaimInterface;
            foreach ($recover ? $this->handoffRecovery->lostHandoffs($cutoff, self::LOST_HANDOFF_SWEEP_LIMIT) : [] as $lost) {
                if (microtime(true) >= $until) {
                    break;
                }
                try {
                    // The claim first: a mail whose mailer cannot be resolved is touched too, and waits
                    // a window; left unclaimed, a hundred of them stopped the oldest-first sweep for good.
                    // A `sending` one a worker died on is the takeover's below, which MailTakeover counts.
                    $dead = $lost->getStatus() === MailMessageStatus::Sending->value && $this->abandoned() !== null;
                    if ($dead || !$this->handoffRecovery->claimLostHandoff($lost, $cutoff)) {
                        continue;
                    }
                    $queue = $this->configResolver->resolve($lost->getTenantId(), $lost->getMailerKey())->queue;
                    MailService::publishHandoff($lost->getId(), $queue, recoveryOnly: true);
                    $published++;
                } catch (\Throwable $e) {
                    $this->log("Could not publish unattempted mail '{$lost->getId()}' again: {$e->getMessage()}", 'warning');
                }
            }
            if ($published > 0) {
                $this->log("Published {$published} unattempted mail(s) again: untouched for {$minutes} minutes.");
            }
            $until = microtime(true) + 2.0;
            $abandonedBefore = new \DateTimeImmutable('-' . MailService::ABANDONED_AFTER_SECONDS . ' seconds');
            foreach ($this->abandoned()?->abandonedSending($abandonedBefore, self::LOST_HANDOFF_SWEEP_LIMIT) ?? [] as $abandoned) {
                if (microtime(true) >= $until) {
                    break;
                }
                // A fresh retry budget, never a second send; MailTakeover stops a mail that killed its last workers.
                $this->processPayloadNow((new QueuedMailMessage(messageId: $abandoned->getId(), takeoverOnly: true))->toJson());
            }
        } catch (\Throwable $e) {
            $this->log("Mail lost-handoff sweep failed: {$e->getMessage()}", 'warning');
        }
    }

    private function processMessage(QueuedMailMessage $message): void
    {
        $mailMessage = $this->mailRepository->findById($message->messageId);

        if ($mailMessage === null) {
            // MailService publishes after the commit of a transaction on its
            // own connection, but a sender in a transaction it cannot see (raw
            // PDO, another connection) still publishes first: a worker quicker
            // than that commit found no row and dropped the mail. A fresh
            // message is looked at again a few seconds later; one whose row
            // never appears (the sender rolled back) is dropped after 30 s.
            $queuedAt = strtotime($message->queuedAt) ?: 0;
            if (time() - $queuedAt < 30 && $this->republishLater($message, 3)) {
                $this->log("Mail message '{$message->messageId}' not in the DB yet — looking again shortly.", 'info');
                return;
            }
            $this->log("Mail message '{$message->messageId}' not found in DB — discarding.", 'warning');
            return;
        }

        // A queue delivers a message at least once. A mail that ended is not sent again by its second copy: a
        // failed one may have arrived (no reply after it went out), and to try it again is send()'s to decide.
        if (in_array($mailMessage->getStatus(), [MailMessageStatus::Sent->value, MailMessageStatus::Failed->value], true)) {
            $this->log("Mail message '{$message->messageId}' already {$mailMessage->getStatus()} — skipping.", 'info');
            return;
        }
        // The other worker ended it some other way: its retry or failure stands.
        if ($message->takeoverOnly && $mailMessage->getStatus() !== MailMessageStatus::Sending->value) {
            $this->log("Mail message '{$message->messageId}' was finished by the worker that held it ({$mailMessage->getStatus()}) — skipping.", 'info');
            return;
        }

        $token = MailClaim::token();
        if ($message->recoveryOnly && !$this->claimForRecovery($message, $mailMessage, $token)) {
            return;
        }

        // Mark as sending, unless another worker on a redelivered copy has
        // sent it since the read above (a plain save set it back to sending),
        // or is sending it now: a redelivery while the first worker was still
        // on it delivered the mail twice. A `sending` row untouched for
        // ABANDONED_AFTER_SECONDS is a worker that died, and is taken over.
        $wasSending = $mailMessage->getStatus() === MailMessageStatus::Sending->value;
        $mailMessage = $mailMessage->with([
            'status' => MailMessageStatus::Sending->value,
            'lastAttemptAt' => new \DateTimeImmutable(),
        ]);
        $abandonedBefore = new \DateTimeImmutable('-' . MailService::ABANDONED_AFTER_SECONDS . ' seconds');
        $abandoned = $this->abandoned();
        // A recovery copy made its claim above. A takeover copy takes only a
        // row still abandoned, in one write: claimForSending takes `deferred`
        // too, a mail whose retry was scheduled since the read above.
        $claimed = match (true) {
            $message->recoveryOnly => true,
            $this->mailRepository instanceof MailClaimOwnershipInterface => $this->mailRepository->claimHeld($mailMessage, $abandonedBefore, $token, $message->takeoverOnly ? MailClaimOwnershipInterface::AS_TAKEOVER : MailClaimOwnershipInterface::AS_SENDING),
            $message->takeoverOnly && $abandoned !== null => $abandoned->claimAbandonedSending($mailMessage, $abandonedBefore),
            $this->mailRepository instanceof MailSendingClaimInterface => $this->mailRepository->claimForSending($mailMessage, $abandonedBefore),
            default => true,
        };
        if (!$claimed) {
            $status = $this->mailRepository->findById($message->messageId)?->getStatus();
            // Whichever copy this is: the worker that held the mail ended it, and a retry is that worker's.
            if ($status !== MailMessageStatus::Sending->value) {
                $this->log("Mail message '{$message->messageId}' was finished by the worker that held it (" . ($status ?? 'gone') . ') — skipping.', 'info');
                return;
            }
            // Another worker is on it — or was, and died: a redelivery comes
            // well inside the takeover window, and acknowledged here the mail
            // was lost. Looked at again once that worker would be presumed
            // dead: sent by then, it is skipped; still `sending`, it is taken.
            $takeover = clone $message;
            $takeover->takeoverOnly = true;
            if ($this->republishLater($takeover, MailService::ABANDONED_AFTER_SECONDS + 5)) {
                $this->log("Mail message '{$message->messageId}' is being sent by another worker — looking again later.", 'info');
                return;
            }
            // No copy could be held back (the transport cannot, or its delayed
            // publish failed). Delivered here, the mail went out twice, beside
            // the worker holding the row: this copy is dropped. If that worker
            // is dead the row stays `sending`, and the sweep takes it over.
            if ($abandoned !== null) {
                $this->log("Mail message '{$message->messageId}' is being sent by another worker and cannot be looked at again later — dropping this copy.", 'warning');
                return;
            }
            // A project's own repository lists no abandoned mail, and a dropped
            // one were lost: delivered as before, a second delivery risked.
        }
        // The row is this worker's only while it carries the token: renewed while the mail is sent, the outcome written over it alone.
        $claim = MailClaim::take($this->mailRepository, $mailMessage, $claimed ? $token : null);
        if ($claim === null) {
            $this->log("Mail message '{$message->messageId}' is sent, or another worker's, by now — skipping.", 'info');
            return;
        }
        // Any copy that took a `sending` row took a dead worker's try (a live one's row cannot be claimed): counted.
        if ($wasSending && $abandoned !== null && ($stop = MailTakeover::record($mailMessage, $this->attemptRepository)) !== null) {
            $this->failMessage($claim, $mailMessage, MailErrorCode::UnknownTransportError->value, $stop);
            return;
        }

        try {
            // With its mailerKey: the worker resolved every queued mail to the
            // tenant's default mailer, whichever one send() had chosen.
            $config = $this->configResolver->resolve($mailMessage->getTenantId(), $mailMessage->getMailerKey());
        } catch (\Throwable $e) {
            $this->failMessage($claim, $mailMessage, MailErrorCode::ConfigError->value, $e->getMessage());
            $this->log("Config error for '{$message->messageId}': {$e->getMessage()}", 'error');
            return;
        }

        // Reconstruct attachment references from stored JSON
        $attachmentRefs = [];
        foreach ($mailMessage->getAttachments() as $raw) {
            $attachmentRefs[] = AttachmentReference::fromStored($raw);
        }

        // Resolve attachment contents
        try {
            $resolvedAttachments = $this->attachmentResolver->resolve($attachmentRefs);
        } catch (\Throwable $e) {
            $this->failMessage($claim, $mailMessage, MailErrorCode::AttachmentMissing->value, $e->getMessage());
            $this->log("Attachment error for '{$message->messageId}': {$e->getMessage()}", 'error');
            return;
        }

        // A row stored before send() refused such a header fails here, once,
        // rather than throwing from the MIME builder on every redelivery.
        $reserved = MimeBuilder::reservedHeaderProblem($mailMessage->getHeaders());
        if ($reserved !== null) {
            $this->failMessage($claim, $mailMessage, MailErrorCode::InvalidMessage->value, $reserved);
            $this->log("Refused '{$message->messageId}': {$reserved}", 'error');
            return;
        }

        $prepared              = new PreparedMailMessage();
        $prepared->messageId   = $message->messageId;
        $prepared->from        = new MailRecipient($mailMessage->getFromEmail(), $mailMessage->getFromName());
        $prepared->replyTo     = $mailMessage->getReplyTo() !== null ? new MailRecipient($mailMessage->getReplyTo(), $mailMessage->getReplyToName()) : null;
        $prepared->to          = $this->arrayToRecipients($mailMessage->getTo());
        $prepared->cc          = $this->arrayToRecipients($mailMessage->getCc());
        $prepared->bcc         = $this->arrayToRecipients($mailMessage->getBcc());
        $prepared->subject     = $mailMessage->getSubject();
        $prepared->htmlBody    = $mailMessage->getHtmlBody();
        $prepared->textBody    = $mailMessage->getTextBody();
        $prepared->headers     = $mailMessage->getHeaders();
        $prepared->attachments = $resolvedAttachments;

        // An unknown MAIL_DRIVER threw back to the queue, which redelivered
        // until it gave up, and the row stayed `sending` for good.
        try {
            $transport = MailTransportRegistry::get($config->driver);
        } catch (\InvalidArgumentException $e) {
            $this->failMessage($claim, $mailMessage, MailErrorCode::ConfigError->value, $e->getMessage());
            $this->log("Config error for '{$message->messageId}': {$e->getMessage()}", 'error');
            return;
        }
        // Reading the attachments has no time limit: past the takeover window the mail is another worker's.
        if (!$claim->renew(true)) {
            $this->log("Mail message '{$message->messageId}' is no longer held by this worker (taken over, or the hold could not be confirmed) — not sending it.", 'warning');
            return;
        }
        $startedAt  = new \DateTimeImmutable();
        $result     = $transport instanceof MailClaimedDeliveryInterface ? $transport->deliverWhileHeld($prepared, $config, $claim) : $transport->deliver($prepared, $config);
        $finishedAt = new \DateTimeImmutable();
        $this->attemptEndedAt = microtime(true);

        // The attempt is recorded after the mail's status: written first, a
        // database error on it (the server gone away) left a delivered mail
        // `sending`, the queue redelivered it, and it was delivered twice.
        // Its own failure is only said.
        $recordAttempt = function () use ($message, $mailMessage, $config, $result, $startedAt, $finishedAt): int {
            try {
                $attemptNo = $this->attemptRepository->countByMessageId($message->messageId) + 1;
                $this->attemptRepository->save(new MailAttempt(
                    id: '',
                    tenantId: $mailMessage->getTenantId(),
                    mailMessageId: $message->messageId,
                    attemptNo: $attemptNo,
                    driver: $config->driver,
                    status: $result->status->value,
                    startedAt: $startedAt,
                    finishedAt: $finishedAt,
                    providerMessageId: $result->providerMessageId,
                    providerStatus: $result->providerStatus,
                    providerResponse: $result->providerResponse,
                    errorCode: $result->errorCode,
                    errorMessage: $result->errorMessage,
                ));

                return $attemptNo;
            } catch (\Throwable $e) {
                $this->log("The attempt of mail '{$message->messageId}' could not be recorded: {$e->getMessage()}", 'error');

                return 0;
            }
        };

        if ($result->status === MailTransportStatus::Accepted) {
            // Written whoever holds the row by now: the provider has the mail.
            $this->mailRepository->save(SensitiveMailBodies::erasedIfSensitive($mailMessage)->with([
                'status' => MailMessageStatus::Sent->value,
                'providerMessageId' => $result->providerMessageId,
                'errorCode' => null,
                // Sent to some recipients only: who did not get it.
                'errorMessage' => $result->errorMessage,
            ]));
            $attemptNo = $recordAttempt();
            $this->outcome = 'processed';
            $this->log("Mail '{$message->messageId}' sent (attempt {$attemptNo}).", 'success');
            $warning = $result->warningForLog();
            if ($warning !== null) {
                $this->log("Mail '{$message->messageId}': {$warning}", 'warning');
            }
            return;
        }

        $attemptNo = $recordAttempt();

        // Determine retry eligibility
        $errorCode = $result->errorCode !== null
            ? MailErrorCode::tryFrom($result->errorCode)
            : null;

        $isRetryable = $errorCode?->isRetryable() ?? ($result->status === MailTransportStatus::Deferred);

        if ($isRetryable && $message->attempts < $message->maxRetries) {
            // Deferred before the retry is published, and only over this
            // worker's own claim: never over a `sent`, or the row of a worker
            // that took the mail over, whose retry is its own. If the retry
            // cannot be published the row says so.
            $mailMessage = $mailMessage->with([
                'status' => MailMessageStatus::Deferred->value,
                'errorCode' => $result->errorCode,
                'errorMessage' => $result->errorMessage,
            ]);
            if (!$claim->saveOutcome($mailMessage)) {
                $this->log("Mail '{$message->messageId}' was sent or taken over by another worker meanwhile.", 'info');
                return;
            }
            $requeueError = $this->requeueMessage($message, $config->queue);
            if ($requeueError !== null) {
                if ($claim->saveOutcome($mailMessage->with([
                    'status' => MailMessageStatus::EnqueueFailed->value,
                    'errorCode' => MailErrorCode::QueueUnavailable->value,
                    'errorMessage' => "The retry could not be queued: {$requeueError}",
                ]), MailMessageStatus::Deferred->value)) {
                    $this->outcome = 'dead_lettered';
                }
                return;
            }
            $this->outcome = 'retried';
            $nextAttempt = $message->attempts + 1;
            $this->log("Mail '{$message->messageId}' deferred — retry {$nextAttempt}/{$message->maxRetries}.", 'warning');
            return;
        }

        // Terminal failure
        $mailMessage = $mailMessage->with(['providerMessageId' => $result->providerMessageId]);
        $this->log($this->failMessage($claim, $mailMessage, $result->errorCode, $result->errorMessage)
            ? "Mail '{$message->messageId}' failed permanently after {$attemptNo} attempt(s): {$result->errorMessage}"
            : "Mail '{$message->messageId}' was sent or taken over by another worker meanwhile: its failure here ({$result->errorMessage}) is not written.", 'error');
    }

    /** False when the mail is `sent` or another worker's by now: this worker failed nothing, and counts nothing. */
    private function failMessage(MailClaim $claim, MailMessage $mailMessage, ?string $errorCode, ?string $errorMessage): bool
    {
        $written = $claim->saveOutcome($mailMessage->with(['status' => MailMessageStatus::Failed->value, 'errorCode' => $errorCode, 'errorMessage' => $errorMessage]));
        if ($written) {
            $this->outcome = 'dead_lettered';
        }

        return $written;
    }

    /**
     * The sweep's copy of a mail takes it through one conditional write, or
     * not at all. The sweep cannot tell a lost publish from one still waiting
     * in the broker, so by the time its copy is read the mail may be anywhere:
     * sent, failed (perhaps after the server took it), deferred with a retry
     * on the way, or with a worker on it. Reading the status and then
     * claiming left a window at every one of those; the write takes the row
     * only while nothing has tried it — `queued` or `pending`, or `sending`
     * by a worker presumed dead (untouched for ABANDONED_AFTER_SECONDS, as
     * the ordinary takeover reads it). Refused, the copy is done: nothing is
     * delivered, thrown or published again. A mail whose worker dies later
     * is found by the next sweep, which lists such a `sending` row too.
     *
     * A project's own repository without MailRecoveryClaimInterface has no
     * such write: the sweep does not run for it, and a copy is skipped.
     */
    private function claimForRecovery(QueuedMailMessage $message, MailMessage $mailMessage, string $token): bool
    {
        $before = new \DateTimeImmutable('-' . MailService::ABANDONED_AFTER_SECONDS . ' seconds');
        if ($this->mailRepository instanceof MailClaimOwnershipInterface
            ? $this->mailRepository->claimHeld($mailMessage, $before, $token, MailClaimOwnershipInterface::AS_RECOVERY)
            : $this->mailRepository instanceof MailRecoveryClaimInterface && $this->mailRepository->claimRecoveryForSending($mailMessage, $before)) {
            return true;
        }
        $this->log("Mail message '{$message->messageId}' is not waiting untried ({$mailMessage->getStatus()} when read) — skipping the recovery copy.", 'info');

        return false;
    }

    /** The same queue message again, its attempts and queuedAt unchanged, $delay seconds later. */
    private function republishLater(QueuedMailMessage $message, int $delay): bool
    {
        try {
            $transport = QueueTransportRegistry::create($this->currentTransport ?? QueueConfig::defaultTransport());
            // Only where the transport holds it back: a sleep here would stall
            // every mail behind it, the reason retries no longer sleep.
            if (!$transport instanceof DelayedQueueTransportInterface) {
                return false;
            }
            $transport->publishDelayed($this->currentQueue ?? 'mail', $message->toJson(), $delay);

            return true;
        } catch (\Throwable $e) {
            $this->log("Could not look at mail '{$message->messageId}' again: {$e->getMessage()}", 'warning');

            return false;
        }
    }

    /**
     * Publish the next attempt. A transport that can hold a message back gets
     * it delayed; the worker used to sleep the delay inside the consumer, and
     * one failing mail held up every mail behind it.
     *
     * @return string|null why it could not be published
     */
    private function requeueMessage(QueuedMailMessage $message, string $queue): ?string
    {
        try {
            $retried             = clone $message;
            $retried->attempts   = $message->attempts + 1;
            $retried->queuedAt   = date(DATE_ATOM);
            // A retry of a takeover copy is this worker's own: still marked,
            // it met the `deferred` row this worker wrote, stopped there as
            // finished by its holder, and the mail was never tried again.
            $retried->takeoverOnly = false;
            // And of a recovery copy: still marked, it met the `deferred` row
            // this worker wrote and was skipped.
            $retried->recoveryOnly = false;

            $transport = QueueTransportRegistry::create(
                $this->currentTransport ?? QueueConfig::defaultTransport(),
            );
            if ($message->retryDelay > 0 && $transport instanceof DelayedQueueTransportInterface) {
                $transport->publishDelayed($queue, $retried->toJson(), $message->retryDelay);

                return null;
            }
            if ($message->retryDelay > 0) {
                sleep($message->retryDelay);
            }
            $transport->publish($queue, $retried->toJson());

            return null;
        } catch (\Throwable $e) {
            $this->log("Failed to re-enqueue mail '{$message->messageId}': {$e->getMessage()}", 'error');

            return $e->getMessage();
        }
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param list<array{email: string, name?: string|null}> $data
     * @return list<MailRecipient>
     */
    private function arrayToRecipients(array $data): array
    {
        return array_map(
            fn(array $r) => new MailRecipient($r['email'], $r['name'] ?? null),
            $data,
        );
    }

    private function log(string $message, string $level = 'info'): void
    {
        if ($this->output !== null) {
            $tag = match ($level) {
                'error'   => 'error',
                'warning' => 'comment',
                'success' => 'info',
                default   => 'info',
            };
            $this->output->writeln("<{$tag}>{$message}</{$tag}>");
        } else {
            echo "{$message}\n";
        }
    }
}
