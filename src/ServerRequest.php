<?php

declare(strict_types=1);

namespace Waffle\Commons\Http;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Waffle\Commons\Http\Abstract\AbstractRequest;

/**
 * PSR-7 ServerRequestInterface implementation.
 *
 * @see https://www.php-fig.org/psr/psr-7/#321-psrhttpmessageserverrequestinterface
 */
final class ServerRequest extends AbstractRequest implements ServerRequestInterface
{
    private readonly array $attributes;
    private readonly array $cookieParams;
    private readonly array|object|null $parsedBody;
    private readonly array $queryParams;
    private readonly array $serverParams;
    private readonly array $uploadedFiles;

    /**
     * @param string $method HTTP method.
     * @param UriInterface $uri URI instance.
     * @param array $headers Request headers.
     * @param StreamInterface|resource|string|null $body Request body.
     * @param string $version Protocol version.
     * @param array $serverParams SAPI parameters (typically $_SERVER).
     * @param array $cookieParams Cookies (typically $_COOKIE).
     * @param array $queryParams Query parameters (typically $_GET).
     * @param array|object|null $parsedBody Parsed body (typically $_POST or decoded JSON).
     * @param array $uploadedFiles Uploaded files (typically $_FILES).
     */
    public function __construct(
        string $method,
        UriInterface $uri,
        array $headers = [],
        $body = null,
        string $version = '1.1',
        array $serverParams = [],
        array $cookieParams = [],
        array $queryParams = [],
        array|object|null $parsedBody = null,
        array $uploadedFiles = [],
    ) {
        parent::__construct($method, $uri);
        $this->headers = $this->normalizeHeaders($headers);
        $this->body = $this->createStreamBody($body);
        $this->protocolVersion = $version;
        $this->serverParams = $serverParams;
        $this->cookieParams = $cookieParams;
        $this->queryParams = $queryParams;
        $this->parsedBody = $parsedBody;
        $this->uploadedFiles = $uploadedFiles;
        $this->attributes = [];
    }

    /**
     * Creates a Stream instance for the request body.
     *
     * @param StreamInterface|resource|string|null $body
     * @return StreamInterface
     */
    private function createStreamBody($body): StreamInterface
    {
        if ($body instanceof StreamInterface) {
            return $body;
        }

        if (is_string($body) || null === $body) {
            $resource = fopen(filename: 'php://temp', mode: 'r+');
            if (false === $resource) {
                throw new \RuntimeException('Failed to open php://temp stream.');
            }
            if (is_string($body) && '' !== $body) {
                fwrite(stream: $resource, data: $body);
                fseek(stream: $resource, offset: 0);
            }
            return new Stream($resource);
        }

        if (is_resource($body)) {
            return new Stream($body);
        }

        throw new InvalidArgumentException('Invalid body type; must be string, resource, null, or StreamInterface.');
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getServerParams(): array
    {
        return $this->serverParams;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getCookieParams(): array
    {
        return $this->cookieParams;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withCookieParams(array $cookies): ServerRequestInterface
    {
        return clone($this, ['cookieParams' => $cookies]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getQueryParams(): array
    {
        return $this->queryParams;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withQueryParams(array $query): ServerRequestInterface
    {
        return clone($this, ['queryParams' => $query]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getUploadedFiles(): array
    {
        return $this->uploadedFiles;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withUploadedFiles(array $uploadedFiles): ServerRequestInterface
    {
        // NOTE: Deep validation to ensure array only contains
        // UploadedFileInterface instances could be added here.
        return clone($this, ['uploadedFiles' => $uploadedFiles]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getParsedBody(): array|object|null
    {
        return $this->parsedBody;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withParsedBody(mixed $data): ServerRequestInterface
    {
        // Validates $data type according to PSR-7
        $isValid = $data === null || is_array($data) || is_object($data);
        if (!$isValid) {
            throw new InvalidArgumentException('Parsed body must be an array, object, or null.');
        }
        return clone($this, ['parsedBody' => $data]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getAttribute(string $name, $default = null)
    {
        return $this->attributes[$name] ?? $default;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withAttribute(string $name, $value): ServerRequestInterface
    {
        $attributes = $this->attributes;
        $attributes[$name] = $value;
        return clone($this, ['attributes' => $attributes]);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function withoutAttribute(string $name): ServerRequestInterface
    {
        if (!array_key_exists($name, $this->attributes)) {
            return clone $this; // No need to clone if attribute doesn't exist
        }
        $attributes = $this->attributes;
        unset($attributes[$name]);
        return clone($this, ['attributes' => $attributes]);
    }
}
