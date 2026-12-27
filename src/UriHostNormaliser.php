<?php

declare(strict_types=1);

namespace Waffle\Commons\Http;

use InvalidArgumentException;
use Waffle\Commons\Utils\Http\NumericHost;

/**
 * Validates and normalises the host of a {@see Uri}.
 *
 * RFC 3986 section 3.2.2: a host is an IP literal in brackets or a registered name
 * (unreserved, sub-delims, percent-encoded or non-ASCII octets). Anything else, such
 * as `/ ? # @ \ :`, whitespace or a control character, is refused.
 *
 * An IP literal is lowercased. A registered name is brought to the one form an HTTP
 * client resolves, the way cURL does: percent-decoding first, then an internationalised
 * name to its ASCII form (IDNA2008 with the UTS #46 mapping, nontransitional), then
 * lowercase. So `Uri::getHost()` is the host a client contacts when it is given the
 * string form of the URI. A name that ends in a number, such as `127.1` or `2130706433`,
 * is refused unless it is a dotted-quad IPv4 address: a client would contact an address
 * the name does not show.
 *
 * @internal
 */
final readonly class UriHostNormaliser
{
    /**
     * An RFC 3986 host: a bracketed IP literal, or a registered name (possibly empty).
     */
    private const string HOST_PATTERN = '/^(?:\[[a-zA-Z0-9\-\._~!\$&\'\(\)\*\+,;=:%]+\]|[a-zA-Z0-9\-\._~!\$&\'\(\)\*\+,;=%\x80-\xFF]*)$/D';

    /**
     * A normalised registered name: lowercase ASCII unreserved and sub-delims only,
     * with no percent-encoding left.
     */
    private const string NORMALISED_REG_NAME_PATTERN = '/^[a-z0-9\-\._~!\$&\'\(\)\*\+,;=]*$/D';

    /**
     * @throws InvalidArgumentException For an invalid host, or one without a safe normalised form.
     */
    public static function normalise(string $host): string
    {
        if (1 !== preg_match(self::HOST_PATTERN, $host)) {
            throw new InvalidArgumentException('Invalid URI host; it must be an RFC 3986 host.');
        }

        if (str_starts_with($host, '[')) {
            return strtolower($host);
        }

        return self::normaliseRegName($host);
    }

    /**
     * The result must be plain ASCII unreserved or sub-delims characters: a name whose
     * decoded or converted form holds a delimiter, a control character, a space or a
     * `%` is refused, and so is a non-ASCII name when the intl extension is absent or
     * the conversion fails.
     *
     * @throws InvalidArgumentException When the name has no safe normalised form.
     */
    private static function normaliseRegName(string $host): string
    {
        $name = $host;
        if (str_contains($name, '%')) {
            if (1 === preg_match('/%(?![A-Fa-f0-9]{2})/', $name)) {
                throw new InvalidArgumentException('Invalid URI host; a "%" must start a percent-encoded octet.');
            }
            $name = rawurldecode($name);
        }

        if (1 === preg_match('/[\x80-\xFF]/', $name)) {
            $name = self::toAsciiName($name);
        }

        $name = strtolower($name);
        if (1 !== preg_match(self::NORMALISED_REG_NAME_PATTERN, $name)) {
            throw new InvalidArgumentException('Invalid URI host; its normalised form is not a valid host.');
        }

        if (NumericHost::isShorthand($name)) {
            throw new InvalidArgumentException('Invalid URI host; a numeric host must be a dotted-quad IPv4 address.');
        }

        return $name;
    }

    /**
     * Converts an internationalised name to ASCII (punycode labels).
     *
     * @throws InvalidArgumentException When intl is absent or the name cannot be converted.
     */
    private static function toAsciiName(string $name): string
    {
        if (!function_exists('idn_to_ascii')) {
            throw new InvalidArgumentException('Invalid URI host; a non-ASCII host needs the intl extension.');
        }

        $ascii = idn_to_ascii(
            $name,
            IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ,
            INTL_IDNA_VARIANT_UTS46,
        );
        if (false === $ascii) {
            throw new InvalidArgumentException('Invalid URI host; it is not a valid internationalised name.');
        }

        return $ascii;
    }
}
