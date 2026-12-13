<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Application\Service\SmtpMailTransport;
use Semitexa\Mail\Domain\Contract\MailDeliveryClaimInterface;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Model\MailRecipient;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;
use Semitexa\Mail\Domain\Model\ResolvedAttachment;

/**
 * idea-mail-claim-heartbeat-and-ownership: a delivery that outlasts the
 * takeover window is taken over by another worker, and the first one, still
 * alive, sent the mail too. The SMTP conversation keeps to its time limit
 * whatever the server does, keeps the worker's hold while it waits, and does
 * not send the final dot once the hold is lost.
 */
final class SmtpHeldDeliveryTest extends TestCase
{
    /** Each byte came inside the read timeout, so one fgets() waited for the whole line: twelve seconds against a limit of two. */
    #[Test]
    public function a_reply_sent_a_byte_at_a_time_does_not_outlast_the_conversations_limit(): void
    {
        [$process, $port, $pipes] = self::smtpServer(greetingByteEvery: 300000);
        $started = microtime(true);
        try {
            $result = (new SmtpMailTransport(conversationSeconds: 2))
                ->deliver(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5));
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertSame('deferred', $result->status->value);
        self::assertStringContainsString('2 s a whole SMTP conversation may take', (string) $result->errorMessage);
        self::assertLessThan(4.0, microtime(true) - $started, 'stopped at the limit, not when the line was complete');
    }

    /**
     * The server reads the message slowly, never stopping for as long as the
     * read timeout. One write of it all waited for the last byte to go, sent
     * the final dot past the limit, and the server took the mail: by then, in
     * a real run, another worker had it.
     */
    #[Test]
    #[RequiresPhpExtension('sockets')]
    public function a_message_the_server_reads_too_slowly_is_not_completed_past_the_limit(): void
    {
        // verify:accept-test-change review on mail#36: the slow server sets its receive buffer through ext-sockets, and without it the test is skipped rather than failing
        [$process, $port, $pipes] = self::smtpServer(slowData: true);
        $message = self::message();
        // More than the socket buffers hold: past them the write goes at the server's pace, for five seconds or more.
        $message->attachments = [new ResolvedAttachment('big.bin', 'application/octet-stream', str_repeat('x', 6 * 1024 * 1024))];
        try {
            $result = (new SmtpMailTransport(conversationSeconds: 2))
                ->deliver($message, new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5));
            unset($message);
            $seen = (string) stream_get_contents($pipes[1]);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertStringContainsString('DATA', $seen, 'the message was begun');
        self::assertStringNotContainsString('DOT', $seen, 'the server never got the final dot: it has no mail');
        self::assertSame('deferred', $result->status->value);
        self::assertSame('network_error', $result->errorCode, 'retried, as a mail that was not sent');
    }

    /** The last moment a delivery can be stopped: the hold is asked for at the row, and lost, the dot is not sent. */
    #[Test]
    public function the_final_dot_is_not_sent_once_the_hold_is_lost(): void
    {
        [$process, $port, $pipes] = self::smtpServer();
        // Kept all the way; gone at the check made just before the dot.
        $claim = new SmtpHeldDeliveryClaim(static fn (bool $now): bool => !$now);
        try {
            $result = (new SmtpMailTransport())->deliverWhileHeld(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5), $claim);
            $seen = (string) stream_get_contents($pipes[1]);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertStringContainsString('DATA', $seen, 'the conversation got as far as the message');
        self::assertStringNotContainsString('DOT', $seen, 'and stopped before the dot');
        self::assertSame('deferred', $result->status->value);
        self::assertStringContainsString('no longer holds the mail', (string) $result->errorMessage);
        self::assertSame([true], array_values(array_unique(array_slice($claim->asked, -1))), 'the last check asked the row itself');
    }

    /** The renewal is a write to the database and takes its own time: the time left is looked at after it, not before (review, mail#36). */
    #[Test]
    public function the_final_dot_is_not_sent_when_the_limit_passed_during_the_renewal(): void
    {
        [$process, $port, $pipes] = self::smtpServer();
        $claim = new SmtpHeldDeliveryClaim(static function (bool $now): bool {
            if ($now) {
                usleep(2_500_000);
            }

            return true;
        });
        try {
            $result = (new SmtpMailTransport(conversationSeconds: 2))->deliverWhileHeld(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5), $claim);
            $seen = (string) stream_get_contents($pipes[1]);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertStringContainsString('DATA', $seen, 'the conversation got as far as the message');
        self::assertStringNotContainsString('DOT', $seen, 'and stopped before the dot');
        self::assertSame('deferred', $result->status->value);
        self::assertStringContainsString('2 s a whole SMTP conversation may take', (string) $result->errorMessage);
    }

    /** Lost earlier, it stops earlier: no step follows a reply read without the hold. */
    #[Test]
    public function a_hold_lost_between_the_steps_stops_the_conversation_there(): void
    {
        [$process, $port, $pipes] = self::smtpServer();
        $calls = 0;
        $claim = new SmtpHeldDeliveryClaim(static function () use (&$calls): bool {
            return ++$calls < 3;
        });
        try {
            $result = (new SmtpMailTransport())->deliverWhileHeld(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5), $claim);
            $seen = (string) stream_get_contents($pipes[1]);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertStringContainsString('EHLO', $seen, 'the conversation had begun');
        self::assertStringNotContainsString('DATA', $seen);
        self::assertSame('deferred', $result->status->value);
        self::assertStringContainsString('no longer holds the mail', (string) $result->errorMessage);
    }

    /**
     * The reply to the final dot may take minutes (a content filter). The
     * hold is kept all that time, or the mail is taken over and sent again;
     * and whatever the hold says by then, the server has the mail: it is sent.
     */
    #[Test]
    public function the_hold_is_kept_while_the_reply_to_the_final_dot_is_waited_for(): void
    {
        [$process, $port, $pipes] = self::smtpServer(sleepBeforeFinalReply: 1);
        $claim = new SmtpHeldDeliveryClaim(static fn (bool $now): bool => true);
        try {
            $result = (new SmtpMailTransport(checkSeconds: 0.1))->deliverWhileHeld(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5), $claim);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertSame('accepted', $result->status->value);
        $beforeTheDot = (int) array_search(true, $claim->asked, true);
        self::assertGreaterThanOrEqual(5, count($claim->asked) - $beforeTheDot - 1, 'renewed again and again during the wait, not once before it');

        [$process, $port, $pipes] = self::smtpServer(sleepBeforeFinalReply: 1);
        $dotOut = false;
        $claim = new SmtpHeldDeliveryClaim(static function (bool $now) use (&$dotOut): bool {
            [$held, $dotOut] = [!$dotOut, $dotOut || $now];

            return $held;
        });
        try {
            $result = (new SmtpMailTransport(checkSeconds: 0.1))->deliverWhileHeld(self::message(), new MailerConfig(host: '127.0.0.1', port: $port, timeoutSeconds: 5), $claim);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        self::assertSame('accepted', $result->status->value, 'a hold lost after the dot stops nothing: the reply is still read');
    }

    private static function message(): PreparedMailMessage
    {
        $message = new PreparedMailMessage();
        $message->messageId = '01a15c00-0000-7000-8000-000000000009';
        $message->from = new MailRecipient('noreply@shop.example');
        $message->to = [new MailRecipient('ada@example.test')];
        $message->subject = 'Receipt';
        $message->textBody = 'Paid';

        return $message;
    }

    /**
     * A one-connection SMTP server. It writes every command it reads to its
     * output, and DOT when the final dot of a message arrives.
     *
     * @param int $greetingByteEvery microseconds between the bytes of the greeting, 0 for all at once
     * @param bool $slowData the message is read at 800 KB a second at most
     * @param int $sleepBeforeFinalReply seconds before the reply to the final dot
     * @return array{resource, int, array<int, resource>}
     */
    private static function smtpServer(int $greetingByteEvery = 0, bool $slowData = false, int $sleepBeforeFinalReply = 0): array
    {
        $script = '$every = ' . $greetingByteEvery . '; $slow = ' . var_export($slowData, true) . '; $beforeReply = ' . $sleepBeforeFinalReply . ';'
            . '$s = stream_socket_server("tcp://127.0.0.1:0");'
            // A small receive buffer: the sender is told of every few kilobytes read, and waits for the rest.
            . 'if ($slow) { socket_set_option(socket_import_stream($s), SOL_SOCKET, SO_RCVBUF, 65536); }'
            . 'fwrite(STDOUT, stream_socket_get_name($s, false) . "\n"); fflush(STDOUT);'
            . '$c = stream_socket_accept($s, 10);'
            . 'if ($every > 0) { foreach (str_split("220 test ESMTP, in no hurry to say so at all\r\n") as $b) { if (@fwrite($c, $b) === false) { exit; } usleep($every); } } else { fwrite($c, "220 test ESMTP\r\n"); }'
            . '$data = false;'
            . 'while (($l = fgets($c)) !== false) { if ($data) { if (rtrim($l, "\r\n") === ".") { $data = false; fwrite(STDOUT, "DOT\n"); sleep($beforeReply); fwrite($c, "250 queued\r\n"); } continue; }'
            . '$u = strtoupper(trim($l)); fwrite(STDOUT, $u . "\n");'
            . 'if (str_starts_with($u, "EHLO")) { fwrite($c, "250 test\r\n"); }'
            . 'elseif ($u === "DATA") { $data = true; fwrite($c, "354 go\r\n");'
            . ' if ($slow) { $tail = ""; stream_set_chunk_size($c, 16384); while (($b = fread($c, 16384)) !== false && $b !== "") { $tail = substr($tail . $b, -5); if ($tail === "\r\n.\r\n") { fwrite(STDOUT, "DOT\n"); fwrite($c, "250 queued\r\n"); break; } usleep(20000); } $data = false; } }'
            . 'elseif ($u === "QUIT") { fwrite($c, "221 bye\r\n"); break; } else { fwrite($c, "250 ok\r\n"); } }';
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $address = trim((string) fgets($pipes[1]));

        return [$process, (int) substr($address, (int) strrpos($address, ':') + 1), $pipes];
    }
}

/** A worker's hold that answers as the test says, and remembers how it was asked. */
final class SmtpHeldDeliveryClaim implements MailDeliveryClaimInterface
{
    /** @var list<bool> the $now of every renew() */
    public array $asked = [];

    /** @param \Closure(bool): bool $answer */
    public function __construct(private readonly \Closure $answer)
    {
    }

    public function renew(bool $now = false): bool
    {
        $this->asked[] = $now;

        return ($this->answer)($now);
    }
}
