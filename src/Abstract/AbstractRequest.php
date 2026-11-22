<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Abstract;

use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * The request line of a PSR-7 request: method, request target and URI, plus the
 * Host header the URI drives. Shared by the client-side Request and the
 * ServerRequest, so both validate and copy these the same way.
 */
abstract class AbstractRequest extends AbstractMessage implements RequestInterface
{
    private string $method;
    private UriInterface $uri;
    private ?string $requestTarget = null;

    /**
     * @throws InvalidArgumentException When the method is not an RFC 9110 token.
     */
    protected function __construct(string $method, UriInterface $uri)
    {
        $this->method = $this->filterMethod($method);
        $this->uri = $uri;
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

        $new = clone $this;
        $new->requestTarget = $requestTarget;
        return $new;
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
        $new = clone $this;
        $new->method = $this->filterMethod($method);
        return $new;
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
        $new = clone $this;
        $new->uri = $uri;

        if ($preserveHost && $this->hasHeader('Host')) {
            return $new;
        }

        $new->syncHostHeader($uri);
        return $new;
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
     * Sets the Host header from the URI (host, then `:port` when it is not the
     * scheme's default), replacing any Host header whatever its case. A URI
     * without a host leaves the headers unchanged. The value is validated like
     * any other header value.
     *
     * @throws InvalidArgumentException When the derived value is not a valid header value.
     */
    #[WorkerSafe(
        scope: 'per-request-message',
        reason: 'constructor and clone (withUri) Host sync; per-request message, never shared',
    )]
    protected function syncHostHeader(UriInterface $uri): void
    {
        $host = $uri->getHost();
        if ($host === '') {
            return;
        }

        $port = $uri->getPort();
        if (null !== $port) {
            $host .= ':' . $port;
        }

        $value = $this->normalizeHeaderValue($host);
        if (array_key_exists('host', $this->headerNames)) {
            unset($this->headers[$this->headerNames['host']]);
        }

        $this->headerNames['host'] = 'Host';
        $this->headers['Host'] = $value;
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
