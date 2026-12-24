<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Model;

use Semitexa\Core\Support\Str;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;

final readonly class MailTransportResult
{
    /** What a MySQL TEXT column (error_message) holds, in bytes. */
    public const int MAX_ERROR_MESSAGE = 65535;

    private const string TRUNCATED = ' … (truncated)';

    public ?string $errorMessage;

    public function __construct(
        public MailTransportStatus $status,
        public ?string $providerMessageId = null,
        public ?string $providerStatus = null,
        public ?string $errorCode = null,
        ?string $errorMessage = null,
        /** @var array<string, mixed> */
        public array $providerResponse = [],
    ) {
        $this->errorMessage = $errorMessage === null ? null : self::storable($errorMessage);
    }

    /**
     * The other side answers in a charset of its own and at any length. A column that cannot hold
     * the answer refuses the outcome with it: the mail stayed `sending`, and was sent again though
     * the server had it, or asked for again though the server had refused it.
     */
    private static function storable(string $words): string
    {
        $words = Str::utf8($words);
        if (strlen($words) <= self::MAX_ERROR_MESSAGE) {
            return $words;
        }

        // Between letters: a byte 10xxxxxx goes on with one. By hand, because no polyfill has
        // mb_strcut(), and a PHP without it would report a mail the server accepted as failed.
        $end = self::MAX_ERROR_MESSAGE - strlen(self::TRUNCATED);
        while ((ord($words[$end]) & 0b1100_0000) === 0b1000_0000) {
            $end--;
        }

        return substr($words, 0, $end) . self::TRUNCATED;
    }

    /**
     * The warning of an accepted mail, as a log line may carry it. A partial
     * refusal names every refused address and the server's reply to it: those
     * stay on the mail row, and the log says how many. Another transport's
     * warning is said as it is.
     */
    public function warningForLog(): ?string
    {
        if ($this->errorMessage === null) {
            return null;
        }
        $refused = $this->providerResponse['refused_recipients'] ?? null;

        return is_array($refused)
            ? sprintf('%d recipient(s) refused; who and why is on the mail row.', count($refused))
            : $this->errorMessage;
    }
}
