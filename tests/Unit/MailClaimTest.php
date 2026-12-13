<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Application\Service\MailClaim;
use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Model\MailMessage;

/** idea-mail-claim-heartbeat-and-ownership: the hold a worker keeps on the mail it is sending. */
final class MailClaimTest extends TestCase
{
    #[Test]
    public function the_row_is_written_at_most_every_few_seconds_and_at_once_when_asked_now(): void
    {
        $rows = new MailClaimRows();
        $claim = MailClaim::take($rows, self::mail());
        self::assertNotNull($claim);

        self::assertTrue($claim->renew());
        self::assertTrue($claim->renew());
        self::assertSame(0, $rows->renewals, 'the hold was taken a moment ago');
        self::assertTrue($claim->renew(true));
        self::assertSame(1, $rows->renewals, 'asked at the row');

        $due = MailClaim::take($rows, self::mail(), renewEvery: 0);
        self::assertTrue($due?->renew());
        self::assertSame(2, $rows->renewals, 'and when a renewal is due');
    }

    #[Test]
    public function a_hold_once_lost_stays_lost_and_one_that_cannot_be_confirmed_is_not_kept(): void
    {
        $rows = new MailClaimRows();
        $claim = MailClaim::take($rows, self::mail());
        self::assertNotNull($claim);

        $rows->answer = new \RuntimeException('MySQL server has gone away');
        self::assertFalse($claim->renew(true), 'not confirmed: nothing more is sent');
        $rows->answer = true;
        self::assertTrue($claim->renew(true), 'the database is back, and the row still this worker\'s');

        $rows->answer = false;
        self::assertFalse($claim->renew(true));
        $rows->answer = true;
        self::assertFalse($claim->renew(true), 'taken over: it does not come back');
        self::assertFalse($claim->renew());
    }

    /** A project's own repository has no such writes: nothing is renewed, and the worker goes on as it did. */
    #[Test]
    public function without_the_ownership_writes_the_hold_reads_as_kept_and_the_outcome_is_saved_as_it_is(): void
    {
        $rows = new class implements MailRepositoryInterface {
            /** @var list<string> */
            public array $saved = [];

            public function findById(int|string $id): ?MailMessage
            {
                return null;
            }

            public function findByIdempotencyKey(?string $tenantId, string $idempotencyKey): ?MailMessage
            {
                return null;
            }

            public function save(MailMessage $entity): MailMessage
            {
                $this->saved[] = $entity->getStatus();

                return $entity;
            }
        };
        $claim = MailClaim::take($rows, self::mail(), renewEvery: 0);

        self::assertTrue($claim?->renew(true));
        self::assertTrue($claim->saveOutcome(self::mail()->with(['status' => 'deferred'])));
        self::assertSame(['sending', 'deferred'], $rows->saved);
    }

    private static function mail(): MailMessage
    {
        return new MailMessage(
            id: 'm-1', tenantId: null, status: 'sending', driver: 'fake', fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello', lastAttemptAt: new \DateTimeImmutable(),
        );
    }
}

/** A repository whose renewal answers as the test says. */
final class MailClaimRows implements MailRepositoryInterface, MailClaimOwnershipInterface
{
    public int $renewals = 0;

    public bool|\Throwable $answer = true;

    public function findById(int|string $id): ?MailMessage
    {
        return null;
    }

    public function findByIdempotencyKey(?string $tenantId, string $idempotencyKey): ?MailMessage
    {
        return null;
    }

    public function save(MailMessage $entity): MailMessage
    {
        return $entity;
    }

    public function renewClaim(MailMessage $message): bool
    {
        $this->renewals++;

        return $this->answer instanceof \Throwable ? throw $this->answer : $this->answer;
    }

    public function saveOutcomeWhileHeld(MailMessage $entity, string $heldAs = 'sending'): bool
    {
        return true;
    }
}
