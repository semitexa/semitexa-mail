<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Application\Service\FakeMailTransport;
use Semitexa\Mail\Application\Service\MailService;
use Semitexa\Mail\Application\Service\NullMailTransport;
use Semitexa\Mail\Application\Service\SmtpMailTransport;
use Semitexa\Mail\Domain\Contract\MailClaimedDeliveryInterface;
use Semitexa\Mail\Domain\Contract\MailDeliveryClaimInterface;
use Semitexa\Mail\Domain\Contract\MailTransportInterface;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailRecipient;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;

/**
 * An exception's trace holds what every call was given, and a log, an error page or an error tracker can show it. The
 * app image keeps it (zend.exception_ignore_args=0): what failed while a mail was sent brought the server's password along.
 */
final class SecretsStayOutOfTracesTest extends TestCase
{
    private const string PASSWORD = 'made-up-password';

    /** Each reply is waited for with the worker's hold renewed, so what a renewal throws has all of the delivery above it. */
    #[Test]
    #[TestWith(['LOGIN'])]
    #[TestWith(['PLAIN'])]
    public function the_password_of_the_server_is_not_in_the_trace_of_what_fails_below(string $mechanism): void
    {
        $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); fwrite(STDOUT, stream_socket_get_name($s, false) . "\n"); fflush(STDOUT);'
            . '$c = stream_socket_accept($s, 10); fwrite($c, "220 test\r\n"); while (($l = fgets($c)) !== false) { $u = trim($l); fwrite(STDOUT, $u . "\n");'
            // Asked for the password by itself: to PLAIN in one line it says 334 first, as some servers do.
            . 'fwrite($c, str_starts_with($u, "EHLO") ? "250 AUTH ' . $mechanism . '\r\n" : "334 go on\r\n"); }';
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $port = (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1);
        $claim = new class implements MailDeliveryClaimInterface {
            /** @var list<string> the calls each renewal was made below */
            public array $calls = [];

            public function renew(bool $now = false): bool
            {
                $trace = (new \RuntimeException('the database is away'))->getTrace();
                $own = array_search('converse', array_column($trace, 'function'), true);
                $this->calls[] = print_r(\array_slice($trace, 0, (int) $own + 2), true);

                return true;
            }
        };
        $before = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            $message = new PreparedMailMessage();
            $message->from = new MailRecipient('from@example.test');
            $message->to = [new MailRecipient('to@example.test')];
            $message->textBody = 'text';
            (new SmtpMailTransport())->deliverWhileHeld(
                $message,
                new MailerConfig(host: '127.0.0.1', port: $port, username: 'someone', password: self::PASSWORD, timeoutSeconds: 5),
                $claim,
            );
        } finally {
            ini_set('zend.exception_ignore_args', $before);
            proc_terminate($process);
        }
        $sent = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        $words = [self::PASSWORD, base64_encode(self::PASSWORD), base64_encode("\0someone\0" . self::PASSWORD)];
        self::assertStringContainsString($mechanism === 'LOGIN' ? $words[1] : $words[2], $sent, 'the server was given it');
        $calls = implode('', $claim->calls);
        self::assertSame(['authenticate', 'sendCommand'], array_values(array_filter(['authenticate', 'sendCommand'], static fn (string $call): bool => str_contains($calls, $call))));
        self::assertSame([], array_values(array_filter($words, static fn (string $word): bool => str_contains($calls, $word))));
    }

    /** What the call above does not reach: a function added later that is given a password, or the settings with one, has to say so too. */
    #[Test]
    public function whatever_is_given_a_secret_is_marked(): void
    {
        $marked = $plain = [];
        foreach ([MailerConfig::class, SmtpMailTransport::class, FakeMailTransport::class, NullMailTransport::class, MailTransportInterface::class, MailClaimedDeliveryInterface::class, MailService::class] as $class) {
            foreach ((new \ReflectionClass($class))->getMethods() as $method) {
                foreach ($method->getParameters() as $parameter) {
                    $name = $method->class . '::' . $method->name . '($' . $parameter->name . ')';
                    if ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                        $marked[] = $name;
                    } elseif (\in_array($parameter->name, ['password', 'apiToken', 'command'], true) || (string) $parameter->getType() === MailerConfig::class) {
                        $plain[] = $name;
                    }
                }
            }
        }

        self::assertSame([], $plain);
        self::assertContains(MailerConfig::class . '::__construct($password)', $marked);
        self::assertContains(MailService::class . '::sendSync($config)', $marked);
    }
}
