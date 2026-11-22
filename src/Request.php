<?php

declare(strict_types=1);

namespace Waffle\Commons\Http;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Waffle\Commons\Http\Abstract\AbstractRequest;

/**
 * PSR-7 Request implementation (Client-side).
 */
final class Request extends AbstractRequest
{
    /**
     * @param string $method HTTP method (an RFC 9110 token).
     * @param UriInterface $uri URI.
     * @throws InvalidArgumentException When the method is not a token or the URI host is not a valid header value.
     */
    public function __construct(string $method, UriInterface $uri)
    {
        parent::__construct($method, $uri);
        $this->body = new Stream('php://temp', 'r+'); // Default empty body

        // PSR-7: during construction, implementations MUST attempt to set the Host header from a provided URI.
        $this->syncHostHeader($uri);
    }
}
