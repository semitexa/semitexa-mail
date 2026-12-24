<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailAttemptRepository;
use Semitexa\Mail\Application\Db\MySQL\Repository\MailMessageRepository;
use Semitexa\Mail\Application\Service\AttachmentResolver;
use Semitexa\Mail\Application\Service\MailWorker;
use Semitexa\Mail\Domain\Contract\MailerConfigResolverInterface;
use Semitexa\Mail\Domain\Model\MailAttempt;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailMessage;
use Semitexa\Mail\Domain\Model\QueuedMailMessage;
use Semitexa\Orm\Application\Service\Uuid7;
use Semitexa\Orm\OrmManager;
use Symfony\Component\Console\Output\NullOutput;

/**
 * tk-mail-server-words-not-utf8: an SMTP server answers in a charset of its own, and strict MySQL
 * refuses a whole text over one byte that is not UTF-8. The outcome of the delivery was not
 * written: the mail stayed `sending`, a refusal was asked for again by every takeover, and a mail
 * the server wanted a little later had no retry.
 */
final class SmtpReplyCharsetTest extends TestCase
{
    private OrmManager $orm;
    private MailMessageRepository $messages;
    private MailAttemptRepository $attempts;

    /** @var list<string> */
    private array $ids = [];

    /** @var \ArrayObject<int, array{string, int}> the queue of each retry, and its number */
    private \ArrayObject $published;

    /** @var array<string, mixed> */
    private array $queues = [];

    private string|false $eventsTransport;

    protected function setUp(): void
    {
        $this->orm = new OrmManager();
        self::assertSame('mysql', $this->orm->getDriver(), 'bin/semitexa test:run runs on MySQL');
        $this->messages = new MailMessageRepository();
        $this->attempts = new MailAttemptRepository();

        $this->published = new \ArrayObject();
        foreach ((new \ReflectionClass(QueueTransportRegistry::class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            $this->queues[$property->getName()] = $property->getValue();
        }
        QueueTransportRegistry::register('mail-reply-charset-test', new class($this->published) implements QueueTransportFactoryInterface {
            /** @param \ArrayObject<int, array{string, int}> $published */
            public function __construct(private readonly \ArrayObject $published)
            {
            }

            public function create(): QueueTransportInterface
            {
                return new class($this->published) implements QueueTransportInterface {
                    /** @param \ArrayObject<int, array{string, int}> $published */
                    public function __construct(private readonly \ArrayObject $published)
                    {
                    }

                    public function publish(string $queueName, string $payload): void
                    {
                        $this->published->append([$queueName, QueuedMailMessage::fromJson($payload)->attempts]);
                    }

                    public function consume(string $queueName, callable $callback): void
                    {
                    }
                };
            }
        });
        $this->eventsTransport = getenv('EVENTS_TRANSPORT');
        putenv('EVENTS_TRANSPORT=mail-reply-charset-test');
    }

    protected function tearDown(): void
    {
        putenv($this->eventsTransport === false ? 'EVENTS_TRANSPORT' : 'EVENTS_TRANSPORT=' . $this->eventsTransport);
        foreach ($this->queues as $name => $value) {
            (new \ReflectionProperty(QueueTransportRegistry::class, $name))->setValue(null, $value);
        }
        foreach ($this->ids as $id) {
            $this->orm->getAdapter()->execute('DELETE FROM mail_attempts WHERE mail_message_id = :id', ['id' => Uuid7::toBytes($id)]);
            $this->orm->getAdapter()->execute('DELETE FROM mail_messages WHERE id = :id', ['id' => Uuid7::toBytes($id)]);
        }
        $this->orm->shutdown();
    }

    /** @return iterable<string, array{string, string, string, non-empty-string, list<array{string, int}>}> */
    public static function refusals(): iterable
    {
        // «Нет такого» and «Позже» in windows-1251.
        yield 'for good' => ["550 5.1.1 \xCD\xE5\xF2 \xF2\xE0\xEA\xEE\xE3\xEE", 'failed', '~^Expected 250, got 550: 550 5\.1\.1 \x{FFFD}+ \x{FFFD}+\R$~u', '550 5.1.1', []];
        yield 'for now' => ["450 4.2.0 \xCF\xEE\xE7\xE6\xE5", 'deferred', '~^Expected 250, got 450: 450 4\.2\.0 \x{FFFD}+\R$~u', '450 4.2.0', [['outbox', 1]]];
        // A server that speaks UTF-8 is quoted letter for letter.
        yield 'in UTF-8' => ['550 5.1.1 Немає такої скриньки', 'failed', '~^Expected 250, got 550: 550 5\.1\.1 Немає такої скриньки\R$~u', '550 5.1.1 Немає', []];
    }

    /**
     * @param non-empty-string        $said
     * @param list<array{string, int}> $retries
     */
    #[Test]
    #[DataProvider('refusals')]
    public function a_refusal_in_any_charset_is_the_outcome_of_the_mail(string $reply, string $status, string $error, string $said, array $retries): void
    {
        $id = $this->deliver(recipient: $reply);

        $row = $this->messages->findById($id);
        self::assertSame($status, $row?->getStatus());
        self::assertMatchesRegularExpression($error, (string) $row->getErrorMessage());
        $attempts = $this->attempts->findByMessageId($id);
        self::assertSame([$status], array_map(static fn ($attempt): string => $attempt->getStatus(), $attempts));
        self::assertStringStartsWith($said, self::reply($attempts[0]));
        self::assertSame($retries, $this->published->getArrayCopy());
    }

    /** The row was right; the record of the attempt was lost. */
    #[Test]
    public function a_mail_accepted_in_another_charset_has_its_attempt_recorded(): void
    {
        $id = $this->deliver(accepted: "250 2.0.0 Angenommen f\xFCr Zustellung");

        self::assertSame('sent', $this->messages->findById($id)?->getStatus());
        $attempts = $this->attempts->findByMessageId($id);
        self::assertSame(['accepted'], array_map(static fn ($attempt): string => $attempt->getStatus(), $attempts));
        self::assertSame("250 2.0.0 Angenommen f\u{FFFD}r Zustellung\r\n", self::reply($attempts[0]));
    }

    private static function reply(MailAttempt $attempt): string
    {
        $reply = $attempt->getProviderResponse()['smtp_response'] ?? null;
        self::assertIsString($reply);

        return $reply;
    }

    /** One mail through the worker and a server that gives these replies, to its recipient and to the message. */
    private function deliver(string $recipient = '250 ok', string $accepted = '250 queued'): string
    {
        $mail = $this->messages->save(new MailMessage(
            id: '', tenantId: null, status: 'queued', driver: 'smtp', fromEmail: 'noreply@example.test', subject: 'Verify',
            to: [['email' => 'ada@example.test', 'name' => 'Ada']], textBody: 'Hello',
        ));
        $this->ids[] = $mail->getId();

        $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); fwrite(STDOUT, stream_socket_get_name($s, false) . "\n"); fflush(STDOUT);'
            . '$c = stream_socket_accept($s, 10); fwrite($c, "220 test ESMTP\r\n"); $data = false;'
            . 'while (($l = fgets($c)) !== false) { if ($data) { if (rtrim($l, "\r\n") === ".") { $data = false; fwrite($c, base64_decode($argv[2]) . "\r\n"); } continue; }'
            . '$u = strtoupper(trim($l));'
            . 'if (str_starts_with($u, "RCPT TO")) { fwrite($c, base64_decode($argv[1]) . "\r\n"); }'
            . 'elseif ($u === "DATA") { $data = true; fwrite($c, "354 go\r\n"); }'
            . 'elseif ($u === "QUIT") { fwrite($c, "221 bye\r\n"); break; } else { fwrite($c, "250 ok\r\n"); } }';
        $server = proc_open([PHP_BINARY, '-r', $script, '--', base64_encode($recipient), base64_encode($accepted)], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        $address = trim((string) fgets($pipes[1]));
        $config = new class((int) substr($address, strrpos($address, ':') + 1)) implements MailerConfigResolverInterface {
            public function __construct(private readonly int $port)
            {
            }

            public function resolve(?string $tenantId = null, ?string $mailerKey = null): MailerConfig
            {
                return new MailerConfig(host: '127.0.0.1', port: $this->port, timeoutSeconds: 5, queue: 'outbox');
            }
        };
        $worker = new MailWorker($this->messages, $this->attempts, $config, (new \ReflectionClass(AttachmentResolver::class))->newInstanceWithoutConstructor(), null, null);
        $worker->setOutput(new NullOutput());
        try {
            $worker->processPayload((new QueuedMailMessage(messageId: $mail->getId(), retryDelay: 0))->toJson());
        } finally {
            proc_terminate($server);
            proc_close($server);
        }

        return $mail->getId();
    }
}
