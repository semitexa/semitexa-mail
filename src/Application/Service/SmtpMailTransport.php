<?php

declare(strict_types=1);

namespace Semitexa\Mail\Application\Service;

use Semitexa\Core\Environment;
use Semitexa\Mail\Exception\MailTlsException;
use Semitexa\Mail\Exception\SmtpException;

use Semitexa\Mail\Domain\Contract\MailClaimedDeliveryInterface;
use Semitexa\Mail\Domain\Contract\MailDeliveryClaimInterface;
use Semitexa\Mail\Application\Service\MimeBuilder;
use Semitexa\Mail\Domain\Model\MailerConfig;
use Semitexa\Mail\Domain\Enum\MailErrorCode;
use Semitexa\Mail\Domain\Model\MailTransportResult;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\PreparedMailMessage;
use Semitexa\Mail\Domain\Model\MailRecipient;

final class SmtpMailTransport implements MailClaimedDeliveryInterface
{
    private readonly MimeBuilder $mimeBuilder;

    /**
     * The wait for the reply to the final dot. RFC 5321 gives ten minutes;
     * a queue's message comes back to another worker after its ack wait
     * (NATS: 300 s), which would send the mail a second time, so less.
     */
    private const FINAL_REPLY_SECONDS = 240;

    /** A MySQL TEXT column (error_message) holds 65 535 bytes. */
    public const int MAX_ERROR_MESSAGE = 65535;

    private const string TRUNCATED = ' … (truncated)';

    /**
     * The whole conversation, connect to the last reply. A worker takes over
     * a row left `sending` for MailService::ABANDONED_AFTER_SECONDS (900), so
     * a delivery still running then is sent a second time; MAIL_TIMEOUT bounds
     * one read, and a conversation is many reads.
     */
    public const int CONVERSATION_SECONDS = 600;

    /** No read waits longer than this before the time left and the worker's hold are looked at again. */
    public const float CHECK_SECONDS = 10.0;

    /** The message goes out in pieces of this size, the same looked at between them. */
    private const WRITE_BYTES = 65536;

    /**
     * @var array<int, array{float, int, ?MailDeliveryClaimInterface, string, bool}> socket id =>
     *      [when its conversation ends, its read timeout, the worker's hold, bytes read past the last reply, the final dot is out]
     */
    private array $sockets = [];

    public function __construct(
        private readonly int $conversationSeconds = self::CONVERSATION_SECONDS,
        private readonly float $checkSeconds = self::CHECK_SECONDS,
    ) {
        $this->mimeBuilder = new MimeBuilder();
    }

    public function key(): string
    {
        return 'smtp';
    }

    public function deliver(PreparedMailMessage $message, MailerConfig $config): MailTransportResult
    {
        return $this->converse($message, $config, null);
    }

    /**
     * The hold is renewed between the steps and during every wait, and the
     * conversation stops where it is once the hold is lost. The final dot is
     * what makes a delivery of it: it goes out only after a renewal made at
     * that moment, so however long anything before it took (a server that
     * reads the message slowly), a mail taken over meanwhile is not completed.
     */
    public function deliverWhileHeld(PreparedMailMessage $message, MailerConfig $config, MailDeliveryClaimInterface $claim): MailTransportResult
    {
        return $this->converse($message, $config, $claim);
    }

    private function converse(PreparedMailMessage $message, MailerConfig $config, ?MailDeliveryClaimInterface $claim): MailTransportResult
    {
        $socket = null;
        // From here, not from the connection: a slow connect counts too.
        $endsAt = microtime(true) + $this->conversationSeconds;
        try {
            // Both before the connection: a bad MAIL_ENCRYPTION or a message
            // the builder refuses touched the network first, and could be
            // reported as a network error and retried.
            $encryption = MailerConfig::normalizeEncryption($config->encryption);
            if ($encryption !== null && !in_array($encryption, ['tls', 'ssl'], true)) {
                throw new MailTlsException("MAIL_ENCRYPTION '{$config->encryption}' is not tls or ssl: nothing is sent in plain text instead.");
            }
            // A non-ASCII domain went out raw, in RCPT TO and the headers: it
            // goes as its ASCII (punycode) form when ext-intl is there.
            // The refusals name the address as stored, not its punycode.
            $original = $message;
            $message = self::withAsciiDomains($message);
            $mime = $this->mimeBuilder->build($message);

            $socket = $this->connect($config, $encryption, $endsAt, $claim);
            $this->readResponse($socket, 220);

            $ehlo = $this->sendEhlo($socket);

            if ($encryption === 'tls') {
                try {
                    $this->sendCommand($socket, 'STARTTLS', 220);
                } catch (SmtpException $e) {
                    // A server that does not offer STARTTLS (502) answered
                    // provider_5xx, which again() takes for a mail refused for
                    // good: after MAIL_ENCRYPTION was fixed, it was never sent.
                    // A setup problem; a temporary 454 stays deferred.
                    if ($e->smtpCode >= 500) {
                        throw new MailTlsException("{$config->host} refused STARTTLS ({$e->smtpCode} " . trim((string) $e->smtpResponse) . "): it does not offer it on this port, or cannot start TLS. Use MAIL_ENCRYPTION=ssl (port 465) or the server's STARTTLS port.", 0, $e);
                    }
                    throw $e;
                }
                // A failed handshake left the connection in plain text, and
                // AUTH went out over it.
                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    throw new MailTlsException("STARTTLS with {$config->host} failed: " . (error_get_last()['message'] ?? 'certificate not trusted, or no common TLS version'));
                }
                // Whatever came in plain text after the 220 is not the server's word over TLS.
                $this->sockets[(int) $socket][3] = '';
                $ehlo = $this->sendEhlo($socket);
            }

            // What is still not ASCII (a local part, or a domain without
            // ext-intl) needs SMTPUTF8 (RFC 6531); a server without it got
            // raw 8-bit bytes in MAIL FROM, RCPT TO and the headers.
            $international = self::nonAsciiAddresses($message);
            $smtpUtf8 = $international !== [] && preg_match('/^250[ -]SMTPUTF8\b/mi', $ehlo) === 1;
            // config_error, not invalid_recipient: again() refuses to resend
            // that, and the fix (ext-intl, another MAIL_HOST) is a setup one.
            if ($international !== [] && !$smtpUtf8) {
                $domainOnly = array_filter($international, static fn (string $a): bool => preg_match('/[^\x00-\x7F]/', substr($a, 0, (int) strrpos($a, '@'))) !== 1);
                return new MailTransportResult(
                    status: MailTransportStatus::Failed,
                    errorCode: MailErrorCode::ConfigError->value,
                    errorMessage: 'Not sent: ' . implode(', ', $international) . " needs SMTPUTF8, which {$config->host} does not offer"
                        . ($domainOnly !== [] && !function_exists('idn_to_ascii') ? ' (with the PHP intl extension a non-ASCII domain is sent as punycode).' : '.'),
                );
            }

            if ($config->username !== null && $config->password !== null) {
                // The password went to any host in plain text when
                // MAIL_ENCRYPTION was empty, its default. A local relay (this
                // machine, a compose service) is let through; anything else
                // needs TLS or MAIL_ALLOW_PLAINTEXT_AUTH=1.
                if ($encryption === null && !self::isLocalRelay($config->host, (string) stream_socket_get_name($socket, true)) && !self::plaintextAuthAllowed()) {
                    throw new MailTlsException("Not signing in to {$config->host} without TLS: the password would cross the network in plain text. Set MAIL_ENCRYPTION=tls (or ssl), or MAIL_ALLOW_PLAINTEXT_AUTH=1 for a trusted network.");
                }
                $this->authenticate($socket, $config->username, $config->password, $ehlo);
            }

            $this->sendCommand($socket, "MAIL FROM:<{$message->from->email}>" . ($smtpUtf8 ? ' SMTPUTF8' : ''), 250);

            $allRecipients = [...$message->to, ...$message->cc, ...$message->bcc];
            $storedRecipients = [...$original->to, ...$original->cc, ...$original->bcc];
            // One address the server refuses for good (a mistyped cc) failed
            // the mail for everyone: it goes to the others, and the refused
            // ones are reported. A temporary refusal still defers the whole
            // mail: sent now, its retry would reach the others twice.
            $refused = [];
            $lastRefusal = null;
            foreach ($allRecipients as $i => $recipient) {
                try {
                    $this->sendCommand($socket, "RCPT TO:<{$recipient->email}>", 250);
                } catch (SmtpException $e) {
                    // 251, "will forward", is an accepted recipient too.
                    if ($e->smtpCode === 251) {
                        continue;
                    }
                    // "Too many recipients" (5.5.3; RFC 5321 §4.5.3.1.10 asks 452,
                    // servers also answer 550/552/554): skipped, the rest of a long
                    // list was dropped and the mail counted as sent; deferred, every
                    // retry hits the same limit. It fails the mail at once, as
                    // invalid_recipient. Another 552 (a full mailbox, 5.2.2)
                    // refuses that one recipient.
                    if ($e->smtpCode >= 400 && $e->smtpCode < 600 && preg_match('/^\d{3}[ -][45]\.5\.3\b|too many recipients/im', $e->smtpResponse) === 1) {
                        throw new SmtpException($e->getMessage() . ' (too many recipients for this server: split the list)', 552, $e->smtpResponse, $e);
                    }
                    // Only a 5xx is a refusal for good; anything else (a 4xx,
                    // no reply, a reply out of step) stops the whole mail.
                    if ($e->smtpCode < 500 || $e->smtpCode >= 600) {
                        throw $e;
                    }
                    // One line: a multi-line reply split the row's message and the log line.
                    // ASCII only: a legacy server's 8-bit reply made strict MySQL refuse
                    // the save of the sent row, left sending, and sent again.
                    $refused[] = ['email' => $storedRecipients[$i]->email, 'smtp_code' => $e->smtpCode, 'smtp_response' => trim((string) preg_replace(['/\s*\r?\n\s*/', '/[^\x20-\x7E]/'], [' ', '?'], $e->smtpResponse))];
                    $lastRefusal = $e;
                }
            }
            if ($lastRefusal !== null && count($refused) === count($allRecipients)) {
                throw $lastRefusal;
            }

            $this->sendCommand($socket, 'DATA', 354);

            $data = $mime['headers'] . "\r\n" . $mime['body'];

            // Dot-stuffing
            $data = str_replace("\r\n.", "\r\n..", $data) . "\r\n";

            // In pieces, and the final dot apart. One write of it all waited
            // as long as the server took to read it, past the conversation's
            // limit and the takeover window, and then sent the dot: the mail
            // was delivered here and by the worker that had taken it over.
            // Cut short, the server never got the final dot: not delivered,
            // and retried as a network error, not taken for a mail that may be.
            for ($at = 0, $length = strlen($data); $at < $length; $at += self::WRITE_BYTES) {
                $this->stillMine($socket);
                $piece = substr($data, $at, self::WRITE_BYTES);
                if (@fwrite($socket, $piece) !== strlen($piece)) {
                    throw new SmtpException('Connection lost while sending the message', 0, '');
                }
            }
            $this->stillMine($socket, now: true);
            if (@fwrite($socket, ".\r\n") !== 3) {
                throw new SmtpException('Connection lost while sending the message', 0, '');
            }
            // Nothing stops it now: the hold is only kept while the reply is waited for.
            $this->sockets[(int) $socket][4] = true;
            // The reply to the final dot can be slow (a content filter): cut
            // off at MAIL_TIMEOUT, a mail the server then accepted was sent
            // again. Without any reply the
            // outcome is unknown, and it is not sent again on its own.
            $this->readTimeout($socket, max($config->timeoutSeconds, self::FINAL_REPLY_SECONDS));
            try {
                $dataResponse = $this->readResponse($socket, 250);
            } catch (SmtpException $e) {
                if ($e->smtpCode !== 0) {
                    throw $e;
                }

                return new MailTransportResult(
                    status: MailTransportStatus::Failed,
                    errorCode: MailErrorCode::UnknownTransportError->value,
                    errorMessage: "No reply after the message was sent to {$config->host}: it may have been delivered, so it is not sent again. Check the recipient before resending.",
                );
            }

            // The server has accepted the message: a failing QUIT or a dropped
            // connection now is not a failed delivery. Counted as one, the
            // worker sent it again and the recipient got it twice.
            try {
                $this->sendCommand($socket, 'QUIT', 221);
            } catch (\Throwable) {
            }

            $notDelivered = $refused === [] ? null : 'Not delivered to: ' . implode('; ', array_map(
                // The reply starts with its code.
                static fn (array $r): string => "{$r['email']} ({$r['smtp_response']})",
                $refused,
            ));
            // error_message is a TEXT column: a few hundred refused addresses
            // went past it, the save of the sent row failed, the row stayed
            // `sending` and a resend delivered the mail again. Cut between
            // characters (a stored address may be UTF-8); every address is
            // still in providerResponse.
            if ($notDelivered !== null && strlen($notDelivered) > self::MAX_ERROR_MESSAGE) {
                $notDelivered = mb_strcut($notDelivered, 0, self::MAX_ERROR_MESSAGE - strlen(self::TRUNCATED), 'UTF-8') . self::TRUNCATED;
            }

            return new MailTransportResult(
                status: MailTransportStatus::Accepted,
                providerMessageId: $message->messageId,
                // Said on the message row, which still reads sent: a refused
                // cc showed nowhere anyone looks.
                errorMessage: $notDelivered,
                providerStatus: $refused === [] ? 'sent' : 'sent_partially',
                providerResponse: ['smtp_response' => $dataResponse] + ($refused === [] ? [] : ['refused_recipients' => $refused]),
            );
        } catch (SmtpException $e) {
            $errorCode = $this->classifySmtpError($e);
            return new MailTransportResult(
                status: self::isTemporary($e->smtpCode) ? MailTransportStatus::Deferred : MailTransportStatus::Failed,
                errorCode: $errorCode->value,
                errorMessage: $e->getMessage(),
                providerResponse: ['smtp_code' => $e->smtpCode, 'smtp_response' => $e->smtpResponse],
            );
        } catch (\InvalidArgumentException $e) {
            // A malformed message (a custom header name the MIME builder
            // refuses): sending it again builds the same message.
            return new MailTransportResult(
                status: MailTransportStatus::Failed,
                errorCode: MailErrorCode::ConfigError->value,
                errorMessage: $e->getMessage(),
            );
        } catch (MailTlsException $e) {
            // Not network_error: the worker retries that, and a certificate
            // problem was retried four times, a minute apart.
            return new MailTransportResult(
                status: MailTransportStatus::Failed,
                errorCode: MailErrorCode::ConfigError->value,
                errorMessage: $e->getMessage(),
            );
        } catch (\Throwable $e) {
            return new MailTransportResult(
                status: MailTransportStatus::Failed,
                errorCode: MailErrorCode::NetworkError->value,
                errorMessage: $e->getMessage(),
            );
        } finally {
            if (is_resource($socket)) {
                unset($this->sockets[(int) $socket]);
                fclose($socket);
            }
        }
    }

    /**
     * @return resource
     */
    private function connect(MailerConfig $config, ?string $encryption, float $endsAt, ?MailDeliveryClaimInterface $claim)
    {
        $protocol = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $address = "{$protocol}://{$config->host}:{$config->port}";

        // Certificates are checked: with checking off, anyone on the path
        // could read the mail and the AUTH password. MAIL_VERIFY_PEER=false
        // is for a local test server with a self-signed certificate.
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $config->verifyPeer,
            'verify_peer_name' => $config->verifyPeer,
            'allow_self_signed' => !$config->verifyPeer,
            'peer_name' => $config->host,
        ]]);

        $socket = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            max(1, min($config->timeoutSeconds, (int) ceil($endsAt - microtime(true)))),
            STREAM_CLIENT_CONNECT,
            $context,
        );

        if ($socket === false) {
            // With ssl:// a certificate failure reports errno 0 and an empty
            // errstr; the reason is only in the last PHP warning.
            $reason = trim($errstr) !== '' ? $errstr : (string) (error_get_last()['message'] ?? '');
            if ($encryption === 'ssl' && preg_match('/ssl|certificate|tls/i', $reason) === 1) {
                throw new MailTlsException("TLS with {$config->host} failed: {$reason}");
            }
            throw new SmtpException("Connection failed: {$reason} ({$errno})", 0, '');
        }

        $this->sockets[(int) $socket] = [$endsAt, $config->timeoutSeconds, $claim, '', false];
        $this->readTimeout($socket, $config->timeoutSeconds);

        return $socket;
    }

    /**
     * @param resource $socket
     * @return string the EHLO reply (its AUTH lines name the mechanisms), '' after HELO
     */
    private function sendEhlo($socket): string
    {
        $name = self::clientName($socket);
        try {
            return $this->sendCommand($socket, "EHLO {$name}", 250);
        } catch (SmtpException) {
            $this->sendCommand($socket, "HELO {$name}", 250);

            return '';
        }
    }

    /**
     * @param resource $socket
     */
    private function authenticate($socket, string $username, string $password, string $ehloReply): void
    {
        // LOGIN as before, PLAIN when the server offers only that (LOGIN was
        // the one mechanism, and such servers refused every send).
        if (self::authMechanism($ehloReply) === 'PLAIN') {
            $credentials = base64_encode("\0{$username}\0{$password}");
            fwrite($socket, "AUTH PLAIN {$credentials}\r\n");
            try {
                $this->readResponse($socket, 235);
            } catch (SmtpException $e) {
                // A server that wants the credentials as a continuation (334).
                if ($e->smtpCode !== 334) {
                    throw $e;
                }
                $this->sendCommand($socket, $credentials, 235);
            }

            return;
        }
        $this->sendCommand($socket, 'AUTH LOGIN', 334);
        $this->sendCommand($socket, base64_encode($username), 334);
        $this->sendCommand($socket, base64_encode($password), 235);
    }

    /** @param resource $socket */
    private function readTimeout($socket, int $seconds): void
    {
        if (isset($this->sockets[(int) $socket])) {
            $this->sockets[(int) $socket][1] = $seconds;
        }
        stream_set_timeout($socket, $seconds);
    }

    /**
     * @param resource $socket
     */
    private function sendCommand($socket, string $command, int $expectedCode): string
    {
        fwrite($socket, $command . "\r\n");
        return $this->readResponse($socket, $expectedCode);
    }

    /**
     * Before more of the message goes out: the conversation still has time,
     * and the mail is still this worker's. $now asks the row itself, not the
     * last answer.
     *
     * @param resource $socket
     */
    private function stillMine($socket, bool $now = false): void
    {
        [$endsAt, $readSeconds, $claim] = $this->sockets[(int) $socket];
        if ($claim !== null && !$claim->renew($now)) {
            throw new SmtpException('Stopped before the message was complete: this worker no longer holds the mail (another took it over), or could not confirm that it does.', 0, '');
        }
        // After the renewal, which takes its own time at the database.
        $left = $endsAt - microtime(true);
        if ($left <= 0) {
            throw new SmtpException("Not done within the {$this->conversationSeconds} s a whole SMTP conversation may take", 0, '');
        }
        stream_set_timeout($socket, max(1, (int) ceil(min($left, $readSeconds))));
    }

    /**
     * Read in pieces, as they come, never by the line: a server that sends a
     * reply a byte at a time kept one fgets() waiting without end, each byte
     * inside the read timeout, past the conversation's limit and the takeover
     * window. Between the pieces the time left is looked at, and the worker's
     * hold renewed.
     *
     * @param resource $socket
     */
    private function readResponse($socket, int $expectedCode): string
    {
        $id = (int) $socket;
        $response = '';
        $idleUntil = microtime(true) + $this->sockets[$id][1];
        while (true) {
            while (($line = $this->line($id)) !== null) {
                $response .= $line;
                // Multi-line response continues with "code-", ends with "code "
                if (isset($line[3]) && $line[3] !== '-') {
                    break 2;
                }
            }
            [$endsAt, $readSeconds, $claim, , $dotOut] = $this->sockets[$id];
            // After the final dot the reply is waited for whatever the hold says: the server has the mail.
            if ($claim !== null && !$claim->renew() && !$dotOut) {
                throw new SmtpException('Stopped before the message was sent: this worker no longer holds the mail (another took it over), or could not confirm that it does.', 0, $response);
            }
            // After the renewal, which takes its own time at the database. No read may wait past the conversation's end.
            $now = microtime(true);
            if ($endsAt <= $now) {
                throw new SmtpException("Not done within the {$this->conversationSeconds} s a whole SMTP conversation may take", 0, $response);
            }
            if ($idleUntil <= $now) {
                throw new SmtpException('Connection lost reading response', 0, $response);
            }
            $wait = min($endsAt - $now, $idleUntil - $now, $this->checkSeconds);
            stream_set_timeout($socket, (int) $wait, max(1000, (int) (($wait - (int) $wait) * 1_000_000)));
            $piece = fread($socket, 4096);
            if ($piece === false || $piece === '') {
                // A wait that ran out comes round again; anything else is the end of the connection.
                if (stream_get_meta_data($socket)['timed_out']) {
                    continue;
                }
                throw new SmtpException('Connection lost reading response', 0, $response);
            }
            $this->sockets[$id][3] .= $piece;
            $idleUntil = microtime(true) + $readSeconds;
        }
        // The waits above were short ones: what follows (a write, the TLS handshake) has the read timeout again.
        stream_set_timeout($socket, max(1, (int) ceil(min($this->sockets[$id][0] - microtime(true), $this->sockets[$id][1]))));

        $code = (int) substr($response, 0, 3);
        if ($code !== $expectedCode) {
            throw new SmtpException("Expected {$expectedCode}, got {$code}: {$response}", $code, $response);
        }

        return $response;
    }

    /** The next whole line read from the socket and not yet taken; one without an end is cut at 4095 bytes, as fgets() cut it. */
    private function line(int $id): ?string
    {
        $buffer = $this->sockets[$id][3];
        $end = strpos($buffer, "\n");
        if ($end === false) {
            if (strlen($buffer) < 4095) {
                return null;
            }
            $end = 4094;
        }
        $this->sockets[$id][3] = substr($buffer, $end + 1);

        return substr($buffer, 0, $end + 1);
    }

    /**
     * In SMTP a 4xx reply is temporary (greylisting answers 450/451) and a 5xx
     * one permanent; 0 is a lost connection. The shared error codes say the
     * opposite for HTTP providers, which is how greylisted mail failed for
     * good and a 554 rejection was retried.
     */
    /**
     * The name EHLO announces: this client's (it sent the server's own name,
     * MAIL_HOST). A host name that is not a full domain (a container's hex id)
     * is refused by strict servers, so it is then the address literal of the
     * local end of the connection.
     *
     * @param resource $socket
     */
    private static function clientName($socket): string
    {
        $name = gethostname();
        if (is_string($name) && self::isDomain($name)) {
            return $name;
        }
        $local = stream_socket_get_name($socket, false);
        $ip = is_string($local) ? preg_replace('/:\d+$/', '', $local) : null;
        if (is_string($ip) && filter_var(trim($ip, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return '[IPv6:' . trim($ip, '[]') . ']';
        }

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? "[{$ip}]" : '[127.0.0.1]';
    }

    /** The message with every non-ASCII domain in its ASCII form, when ext-intl can make one. */
    private static function withAsciiDomains(PreparedMailMessage $message): PreparedMailMessage
    {
        if (!function_exists('idn_to_ascii') || self::nonAsciiAddresses($message) === []) {
            return $message;
        }
        $ascii = static function (MailRecipient $r): MailRecipient {
            $at = strrpos($r->email, '@');
            if ($at === false || preg_match('/[^\x00-\x7F]/', substr($r->email, $at + 1)) !== 1) {
                return $r;
            }
            $domain = idn_to_ascii(substr($r->email, $at + 1), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            return $domain === false ? $r : new MailRecipient(substr($r->email, 0, $at + 1) . $domain, $r->name);
        };
        $copy = clone $message;
        $copy->from = $ascii($message->from);
        $copy->replyTo = $message->replyTo === null ? null : $ascii($message->replyTo);
        $copy->to = array_map($ascii, $message->to);
        $copy->cc = array_map($ascii, $message->cc);
        $copy->bcc = array_map($ascii, $message->bcc);

        return $copy;
    }

    /** @return list<string> every address of the message that is not plain ASCII */
    private static function nonAsciiAddresses(PreparedMailMessage $message): array
    {
        $addresses = array_map(
            static fn (MailRecipient $r): string => $r->email,
            [$message->from, ...($message->replyTo === null ? [] : [$message->replyTo]), ...$message->to, ...$message->cc, ...$message->bcc],
        );

        return array_values(array_unique(array_filter($addresses, static fn (string $a): bool => preg_match('/[^\x00-\x7F]/', $a) === 1)));
    }

    /** A fully qualified domain name: dot-separated labels, a letters-only last one. */
    public static function isDomain(string $name): bool
    {
        return preg_match('/^(?=.{1,253}$)([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/', $name) === 1;
    }

    /**
     * This machine, or a one-word host (a compose service on the same
     * network) — reached at an address that is not public. A one-word name
     * alone proved nothing: a resolver's search domain can turn `smtp` into
     * a server across the internet, and the password went to it in plain text.
     *
     * @param string $peer the connected address, "ip:port" or "[ip]:port"
     */
    public static function isLocalRelay(string $host, string $peer): bool
    {
        $host = strtolower(trim($host, '[] '));
        $named = in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            || (filter_var($host, FILTER_VALIDATE_IP) === false && !str_contains($host, '.'));
        $colon = strrpos($peer, ':');
        $ip = trim($colon === false ? $peer : substr($peer, 0, $colon), '[]');

        // Loopback, private and link-local addresses fail the public check.
        return $named
            && filter_var($ip, FILTER_VALIDATE_IP) !== false
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function plaintextAuthAllowed(): bool
    {
        return in_array(strtolower(trim((string) Environment::getEnvValue('MAIL_ALLOW_PLAINTEXT_AUTH', ''))), ['1', 'true', 'yes', 'on'], true);
    }

    /** PLAIN when the EHLO reply offers PLAIN and not LOGIN, LOGIN otherwise. */
    public static function authMechanism(string $ehloReply): string
    {
        preg_match_all('/^250[ -]AUTH[ =](.*)$/mi', $ehloReply, $m);
        $offered = [];
        foreach ($m[1] as $line) {
            $offered = [...$offered, ...(preg_split('/\s+/', strtoupper(trim($line))) ?: [])];
        }

        return in_array('PLAIN', $offered, true) && !in_array('LOGIN', $offered, true) ? 'PLAIN' : 'LOGIN';
    }

    public static function isTemporary(int $smtpCode): bool
    {
        return $smtpCode === 0 || ($smtpCode >= 400 && $smtpCode < 500);
    }

    private function classifySmtpError(SmtpException $e): MailErrorCode
    {
        $code = $e->smtpCode;

        if ($code === 0) {
            return MailErrorCode::NetworkError;
        }

        if ($code === 421) {
            return MailErrorCode::RateLimited;
        }

        if ($code === 535 || $code === 534) {
            return MailErrorCode::AuthError;
        }

        if ($code >= 550 && $code <= 553) {
            return MailErrorCode::InvalidRecipient;
        }

        if ($code >= 400 && $code < 500) {
            return MailErrorCode::Provider4xx;
        }

        if ($code >= 500) {
            return MailErrorCode::Provider5xx;
        }

        return MailErrorCode::UnknownTransportError;
    }
}
