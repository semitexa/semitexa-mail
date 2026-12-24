<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\DelayedQueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Mail\Application\Service\AttachmentResolver;
use Semitexa\Mail\Application\Service\MailClaim;
use Semitexa\Mail\Application\Service\MailTakeover;
use Semitexa\Mail\Application\Service\MailTransportRegistry;
use Semitexa\Mail\Application\Service\MailWorker;
use Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface;
use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailClaimedDeliveryInterface;
use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
use Semitexa\Mail\Domain\Contract\MailDeliveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailerConfigResolverInterface;
use Semitexa\Mail\Domain\Contract\MailOutcomeGuardInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailTransportInterface;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Model\MailTransportResult;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;
use Semitexa\Mail\Domain\Model\QueuedMailMessage;
use Semitexa\Storage\Contract\StorageDriverInterface;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * idea-mail-claim-heartbeat-and-ownership: a `sending` mail is taken over by
 * time alone, so a holder that was only slow had its mail taken, and then
 * sent it too and wrote its own outcome over the other worker's. The holder
 * checks its hold before it sends, hands it to a transport that can keep it,
 * and writes an outcome only over its own claim.
 */
final class MailWorkerClaimHoldTest extends TestCase
{
    private const TRANSPORT = 'mail-claim-hold-test';

    /** @var array<string, string|false> */
    private array $env = [];

    /** @var array<class-string, array<string, mixed>> the process-global registries as the test found them */
    private array $registries = [];

    private MailClaimHoldMessages $messages;

    private MailClaimHoldAttempts $attempts;

    private MailClaimHoldQueue $queue;

    private MailClaimHoldTransport $transport;

    private BufferedOutput $output;

    protected function setUp(): void
    {
        foreach (['EVENTS_ASYNC', 'EVENTS_TRANSPORT', 'MAIL_LOST_HANDOFF_MINUTES', 'MAIL_RETENTION_DAYS'] as $key) {
            $this->env[$key] = getenv($key);
        }
        foreach ([MailTransportRegistry::class, QueueTransportRegistry::class] as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $this->registries[$class][$property->getName()] = $property->getValue();
            }
        }
        $this->messages = new MailClaimHoldMessages();
        $this->attempts = new MailClaimHoldAttempts();
        $this->output = new BufferedOutput();
        $this->queue = new MailClaimHoldQueue();
        $this->transport = new MailClaimHoldTransport();
        MailTransportRegistry::reset();
        MailTransportRegistry::register($this->transport);
        QueueTransportRegistry::reset();
        QueueTransportRegistry::register(self::TRANSPORT, new class($this->queue) implements QueueTransportFactoryInterface {
            public function __construct(private readonly QueueTransportInterface $queue)
            {
            }

            public function create(): QueueTransportInterface
            {
                return $this->queue;
            }
        });
        putenv('EVENTS_ASYNC=1');
        putenv('EVENTS_TRANSPORT=' . self::TRANSPORT);
        putenv('MAIL_LOST_HANDOFF_MINUTES');
        putenv('MAIL_RETENTION_DAYS');
    }

    protected function tearDown(): void
    {
        // Put back, not cleared: what was set before this class is there for the tests after it.
        foreach ($this->env as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        foreach ($this->registries as $class => $values) {
            foreach ($values as $name => $value) {
                (new \ReflectionProperty($class, $name))->setValue(null, $value);
            }
        }
    }

    /** Reading an attachment from storage has no time limit: it outlasted the takeover window, and the mail went out from both workers. */
    #[Test]
    public function a_mail_taken_over_while_its_attachments_were_read_is_not_sent(): void
    {
        $this->messages->store('m-1', 'queued', attachments: [['filename' => 'invoice.pdf', 'mimeType' => 'application/pdf', 'storagePath' => 'invoices/1.pdf']]);
        $storage = $this->createStub(StorageDriverInterface::class);
        $storage->method('get')->willReturnCallback(function (): string {
            $this->messages->takenOverByAnotherWorker('m-1');

            return '%PDF';
        });

        $this->worker(storage: $storage)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(0, $this->transport->deliveries, 'the worker that took it over sends it');
        self::assertTrue($this->messages->isTheOtherWorkers('m-1'), 'and its row is left as that worker has it');
        self::assertStringContainsString('no longer held by this worker', $this->output->fetch());
    }

    /**
     * The delivery itself outlasted the window and came back failed. Its
     * outcome went over the row of the worker that had taken the mail over,
     * and its retry was one more delivery beside that worker's.
     *
     * @return iterable<string, array{MailTransportResult}>
     */
    public static function outcomesOfALostDelivery(): iterable
    {
        yield 'deferred: a retry would follow' => [new MailTransportResult(status: MailTransportStatus::Deferred, errorMessage: '451 later')];
        yield 'failed for good' => [new MailTransportResult(status: MailTransportStatus::Failed, errorCode: 'config_error', errorMessage: 'no')];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomesOfALostDelivery')]
    public function a_worker_that_lost_the_mail_while_sending_writes_no_outcome_and_queues_no_retry(MailTransportResult $result): void
    {
        $this->messages->store('m-1', 'queued');
        $this->transport->result = $result;
        $this->transport->during = fn () => $this->messages->takenOverByAnotherWorker('m-1');

        $this->worker()->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(1, $this->transport->deliveries);
        self::assertTrue($this->messages->isTheOtherWorkers('m-1'), 'still `sending`, and the other worker\'s');
        self::assertSame([], $this->queue->delayed, 'the retry is the other worker\'s to make');
        self::assertStringContainsString('taken over by another worker meanwhile', $this->output->fetch());
    }

    /**
     * A queue delivers a message at least once: again when its worker's
     * acknowledgement was late or lost. The mail had been stopped, as it may
     * have arrived, and the second copy sent it once more (review, mail#37).
     */
    #[Test]
    public function a_second_copy_of_the_message_does_not_send_a_mail_that_failed(): void
    {
        $this->messages->store('m-1', 'queued');
        $this->transport->result = new MailTransportResult(status: MailTransportStatus::Failed, errorCode: 'unknown_transport_error', errorMessage: 'No reply after the message was sent');
        $copy = (new QueuedMailMessage(messageId: 'm-1'))->toJson();

        $this->worker()->processPayload($copy);
        self::assertSame(1, $this->transport->deliveries);
        $this->worker()->processPayload($copy);

        self::assertSame(1, $this->transport->deliveries, 'only a new send() may try it again');
        $row = $this->messages->findById('m-1');
        self::assertSame(['failed', 'unknown_transport_error'], [$row?->getStatus(), $row?->getErrorCode()]);
        self::assertStringContainsString("'m-1' already failed", $this->output->fetch());
    }

    /**
     * The worker stalled between its claim and its first write, past the
     * takeover window. That write put its own mark back on the row another
     * worker had taken meanwhile, and it sent the mail beside that worker
     * (review, mail#36).
     */
    #[Test]
    public function a_worker_that_stalled_after_its_claim_does_not_take_the_mail_back(): void
    {
        $this->messages->store('m-1', 'queued');
        $this->messages->afterClaim = fn () => $this->messages->takenOverByAnotherWorker('m-1');

        $this->worker()->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(0, $this->transport->deliveries);
        self::assertTrue($this->messages->isTheOtherWorkers('m-1'), 'nothing was written over the other worker\'s claim');
        self::assertStringContainsString("another worker's, by now", $this->output->fetch());
    }

    /** Its own mail it still ends as before. */
    #[Test]
    public function a_worker_that_kept_the_mail_writes_its_outcome_and_queues_its_retry(): void
    {
        $this->messages->store('m-1', 'queued');
        $this->transport->result = new MailTransportResult(status: MailTransportStatus::Deferred, errorMessage: '451 later');

        $this->worker()->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame('deferred', $this->messages->findById('m-1')?->getStatus());
        self::assertCount(1, $this->queue->delayed);
    }

    /** The hold is asked for at the row just before the delivery, and a transport that can keep it during a long one is given it. */
    #[Test]
    public function the_hold_is_checked_before_the_delivery_and_handed_to_the_transport(): void
    {
        $this->messages->store('m-1', 'queued');
        $during = [];
        $this->transport->during = function () use (&$during): void {
            $during = [$this->messages->renewals, $this->transport->claim?->renew(true), $this->messages->renewals];
        };

        $this->worker()->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        $claim = $this->transport->claim;
        self::assertInstanceOf(MailClaim::class, $claim);
        // verify:accept-test-change review on mail#36: the claim's own token is looked for once more, right after the claim, in place of a write
        self::assertSame([2, true, 3], $during, 'looked for after the claim, asked once before the delivery; and the hold the transport has is the row\'s');
        self::assertSame('sent', $this->messages->findById('m-1')?->getStatus());
        self::assertFalse($claim->renew(true), 'ended: nothing is held any more');
    }

    /**
     * The worker that held the mail wrote no outcome and no attempt: its try
     * showed nowhere. The takeover records it. The takeover's own retries are
     * not counted from it: a fresh budget, as before.
     */
    #[Test]
    public function a_takeover_records_the_try_it_replaces_and_keeps_a_fresh_retry_budget(): void
    {
        // verify:accept-test-change review on mail#36: the retry accounting is cut from this change (it needs a run identifier); the record of the abandoned try stays, as history
        $this->transport->result = new MailTransportResult(status: MailTransportStatus::Deferred, errorMessage: '451 later');
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker(sweeping: true)->processPayload('{"type":"other"}');

        self::assertSame(1, $this->transport->deliveries);
        self::assertSame([MailTakeover::ABANDONED, null], array_map(static fn (MailAttempt $a): ?string => $a->getProviderStatus(), $this->attempts->saved), 'the try nobody finished, then this one');
        self::assertSame([1, 2], array_map(static fn (MailAttempt $a): int => $a->getAttemptNo(), $this->attempts->saved));
        self::assertStringContainsString('It may have been delivered', (string) $this->attempts->saved[0]->getErrorMessage());
        self::assertCount(1, $this->queue->delayed);
        self::assertSame(1, QueuedMailMessage::fromJson($this->queue->delayed[0][1])->attempts, 'the first of three retries');
    }

    /** $sweeping false: the sweep is not due, so only the message itself is processed. */
    private function worker(bool $sweeping = false, ?StorageDriverInterface $storage = null): MailWorker
    {
        $config = new class implements MailerConfigResolverInterface {
            public function resolve(?string $tenantId = null, ?string $mailerKey = null): MailerConfig
            {
                return new MailerConfig(driver: 'fake', queue: 'outbox');
            }
        };
        $resolver = (new \ReflectionClass(AttachmentResolver::class))->newInstanceWithoutConstructor();
        if ($storage !== null) {
            (new \ReflectionProperty(AttachmentResolver::class, 'storage'))->setValue($resolver, $storage);
        }
        $worker = new MailWorker($this->messages, $this->attempts, $config, $resolver, null, $this->messages);
        $worker->setOutput($this->output);
        if (!$sweeping) {
            (new \ReflectionProperty(MailWorker::class, 'nextHandoffSweepAt'))->setValue($worker, time() + 3600);
        }

        return $worker;
    }
}

/**
 * The mail rows with the repository's conditional writes. A `sending` row is
 * its claimant's, told by the token the claim left on it.
 */
final class MailClaimHoldMessages implements MailRepositoryInterface, MailOutcomeGuardInterface, MailAbandonedSendingInterface, MailClaimOwnershipInterface
{
    public int $renewals = 0;

    /** Called once, after the next claim was made: what happened before the claimant went on. */
    public ?\Closure $afterClaim = null;

    /** @var array<string, MailMessage> */
    private array $byId = [];

    /** @var array<string, string> the token on each claimed row */
    private array $tokens = [];

    /** @var array<string, true> `sending` rows untouched for longer than the takeover window */
    private array $abandoned = [];

    /** @param list<array<string, mixed>> $attachments */
    public function store(string $id, string $status, bool $abandoned = false, array $attachments = []): void
    {
        $this->byId[$id] = new MailMessage(
            id: $id, tenantId: null, status: $status, driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello', attachments: $attachments,
        );
        unset($this->abandoned[$id], $this->tokens[$id]);
        if ($abandoned) {
            $this->abandoned[$id] = true;
            $this->tokens[$id] = 'a-worker-that-died';
        }
    }

    /** Past the takeover window another worker claimed the row: `sending`, with that claim's token. */
    public function takenOverByAnotherWorker(string $id): void
    {
        $this->byId[$id] = $this->byId[$id]->with(['status' => 'sending']);
        $this->tokens[$id] = 'another-worker';
    }

    public function isTheOtherWorkers(string $id): bool
    {
        return $this->byId[$id]->getStatus() === 'sending' && ($this->tokens[$id] ?? null) === 'another-worker'
            && $this->byId[$id]->getErrorMessage() === null;
    }

    public function findById(int|string $id): ?MailMessage
    {
        return $this->byId[(string) $id] ?? null;
    }

    public function findByIdempotencyKey(?string $tenantId, string $idempotencyKey): ?MailMessage
    {
        return null;
    }

    /** A whole-row save is nobody's claim: it leaves no token. */
    public function save(MailMessage $entity): MailMessage
    {
        unset($this->abandoned[$entity->getId()], $this->tokens[$entity->getId()]);

        return $this->byId[$entity->getId()] = $entity;
    }

    public function saveOutcomeUnlessSent(MailMessage $entity): bool
    {
        if ($this->byId[$entity->getId()]->getStatus() === 'sent') {
            return false;
        }
        $this->byId[$entity->getId()] = $entity;

        return true;
    }

    public function claimHeld(MailMessage $message, \DateTimeImmutable $abandonedBefore, string $token, string $as = self::AS_SENDING): bool
    {
        $id = $message->getId();
        $status = $this->byId[$id]->getStatus();
        $stale = $status === 'sending' && isset($this->abandoned[$id]);
        if (!($as === self::AS_TAKEOVER ? $stale : !in_array($status, ['sent', 'failed'], true) && ($status !== 'sending' || $stale))) {
            return false;
        }
        // The claim's one write: `sending`, with the claimant's token.
        unset($this->abandoned[$id]);
        $this->byId[$id] = $this->byId[$id]->with(['status' => 'sending']);
        $this->tokens[$id] = $token;
        if ($this->afterClaim !== null) {
            [$then, $this->afterClaim] = [$this->afterClaim, null];
            $then();
        }

        return true;
    }

    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        return $this->claimHeld($message, $abandonedBefore, 'nobody', self::AS_TAKEOVER);
    }

    public function abandonedSending(\DateTimeImmutable $abandonedBefore, int $limit): array
    {
        return array_values(array_intersect_key($this->byId, $this->abandoned));
    }

    public function lostHandoffs(\DateTimeImmutable $untouchedSince, int $limit): array
    {
        return [];
    }

    public function claimLostHandoff(MailMessage $message, \DateTimeImmutable $untouchedSince): bool
    {
        return false;
    }

    public function renewClaim(MailMessage $message, string $token): bool
    {
        $this->renewals++;

        return $this->holds($message, $token, 'sending');
    }

    public function saveOutcomeWhileHeld(MailMessage $entity, string $token, string $heldAs = 'sending'): bool
    {
        if (!$this->holds($entity, $token, $heldAs)) {
            return false;
        }
        $this->byId[$entity->getId()] = $entity;

        return true;
    }

    private function holds(MailMessage $message, string $token, string $heldAs): bool
    {
        return $this->byId[$message->getId()]->getStatus() === $heldAs && ($this->tokens[$message->getId()] ?? null) === $token;
    }
}

/** The attempts, kept. */
final class MailClaimHoldAttempts implements MailAttemptRepositoryInterface
{
    /** @var list<MailAttempt> */
    public array $saved = [];

    public function save(MailAttempt $entity): MailAttempt
    {
        return $this->saved[] = $entity;
    }

    public function findByMessageId(string $messageId): array
    {
        return $this->saved;
    }

    public function countByMessageId(string $messageId): int
    {
        return count($this->saved);
    }
}

/** A transport that can keep the worker's hold: it remembers the one it was given. */
final class MailClaimHoldTransport implements MailClaimedDeliveryInterface
{
    public int $deliveries = 0;

    public ?MailDeliveryClaimInterface $claim = null;

    public ?MailTransportResult $result = null;

    /** What happens while the delivery runs. */
    public ?\Closure $during = null;

    public function key(): string
    {
        return 'fake';
    }

    public function deliver(PreparedMailMessage $message, MailerConfig $config): MailTransportResult
    {
        $this->deliveries++;
        if ($this->during !== null) {
            ($this->during)();
        }

        return $this->result ?? new MailTransportResult(status: MailTransportStatus::Accepted, providerMessageId: $message->messageId);
    }

    public function deliverWhileHeld(PreparedMailMessage $message, MailerConfig $config, MailDeliveryClaimInterface $claim): MailTransportResult
    {
        $this->claim = $claim;

        return $this->deliver($message, $config);
    }
}

/** A queue that holds a message back. */
final class MailClaimHoldQueue implements QueueTransportInterface, DelayedQueueTransportInterface
{
    /** @var list<array{string, string, int}> queue, payload and delay */
    public array $delayed = [];

    public function publish(string $queueName, string $payload): void
    {
    }

    public function consume(string $queueName, callable $callback): void
    {
    }

    public function publishDelayed(string $queueName, string $payload, int $delaySeconds): void
    {
        $this->delayed[] = [$queueName, $payload, $delaySeconds];
    }
}
