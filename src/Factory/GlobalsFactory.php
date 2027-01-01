<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Factory;

use Closure;
use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Waffle\Commons\Contracts\Http\GlobalsFactoryInterface;
use Waffle\Commons\Http\ServerRequest;
use Waffle\Commons\Http\Stream;
use Waffle\Commons\Utils\Error\CapturedError;
use Waffle\Commons\Utils\Error\ErrorCapture;
use Waffle\Commons\Utils\Http\RequestBodyError;

/**
 * Creates a ServerRequestInterface (PSR-7) instance from PHP superglobals.
 *
 * This factory is specific to the Waffle framework's bootstrap process.
 *
 * Trusted-host enforcement is NOT performed here. Per RFC-003 §3.2 (Alpha 6 P0),
 * Host Header Injection is rejected by `Waffle\Commons\Pipeline\Middleware\TrustedHostMiddleware`
 * which sits between ErrorHandlerMiddleware and CoreRoutingMiddleware in the PSR-15 stack.
 *
 * A JSON body is decoded here, before the pipeline, so before anything knows who sent it: only up to a length and a
 * depth, past which the body is left unparsed and reported ({@see RequestBodyError}).
 */
class GlobalsFactory implements GlobalsFactoryInterface
{
    /**
     * The request attribute that reports a body the factory did not parse. It is
     * absent when the body parsed or was empty, so a `null` parsed body without it
     * keeps meaning "no body content" (PSR-7).
     */
    public const string BODY_ERROR_ATTRIBUTE = RequestBodyError::ATTRIBUTE;

    /**
     * The {@see self::BODY_ERROR_ATTRIBUTE} value for a JSON body that is not valid JSON, or nests too deeply.
     */
    public const string BODY_ERROR_MALFORMED_JSON = RequestBodyError::MALFORMED_JSON;

    /**
     * The {@see self::BODY_ERROR_ATTRIBUTE} value for a JSON body that is too long.
     */
    public const string BODY_ERROR_TOO_LARGE = RequestBodyError::TOO_LARGE;

    /** The longest JSON body decoded by default, in bytes: the serializer's own default. */
    public const int DEFAULT_MAX_JSON_BYTES = 1_048_576;

    /** The deepest JSON nesting decoded by default: the serializer's own default. */
    public const int DEFAULT_MAX_JSON_DEPTH = 64;

    /** The deepest nesting json_decode() accepts. */
    private const int DEEPEST_JSON = 2_147_483_647;

    /** A JSON body is read in pieces of this many bytes, so that reading stops at the limit. */
    private const int READ_LENGTH = 8_192;

    /**
     * @var Closure(): StreamInterface
     */
    private readonly Closure $bodyStreamFactory;

    private readonly UploadedFilesNormalizer $uploadedFilesNormalizer;

    private readonly ServerRequestHeadersMapper $headersMapper;

    private readonly ServerRequestUriMapper $uriMapper;

    /**
     * @param (callable(): StreamInterface)|null $bodyStreamFactory Factory to create a Stream for php://input.
     * @param UploadedFilesNormalizer|null $uploadedFilesNormalizer Normalizes the $_FILES tree (defaults to a fresh
     *        instance). When given explicitly, it is used as-is — $uploadBaseDir below is ignored, since a
     *        caller-supplied normalizer is assumed to already be fully configured.
     * @param ServerRequestHeadersMapper|null $headersMapper Maps $_SERVER into the PSR-7 header set (defaults to a fresh instance).
     * @param ServerRequestUriMapper|null $uriMapper Reconstructs the PSR-7 URI from $_SERVER (defaults to a fresh instance).
     * @param string|null $uploadBaseDir SEC-03: an upload root every `$_FILES`-derived {@see UploadedFile} should
     *        enforce containment against (see {@see UploadedFilesNormalizer}). Only takes effect when
     *        $uploadedFilesNormalizer is left null (the default normalizer is built with it). Created on disk
     *        if it does not already exist — {@see \Waffle\Commons\Utils\Assert::within()} requires the base to
     *        be resolvable.
     * @param int $maxJsonBytes The longest JSON body decoded, in bytes: at least 1.
     * @param int $maxJsonDepth The deepest JSON nesting decoded, from 1 to json_decode()'s own limit. It counts the
     *        innermost value too, as json_decode() does: 64 fits 63 nested lists or objects.
     *
     * @throws InvalidArgumentException When a JSON limit is out of range.
     */
    public function __construct(
        ?callable $bodyStreamFactory = null,
        ?UploadedFilesNormalizer $uploadedFilesNormalizer = null,
        ?ServerRequestHeadersMapper $headersMapper = null,
        ?ServerRequestUriMapper $uriMapper = null,
        ?string $uploadBaseDir = null,
        private readonly int $maxJsonBytes = self::DEFAULT_MAX_JSON_BYTES,
        private readonly int $maxJsonDepth = self::DEFAULT_MAX_JSON_DEPTH,
    ) {
        self::assertJsonLimits($maxJsonBytes, $maxJsonDepth);

        // Provides a default factory if none is given
        $this->bodyStreamFactory = null !== $bodyStreamFactory
            ? $bodyStreamFactory(...)
            : static function (): Stream {
                $resource = fopen('php://input', mode: 'r');
                if (false === $resource) {
                    throw new RuntimeException('Failed to open php://input stream.');
                }
                assert(is_resource($resource), description: 'fopen must return a resource after false check.');
                return new Stream($resource);
            };
        $this->uploadedFilesNormalizer =
            $uploadedFilesNormalizer ?? new UploadedFilesNormalizer($this->ensureUploadBaseDir($uploadBaseDir));
        $this->headersMapper = $headersMapper ?? new ServerRequestHeadersMapper();
        $this->uriMapper = $uriMapper ?? new ServerRequestUriMapper();
    }

    /**
     * Checked at boot: a byte limit of 0 would refuse every body, and json_decode() throws a ValueError for each
     * request when its depth is out of range.
     *
     * @throws InvalidArgumentException
     */
    private static function assertJsonLimits(int $maxBytes, int $maxDepth): void
    {
        if ($maxBytes < 1) {
            throw new InvalidArgumentException(sprintf(
                "The request factory's maxJsonBytes must be at least 1, %d given.",
                $maxBytes,
            ));
        }

        if ($maxDepth < 1 || $maxDepth > self::DEEPEST_JSON) {
            throw new InvalidArgumentException(sprintf(
                "The request factory's maxJsonDepth must be between 1 and %d, %d given.",
                self::DEEPEST_JSON,
                $maxDepth,
            ));
        }
    }

    /**
     * Creates $uploadBaseDir on disk when it does not already exist, so a
     * boot-time-configured upload root is always ready for
     * {@see \Waffle\Commons\Utils\Assert::within()} (which requires an
     * existing, `realpath()`-resolvable base) the first time an upload lands
     * — no separate provisioning step for the app to remember.
     */
    private function ensureUploadBaseDir(?string $uploadBaseDir): ?string
    {
        if ($uploadBaseDir === null) {
            return null;
        }

        // Race-safe and fail-fast. Discarding mkdir()'s result meant a failed
        // or concurrent creation was swallowed here and resurfaced much later,
        // on the first upload, as "Base directory does not exist" from
        // Assert::within() — an error that names the symptom and hides the
        // cause. The second is_dir() covers the benign race where a parallel
        // worker created the directory between the check and the call.
        if (!is_dir($uploadBaseDir)) {
            [$created, $error] = self::createDirectory($uploadBaseDir);
            if (!$created && !is_dir($uploadBaseDir)) {
                // mkdir()'s own warning ("mkdir(): Permission denied") names the cause, never the path.
                throw new RuntimeException(sprintf(
                    'Upload base directory "%s" does not exist and could not be created%s.',
                    $uploadBaseDir,
                    $error === null ? '' : ': ' . $error->message,
                ));
            }
        }

        return $uploadBaseDir;
    }

    /**
     * mkdir() without its E_WARNING and without the `@` operator (POLICY-05, as in
     * `FileCache::attempt()`). Workers that boot together race to create the same
     * directory: the loser's mkdir() returns false AND emits "mkdir(): File exists",
     * which reached the logs on every concurrent boot. The scoped handler turns
     * that warning into the boolean result (utils' `ErrorCapture`); the caller's is_dir() re-check
     * decides, so a directory that really could not be created still throws, with the warning's reason.
     *
     * @return array{0: bool, 1: ?CapturedError} Whether mkdir() succeeded, and the warning it raised.
     */
    private static function createDirectory(string $path): array
    {
        return ErrorCapture::run(static fn(): bool => mkdir($path, 0o775, true));
    }

    /**
     * Creates a ServerRequest from PHP superglobals.
     *
     * @return ServerRequestInterface
     */
    #[\Override]
    #[WorkerSafe(
        reason: 'the single superglobal boundary (AGENTS.md section 2): FrankenPHP repopulates the superglobals for every request and they are read at call time into locals',
    )]
    public function createFromGlobals(): ServerRequestInterface
    {
        /** @var array<string, string> $server The CGI/SAPI server parameters; values are strings. */
        $server = $_SERVER;

        // Method, URI, Headers, Body, Version
        $method = $server['REQUEST_METHOD'] ?? 'GET';
        $uri = $this->uriMapper->map($server);
        $headers = $this->headersMapper->map($server);
        $body = ($this->bodyStreamFactory)(); // Creates the body stream
        $protocol = str_replace(search: 'HTTP/', replace: '', subject: $server['SERVER_PROTOCOL'] ?? '1.1');

        // ServerRequest-specific parameters
        $cookies = $_COOKIE;
        $queryParams = $_GET;
        $uploadedFiles = $this->createUploadedFilesFromGlobals();
        // Parsed body (depends on method and Content-Type). A JSON body that is malformed or past
        // the limits leaves it null, like an empty body, and is reported by the body-error attribute.
        [$parsedBody, $bodyError] = $this->parseBody($method, $headers, $body);

        $request = new ServerRequest(
            $method,
            $uri,
            $headers,
            $body,
            $protocol,
            $server,
            $cookies,
            $queryParams,
            $parsedBody,
            $uploadedFiles,
        );

        return null === $bodyError ? $request : $request->withAttribute(self::BODY_ERROR_ATTRIBUTE, $bodyError);
    }

    /**
     * The parsed body (e.g., $_POST or decoded JSON), and the error to report when a body was not decoded.
     *
     * Dispatches to a per-content-type helper so the top-level method stays a
     * flat decision table (Beta-1 hardening: reduce cyclomatic complexity per
     * Roadmap §1.5).
     *
     * @param array<string, string> $headers
     * @return array{0: array|null, 1: string|null}
     */
    #[WorkerSafe(
        reason: 'the single superglobal boundary (AGENTS.md section 2): $_POST is read at call time for the request being built',
    )]
    private function parseBody(string $method, array $headers, StreamInterface $body): array
    {
        if ('POST' !== $method) {
            return [null, null];
        }

        $mime = $this->extractMimeType($headers);

        if ($this->isFormPostMime($mime)) {
            return [$_POST, null];
        }

        if ('application/json' === $mime) {
            return $this->parseJsonBody($body);
        }

        return [null, null];
    }

    /**
     * Extracts the bare MIME type from a Content-Type header value
     * (strips charset, boundary, and any other parameters).
     *
     * @param array<string, string> $headers
     */
    private function extractMimeType(array $headers): string
    {
        $contentType = $headers['content-type'] ?? '';
        $parts = explode(separator: ';', string: $contentType);
        return mb_trim(strtolower($parts[0]));
    }

    /**
     * @return bool Whether the MIME type belongs to the form-POST family
     *              (urlencoded or multipart) — both bodies are parsed into $_POST.
     */
    private function isFormPostMime(string $mime): bool
    {
        return $mime === 'application/x-www-form-urlencoded' || $mime === 'multipart/form-data';
    }

    /**
     * Decodes a JSON request body into an array: `null` for an empty body or a scalar/null
     * payload. A body that is too long, too deep or malformed is not those: its error comes
     * with it. A failure to read the body propagates, so it is not mistaken for "no body".
     *
     * @return array{0: array|null, 1: string|null}
     */
    private function parseJsonBody(StreamInterface $body): array
    {
        $json = $this->readJson($body);
        if ($json === '') {
            return [null, null];
        }

        if (strlen($json) > $this->maxJsonBytes) {
            return [null, self::BODY_ERROR_TOO_LARGE];
        }

        // No JSON_THROW_ON_ERROR: the exception json_decode() throws would hold the whole body in its trace.
        $decoded = json_decode(json: $json, associative: true, depth: $this->maxJsonDepth);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [null, self::BODY_ERROR_MALFORMED_JSON];
        }

        return [is_array($decoded) ? $decoded : null, null];
    }

    /**
     * Reads the body, at most one byte past the limit: enough to know that it is longer. A stream that can seek is
     * then back at its start, so whoever reads the raw body next gets all of it.
     */
    private function readJson(StreamInterface $body): string
    {
        $json = '';
        do {
            $piece = $body->read(min(self::READ_LENGTH, $this->maxJsonBytes + 1 - strlen($json)));
            $json .= $piece;
        } while ($piece !== '' && strlen($json) <= $this->maxJsonBytes);

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $json;
    }

    /**
     * Creates and normalizes the uploaded files structure from $_FILES.
     *
     * @return array<string, UploadedFileInterface>
     */
    #[WorkerSafe(
        reason: 'the single superglobal boundary (AGENTS.md section 2): $_FILES is read at call time for the request being built',
    )]
    private function createUploadedFilesFromGlobals(): array
    {
        return $this->uploadedFilesNormalizer->normalize($_FILES);
    }
}
