<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Abstract;

use InvalidArgumentException;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Abstract implementation of PSR-7 MessageInterface.
 *
 * Provides the common logic for managing protocol version, headers, and body,
 * as shared by Request, ServerRequest, and Response.
 */
abstract class AbstractMessage implements MessageInterface
{
    /** @var string $protocolVersion Protocol version. */
    protected readonly string $protocolVersion;

    /**
     * @var array<string, string> Map of normalized header names to their original casing.
     */
    protected readonly array $headerNames;

    /**
     * @var array<string, string[]> Map of original header names to an array of values.
     */
    protected readonly array $headers;

    /** @var StreamInterface $body Message body. */
    protected readonly StreamInterface $body;

    /**
     * Initialises the shared message fields once, from a subclass constructor.
     *
     * @param array $headers Associative array of headers (validated and normalised).
     * @throws InvalidArgumentException For an invalid header name or value.
     */
    protected function __construct(array $headers, StreamInterface $body, string $protocolVersion = '1.1')
    {
        $this->headers = $this->normalizeHeaders($headers);
        $headerNames = [];
        foreach (array_keys($this->headers) as $name) {
            $headerNames[strtolower($name)] = $name;
        }
        $this->headerNames = $headerNames;
        $this->body = $body;
        $this->protocolVersion = $protocolVersion;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getProtocolVersion(): string
    {
        return $this->protocolVersion;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withProtocolVersion(string $version): MessageInterface
    {
        if (!in_array($version, ['1.0', '1.1', '2.0', '2', '3.0'], strict: true)) {
            throw new InvalidArgumentException(sprintf('Unsupported protocol version "%s".', $version));
        }
        if ($this->protocolVersion === $version) {
            return $this;
        }
        return clone($this, ['protocolVersion' => $version]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function hasHeader(string $name): bool
    {
        return array_key_exists(strtolower($name), $this->headerNames);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getHeader(string $name): array
    {
        $normalizedName = $this->headerNames[strtolower($name)] ?? null;

        if ($normalizedName === null) {
            return [];
        }

        return $this->headers[$normalizedName] ?? [];
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withHeader(string $name, $value): MessageInterface
    {
        $this->validateHeaderName($name);

        return $this->replaceHeader($name, $this->normalizeHeaderValue($value));
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withAddedHeader(string $name, $value): MessageInterface
    {
        $this->validateHeaderName($name);
        $value = $this->normalizeHeaderValue($value);

        $originalName = $this->headerNames[strtolower($name)] ?? null;
        if (null === $originalName) {
            return $this->replaceHeader($name, $value);
        }

        // Merge into the existing header, under its original casing.
        $headers = $this->headers;
        $headers[$originalName] = array_merge($headers[$originalName] ?? [], $value);

        return clone($this, ['headers' => $headers]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withoutHeader(string $name): MessageInterface
    {
        $normalizedName = strtolower($name);
        if (!array_key_exists($normalizedName, $this->headerNames)) {
            return $this; // No change, return same instance
        }

        // Remove header from both maps
        $headerNames = $this->headerNames;
        $headers = $this->headers;
        unset($headers[$headerNames[$normalizedName]], $headerNames[$normalizedName]);

        return clone($this, ['headerNames' => $headerNames, 'headers' => $headers]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getBody(): StreamInterface
    {
        return $this->body;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withBody(StreamInterface $body): MessageInterface
    {
        if ($body === $this->body) {
            return $this; // No change, return same instance
        }
        return clone($this, ['body' => $body]);
    }

    /**
     * Returns a copy with the header set to the given (already validated) values,
     * replacing any header of the same name whatever its case.
     *
     * @param string[] $value
     */
    protected function replaceHeader(string $name, array $value): static
    {
        $normalizedName = strtolower($name);
        $headerNames = $this->headerNames;
        $headers = $this->headers;
        if (array_key_exists($normalizedName, $headerNames)) {
            unset($headers[$headerNames[$normalizedName]]);
        }

        // Store the new case and value
        $headerNames[$normalizedName] = $name;
        $headers[$name] = $value;

        return clone($this, ['headerNames' => $headerNames, 'headers' => $headers]);
    }

    /**
     * Validates a header name.
     *
     * @param string $name
     * @throws InvalidArgumentException
     */
    protected function validateHeaderName(string $name): void
    {
        // Complies with RFC 7230, section 3.2.
        if (1 !== preg_match('/^[a-zA-Z0-9\'`#$%&*+.^~_|-]+$/D', $name)) {
            throw new InvalidArgumentException(sprintf('Invalid header name "%s".', $name));
        }
    }

    /**
     * Normalizes a header value to an array of strings.
     *
     * @param string|string[] $value
     * @return string[]
     * @throws InvalidArgumentException
     */
    protected function normalizeHeaderValue($value): array
    {
        if (!is_array($value)) {
            $value = [$value];
        }

        if ($value === []) {
            throw new InvalidArgumentException('Header value must not be an empty array.');
        }

        $normalized = [];
        foreach ($value as $v) {
            // Validates that each value is scalar or null

            // Validates header value characters (RFC 7230, section 3.2)
            if (1 !== preg_match('/^[ \t\x21-\x7E\x80-\xFF]*$/D', $v)) {
                throw new InvalidArgumentException(sprintf('Invalid header value: "%s".', $v));
            }
            $normalized[] = $v;
        }

        return $normalized;
    }

    /**
     * Normalizes an array of headers: validates each name and value, keeps the casing given.
     *
     * @param array $headers Associative array of headers.
     * @return array<string, string[]> Normalized array of headers.
     */
    protected function normalizeHeaders(array $headers): array
    {
        $normalizedHeaders = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name)) {
                throw new InvalidArgumentException(sprintf(
                    'Header name must be a string, %s provided.',
                    gettype($name),
                ));
            }
            $this->validateHeaderName($name);
            $normalizedHeaders[$name] = $this->normalizeHeaderValue($value);
        }

        return $normalizedHeaders;
    }
}
