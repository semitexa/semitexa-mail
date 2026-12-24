<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Domain\Enum\MailTransportStatus;
use Semitexa\Mail\Domain\Model\MailTransportResult;

/** Whatever a transport was told, the column error_message takes: strict MySQL refuses the whole outcome otherwise. */
final class MailTransportResultTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function words(): iterable
    {
        yield 'none' => [null, null];
        yield 'text' => ['550 Немає такої скриньки', '550 Немає такої скриньки'];
        yield 'bytes of another charset' => ["550 Empf\xE4nger", "550 Empf\u{FFFD}nger"];
        yield 'as long as the column' => [str_repeat('я', 32767) . 'a', str_repeat('я', 32767) . 'a'];
        // Three bytes stand for one that is no text: cut before that, it would not fit after it.
        yield 'too long once it is text' => [str_repeat("\xE4", 65535), str_repeat("\u{FFFD}", 21839) . ' … (truncated)'];
        yield 'cut between letters' => [str_repeat('я', 32768), str_repeat('я', 32759) . ' … (truncated)'];
    }

    #[Test]
    #[DataProvider('words')]
    public function the_error_is_text_that_fits_its_column(?string $said, ?string $kept): void
    {
        $result = new MailTransportResult(status: MailTransportStatus::Failed, errorMessage: $said);

        self::assertSame($kept, $result->errorMessage);
        self::assertLessThanOrEqual(65535, strlen((string) $kept));
    }
}
