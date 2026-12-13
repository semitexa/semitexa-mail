<?php

declare(strict_types=1);

namespace Semitexa\Mail\Domain\Model;

/**
 * Whether a string is an email address a mail can be sent to.
 *
 * A non-ASCII domain is converted to its ASCII form (IDNA, as the transport
 * converts it) first; the local
 * part may stay Unicode (SMTPUTF8). A dotless domain such as `localhost` or
 * `mailpit` is accepted in every environment: dev mail catchers and the
 * framework's own default sender (noreply@localhost) use one, and whether it
 * delivers is the SMTP server's answer, not a syntax question. An address
 * literal (`user@[10.0.0.1]`) is accepted as filter_var accepts it.
 */
final class MailAddress
{
    /**
     * The first address of the mail that cannot be sent to, named with its
     * role: every to, cc and bcc, the effective from, and a reply-to that is
     * set (null is none; an empty one wrote an empty header).
     */
    public static function firstProblem(MailEnvelope $envelope, string $from, ?string $replyTo): ?string
    {
        $addresses = [];
        foreach (['to' => $envelope->to, 'cc' => $envelope->cc, 'bcc' => $envelope->bcc] as $role => $list) {
            foreach ($list as $recipient) {
                $addresses[] = [$role, $recipient->email];
            }
        }
        $addresses[] = ['from', $from];
        if ($replyTo !== null) {
            $addresses[] = ['reply-to', $replyTo];
        }
        foreach ($addresses as [$role, $address]) {
            $problem = self::problem($address);
            if ($problem !== null) {
                return sprintf("The %s address '%s' cannot be sent to: %s.", $role, $address, $problem);
            }
        }

        return null;
    }

    /** Why $address cannot be sent to, or null when it can. */
    public static function problem(string $address): ?string
    {
        if (trim($address) === '') {
            return 'it is empty';
        }
        $at = strrpos($address, '@');
        if ($at === false || $at === 0 || $at === strlen($address) - 1) {
            return 'it is not an email address';
        }
        $local = substr($address, 0, $at);
        $domain = substr($address, $at + 1);

        if (!str_starts_with($domain, '[') && preg_match('/[^\x00-\x7F]/', $domain) === 1) {
            $ascii = self::asciiDomain($domain);
            if ($ascii === null) {
                return 'its domain is not a valid international domain name';
            }
            $domain = $ascii;
        }
        // filter_var refuses a dotless domain; one valid DNS label is checked as if it had a TLD.
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $domain) === 1) {
            $domain .= '.test';
        }

        return filter_var($local . '@' . $domain, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false
            ? 'it is not an email address'
            : null;
    }

    /**
     * The domain the transport delivers to: the same nontransitional UTS #46
     * conversion as SmtpMailTransport, so `ß` stays `ß` rather than `ss`.
     * Without the intl extension the transport sends the domain as it is, so
     * only its shape is checked here: dot-separated labels with no space,
     * `@` or bracket and no hyphen at either end (not their length, which is
     * the punycode form's), standing in for one valid ASCII domain.
     */
    private static function asciiDomain(string $domain): ?string
    {
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

            return $ascii === false ? null : $ascii;
        }

        return self::hasDomainShape($domain) ? 'idn.test' : null;
    }

    /**
     * A non-ASCII domain's shape, for when intl cannot convert it: each label
     * holds no space, dot, @ or bracket and has no hyphen at either end. Its
     * length is not checked: the 63-octet limit applies to the punycode form,
     * which cannot be computed without intl.
     *
     * @internal public for its test, which runs where intl is installed
     */
    public static function hasDomainShape(string $domain): bool
    {
        foreach (explode('.', $domain) as $label) {
            if (preg_match('/^[^\s.@\[\]\-](?:[^\s.@\[\]]*[^\s.@\[\]\-])?$/u', $label) !== 1) {
                return false;
            }
        }

        return true;
    }
}
