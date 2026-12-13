<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailMessageRepository;
use Semitexa\Mail\Application\Service\MailClaim;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;

/**
 * idea-mail-claim-heartbeat-and-ownership, against the MySQL test database:
 * the holder of a `sending` mail keeps its hold by marking the row changed,
 * and a holder whose mail was taken over can neither renew nor write.
 */
final class MailClaimOwnershipTest extends TestCase
{
    private OrmManager $orm;

    /** @var list<string> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
    }

    protected function tearDown(): void
    {
        foreach ($this->ids as $id) {
            $this->orm->getAdapter()->execute('DELETE FROM mail_messages WHERE id = :id', ['id' => Uuid7::toBytes($id)]);
        }
        $this->orm->shutdown();
    }

    /** A holder still working past the window was taken over: its renewal keeps the row out of every takeover. */
    #[Test]
    public function a_renewal_marks_the_row_changed_so_no_takeover_takes_it(): void
    {
        $repository = new MailMessageRepository();
        $held = $this->claimed($repository, new \DateTimeImmutable('-20 minutes'));
        $window = new \DateTimeImmutable('-15 minutes');
        self::assertContains($held->getId(), $this->abandoned($repository, $window), 'untouched for twenty minutes: listed for a takeover');

        self::assertTrue($repository->renewClaim($held));

        self::assertNotContains($held->getId(), $this->abandoned($repository, $window));
        self::assertFalse($repository->claimAbandonedSending($held, $window), 'its worker is on it');
        self::assertFalse($repository->claimForSending($held, $window));
        self::assertTrue($repository->renewClaim($held), 'a second renewal in the same second changes nothing, and is still a hold');
        self::assertEqualsWithDelta(time() - 1200, $repository->findById($held->getId())?->getLastAttemptAt()?->getTimestamp(), 5, 'the claim\'s own time is left as it was');
    }

    /**
     * The original bug's second half: the first holder, alive after all,
     * wrote `deferred` over the row of the worker that had taken the mail
     * over, and its retry sent the mail again.
     */
    #[Test]
    public function a_holder_whose_mail_was_taken_over_can_neither_renew_nor_write_its_outcome(): void
    {
        $repository = new MailMessageRepository();
        $first = $this->claimed($repository, new \DateTimeImmutable('-20 minutes'));

        // Another worker's takeover, as MailWorker makes it: the claim, then its own `sending` row.
        self::assertTrue($repository->claimAbandonedSending($first, new \DateTimeImmutable('-15 minutes')));
        $second = $first->with(['lastAttemptAt' => new \DateTimeImmutable()]);
        self::assertNotNull(MailClaim::take($repository, $second));

        self::assertFalse($repository->renewClaim($first));
        self::assertFalse($repository->saveOutcomeWhileHeld($first->with(['status' => 'deferred', 'errorMessage' => '451 later'])));
        self::assertFalse($repository->saveOutcomeWhileHeld($first->with(['status' => 'failed', 'errorMessage' => 'no'])));
        $row = $repository->findById($first->getId());
        self::assertSame(['sending', null], [$row?->getStatus(), $row?->getErrorMessage()], 'the row is as its new holder left it');

        self::assertTrue($repository->renewClaim($second));
        self::assertTrue($repository->saveOutcomeWhileHeld($second->with(['status' => 'deferred', 'errorCode' => 'provider_4xx', 'errorMessage' => '451 later'])));
        $row = $repository->findById($first->getId());
        self::assertSame(['deferred', 'provider_4xx', '451 later'], [$row?->getStatus(), $row?->getErrorCode(), $row?->getErrorMessage()]);
        self::assertFalse($repository->renewClaim($second), 'ended: nothing is held any more');
    }

    /** "The retry could not be queued" goes over this worker's own `deferred` only: by then the retry may be another worker's `sending`. */
    #[Test]
    public function a_correction_is_written_only_over_the_status_this_worker_left(): void
    {
        $repository = new MailMessageRepository();
        $mine = $this->claimed($repository, new \DateTimeImmutable());
        $deferred = $mine->with(['status' => 'deferred', 'errorMessage' => '451 later']);
        self::assertTrue($repository->saveOutcomeWhileHeld($deferred));

        self::assertFalse($repository->saveOutcomeWhileHeld($deferred->with(['status' => 'enqueue_failed'])), 'not as `sending`: the row is `deferred` now');
        self::assertTrue($repository->saveOutcomeWhileHeld($deferred->with(['status' => 'enqueue_failed']), 'deferred'));
        self::assertSame('enqueue_failed', $repository->findById($mine->getId())?->getStatus());

        $sent = $this->claimed($repository, new \DateTimeImmutable());
        $repository->save($sent->with(['status' => 'sent']));
        self::assertFalse($repository->saveOutcomeWhileHeld($sent->with(['status' => 'failed'])), 'a sent row is nobody\'s to fail');
        self::assertSame('sent', $repository->findById($sent->getId())?->getStatus());
    }

    /** A `sending` row as its worker has it: claimed at $claimedAt, and not changed since. */
    private function claimed(MailMessageRepository $repository, \DateTimeImmutable $claimedAt): MailMessage
    {
        $row = $repository->save(new MailMessage(
            id: '', tenantId: null, status: 'queued', driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Receipt',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Paid',
        ));
        $this->ids[] = $row->getId();
        $held = $row->with(['status' => 'sending', 'lastAttemptAt' => $claimedAt]);
        self::assertTrue($repository->claimForSending($held, new \DateTimeImmutable('-15 minutes')));
        self::assertNotNull(MailClaim::take($repository, $held));
        $this->orm->getAdapter()->execute('UPDATE mail_messages SET updated_at = :u WHERE id = :id', [
            'u' => $claimedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'id' => Uuid7::toBytes($row->getId()),
        ]);

        return $held;
    }

    /** @return list<string> the ids listed for a takeover */
    private function abandoned(MailMessageRepository $repository, \DateTimeImmutable $before): array
    {
        return array_map(static fn (MailMessage $m): string => $m->getId(), $repository->abandonedSending($before, 500));
    }
}
