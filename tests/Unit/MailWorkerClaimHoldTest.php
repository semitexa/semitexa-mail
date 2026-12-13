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
use Semitexa\Mail\Domain\Contract\MailSendingClaimInterface;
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
        self::assertSame([1, true, 2], $during, 'asked once before the delivery; and the hold the transport has is the row\'s');
        self::assertSame('sent', $this->messages->findById('m-1')?->getStatus());
        self::assertFalse($claim->renew(true), 'ended: nothing is held any more');
    }

    /**
     * The sweep's takeover has no queue message to read a count from, and
     * began a fresh retry budget every time: a mail whose worker died on each
     * try was tried without end. The try that was abandoned is recorded, and
     * each one recorded is a retry used.
     */
    #[Test]
    public function every_takeover_by_the_sweep_uses_up_a_retry(): void
    {
        $this->transport->result = new MailTransportResult(status: MailTransportStatus::Deferred, errorMessage: '451 later');
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker(sweeping: true)->processPayload('{"type":"other"}');

        self::assertSame(1, $this->transport->deliveries);
        self::assertSame([MailTakeover::ABANDONED, null], array_map(static fn (MailAttempt $a): ?string => $a->getProviderStatus(), $this->attempts->saved), 'the try nobody finished, then this one');
        self::assertStringContainsString('It may have been delivered', (string) $this->attempts->saved[0]->getErrorMessage());
        self::assertCount(1, $this->queue->delayed);
        self::assertSame(2, QueuedMailMessage::fromJson($this->queue->delayed[0][1])->attempts, 'the abandoned try and this one, of three retries');

        // Its worker died twice more, and the mail is left `sending` again.
        $this->attempts->saved = [$this->attempts->saved[0], $this->attempts->saved[0], $this->attempts->saved[0]];
        $this->queue->delayed = [];
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker(sweeping: true)->processPayload('{"type":"other"}');

        self::assertSame(2, $this->transport->deliveries, 'tried once more');
        self::assertSame([], $this->queue->delayed, 'with no retry left');
        self::assertSame('failed', $this->messages->findById('m-1')?->getStatus());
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
 * its claimant's, told by the `last_attempt_at` the claim left on it.
 */
final class MailClaimHoldMessages implements MailRepositoryInterface, MailSendingClaimInterface, MailOutcomeGuardInterface, MailAbandonedSendingInterface, MailClaimOwnershipInterface
{
    public int $renewals = 0;

    /** @var array<string, MailMessage> */
    private array $byId = [];

    /** @var array<string, true> `sending` rows untouched for longer than the takeover window */
    private array $abandoned = [];

    /** @var array<string, \DateTimeImmutable> the claim another worker made */
    private array $others = [];

    /** @param list<array<string, mixed>> $attachments */
    public function store(string $id, string $status, bool $abandoned = false, array $attachments = []): void
    {
        $this->byId[$id] = new MailMessage(
            id: $id, tenantId: null, status: $status, driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello', attachments: $attachments,
            lastAttemptAt: $abandoned ? new \DateTimeImmutable('-20 minutes') : null,
        );
        unset($this->abandoned[$id]);
        if ($abandoned) {
            $this->abandoned[$id] = true;
        }
    }

    /** Past the takeover window another worker claimed the row: `sending`, with that claim's time. */
    public function takenOverByAnotherWorker(string $id): void
    {
        $this->others[$id] = new \DateTimeImmutable('+20 minutes');
        $this->byId[$id] = $this->byId[$id]->with(['status' => 'sending', 'lastAttemptAt' => $this->others[$id]]);
    }

    public function isTheOtherWorkers(string $id): bool
    {
        return $this->byId[$id]->getStatus() === 'sending' && $this->byId[$id]->getLastAttemptAt() === ($this->others[$id] ?? null)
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

    public function save(MailMessage $entity): MailMessage
    {
        unset($this->abandoned[$entity->getId()]);

        return $this->byId[$entity->getId()] = $entity;
    }

    public function saveOutcomeUnlessSent(MailMessage $entity): bool
    {
        if ($this->byId[$entity->getId()]->getStatus() === 'sent') {
            return false;
        }
        $this->save($entity);

        return true;
    }

    public function claimForSending(MailMessage $message, \DateTimeImmutable $staleBefore): bool
    {
        $status = $this->byId[$message->getId()]->getStatus();

        return $status !== 'sent' && ($status !== 'sending' || isset($this->abandoned[$message->getId()]));
    }

    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        $id = $message->getId();
        if ($this->byId[$id]->getStatus() !== 'sending' || !isset($this->abandoned[$id])) {
            return false;
        }
        unset($this->abandoned[$id]);

        return true;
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

    public function renewClaim(MailMessage $message): bool
    {
        $this->renewals++;

        return $this->holds($message, 'sending');
    }

    public function saveOutcomeWhileHeld(MailMessage $entity, string $heldAs = 'sending'): bool
    {
        if (!$this->holds($entity, $heldAs)) {
            return false;
        }
        $this->save($entity);

        return true;
    }

    private function holds(MailMessage $message, string $heldAs): bool
    {
        $row = $this->byId[$message->getId()];

        return $row->getStatus() === $heldAs && $row->getLastAttemptAt() == $message->getLastAttemptAt();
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
