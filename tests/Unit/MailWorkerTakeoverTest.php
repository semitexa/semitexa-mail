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
use Semitexa\Mail\Application\Service\FakeMailTransport;
use Semitexa\Mail\Application\Service\MailSweepWakeUp;
use Semitexa\Mail\Application\Service\MailTransportRegistry;
use Semitexa\Mail\Application\Service\MailTakeover;
use Semitexa\Mail\Application\Service\MailWorker;
use Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface;
use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailerConfigResolverInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailRecoveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailSendingClaimInterface;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Model\QueuedMailMessage;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * idea-mail-redelivery-without-takeover-sends-twice: a redelivery that met a
 * row a live worker held, and could not be held back, was delivered beside
 * that worker. It is dropped now, which is safe only because a mail left
 * `sending` by a dead worker is found again: the worker's sweep takes it over,
 * by one conditional write, and the sweep runs on an idle queue too.
 */
final class MailWorkerTakeoverTest extends TestCase
{
    private const TRANSPORT = 'mail-takeover-test';

    /** @var array<string, string|false> */
    private array $env = [];

    /** @var array<class-string, array<string, mixed>> the process-global registries as the test found them */
    private array $registries = [];

    private FakeMailTransport $fake;

    private MailTakeoverMessages $messages;

    /** @var list<MailAttempt> every attempt written, in order */
    private array $attempts = [];

    private MailTakeoverQueueSpy $queue;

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
        MailTransportRegistry::reset();
        $this->fake = new FakeMailTransport();
        MailTransportRegistry::register($this->fake);
        $this->messages = new MailTakeoverMessages();
        $this->output = new BufferedOutput();
        putenv('MAIL_LOST_HANDOFF_MINUTES');
        putenv('MAIL_RETENTION_DAYS');
        $this->useQueue(new MailTakeoverQueueSpy());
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

    /** The original bug: delivered here, the mail went out twice, once from each worker. */
    #[Test]
    public function a_redelivery_that_cannot_be_held_back_is_dropped_beside_the_worker_holding_the_row(): void
    {
        $this->messages->store('m-1', 'sending');

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(0, $this->fake->count(), 'not sent beside the other worker');
        self::assertSame('sending', $this->messages->status('m-1'), 'the row is left to its holder');
        self::assertSame([], $this->queue->published);
        self::assertStringContainsString('dropping this copy', $this->output->fetch());
    }

    /** The same on a queue that holds messages back, when that publish fails. */
    #[Test]
    public function a_redelivery_whose_takeover_copy_cannot_be_published_is_dropped_too(): void
    {
        $this->useQueue(new MailTakeoverDelayedQueueSpy(refuses: true));
        $this->messages->store('m-1', 'sending');

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(0, $this->fake->count());
        self::assertSame('sending', $this->messages->status('m-1'));
    }

    /** What makes the drop safe: the worker that held the row died, and nothing else would read the mail again. */
    #[Test]
    public function the_sweep_takes_over_a_mail_left_sending_by_a_dead_worker(): void
    {
        $this->messages->store('m-1', 'sending', abandoned: true);
        $this->messages->store('m-2', 'sending');
        $before = time();

        $this->worker()->processPayload('{"type":"other"}');

        self::assertSame(['m-1'], $this->sent(), 'the abandoned one, not the one a live worker holds');
        self::assertSame(['m-1' => 'sent', 'm-2' => 'sending'], [...$this->messages->statuses()]);
        self::assertEqualsWithDelta($before - 900, $this->messages->listedBefore[0]->getTimestamp(), 5, 'past the takeover window');
        self::assertSame([1, 0], [$this->messages->takeoverClaims, $this->messages->sendingClaims], 'by the takeover claim alone');
    }

    /** MAIL_LOST_HANDOFF_MINUTES=0 turns off the recovery copies, which guess; a `sending` row past the window is abandoned for certain. */
    #[Test]
    public function the_takeover_runs_with_the_lost_handoff_sweep_turned_off(): void
    {
        putenv('MAIL_LOST_HANDOFF_MINUTES=0');
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker()->processPayload('{"type":"other"}');

        self::assertSame(['m-1'], $this->sent());
    }

    /**
     * Two takeover copies of one mail both read it `sending`. The first took
     * it, failed and scheduled its retry before the second claimed: through
     * the ordinary claim, which takes a `deferred` row, the second sent it.
     *
     * @return iterable<string, array{string}>
     */
    public static function outcomesSinceTheRead(): iterable
    {
        yield 'deferred, its retry on the way' => ['deferred'];
        yield 'failed for good' => ['failed'];
        yield 'taken over by the other copy' => ['sending'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomesSinceTheRead')]
    public function a_takeover_copy_takes_only_a_row_still_abandoned_when_it_claims(string $meanwhile): void
    {
        $this->useQueue(new MailTakeoverDelayedQueueSpy());
        $this->messages->store('m-1', 'sending', abandoned: true);
        $this->messages->beforeClaim = static fn (MailTakeoverMessages $messages) => $messages->store('m-1', $meanwhile);

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1', takeoverOnly: true))->toJson());

        self::assertSame(0, $this->fake->count(), 'the other copy has it, or ended it');
        self::assertSame($meanwhile, $this->messages->status('m-1'));
        self::assertSame([1, 0], [$this->messages->takeoverClaims, $this->messages->sendingClaims], 'one conditional write decides');
    }

    /** @return iterable<string, array{string, int, string}> the status since the read, deliveries, the status after */
    public static function outcomesAnOrdinaryCopyMeets(): iterable
    {
        yield 'sent' => ['sent', 0, 'sent'];
        yield 'failed for good, perhaps after it had arrived' => ['failed', 0, 'failed'];
        yield 'deferred: this copy may be the retry' => ['deferred', 1, 'sent'];
    }

    /**
     * An ordinary copy that read the row `queued` claims it in one write. That
     * write took a row another worker had ended as `failed` in between, and
     * the mail was sent again (review, mail#37).
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('outcomesAnOrdinaryCopyMeets')]
    public function an_ordinary_copy_takes_no_mail_that_ended_since_it_was_read(string $meanwhile, int $deliveries, string $after): void
    {
        $this->useQueue($queue = new MailTakeoverDelayedQueueSpy());
        $this->messages->store('m-1', 'queued');
        $this->messages->beforeClaim = static fn (MailTakeoverMessages $messages) => $messages->store('m-1', $meanwhile);

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame($deliveries, $this->fake->count());
        self::assertSame($after, $this->messages->status('m-1'));
        self::assertSame([0, 1], [$this->messages->takeoverClaims, $this->messages->sendingClaims], 'one conditional write decides');
        self::assertSame([], $queue->delayed, 'nothing is left to look at later');
    }

    /** On a queue gone idle nothing ran the sweeps again: each one leaves the message that starts the next. */
    #[Test]
    public function a_sweep_leaves_a_wake_up_for_the_next_one_and_the_wake_up_starts_it(): void
    {
        $this->useQueue($queue = new MailTakeoverDelayedQueueSpy());
        $worker = $this->worker()->withStats(null, 'outbox');

        $worker->processPayload('{"type":"other"}');

        self::assertSame([['outbox', '{"type":"mail.sweep"}', MailWorker::LOST_HANDOFF_SWEEP_SECONDS + 5]], $queue->delayed, 'held back until the next sweep is due');
        self::assertCount(1, $this->messages->listedBefore);

        // Five minutes on the queue was idle, and a mail was left `sending` meanwhile.
        $this->output->fetch();
        $this->messages->store('m-1', 'sending', abandoned: true);
        (new \ReflectionProperty(MailWorker::class, 'nextHandoffSweepAt'))->setValue($worker, time());
        $worker->processPayload($queue->delayed[0][1]);

        self::assertSame(['m-1'], $this->sent(), 'found with no mail arriving');
        self::assertCount(2, $queue->delayed, 'and the next wake-up is on its way');
        // Attempt 2: the takeover recorded the dead worker's try as the first.
        self::assertSame("Mail 'm-1' sent (attempt 2).\n", $this->output->fetch(), 'the wake-up itself is no unexpected message: it says nothing');
    }

    /** With several workers each leaves one: read before its reader is due, it starts no sweep and nothing follows it. */
    #[Test]
    public function a_wake_up_read_before_a_sweep_is_due_is_not_followed_by_another(): void
    {
        $this->useQueue($queue = new MailTakeoverDelayedQueueSpy());
        $worker = $this->worker()->withStats(null, 'outbox');
        $worker->processPayload('{"type":"other"}');

        $worker->processPayload($queue->delayed[0][1]);

        self::assertCount(1, $queue->delayed);
        self::assertCount(1, $this->messages->listedBefore);
    }

    /**
     * Its sweep left no wake-up: one already on its way, read within the
     * next minute, found this worker not due, and none followed (review,
     * mail#35). The next message of any kind sweeps again.
     */
    #[Test]
    public function a_wake_up_that_could_not_be_published_leaves_the_next_message_to_sweep(): void
    {
        // verify:accept-test-change review on mail#35: due at once, not a minute later
        $this->useQueue(new MailTakeoverDelayedQueueSpy(refuses: true));
        $worker = $this->worker()->withStats(null, 'outbox');

        $worker->processPayload('{"type":"other"}');
        $worker->processPayload('{"type":"mail.sweep"}');

        self::assertStringContainsString('Could not schedule the next mail sweep: delayed publish refused', $this->output->fetch());
        self::assertCount(2, $this->messages->listedBefore, 'the wake-up read early swept too');
    }

    #[Test]
    public function only_a_message_of_its_own_type_is_a_wake_up(): void
    {
        // verify:accept-test-change a_takeover_by_the_sweep_keeps_the_retries_the_mail_has_used removed with its change: mail_attempts spans resends (mail#35 round 2), so the takeover keeps a fresh retry budget
        self::assertTrue(MailSweepWakeUp::is(['type' => 'mail.sweep']));
        self::assertFalse(MailSweepWakeUp::is(['type' => 'mail']));
        self::assertFalse(MailSweepWakeUp::is('mail.sweep'));
    }

    /** @return list<string> */
    /** A mail that kills every worker taking it was taken over every 15 minutes, for good. */
    #[Test]
    public function a_mail_that_killed_its_last_three_workers_is_failed_not_taken_over_again(): void
    {
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker()->processPayload('{"type":"other"}');

        self::assertSame([], $this->sent(), 'not dispatched');
        self::assertSame('failed', $this->messages->status('m-1'));
        $failed = $this->messages->findById('m-1');
        self::assertNotNull($failed);
        self::assertSame('unknown_transport_error', $failed->getErrorCode(), 'which send() does not resend');
        self::assertStringContainsString('3 workers in a row', (string) $failed->getErrorMessage());
    }

    /** A finished try between takeovers breaks the streak: the mail was not what killed them. */
    #[Test]
    public function a_finished_try_between_takeovers_starts_the_count_again(): void
    {
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->attempt('m-1', null);
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker()->processPayload('{"type":"other"}');

        self::assertSame(['m-1'], $this->sent());
        self::assertSame('sent', $this->messages->status('m-1'));
    }

    /**
     * The first death of a mail with no attempt yet: the lost-handoff sweep, which runs first, recovered it as an
     * unattempted mail, so no takeover recorded it and the limit never counted it. Recording it there instead left
     * a `queued` row with history that no recovery claim or sweep takes. It is the takeover's now.
     */
    #[Test]
    public function a_sending_mail_with_no_attempt_is_left_to_the_takeover_which_counts_it(): void
    {
        $this->messages->unattempted = true;
        $this->messages->store('m-1', 'sending', abandoned: true);
        $this->messages->store('m-2', 'queued', abandoned: true);

        $this->worker()->processPayload('{"type":"other"}');

        self::assertSame(['m-1'], $this->sent(), 'taken over and sent');
        self::assertSame(1, $this->messages->takeoverClaims);
        self::assertSame(['m-1' => 'sent', 'm-2' => 'queued'], [...$this->messages->statuses()]);
        self::assertSame([['m-1', MailTakeover::ABANDONED], ['m-1', null]], array_map(static fn (MailAttempt $a): array => [$a->getMailMessageId(), $a->getProviderStatus()], $this->attempts), 'the dead try counted, then the one that finished');
        self::assertCount(1, $this->queue->published, 'the unattempted queued one is recovered as before');
        self::assertStringContainsString('"recoveryOnly":true', $this->queue->published[0][1] ?? '');
    }

    /** An ordinary copy that wins the claim on an abandoned row takes a dead worker's try too: it counts toward the limit. */
    #[Test]
    public function an_ordinary_copy_that_takes_an_abandoned_row_counts_the_dead_try(): void
    {
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->attempt('m-1', MailTakeover::ABANDONED);
        $this->messages->store('m-1', 'sending', abandoned: true);

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame([], $this->sent(), 'the third death in a row: not dispatched');
        self::assertSame('failed', $this->messages->status('m-1'));
        self::assertSame(1, $this->messages->sendingClaims, 'through the ordinary claim');
    }

    /** A queued row taken by an ordinary copy is no takeover: nothing recorded. */
    #[Test]
    public function an_ordinary_copy_of_a_queued_row_records_no_dead_try(): void
    {
        $this->messages->store('m-1', 'queued');

        $this->worker(sweeping: false)->processPayload((new QueuedMailMessage(messageId: 'm-1'))->toJson());

        self::assertSame(['m-1'], $this->sent());
        self::assertSame([null], array_map(static fn (MailAttempt $a): ?string => $a->getProviderStatus(), $this->attempts), 'only the finished try');
    }

    private function attempt(string $messageId, ?string $providerStatus): void
    {
        $now = new \DateTimeImmutable();
        $this->attempts[] = new MailAttempt(
            id: '', tenantId: null, mailMessageId: $messageId, attemptNo: count($this->attempts) + 1, driver: 'fake',
            status: $providerStatus === null ? 'deferred' : 'failed', startedAt: $now, finishedAt: $now, providerStatus: $providerStatus,
        );
    }

    /** @return list<string> */
    private function sent(): array
    {
        return array_map(static fn ($m): string => $m->messageId, $this->fake->getSentMessages());
    }

    private function useQueue(MailTakeoverQueueSpy $queue): void
    {
        $this->queue = $queue;
        QueueTransportRegistry::reset();
        QueueTransportRegistry::register(self::TRANSPORT, new class($queue) implements QueueTransportFactoryInterface {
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
    }

    /** $sweeping false: the sweep is not due, so only the message itself is processed. */
    private function worker(bool $sweeping = true): MailWorker
    {
        $config = new class implements MailerConfigResolverInterface {
            public function resolve(?string $tenantId = null, ?string $mailerKey = null): MailerConfig
            {
                return new MailerConfig(driver: 'fake', queue: 'outbox');
            }
        };
        $attempts = new class($this->attempts) implements MailAttemptRepositoryInterface {
            /** @param list<MailAttempt> $rows */
            public function __construct(private array &$rows)
            {
            }

            public function save(MailAttempt $entity): MailAttempt
            {
                return $this->rows[] = $entity;
            }

            public function findByMessageId(string $messageId): array
            {
                return array_values(array_filter($this->rows, static fn (MailAttempt $a): bool => $a->getMailMessageId() === $messageId));
            }

            public function countByMessageId(string $messageId): int
            {
                return count($this->findByMessageId($messageId));
            }
        };
        $worker = new MailWorker(
            $this->messages,
            $attempts,
            $config,
            (new \ReflectionClass(AttachmentResolver::class))->newInstanceWithoutConstructor(),
            null,
            $this->messages,
        );
        $worker->setOutput($this->output);
        if (!$sweeping) {
            (new \ReflectionProperty(MailWorker::class, 'nextHandoffSweepAt'))->setValue($worker, time() + 3600);
        }

        return $worker;
    }
}

/** The mail rows, with the conditional writes of the repository: a `sending` row is a live worker's unless marked abandoned. */
final class MailTakeoverMessages implements MailRepositoryInterface, MailSendingClaimInterface, MailAbandonedSendingInterface, MailRecoveryClaimInterface
{
    /** The abandoned rows have no attempt yet, so the lost-handoff sweep finds them first. */
    public bool $unattempted = false;

    /** Called once, just before the next claim of either kind: what another worker did since the row was read. */
    public ?\Closure $beforeClaim = null;

    public int $sendingClaims = 0;

    public int $takeoverClaims = 0;

    /** @var list<\DateTimeImmutable> the cutoff of every abandonedSending() */
    public array $listedBefore = [];

    /** @var array<string, MailMessage> */
    private array $byId = [];

    /** @var array<string, true> `sending` rows untouched for longer than the takeover window */
    private array $abandoned = [];

    public function store(string $id, string $status, bool $abandoned = false): void
    {
        $this->byId[$id] = new MailMessage(
            id: $id, tenantId: null, status: $status, driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello',
        );
        unset($this->abandoned[$id]);
        if ($abandoned) {
            $this->abandoned[$id] = true;
        }
    }

    public function status(string $id): ?string
    {
        return ($this->byId[$id] ?? null)?->getStatus();
    }

    /** @return array<string, string> */
    public function statuses(): array
    {
        return array_map(static fn (MailMessage $m): string => $m->getStatus(), $this->byId);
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
        // Any write touches the row: it is its writer's again.
        unset($this->abandoned[$entity->getId()]);

        return $this->byId[$entity->getId()] = $entity;
    }

    public function claimForSending(MailMessage $message, \DateTimeImmutable $staleBefore): bool
    {
        $this->sendingClaims++;
        $this->sinceTheRead();
        $id = $message->getId();
        $status = $this->status($id);
        if (in_array($status, [null, 'sent', 'failed'], true) || ($status === 'sending' && !isset($this->abandoned[$id]))) {
            return false;
        }
        $this->save($this->byId[$id]->with(['status' => 'sending']));

        return true;
    }

    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        $this->takeoverClaims++;
        $this->sinceTheRead();
        $id = $message->getId();
        if ($this->status($id) !== 'sending' || !isset($this->abandoned[$id])) {
            return false;
        }
        unset($this->abandoned[$id]);

        return true;
    }

    public function abandonedSending(\DateTimeImmutable $abandonedBefore, int $limit): array
    {
        $this->listedBefore[] = $abandonedBefore;

        return array_values(array_intersect_key($this->byId, $this->abandoned));
    }

    public function lostHandoffs(\DateTimeImmutable $untouchedSince, int $limit): array
    {
        return $this->unattempted ? array_values(array_intersect_key($this->byId, $this->abandoned)) : [];
    }

    public function claimLostHandoff(MailMessage $message, \DateTimeImmutable $untouchedSince): bool
    {
        $id = $message->getId();
        if (!$this->unattempted || !isset($this->abandoned[$id])) {
            return false;
        }
        $this->store($id, 'queued');

        return true;
    }

    public function claimRecoveryForSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        return false;
    }

    private function sinceTheRead(): void
    {
        if ($this->beforeClaim !== null) {
            [$meanwhile, $this->beforeClaim] = [$this->beforeClaim, null];
            $meanwhile($this);
        }
    }
}

/** A queue that cannot hold a message back. */
class MailTakeoverQueueSpy implements QueueTransportInterface
{
    /** @var list<array{string, string}> queue and payload */
    public array $published = [];

    public function publish(string $queueName, string $payload): void
    {
        $this->published[] = [$queueName, $payload];
    }

    public function consume(string $queueName, callable $callback): void
    {
    }
}

/** One that can; with $refuses, its delayed publish fails. */
final class MailTakeoverDelayedQueueSpy extends MailTakeoverQueueSpy implements DelayedQueueTransportInterface
{
    /** @var list<array{string, string, int}> queue, payload and delay */
    public array $delayed = [];

    public function __construct(private readonly bool $refuses = false)
    {
    }

    public function publishDelayed(string $queueName, string $payload, int $delaySeconds): void
    {
        if ($this->refuses) {
            throw new \RuntimeException('delayed publish refused');
        }
        $this->delayed[] = [$queueName, $payload, $delaySeconds];
    }
}
