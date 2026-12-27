<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Factory;

use Psr\Http\Message\UriInterface;
use Waffle\Commons\Http\Uri;
use Waffle\Commons\Utils\Http\DefaultPort;
use Waffle\Commons\Utils\Http\NumericHost;

/**
 * Reconstructs a PSR-7 {@see UriInterface} from a server-parameters array (`$_SERVER`).
 *
 * Extracted from {@see GlobalsFactory} (CPLX-04) so the URI-assembly concern
 * (scheme detection, host/port splitting) stays small and independently testable.
 * It NEVER reads the superglobal itself — the server array is passed in by the
 * factory (the single allowed reader), honouring the statelessness mandate.
 *
 * The URI is built from validated parts, never from one concatenated string that is
 * parsed again (S-A01-01): the Basic credentials (`PHP_AUTH_*`) never enter it, so they
 * reach no log line that records the URI and cannot move its host or path, and a Host
 * value that is not a host leaves the host empty, which `TrustedHostMiddleware` refuses.
 */
final class ServerRequestUriMapper
{
    /**
     * A host as a client may name it: a name or IPv4 address (letters, digits, `.`, `-`, `_`, `~`), or a
     * bracketed IPv6 literal, with an optional port. Nothing that would end the authority (`/ ? # @ \`), no
     * whitespace or control character.
     */
    private const string HOST = '/^(\[[0-9A-Fa-f]*:[0-9A-Fa-f:.]*\]|[A-Za-z0-9._~-]+)(?::(\d{1,5}))?$/D';

    /**
     * @param array<string, string> $server
     */
    public function map(array $server): UriInterface
    {
        $scheme = $this->detectScheme($server);
        [$host, $port] = $this->extractHostAndPort($server, $scheme);
        $path = explode(separator: '?', string: $server['REQUEST_URI'] ?? '/', limit: 2)[0];
        $isDefault = DefaultPort::isDefault($scheme, $port);

        return new Uri()
            ->withScheme($scheme)
            ->withHost($host)
            ->withPort($host === '' || $isDefault ? null : $port)
            ->withPath($path === '' ? '/' : $path)
            ->withQuery($server['QUERY_STRING'] ?? '');
    }

    /**
     * Detects the request scheme (http or https) from $_SERVER.
     *
     * @param array<string, string> $server
     */
    private function detectScheme(array $server): string
    {
        if (array_key_exists('HTTPS', $server) && ('on' === $server['HTTPS'] || 1 === (int) $server['HTTPS'])) {
            return 'https';
        }
        return 'http';
    }

    /**
     * The host and port the Host header (else SERVER_NAME) names; an empty host when it is not a host.
     *
     * @param array<string, string> $server
     * @return array{0: string, 1: int}
     */
    private function extractHostAndPort(array $server, string $scheme): array
    {
        $raw = $server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost';
        $default = (int) ($server['SERVER_PORT'] ?? DefaultPort::web($scheme));
        $matches = [];

        if (1 !== preg_match(self::HOST, $raw, $matches)) {
            return ['', $default];
        }

        $name = $matches[1] ?? '';
        $given = $matches[2] ?? '';
        $port = $given === '' ? $default : (int) $given;
        if ($port < 1 || $port > 65_535 || NumericHost::isShorthand($name)) {
            return ['', $default];
        }

        return [$name, $port];
    }
}
