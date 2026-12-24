<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Db\MySQL\Repository;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesRepositoryContract;
use Semitexa\Mail\Application\Db\MySQL\Model\MailMessageResource;
use Semitexa\Mail\Application\Service\MailService;
use Semitexa\Mail\Application\Service\MailTakeover;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Contract\MailRepositoryInterface;
use Semitexa\Mail\Domain\Contract\MailAbandonedSendingInterface;
use Semitexa\Mail\Domain\Contract\MailClaimOwnershipInterface;
use Semitexa\Mail\Domain\Contract\MailHandoffRecoveryInterface;
use Semitexa\Mail\Domain\Contract\MailRecoveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailRecoveryInterface;
use Semitexa\Mail\Domain\Contract\MailSendingClaimInterface;
use Semitexa\Mail\Domain\Contract\MailOutcomeGuardInterface;
use Semitexa\Mail\Domain\Contract\MailResendClaimInterface;
use Semitexa\Mail\Domain\Enum\MailMessageStatus;
use Semitexa\Mail\Domain\Contract\MailRetentionInterface;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Semitexa\Orm\Query\Operator;
use Semitexa\Orm\Query\SystemScopeToken;
use Semitexa\Orm\Repository\DomainRepository;

#[SatisfiesRepositoryContract(of: MailRepositoryInterface::class)]
class MailMessageRepository implements MailRepositoryInterface, MailRetentionInterface, MailRecoveryInterface, MailSendingClaimInterface, MailOutcomeGuardInterface, MailResendClaimInterface, MailHandoffRecoveryInterface, MailRecoveryClaimInterface, MailAbandonedSendingInterface, MailClaimOwnershipInterface
{
    #[InjectAsReadonly]
    protected OrmManager $orm;

    private ?DomainRepository $repository = null;

    private ?DomainRepository $system = null;

    public function findById(int|string $id): ?MailMessage
    {
        if (!is_string($id)) {
            $id = (string) $id;
        }

        /** @var MailMessage|null */
        return $this->system()->findById($id);
    }

    public function findByIdempotencyKey(?string $tenantId, string $idempotencyKey): ?MailMessage
    {
        if ($tenantId !== null && $tenantId !== '') {
            /** @var MailMessage|null */
            return $this->repository()->forTenant($tenantId)->query()
                ->where(MailMessageResource::column('idempotency_key'), Operator::Equals, $idempotencyKey)
                ->fetchOneAs(MailMessage::class, $this->orm()->getMapperRegistry());
        }

        // System mail (no tenant) is stored with tenant '' (the mapper), which
        // the unique index holds to one row per key; a row from before that
        // has NULL, and is found too.
        /** @var MailMessage|null */
        return $this->system()->query()
            ->where(MailMessageResource::column('tenant_id'), Operator::Equals, '')
            ->where(MailMessageResource::column('idempotency_key'), Operator::Equals, $idempotencyKey)
            ->fetchOneAs(MailMessage::class, $this->orm()->getMapperRegistry())
            ?? $this->system()->query()
                ->whereNull(MailMessageResource::column('tenant_id'))
                ->where(MailMessageResource::column('idempotency_key'), Operator::Equals, $idempotencyKey)
                ->fetchOneAs(MailMessage::class, $this->orm()->getMapperRegistry());
    }

    public function save(MailMessage $entity): MailMessage
    {

        // First save stamps the creation time; every save refreshes the update.
        $now = new \DateTimeImmutable();
        $entity = $entity->with(['createdAt' => $entity->getCreatedAt() ?? $now, 'updatedAt' => $now]);

        /** @var MailMessage */
        return $entity->getId() === ''
            ? $this->system()->insert($entity)
            : $this->system()->update($entity);
    }

    /**
     * SYSTEM-scope view — deliberately cross-tenant: the worker addresses a
     * message by its own unique id (from the queue payload), and writes carry
     * the tenant on the row itself. The resource is #[TenantScoped], so any
     * FUTURE tenant-facing finder must call forTenant(...) (see
     * findByIdempotencyKey) or copy this token-marked posture consciously.
     */
    private function system(): DomainRepository
    {
        return $this->system ??= $this->repository()->withoutTenantScope(SystemScopeToken::issue());
    }

    private function repository(): DomainRepository
    {
        return $this->repository ??= $this->orm()->repository(
            MailMessageResource::class,
            MailMessage::class,
        );
    }

    public function saveOutcomeUnlessSent(MailMessage $entity): bool
    {
        $utc = new \DateTimeZone('UTC');
        $id = Uuid7::toBytes($entity->getId());
        $changed = $this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages
             SET status = :status, error_code = :error_code, error_message = :error_message,
                 provider_message_id = :provider_message_id,
                 last_attempt_at = COALESCE(:last_attempt_at, last_attempt_at), updated_at = :updated_at
             WHERE id = :id AND status <> 'sent'",
            [
                'status' => $entity->getStatus(),
                'error_code' => $entity->getErrorCode(),
                'error_message' => $entity->getErrorMessage(),
                'provider_message_id' => $entity->getProviderMessageId(),
                'last_attempt_at' => $entity->getLastAttemptAt()?->setTimezone($utc)->format('Y-m-d H:i:s'),
                'updated_at' => (new \DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
        )->rowCount;
        if ($changed > 0) {
            return true;
        }

        // MySQL counts changed rows: 0 is also "the same values written
        // again". Only a row that is sent was refused.
        $row = $this->orm()->getQueryAdapter()->execute('SELECT status FROM mail_messages WHERE id = :id', ['id' => $id])->rows[0] ?? null;

        return $row !== null && $row['status'] !== 'sent';
    }

    public function renewClaim(MailMessage $message, string $token): bool
    {
        $mine = ['id' => Uuid7::toBytes($message->getId()), 'token' => $token];
        $held = "id = :id AND status = 'sending' AND claim_token = :token";
        if ($this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages SET updated_at = :now WHERE {$held}",
            $mine + ['now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')],
        )->rowCount > 0) {
            return true;
        }

        // MySQL counts changed rows: 0 is also a renewal within the second of the last write.
        return $this->orm()->getQueryAdapter()->execute("SELECT 1 FROM mail_messages WHERE {$held}", $mine)->rows !== [];
    }

    public function saveOutcomeWhileHeld(MailMessage $entity, string $token, string $heldAs = 'sending'): bool
    {
        // An outcome is never the status it replaces, so a row that matched was changed.
        if ($entity->getStatus() === $heldAs) {
            return false;
        }

        return $this->orm()->getQueryAdapter()->execute(
            'UPDATE mail_messages
             SET status = :status, error_code = :error_code, error_message = :error_message,
                 provider_message_id = :provider_message_id, updated_at = :updated_at
             WHERE id = :id AND status = :held_as AND claim_token = :token',
            [
                'status' => $entity->getStatus(),
                'error_code' => $entity->getErrorCode(),
                'error_message' => $entity->getErrorMessage(),
                'provider_message_id' => $entity->getProviderMessageId(),
                'updated_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($entity->getId()),
                'held_as' => $heldAs,
                'token' => $token,
            ],
        )->rowCount === 1;
    }

    /** A token nobody holds: a claim made without one still ends the hold of whoever had the row. */
    private static function nobodys(): string
    {
        return bin2hex(random_bytes(16));
    }

    public function claimHeld(MailMessage $message, \DateTimeImmutable $abandonedBefore, string $token, string $as = self::AS_SENDING): bool
    {
        $utc = new \DateTimeZone('UTC');
        $now = (new \DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s');
        // One write each, the token with it. Read first, a mail its worker had
        // ended in between (deferred, its retry on the way; failed, perhaps
        // after the server took it) was claimed and sent again.
        $when = match ($as) {
            self::AS_TAKEOVER => "status = 'sending' AND updated_at < :abandoned",
            self::AS_RECOVERY => "(status IN ('queued', 'pending') OR (status = 'sending' AND updated_at < :abandoned))
               AND " . self::NEVER_TRIED,
            default => "status NOT IN ('sent', 'failed') AND (status <> 'sending' OR updated_at < :abandoned)",
        };

        return $this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages SET status = 'sending', claim_token = :token, last_attempt_at = :now_attempt, updated_at = :now
             WHERE id = :id AND {$when}",
            [
                'token' => $token,
                'now_attempt' => $now,
                'now' => $now,
                'abandoned' => $abandonedBefore->setTimezone($utc)->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($message->getId()),
            ],
        )->rowCount === 1;
    }

    public function claimForResend(MailMessage $message): bool
    {
        // The error code too, not the status alone: it is what the resend
        // decided on. A caller that read the row before another resend took
        // it still saw `failed` after that resend stored `failed` again, with
        // an outcome it may not repeat (no reply after the message went out),
        // and sent the mail a second time.
        return $this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages SET status = :pending, error_code = NULL, error_message = NULL, claim_token = NULL, updated_at = :now
             WHERE id = :id AND status = :seen AND COALESCE(error_code, '') = :seen_error",
            [
                'pending' => MailMessageStatus::Pending->value,
                'now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($message->getId()),
                'seen' => $message->getStatus(),
                'seen_error' => $message->getErrorCode() ?? '',
            ],
        )->rowCount === 1;
    }

    public function claimAbandoned(MailMessage $message, \DateTimeImmutable $staleBefore): bool
    {
        $utc = new \DateTimeZone('UTC');

        return $this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages SET status = 'pending', claim_token = NULL, updated_at = :now
             WHERE id = :id AND status IN ('pending', 'sending') AND updated_at < :stale",
            [
                'now' => (new \DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($message->getId()),
                'stale' => $staleBefore->setTimezone($utc)->format('Y-m-d H:i:s'),
            ],
        )->rowCount === 1;
    }

    public function claimForSending(MailMessage $message, \DateTimeImmutable $staleBefore): bool
    {
        return $this->claimHeld($message, $staleBefore, self::nobodys(), self::AS_SENDING);
    }

    public function claimRecoveryForSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        return $this->claimHeld($message, $abandonedBefore, self::nobodys(), self::AS_RECOVERY);
    }

    public function takeForDelivery(MailMessage $message): bool
    {
        return $this->orm()->getQueryAdapter()->execute(
            "UPDATE mail_messages SET status = 'sending', claim_token = :token, updated_at = :now WHERE id = :id AND status = 'pending'",
            [
                'token' => self::nobodys(),
                'now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($message->getId()),
            ],
        )->rowCount === 1;
    }

    /** What a lost handoff is, written once for the list and the claim. */
    private const LOST_HANDOFF = "(status IN ('queued', 'pending') OR (status = 'sending' AND updated_at < :abandoned))
        AND driver <> 'null'
        AND created_at < :untouched_created AND updated_at < :untouched_updated
        AND " . self::NEVER_TRIED;

    /**
     * No try that got as far as an outcome. An `abandoned` record is a dead
     * worker's try, written by the send() that took the row over: its handoff
     * to the queue, lost, is as lost as one never tried, and the takeover
     * already chose to send again (semitexa-mail#38).
     */
    private const NEVER_TRIED = "NOT EXISTS (SELECT 1 FROM mail_attempts a WHERE a.mail_message_id = mail_messages.id
        AND (a.provider_status IS NULL OR a.provider_status <> '" . MailTakeover::ABANDONED . "'))";

    public function lostHandoffs(\DateTimeImmutable $untouchedSince, int $limit): array
    {
        $ids = array_column($this->orm()->getQueryAdapter()->execute(
            // The longest untouched first, not the oldest created: a claim touches
            // the row, so one claimed and not published (its mailer cannot be
            // resolved) goes to the back. Ordered by created_at, more such rows
            // than one batch holds kept every later lost mail out for good.
            // No `sending` row: this repository has the takeover, which finds
            // those (abandonedSending) and records the dead try. Listed here
            // and passed over by the worker, they filled the batch, and with
            // 100 of them no queued mail was recovered until they drained.
            'SELECT id FROM mail_messages WHERE ' . self::LOST_HANDOFF . " AND status <> 'sending' ORDER BY updated_at, id LIMIT " . max(1, min($limit, 500)),
            self::untouched($untouchedSince),
        )->rows, 'id');

        return $this->byIds($ids);
    }

    public function abandonedSending(\DateTimeImmutable $abandonedBefore, int $limit): array
    {
        return $this->byIds(array_column($this->orm()->getQueryAdapter()->execute(
            // The longest untouched first: a takeover touches the row, so one that
            // fails again goes to the back.
            "SELECT id FROM mail_messages WHERE status = 'sending' AND updated_at < :abandoned ORDER BY updated_at, id LIMIT " . max(1, min($limit, 500)),
            ['abandoned' => $abandonedBefore->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        )->rows, 'id'));
    }

    public function claimAbandonedSending(MailMessage $message, \DateTimeImmutable $abandonedBefore): bool
    {
        return $this->claimHeld($message, $abandonedBefore, self::nobodys(), self::AS_TAKEOVER);
    }

    /**
     * @param list<mixed> $ids binary ids, in the order to return
     * @return list<MailMessage>
     */
    private function byIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $message = is_string($id) ? $this->system()->findById(Uuid7::fromBytes($id)) : null;
            if ($message instanceof MailMessage) {
                $out[] = $message;
            }
        }

        return $out;
    }

    public function claimLostHandoff(MailMessage $message, \DateTimeImmutable $untouchedSince): bool
    {
        // The claim marks the row changed now; a cutoff after now would leave it
        // still untouched for that cutoff, and the next caller would take it too.
        if ($untouchedSince > new \DateTimeImmutable()) {
            throw new \InvalidArgumentException('claimLostHandoff() takes a cutoff in the past.');
        }

        return $this->orm()->getQueryAdapter()->execute(
            // Left to right: the CASE reads the status the row had.
            "UPDATE mail_messages SET status = CASE WHEN status = 'sending' THEN 'queued' ELSE status END, claim_token = NULL, updated_at = :now
             WHERE id = :id AND " . self::LOST_HANDOFF,
            [
                'now' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                'id' => Uuid7::toBytes($message->getId()),
            ] + self::untouched($untouchedSince),
        )->rowCount === 1;
    }

    /** @return array{untouched_created: string, untouched_updated: string, abandoned: string} UTC, as the columns are written */
    private static function untouched(\DateTimeImmutable $untouchedSince): array
    {
        $utc = new \DateTimeZone('UTC');
        $at = $untouchedSince->setTimezone($utc)->format('Y-m-d H:i:s');

        return [
            'untouched_created' => $at,
            'untouched_updated' => $at,
            // A `sending` row is its worker's for as long as the takeover window.
            'abandoned' => (new \DateTimeImmutable('-' . MailService::ABANDONED_AFTER_SECONDS . ' seconds', $utc))->format('Y-m-d H:i:s'),
        ];
    }

    public function deleteFinishedBefore(\DateTimeImmutable $cutoff, int $limit): int
    {
        $adapter = $this->orm()->getQueryAdapter();
        $finished = "'sent', 'failed'";
        // Through idx_mail_messages_status_updated: without it, every sweep
        // read every finished row in the retained window.
        $ids = array_column($adapter->execute(
            "SELECT id FROM mail_messages WHERE status IN ({$finished}) AND updated_at < :cutoff LIMIT " . max(1, min($limit, 500)),
            ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        )->rows, 'id');
        if ($ids === []) {
            return 0;
        }

        [$in, $params] = self::inList($ids);
        // The mails first, then the attempts of those that went: a mail
        // resent between the SELECT and here is kept by the guard below,
        // and with the attempts deleted first it stayed without them — its
        // history lost, its next attempt numbered 1 again.
        $deleted = $adapter->execute(
            "DELETE FROM mail_messages WHERE id IN ({$in}) AND status IN ({$finished}) AND updated_at < :cutoff",
            $params + ['cutoff' => $cutoff->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        )->rowCount;
        $kept = array_column($adapter->execute("SELECT id FROM mail_messages WHERE id IN ({$in})", $params)->rows, 'id');
        $gone = array_values(array_diff($ids, $kept));
        if ($gone !== []) {
            [$in, $params] = self::inList($gone);
            $adapter->execute("DELETE FROM mail_attempts WHERE mail_message_id IN ({$in})", $params);
        }

        return $deleted;
    }

    /**
     * @param non-empty-list<mixed> $values
     * @return array{string, array<string, mixed>} the placeholders for IN (…) and their parameters
     */
    private static function inList(array $values): array
    {
        $params = [];
        foreach ($values as $i => $value) {
            $params["id{$i}"] = $value;
        }

        return [':' . implode(', :', array_keys($params)), $params];
    }

    private function orm(): OrmManager
    {
        return $this->orm ??= new OrmManager();
    }

}
