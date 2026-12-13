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
    /** A worker that could not confirm its hold leaves the row `sending`: a repository that can lose a hold must also have the sweep's takeover (review, mail#36). */
    #[Test]
    public function a_repository_that_can_lose_a_hold_also_lists_abandoned_mail(): void
    {
        self::assertContains(\Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface::class, (new \ReflectionClass(\Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface::class))->getInterfaceNames());
    }

    #[Test]
    public function the_row_is_written_at_most_every_few_seconds_and_at_once_when_asked_now(): void
    {
        $rows = new MailClaimRows();
        $claim = MailClaim::take($rows, self::mail(), 'mine');
        self::assertNotNull($claim);

        // verify:accept-test-change review on mail#36: take() looks for the claim's token (one renewal) in place of writing the row
        self::assertSame([1, ['mine']], [$rows->renewals, $rows->tokens], 'the claim\'s token was looked for');
        self::assertTrue($claim->renew());
        self::assertTrue($claim->renew());
        self::assertSame(1, $rows->renewals, 'the hold was taken a moment ago');
        self::assertTrue($claim->renew(true));
        self::assertSame(2, $rows->renewals, 'asked at the row');

        $due = MailClaim::take($rows, self::mail(), 'mine', renewEvery: 0);
        self::assertTrue($due?->renew());
        self::assertSame(4, $rows->renewals, 'and when a renewal is due');
    }

    #[Test]
    public function a_hold_once_lost_stays_lost_and_one_that_cannot_be_confirmed_is_not_kept(): void
    {
        $rows = new MailClaimRows();
        $claim = MailClaim::take($rows, self::mail(), 'mine');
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

    /**
     * take() wrote the row `sending` whatever it held: a worker that had
     * stalled since its claim took the mail back from the worker that had
     * taken it over (review, mail#36). It writes nothing now.
     */
    #[Test]
    public function taking_a_mail_whose_claim_is_gone_writes_nothing_and_gives_no_hold(): void
    {
        $rows = new MailClaimRows();
        $rows->answer = false;

        self::assertNull(MailClaim::take($rows, self::mail(), 'mine'));
        self::assertSame([], $rows->saved);

        // No claim was made (a delivery beside a holder that cannot be waited for): written as before, and nothing to lose.
        $beside = MailClaim::take($rows, self::mail());
        self::assertSame(['sending'], $rows->saved);
        self::assertTrue($beside?->renew(true));
        self::assertSame(1, $rows->renewals, 'only the first take asked the row');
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
    public function lostHandoffs(\DateTimeImmutable $untouchedSince, int $limit): array
    {
        return [];
    }

    public function claimLostHandoff(MailMessage $message, \DateTimeImmutable $untouchedSince): bool
    {
        return false;
    }

    public function abandonedSending(\DateTimeImmutable $abandonedBefore, int $limit): array
    {
        return [];
    }

    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        return false;
    }

    public int $renewals = 0;

    public bool|\Throwable $answer = true;

    /** @var list<string> the status of every row written */
    public array $saved = [];

    /** @var list<string> the token of every renewal */
    public array $tokens = [];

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

    public function claimHeld(MailMessage $message, \DateTimeImmutable $abandonedBefore, string $token, string $as = self::AS_SENDING): bool
    {
        return true;
    }

    public function renewClaim(MailMessage $message, string $token): bool
    {
        $this->renewals++;
        $this->tokens[] = $token;

        return $this->answer instanceof \Throwable ? throw $this->answer : $this->answer;
    }

    public function saveOutcomeWhileHeld(MailMessage $entity, string $token, string $heldAs = 'sending'): bool
    {
        return true;
    }
}
