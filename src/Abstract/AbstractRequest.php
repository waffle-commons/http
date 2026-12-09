<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Abstract;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

/**
 * The request line of a PSR-7 request: method, request target and URI, plus the
 * Host header the URI drives. Shared by the client-side Request and the
 * ServerRequest, so both validate and copy these the same way.
 *
 * @internal The shared implementation of Request and ServerRequest, not part of the
 *           public API: do not extend it.
 */
abstract class AbstractRequest extends AbstractMessage implements RequestInterface
{
    private readonly string $method;
    private readonly UriInterface $uri;
    private readonly ?string $requestTarget;

    /**
     * @param array $headers Request headers.
     * @throws InvalidArgumentException When the method is not an RFC 9110 token, or a header is invalid.
     */
    protected function __construct(
        string $method,
        UriInterface $uri,
        array $headers,
        StreamInterface $body,
        string $protocolVersion = '1.1',
    ) {
        parent::__construct($headers, $body, $protocolVersion);
        $this->method = $this->filterMethod($method);
        $this->uri = $uri;
        $this->requestTarget = null;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getRequestTarget(): string
    {
        if (null !== $this->requestTarget) {
            return $this->requestTarget;
        }

        $target = $this->uri->getPath();
        if ($target === '') {
            $target = '/';
        }
        if ($this->uri->getQuery() !== '') {
            $target .= '?' . $this->uri->getQuery();
        }

        return $target;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withRequestTarget(string $requestTarget): static
    {
        // PSR-7 section 3.2.1: the request target must not contain whitespace.
        if (preg_match('/\s/', $requestTarget)) {
            throw new InvalidArgumentException('Invalid request target provided; must not contain whitespace.');
        }

        return clone($this, ['requestTarget' => $requestTarget]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withMethod(string $method): static
    {
        return clone($this, ['method' => $this->filterMethod($method)]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        $new = clone($this, ['uri' => $uri]);

        if ($preserveHost && $this->hasHeader('Host')) {
            return $new;
        }

        $host = $this->hostHeaderValue($uri);
        if (null === $host) {
            return $new;
        }

        return $new->replaceHeader('Host', $this->normalizeHeaderValue($host));
    }

    /**
     * Returns a new instance with the given URI and the Host header preserved.
     * Builder-pattern alternative to withUri($uri, true).
     */
    public function withUriPreservingHost(UriInterface $uri): static
    {
        return $this->withUri($uri, true);
    }

    /**
     * The Host header value a URI sets: its host, then `:port` when the port is not
     * the scheme's default; null for a URI without a host (the headers stay as they are).
     */
    protected function hostHeaderValue(UriInterface $uri): ?string
    {
        $host = $uri->getHost();
        if ($host === '') {
            return null;
        }

        $port = $uri->getPort();

        return null === $port ? $host : $host . ':' . $port;
    }

    /**
     * Validates an HTTP request method: an RFC 9110 token (section 9.1), case kept.
     *
     * A method that is not a token (whitespace, CR, LF, a separator, an empty string)
     * would let the request line be split on the wire, so it is refused.
     *
     * @throws InvalidArgumentException
     */
    private function filterMethod(string $method): string
    {
        if (1 !== preg_match('/^[a-zA-Z0-9!#$%&\'*+.^_`|~-]+$/D', $method)) {
            throw new InvalidArgumentException('Invalid HTTP method; it must be an RFC 9110 token.');
        }

        return $method;
    }
}
