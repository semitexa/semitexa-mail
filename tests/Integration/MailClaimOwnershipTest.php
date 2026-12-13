<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailMessageRepository;
use Semitexa\Mail\Application\Service\MailClaim;
use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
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
        // verify:accept-test-change review on mail#36: a second stale row stays listed, so an empty list cannot pass; and the holder is named by its token, an argument of every write
        $repository = new MailMessageRepository();
        $held = $this->claimed($repository, 'the-holder', untouchedSince: '-20 minutes');
        $left = $this->claimed($repository, 'a-worker-that-died', untouchedSince: '-20 minutes');
        $window = new \DateTimeImmutable('-15 minutes');
        self::assertSame([$held->getId(), $left->getId()], $this->abandoned($repository, $window), 'both untouched for twenty minutes: listed for a takeover');

        self::assertTrue($repository->renewClaim($held, 'the-holder'));

        self::assertSame([$left->getId()], $this->abandoned($repository, $window), 'only the one nobody renewed');
        self::assertFalse($repository->claimAbandonedSending($held, $window), 'its worker is on it');
        self::assertFalse($repository->claimForSending($held, $window));
        self::assertTrue($repository->renewClaim($held, 'the-holder'), 'a second renewal in the same second changes nothing, and is still a hold');
        self::assertFalse($repository->renewClaim($held, 'somebody-else'), 'another token, no hold');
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
        $first = $this->claimed($repository, 'first', untouchedSince: '-20 minutes');

        // Another worker's takeover, as MailWorker makes it: its own token, written by the claim.
        self::assertTrue($repository->claimHeld($first, new \DateTimeImmutable('-15 minutes'), 'second', MailClaimOwnershipInterface::AS_TAKEOVER));
        self::assertNotNull(MailClaim::take($repository, $first, 'second'));

        self::assertFalse($repository->renewClaim($first, 'first'));
        self::assertFalse($repository->saveOutcomeWhileHeld($first->with(['status' => 'deferred', 'errorMessage' => '451 later']), 'first'));
        self::assertFalse($repository->saveOutcomeWhileHeld($first->with(['status' => 'failed', 'errorMessage' => 'no']), 'first'));
        $row = $repository->findById($first->getId());
        self::assertSame(['sending', null], [$row?->getStatus(), $row?->getErrorMessage()], 'the row is as its new holder left it');

        self::assertTrue($repository->renewClaim($first, 'second'));
        self::assertTrue($repository->saveOutcomeWhileHeld($first->with(['status' => 'deferred', 'errorCode' => 'provider_4xx', 'errorMessage' => '451 later']), 'second'));
        $row = $repository->findById($first->getId());
        self::assertSame(['deferred', 'provider_4xx', '451 later'], [$row?->getStatus(), $row?->getErrorCode(), $row?->getErrorMessage()]);
        self::assertFalse($repository->renewClaim($first, 'second'), 'ended: nothing is held any more');
    }

    /**
     * The first worker stalled between its claim and its first write, past
     * the window. That write, refused only by a `sent` row, put the first
     * worker's mark back: the second lost a mail it had rightly taken, and
     * the first sent it (review, mail#36).
     */
    #[Test]
    public function a_worker_that_stalled_after_its_claim_cannot_take_the_mail_back(): void
    {
        $repository = new MailMessageRepository();
        $first = $this->claimed($repository, 'first', untouchedSince: '-20 minutes', taken: false);
        self::assertTrue($repository->claimHeld($first, new \DateTimeImmutable('-15 minutes'), 'second', MailClaimOwnershipInterface::AS_TAKEOVER));

        self::assertNull(MailClaim::take($repository, $first, 'first'), 'the first worker goes on, and finds the mail is not its own');

        self::assertTrue($repository->renewClaim($first, 'second'), 'the second still holds it');
        self::assertNotNull(MailClaim::take($repository, $first, 'second'));
    }

    /**
     * Two claims of one mail within a second: the first worker deferred it,
     * the second took the retry and deferred it too. Told apart by a time in
     * whole seconds, the first worker's "the retry could not be queued" went
     * over the second's `deferred` (review, mail#36).
     */
    #[Test]
    public function two_claims_in_the_same_second_are_two_holders(): void
    {
        $repository = new MailMessageRepository();
        $first = $this->claimed($repository, 'first');
        $deferred = ['status' => 'deferred', 'errorMessage' => '451 later'];
        self::assertTrue($repository->saveOutcomeWhileHeld($first->with($deferred), 'first'));
        self::assertTrue($repository->claimHeld($first, new \DateTimeImmutable('-15 minutes'), 'second'), 'the retry, at once');
        self::assertTrue($repository->saveOutcomeWhileHeld($first->with($deferred), 'second'));

        self::assertFalse($repository->saveOutcomeWhileHeld($first->with(['status' => 'enqueue_failed']), 'first', 'deferred'), 'this `deferred` is the second worker\'s');
        self::assertSame('deferred', $repository->findById($first->getId())?->getStatus());
        self::assertTrue($repository->saveOutcomeWhileHeld($first->with(['status' => 'enqueue_failed']), 'second', 'deferred'));
    }

    /** Whatever gives the row to somebody else, or to nobody, ends the hold: no token outlives its claim. */
    #[Test]
    public function every_other_claim_of_the_row_ends_the_hold(): void
    {
        $repository = new MailMessageRepository();
        $window = new \DateTimeImmutable('-15 minutes');

        $resent = $this->claimed($repository, 'holder', untouchedSince: '-20 minutes');
        self::assertTrue($repository->claimAbandoned($resent, $window), 'a resend takes the stale row back to `pending`');
        self::assertTrue($repository->takeForDelivery($resent), 'and a send delivers it in its own process');
        self::assertFalse($repository->renewClaim($resent, 'holder'), 'the row is `sending` again, and not the old holder\'s');
        self::assertFalse($repository->saveOutcomeWhileHeld($resent->with(['status' => 'failed']), 'holder'));

        $retaken = $this->claimed($repository, 'holder', untouchedSince: '-20 minutes');
        self::assertTrue($repository->claimForSending($retaken, $window), 'a claim that names no holder (a caller of the older contract)');
        self::assertFalse($repository->renewClaim($retaken, 'holder'), 'still ends the hold of the one it took the row from');

        $saved = $this->claimed($repository, 'holder');
        $repository->save($saved->with(['status' => 'sending']));
        self::assertFalse($repository->renewClaim($saved, 'holder'), 'a whole-row save is not a claim: it leaves the row nobody\'s');
    }

    /** "The retry could not be queued" goes over this worker's own `deferred` only: by then the retry may be another worker's `sending`. */
    #[Test]
    public function a_correction_is_written_only_over_the_status_this_worker_left(): void
    {
        $repository = new MailMessageRepository();
        $mine = $this->claimed($repository, 'mine');
        $deferred = $mine->with(['status' => 'deferred', 'errorMessage' => '451 later']);
        // verify:accept-test-change review on mail#36: the holder is named by its token, an argument of every write
        self::assertTrue($repository->saveOutcomeWhileHeld($deferred, 'mine'));

        self::assertFalse($repository->saveOutcomeWhileHeld($deferred->with(['status' => 'enqueue_failed']), 'mine'), 'not as `sending`: the row is `deferred` now');
        self::assertTrue($repository->saveOutcomeWhileHeld($deferred->with(['status' => 'enqueue_failed']), 'mine', 'deferred'));
        self::assertSame('enqueue_failed', $repository->findById($mine->getId())?->getStatus());

        $sent = $this->claimed($repository, 'mine');
        $repository->save($sent->with(['status' => 'sent']));
        self::assertFalse($repository->saveOutcomeWhileHeld($sent->with(['status' => 'failed']), 'mine'), 'a sent row is nobody\'s to fail');
        self::assertSame('sent', $repository->findById($sent->getId())?->getStatus());
    }

    /**
     * A `sending` row as the worker with $token has it after its claim, and
     * with $untouchedSince not changed since then. $taken false: the worker
     * has not gone past the claim yet.
     */
    private function claimed(MailMessageRepository $repository, string $token, ?string $untouchedSince = null, bool $taken = true): MailMessage
    {
        $row = $repository->save(new MailMessage(
            id: '', tenantId: null, status: 'queued', driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Receipt',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Paid',
        ));
        $this->ids[] = $row->getId();
        $held = $row->with(['status' => 'sending', 'lastAttemptAt' => new \DateTimeImmutable()]);
        self::assertTrue($repository->claimHeld($held, new \DateTimeImmutable('-15 minutes'), $token));
        if ($taken) {
            self::assertNotNull(MailClaim::take($repository, $held, $token));
        }
        if ($untouchedSince !== null) {
            $this->orm->getAdapter()->execute('UPDATE mail_messages SET updated_at = :u WHERE id = :id', [
                'u' => (new \DateTimeImmutable($untouchedSince, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($row->getId()),
            ]);
        }

        return $held;
    }

    /** @return list<string> this test's ids listed for a takeover, in the order stored (the shared test database may hold other rows) */
    private function abandoned(MailMessageRepository $repository, \DateTimeImmutable $before): array
    {
        $listed = array_map(static fn (MailMessage $m): string => $m->getId(), $repository->abandonedSending($before, 500));

        return array_values(array_intersect($this->ids, $listed));
    }
}
