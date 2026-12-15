<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Integration;

use Semitexa\Mail\Application\Service\MailTakeover;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailAttemptRepository;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailMessageRepository;
use Semitexa\Mail\Application\Service\AttachmentResolver;
use Semitexa\Mail\Application\Service\MailWorker;
use Semitexa\Mail\Domain\Contract\MailAttemptRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailerConfigResolverInterface;
use Semitexa\Mail\Domain\Contract\MailHandoffRecoveryInterface;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Output\NullOutput;

/**
 * orm-gap-7-package-read-apis: a mail the queue accepted and then lost sits
 * `queued` with no attempt. A project rescuing such mails read mail_messages and
 * mail_attempts itself and wrote the row by its binary id; the repository now
 * lists them and lets exactly one sweep take each, against the MySQL test database.
 */
final class MailLostHandoffTest extends TestCase
{
    /**
     * Older than anything else the shared test database holds, so these rows come
     * first in an oldest-first list however many other lost mails it carries.
     */
    private const LONG_AGO = '1970-01-02 00:00:00';

    private OrmManager $orm;
    private MailMessageRepository $repository;

    /** @var list<string> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $this->repository = new MailMessageRepository();
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $id) {
            $this->orm->getAdapter()->execute('DELETE FROM mail_attempts WHERE mail_message_id = :id', ['id' => Uuid7::toBytes($id)]);
            $this->orm->getAdapter()->execute('DELETE FROM mail_messages WHERE id = :id', ['id' => Uuid7::toBytes($id)]);
        }
        $this->orm->shutdown();
    }

    #[Test]
    public function only_unattempted_queued_or_pending_mails_untouched_since_the_cutoff_are_lost(): void
    {
        $queued = $this->stored('queued', 'smtp', self::LONG_AGO);
        $pending = $this->stored('pending', 'smtp', '1970-01-03 00:00:00');
        $attempted = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1);
        $sink = $this->stored('queued', 'null', self::LONG_AGO);
        $sent = $this->stored('sent', 'smtp', self::LONG_AGO);
        $recent = $this->stored('queued', 'smtp', null);

        // The order assertion holds only if no other row is older than these: said, not assumed.
        $ours = array_map(static fn (string $id): string => Uuid7::toBytes($id), $this->ids);
        $placeholders = implode(', ', array_map(static fn (int $i): string => ':o' . $i, array_keys($ours)));
        $older = $this->orm->getAdapter()->execute(
            "SELECT COUNT(*) AS c FROM mail_messages WHERE updated_at <= '1970-01-03 00:00:00' AND id NOT IN ({$placeholders})",
            array_combine(array_map(static fn (int $i): string => 'o' . $i, array_keys($ours)), $ours),
        )->rows[0]['c'] ?? null;
        self::assertNotNull($older, 'the count came back');
        self::assertSame(0, (int) $older, 'the shared database holds mail rows dated before 1970-01-03 (left by a crashed run of this test?); delete them');

        $listed = array_map(static fn (MailMessage $m): string => $m->getId(), $this->repository->lostHandoffs(new \DateTimeImmutable('-15 minutes'), 500));
        $lost = array_values(array_filter($listed, fn (string $id): bool => in_array($id, $this->ids, true)));

        self::assertSame([$queued->getId(), $pending->getId()], array_slice($listed, 0, 2), 'the longest-untouched lost mails come first');
        self::assertSame([$queued->getId(), $pending->getId()], $lost, 'not the attempted, the null-driver, the sent or the recent one');
        self::assertNotContains($attempted->getId(), $lost);
        self::assertNotContains($sink->getId(), $lost);
        self::assertNotContains($sent->getId(), $lost);
        self::assertNotContains($recent->getId(), $lost);
    }

    /**
     * The longest untouched first, not the oldest created. A claim touches the
     * row, so a mail claimed and not published (its mailer cannot be resolved)
     * goes to the back instead of holding a place at the head of every batch:
     * ordered by created_at, more such rows than one batch holds kept every
     * later lost mail out for good (review, semitexa-mail#29).
     */
    #[Test]
    public function the_longest_untouched_come_first_so_a_claimed_mail_goes_to_the_back(): void
    {
        $claimedEarlier = $this->stored('queued', 'smtp', '1970-01-02 00:00:00', touched: '1970-01-02 03:00:00');
        $older = $this->stored('queued', 'smtp', '1970-01-02 01:00:00');
        $newer = $this->stored('queued', 'smtp', '1970-01-02 02:00:00');

        $listed = array_map(static fn (MailMessage $m): string => $m->getId(), $this->repository->lostHandoffs(new \DateTimeImmutable('-15 minutes'), 500));
        $ours = array_values(array_filter($listed, fn (string $id): bool => in_array($id, $this->ids, true)));

        self::assertSame([$older->getId(), $newer->getId(), $claimedEarlier->getId()], $ours);
    }

    #[Test]
    public function exactly_one_sweep_takes_a_lost_mail_and_it_leaves_the_list_for_a_window(): void
    {
        $lost = $this->stored('queued', 'smtp', self::LONG_AGO);
        $cutoff = new \DateTimeImmutable('-15 minutes');

        self::assertTrue($this->repository->claimLostHandoff($lost, $cutoff));
        self::assertFalse($this->repository->claimLostHandoff($lost, $cutoff), 'a second sweep finds it taken');
        $updatedAt = $this->repository->findById($lost->getId())?->getUpdatedAt();
        self::assertNotNull($updatedAt);
        self::assertGreaterThan($cutoff, $updatedAt, 'claimed now: untouched no longer, so the next sweep leaves it');
        self::assertSame('queued', $this->repository->findById($lost->getId())?->getStatus(), 'the claim changes nothing but the time');
    }

    #[Test]
    public function a_mail_the_worker_has_attempted_is_never_taken(): void
    {
        $attempted = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1);

        self::assertFalse($this->repository->claimLostHandoff($attempted, new \DateTimeImmutable('-15 minutes')));
    }

    /**
     * semitexa-mail#38: a send() that took a mail from a dead worker records
     * that try (`abandoned`) and hands the row to the queue. A handoff lost
     * after that is lost all the same: the list and both claims still take it.
     */
    #[Test]
    public function a_mail_whose_only_tries_are_dead_workers_is_still_a_lost_handoff(): void
    {
        $cutoff = new \DateTimeImmutable('-15 minutes');
        $deadOnly = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 2, providerStatus: MailTakeover::ABANDONED);
        $forRecovery = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1, providerStatus: MailTakeover::ABANDONED);
        $tried = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1, providerStatus: 'rejected');

        // verify:accept-test-change CodeRabbit 4918214262 on semitexa-mail#38: assertContains + assertNotContains become one assertSame on the exact collection, which checks more (the one-try row is listed too)
        $ours = [$deadOnly->getId(), $forRecovery->getId(), $tried->getId()];
        $listed = array_values(array_intersect(array_map(static fn (MailMessage $m): string => $m->getId(), $this->repository->lostHandoffs($cutoff, 500)), $ours));
        $expected = [$deadOnly->getId(), $forRecovery->getId()];
        sort($listed);
        sort($expected);
        self::assertSame($expected, $listed, 'one or two dead tries: listed; a try with an outcome still keeps a row out');
        self::assertTrue($this->repository->claimLostHandoff($deadOnly, $cutoff));
        self::assertTrue($this->repository->claimRecoveryForSending($forRecovery, new \DateTimeImmutable('-900 seconds')));
        self::assertFalse($this->repository->claimRecoveryForSending($tried, new \DateTimeImmutable('-900 seconds')));
    }

    /** A dead worker's record beside a try that ended: the ended try still keeps the row out. */
    #[Test]
    public function a_mail_with_a_dead_try_and_a_finished_one_is_not_a_lost_handoff(): void
    {
        $mixed = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1, providerStatus: MailTakeover::ABANDONED);
        $this->orm->getAdapter()->execute(
            "INSERT INTO mail_attempts (id, mail_message_id, attempt_no, driver, status) VALUES (:id, :m, 2, 'smtp', 'failed')",
            ['id' => Uuid7::toBytes(Uuid7::generate()), 'm' => Uuid7::toBytes($mixed->getId())],
        );
        $control = $this->stored('queued', 'smtp', self::LONG_AGO);
        $cutoff = new \DateTimeImmutable('-15 minutes');

        $listed = array_map(static fn (MailMessage $m): string => $m->getId(), $this->repository->lostHandoffs($cutoff, 500));
        self::assertContains($control->getId(), $listed, 'the sweep lists lost mails here');
        self::assertNotContains($mixed->getId(), $listed);
        self::assertFalse($this->repository->claimLostHandoff($mixed, $cutoff));
        self::assertFalse($this->repository->claimRecoveryForSending($mixed, new \DateTimeImmutable('-900 seconds')));
    }

    /**
     * The path the rule is for, on the real tables: a send() takes a dead
     * worker's row (claimAbandoned, takeForDelivery), records the try,
     * writes it `queued` and dies before the publish. The sweep finds it.
     */
    #[Test]
    public function a_send_takeover_whose_publish_was_lost_is_found_by_the_sweep(): void
    {
        $row = $this->stored('sending', 'smtp', self::LONG_AGO);
        self::assertTrue($this->repository->claimAbandoned($row, new \DateTimeImmutable('-900 seconds')));
        self::assertTrue($this->repository->takeForDelivery($row));
        MailTakeover::record($row, new MailAttemptRepository());
        $this->repository->save(($this->repository->findById($row->getId()) ?? self::fail('gone'))->with(['status' => 'queued']));
        $this->orm->getAdapter()->execute(
            'UPDATE mail_messages SET updated_at = :u WHERE id = :id',
            ['u' => self::LONG_AGO, 'id' => Uuid7::toBytes($row->getId())],
        );
        $cutoff = new \DateTimeImmutable('-15 minutes');

        self::assertSame(1, (new MailAttemptRepository())->countByMessageId($row->getId()), 'the dead try is on record');
        self::assertContains($row->getId(), array_map(static fn (MailMessage $m): string => $m->getId(), $this->repository->lostHandoffs($cutoff, 500)));
        self::assertTrue($this->repository->claimLostHandoff($row, $cutoff));
    }

    /** created_at and updated_at are UTC: a zone mistake would move the boundary by hours. By id, so other rows cannot matter. */
    #[Test]
    public function the_boundary_is_utc(): void
    {
        $utc = new \DateTimeZone('UTC');
        $older = $this->stored('queued', 'smtp', (new \DateTimeImmutable('-16 minutes', $utc))->format('Y-m-d H:i:s'));
        $newer = $this->stored('queued', 'smtp', (new \DateTimeImmutable('-14 minutes', $utc))->format('Y-m-d H:i:s'));
        $cutoff = new \DateTimeImmutable('-15 minutes', new \DateTimeZone('America/New_York'));

        self::assertFalse($this->repository->claimLostHandoff($newer, $cutoff));
        self::assertTrue($this->repository->claimLostHandoff($older, $cutoff));
    }

    #[Test]
    public function a_cutoff_in_the_future_is_refused_rather_than_letting_two_callers_take_one_mail(): void
    {
        $lost = $this->stored('queued', 'smtp', self::LONG_AGO);

        try {
            $this->repository->claimLostHandoff($lost, new \DateTimeImmutable('+1 day'));
            self::fail('a future cutoff must be refused');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('claimLostHandoff() takes a cutoff in the past.', $e->getMessage());
        }
        self::assertTrue($this->repository->claimLostHandoff($lost, new \DateTimeImmutable('-15 minutes')), 'the refused call took nothing');
    }

    /**
     * tk-mail-lost-handoff-no-recovery: nothing called the two methods above.
     * mail:work's sweep does, and a second worker sweeping right after the
     * first publishes nothing: the claim touched the row.
     */
    #[Test]
    public function the_worker_publishes_a_lost_mail_once_however_many_workers_sweep(): void
    {
        $lost = $this->stored('queued', 'smtp', self::LONG_AGO);
        $pending = $this->stored('pending', 'smtp', '1970-01-03 00:00:00');
        $crashed = $this->stored('sending', 'smtp', '1970-01-04 00:00:00');
        $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1);
        $this->stored('queued', 'null', self::LONG_AGO);
        $this->stored('queued', 'smtp', null);
        $this->stored('sending', 'smtp', null);

        $queue = new class implements QueueTransportInterface {
            /** @var list<array{string, mixed}> queue and decoded message */
            public array $published = [];

            public function publish(string $queueName, string $payload): void
            {
                $this->published[] = [$queueName, json_decode($payload, true)];
            }

            public function consume(string $queueName, callable $callback): void
            {
            }
        };
        $eventsTransport = getenv('EVENTS_TRANSPORT');
        $handoffMinutes = getenv('MAIL_LOST_HANDOFF_MINUTES');
        $registry = [];
        foreach ((new \ReflectionClass(QueueTransportRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $registry[$property->getName()] = $property->getValue();
        }
        QueueTransportRegistry::register('mail-lost-handoff-test', new class($queue) implements QueueTransportFactoryInterface {
            public function __construct(private readonly QueueTransportInterface $queue)
            {
            }

            public function create(): QueueTransportInterface
            {
                return $this->queue;
            }
        });
        putenv('EVENTS_TRANSPORT=mail-lost-handoff-test');
        putenv('MAIL_LOST_HANDOFF_MINUTES');
        try {
            $this->worker()->processPayload('{"type":"other"}');
            $this->worker()->processPayload('{"type":"other"}');
        } finally {
            putenv($eventsTransport === false ? 'EVENTS_TRANSPORT' : 'EVENTS_TRANSPORT=' . $eventsTransport);
            putenv($handoffMinutes === false ? 'MAIL_LOST_HANDOFF_MINUTES' : 'MAIL_LOST_HANDOFF_MINUTES=' . $handoffMinutes);
            foreach ($registry as $name => $value) {
                (new \ReflectionProperty(QueueTransportRegistry::class, $name))->setValue(null, $value);
            }
        }

        self::assertSame(
            [['mail-handoff', $lost->getId(), 0, true], ['mail-handoff', $pending->getId(), 0, true]],
            array_map(static fn (array $p): array => [$p[0], $p[1]['messageId'] ?? null, $p[1]['attempts'] ?? null, $p[1]['recoveryOnly'] ?? null], $queue->published),
            // verify:accept-test-change idea-mail-lost-handoff-list-skips-sending: a `sending` row a dead worker left is the takeover's (abandonedSending), not this list's
            'each lost mail once; not the attempted, the null-driver, the recent one, or a `sending` one, which the takeover finds',
        );
        self::assertSame('queued', $this->repository->findById($lost->getId())?->getStatus());
        self::assertSame('pending', $this->repository->findById($pending->getId())?->getStatus());
        self::assertSame('sending', $this->repository->findById($crashed->getId())?->getStatus(), 'left to the takeover');
        self::assertSame([$crashed->getId()], $this->ours($this->repository->abandonedSending(new \DateTimeImmutable('-900 seconds'), 500)), 'which lists it, and not the freshly taken one');
    }

    /**
     * semitexa-mail#29, thread 4686451205: the worker's recovery copy read the
     * row and then claimed it with the ordinary claim, which takes a `failed`
     * row. The recovery claim is one write that takes only an untried mail.
     */
    #[Test]
    public function the_recovery_claim_takes_an_untried_mail_once_and_never_one_that_ended_after_it_was_read(): void
    {
        $queued = $this->stored('queued', 'smtp', self::LONG_AGO);
        $pending = $this->stored('pending', 'smtp', self::LONG_AGO);
        $failedMeanwhile = $this->stored('queued', 'smtp', self::LONG_AGO);
        $deferredMeanwhile = $this->stored('queued', 'smtp', self::LONG_AGO);
        $attempted = $this->stored('queued', 'smtp', self::LONG_AGO, attempts: 1);
        // Read as `queued` above; its first message's worker ended it since.
        foreach ([[$failedMeanwhile, 'failed'], [$deferredMeanwhile, 'deferred']] as [$row, $status]) {
            $this->orm->getAdapter()->execute('UPDATE mail_messages SET status = :s WHERE id = :id', ['s' => $status, 'id' => Uuid7::toBytes($row->getId())]);
        }

        $window = new \DateTimeImmutable('-900 seconds');
        self::assertTrue($this->repository->claimRecoveryForSending($queued, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($queued, $window), 'a second caller finds it taken: `sending`, and fresh');
        self::assertTrue($this->repository->claimRecoveryForSending($pending, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($failedMeanwhile, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($deferredMeanwhile, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($attempted, $window), 'tried once already: a resend or a retry owns it');

        $after = array_map(
            fn (MailMessage $m): ?string => $this->repository->findById($m->getId())?->getStatus(),
            [$queued, $pending, $failedMeanwhile, $deferredMeanwhile, $attempted],
        );
        self::assertSame(['sending', 'sending', 'failed', 'deferred', 'queued'], $after);
        $claimed = $this->repository->findById($queued->getId());
        self::assertEqualsWithDelta(time(), $claimed?->getLastAttemptAt()?->getTimestamp(), 5, 'as the sending claim marks it');
        self::assertEqualsWithDelta(time(), $claimed?->getUpdatedAt()?->getTimestamp(), 5);
        self::assertNull($this->repository->findById($failedMeanwhile->getId())?->getLastAttemptAt(), 'a refused claim writes nothing');
    }

    /**
     * semitexa-mail#29, thread 4686451216: when the publish was lost the
     * recovery copy is the only message, and the worker that took it can die
     * holding the row `sending`. One write takes such a row once it is older
     * than the takeover window, and never a fresh one: a live worker's.
     */
    #[Test]
    public function the_recovery_claim_takes_over_an_untried_sending_row_only_once_its_worker_is_presumed_dead(): void
    {
        $utc = new \DateTimeZone('UTC');
        $abandoned = $this->stored('sending', 'smtp', (new \DateTimeImmutable('-901 seconds', $utc))->format('Y-m-d H:i:s'));
        $fresh = $this->stored('sending', 'smtp', (new \DateTimeImmutable('-890 seconds', $utc))->format('Y-m-d H:i:s'));
        $attempted = $this->stored('sending', 'smtp', self::LONG_AGO, attempts: 1);
        $window = new \DateTimeImmutable('-900 seconds', new \DateTimeZone('America/New_York'));

        self::assertTrue($this->repository->claimRecoveryForSending($abandoned, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($abandoned, $window), 'claimed now: fresh for the second caller');
        self::assertFalse($this->repository->claimRecoveryForSending($fresh, $window));
        self::assertFalse($this->repository->claimRecoveryForSending($attempted, $window), 'tried: the ordinary takeover owns it');

        $claimed = $this->repository->findById($abandoned->getId());
        self::assertSame('sending', $claimed?->getStatus());
        self::assertEqualsWithDelta(time(), $claimed?->getUpdatedAt()?->getTimestamp(), 5);
        self::assertEqualsWithDelta(time(), $claimed?->getLastAttemptAt()?->getTimestamp(), 5);
        self::assertEqualsWithDelta(time() - 890, $this->repository->findById($fresh->getId())?->getUpdatedAt()?->getTimestamp(), 5, 'a refused claim writes nothing');
    }

    /**
     * And the sweep finds it: with no message left on the queue, nothing else
     * would. Listed once past the takeover window, whatever shorter window the
     * sweep asks for, and put back to `queued` by the claim so the message
     * published next finds a mail waiting.
     */
    #[Test]
    public function an_untried_sending_row_is_lost_once_its_worker_is_presumed_dead_and_the_claim_requeues_it(): void
    {
        $utc = new \DateTimeZone('UTC');
        $abandoned = $this->stored('sending', 'smtp', (new \DateTimeImmutable('-901 seconds', $utc))->format('Y-m-d H:i:s'));
        $fresh = $this->stored('sending', 'smtp', (new \DateTimeImmutable('-890 seconds', $utc))->format('Y-m-d H:i:s'));
        $attempted = $this->stored('sending', 'smtp', self::LONG_AGO, attempts: 1);
        $sink = $this->stored('sending', 'null', self::LONG_AGO);
        // The positive control: a `queued` row past the window is what this list does hold.
        $queued = $this->stored('queued', 'smtp', self::LONG_AGO);
        // A sweep with a 5-minute window: a `sending` row still waits out the takeover window.
        $cutoff = new \DateTimeImmutable('-5 minutes');

        // verify:accept-test-change idea-mail-lost-handoff-list-skips-sending: the takeover lists a dead worker's `sending` row; this list holds none
        $taken = $this->ours($this->repository->abandonedSending(new \DateTimeImmutable('-900 seconds'), 500));
        sort($taken);
        $expected = [$abandoned->getId(), $attempted->getId(), $sink->getId()];
        sort($expected);
        self::assertSame($expected, $taken, 'every `sending` row past the window, the fresh one not');
        self::assertSame([$queued->getId()], $this->ours($this->repository->lostHandoffs($cutoff, 500)), 'the takeover finds the `sending` rows, so this list holds the queued one only');
        self::assertFalse($this->repository->claimLostHandoff($fresh, $cutoff));
        self::assertFalse($this->repository->claimLostHandoff($attempted, $cutoff));
        self::assertFalse($this->repository->claimLostHandoff($sink, $cutoff));
        self::assertTrue($this->repository->claimLostHandoff($abandoned, $cutoff));
        self::assertFalse($this->repository->claimLostHandoff($abandoned, $cutoff), 'a second sweep finds it taken');

        self::assertSame(
            ['queued', 'sending', 'sending', 'sending'],
            array_map(fn (MailMessage $m): ?string => $this->repository->findById($m->getId())?->getStatus(), [$abandoned, $fresh, $attempted, $sink]),
        );
        self::assertSame([$queued->getId()], $this->ours($this->repository->lostHandoffs($cutoff, 500)), 'the requeued row is left for a window');
        self::assertTrue($this->repository->claimRecoveryForSending($abandoned, new \DateTimeImmutable('-900 seconds')), 'the copy published next takes it');
    }

    /** A worker whose sweep sees only this test's rows: the shared database's other lost mails are not touched. */
    private function worker(): MailWorker
    {
        // verify:accept-test-change revert of mail#33 for a redesign (two-round rule); the change and its tests are on wip/mail-redelivery-no-double-send
        $ours = new class($this->repository, fn (array $messages): array => array_values(array_filter(
            $messages,
            fn (MailMessage $m): bool => in_array($m->getId(), $this->ids, true),
        ))) implements MailHandoffRecoveryInterface {
            public function __construct(private readonly MailMessageRepository $repository, private readonly \Closure $ours)
            {
            }

            public function lostHandoffs(\DateTimeImmutable $untouchedSince, int $limit): array
            {
                return ($this->ours)($this->repository->lostHandoffs($untouchedSince, $limit));
            }

            public function claimLostHandoff(MailMessage $message, \DateTimeImmutable $untouchedSince): bool
            {
                return $this->repository->claimLostHandoff($message, $untouchedSince);
            }
        };
        $config = new class implements MailerConfigResolverInterface {
            public function resolve(?string $tenantId = null, ?string $mailerKey = null): MailerConfig
            {
                return new MailerConfig(queue: 'mail-handoff');
            }
        };
        $worker = new MailWorker(
            $this->repository,
            self::createStub(MailAttemptRepositoryInterface::class),
            $config,
            (new \ReflectionClass(AttachmentResolver::class))->newInstanceWithoutConstructor(),
            null,
            $ours,
        );
        $worker->setOutput(new NullOutput());

        return $worker;
    }

    /**
     * The shared test database may hold other rows: keep this test's, in the order given.
     *
     * @param list<MailMessage> $messages
     * @return list<string>
     */
    private function ours(array $messages): array
    {
        return array_values(array_filter(
            array_map(static fn (MailMessage $m): string => $m->getId(), $messages),
            fn (string $id): bool => in_array($id, $this->ids, true),
        ));
    }

    private function stored(string $status, string $driver, ?string $untouchedSince, int $attempts = 0, ?string $touched = null, ?string $providerStatus = null): MailMessage
    {
        $row = $this->repository->save(new MailMessage(
            id: '', tenantId: null, status: $status, driver: $driver, fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello',
        ));
        $this->ids[] = $row->getId();
        if ($untouchedSince !== null) {
            $this->orm->getAdapter()->execute(
                'UPDATE mail_messages SET created_at = :c, updated_at = :u WHERE id = :id',
                ['c' => $untouchedSince, 'u' => $touched ?? $untouchedSince, 'id' => Uuid7::toBytes($row->getId())],
            );
        }
        for ($n = 1; $n <= $attempts; $n++) {
            $this->orm->getAdapter()->execute(
                "INSERT INTO mail_attempts (id, mail_message_id, attempt_no, driver, status, provider_status) VALUES (:id, :m, :n, :d, 'failed', :p)",
                ['id' => Uuid7::toBytes(Uuid7::generate()), 'm' => Uuid7::toBytes($row->getId()), 'n' => $n, 'd' => $driver, 'p' => $providerStatus],
            );
        }

        return $row;
    }
}
