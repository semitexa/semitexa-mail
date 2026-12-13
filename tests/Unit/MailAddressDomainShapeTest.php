<?php

declare(strict_types=1);

namespace Semitexa\Mail\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Mail\Domain\Model\MailAddress;

/**
 * The domain check MailAddress falls back to without the intl extension:
 * the transport then sends a non-ASCII domain as it is, so its shape is all
 * that can be checked.
 */
final class MailAddressDomainShapeTest extends TestCase
{
    #[Test]
    public function a_well_formed_international_domain_has_the_shape(): void
    {
        foreach (['пошта.укр', 'münchen.de', 'é.example', 'a-é.example'] as $domain) {
            self::assertTrue(MailAddress::hasDomainShape($domain), $domain);
        }
    }

    #[Test]
    public function a_label_that_starts_or_ends_with_a_hyphen_is_refused(): void
    {
        foreach (['-é.example', 'é-.example', 'ok.-é', 'ok.é-'] as $domain) {
            self::assertFalse(MailAddress::hasDomainShape($domain), $domain);
        }
    }

    #[Test]
    public function an_empty_label_a_space_or_an_over_long_label_is_refused(): void
    {
        foreach (['é..example', '.é.example', 'é.example.', 'é xample.de', str_repeat('é', 32) . '.de', ''] as $domain) {
            self::assertFalse(MailAddress::hasDomainShape($domain), $domain);
        }
        self::assertTrue(MailAddress::hasDomainShape(str_repeat('é', 31) . '.de'), '62 bytes is one label');
    }
}
