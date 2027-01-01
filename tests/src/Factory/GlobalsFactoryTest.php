<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http\Factory;

use InvalidArgumentException;
use phpmock\phpunit\PHPMock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Waffle\Commons\Http\Factory\GlobalsFactory;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Factory\UploadedFilesNormalizer;
use WaffleTests\Commons\Http\AbstractTestCase;

class GlobalsFactoryTest extends AbstractTestCase
{
    use PHPMock;

    private const string FACTORY_NAMESPACE = 'Waffle\Commons\Http\Factory';

    private array $serverBackup;
    private array $getBackup;
    private array $postBackup;
    private array $cookieBackup;
    private array $filesBackup;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        // php-mock: the namespaced fallback must exist BEFORE the first unqualified
        // is_dir() call in the factory namespace, or PHP binds the global for good.
        self::defineFunctionMock(self::FACTORY_NAMESPACE, 'is_dir');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->getBackup = $_GET;
        $this->postBackup = $_POST;
        $this->cookieBackup = $_COOKIE;
        $this->filesBackup = $_FILES;
    }

    #[\Override]
    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_GET = $this->getBackup;
        $_POST = $this->postBackup;
        $_COOKIE = $this->cookieBackup;
        $_FILES = $this->filesBackup;
    }

    private function setGlobals(
        array $server = [],
        array $get = [],
        array $post = [],
        array $cookie = [],
        array $files = [],
    ): void {
        $_SERVER = $server
        + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_HOST' => 'example.com',
        ];
        $_GET = $get;
        $_POST = $post;
        $_COOKIE = $cookie;
        $_FILES = $files;
    }

    public function testCreateFromGlobals(): void
    {
        $this->setGlobals();
        $factory = new GlobalsFactory();
        $request = $factory->createFromGlobals();

        static::assertSame('GET', $request->getMethod());
        static::assertSame('http://example.com/', (string) $request->getUri());
        static::assertSame('1.1', $request->getProtocolVersion());
    }

    public function testCreateWithCustomBodyStreamFactory(): void
    {
        $this->setGlobals();
        $stream = $this->createStub(StreamInterface::class);

        // Test dependency injection for the body stream factory
        $factory = new GlobalsFactory(bodyStreamFactory: static fn() => $stream);
        $request = $factory->createFromGlobals();

        static::assertSame($stream, $request->getBody());
    }

    /**
     * A JSON request body becomes the parsed body; an empty, malformed or scalar one does
     * not, and only a malformed one is reported by the body-error attribute.
     *
     * @return iterable<string, array{string, array<string, int>|null, string|null}>
     */
    public static function jsonBodies(): iterable
    {
        yield 'an object' => ['{"a":1}', ['a' => 1], null];
        yield 'empty' => ['', null, null];
        yield 'malformed' => ['{"a":', null, GlobalsFactory::BODY_ERROR_MALFORMED_JSON];
        yield 'a scalar' => ['42', null, null];
    }

    #[DataProvider('jsonBodies')]
    public function testParsesAJsonBodyOnly(string $json, ?array $expected, ?string $bodyError): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json; charset=utf-8']);
        $stream = new StreamFactory()->createStream($json);
        $stream->rewind();

        $request = new GlobalsFactory(bodyStreamFactory: static fn() => $stream)->createFromGlobals();

        static::assertSame($expected, $request->getParsedBody());
        static::assertSame($bodyError, $request->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE));
    }

    public function testAMalformedJsonBodyIsToldApartFromAnEmptyOne(): void
    {
        static::assertSame([], $this->requestFromJson('')->getAttributes());
        static::assertSame(
            [GlobalsFactory::BODY_ERROR_ATTRIBUTE => GlobalsFactory::BODY_ERROR_MALFORMED_JSON],
            $this->requestFromJson('{"a":')->getAttributes(),
        );
    }

    /** json_decode() counts the innermost value as a level: a limit of 64 fits 63 nested lists. */
    public function testDecodesAJsonBodyDownToItsDepthLimitOnly(): void
    {
        $deepest = $this->requestFromJson(self::nested(GlobalsFactory::DEFAULT_MAX_JSON_DEPTH - 1));
        $deeper = $this->requestFromJson(self::nested(GlobalsFactory::DEFAULT_MAX_JSON_DEPTH));

        static::assertSame(64, GlobalsFactory::DEFAULT_MAX_JSON_DEPTH);
        static::assertIsArray($deepest->getParsedBody());
        static::assertNull($deepest->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE));
        static::assertNull($deeper->getParsedBody());
        static::assertSame(
            GlobalsFactory::BODY_ERROR_MALFORMED_JSON,
            $deeper->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE),
        );
    }

    public function testDecodesAJsonBodyUpToItsByteLimitOnly(): void
    {
        $longest = '{"a":"' . str_repeat('x', times: GlobalsFactory::DEFAULT_MAX_JSON_BYTES - 8) . '"}';

        $fits = $this->requestFromJson($longest);
        $longer = $this->requestFromJson($longest . ' ');

        static::assertSame(1_048_576, strlen($longest));
        static::assertIsArray($fits->getParsedBody());
        static::assertNull($fits->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE));
        static::assertNull($longer->getParsedBody());
        static::assertSame(
            GlobalsFactory::BODY_ERROR_TOO_LARGE,
            $longer->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE),
        );
    }

    public function testTheLimitsAreTheApplicationsToSet(): void
    {
        $limited = $this->requestFromJson('{"a":[1]}', maxJsonBytes: 9, maxJsonDepth: 3);
        $tooLong = $this->requestFromJson('{"a":[1]}', maxJsonBytes: 8, maxJsonDepth: 3);
        $tooDeep = $this->requestFromJson('{"a":[1]}', maxJsonBytes: 9, maxJsonDepth: 2);

        static::assertSame(['a' => [1]], $limited->getParsedBody());
        static::assertSame('too_large', $tooLong->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE));
        static::assertSame('malformed_json', $tooDeep->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE));
    }

    /** A body without an end is read one byte past the limit, never whole. */
    public function testStopsReadingAJsonBodyPastItsByteLimit(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $served = 0;
        $endless = $this->createStub(StreamInterface::class);
        $endless
            ->method('read')
            ->willReturnCallback(static function (int $length) use (&$served): string {
                $served += $length;
                return str_repeat('x', times: max(0, $length));
            });

        $request = new GlobalsFactory(
            bodyStreamFactory: static fn() => $endless,
            maxJsonBytes: 20_000,
        )->createFromGlobals();

        static::assertSame(20_001, $served);
        static::assertNull($request->getParsedBody());
        static::assertSame(
            GlobalsFactory::BODY_ERROR_TOO_LARGE,
            $request->getAttribute(GlobalsFactory::BODY_ERROR_ATTRIBUTE),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function readBodies(): iterable
    {
        yield 'parsed' => ['{"a":1}'];
        yield 'malformed' => ['{"a":'];
        yield 'too long' => ['{"a":"' . str_repeat('x', times: 40) . '"}'];
    }

    #[DataProvider('readBodies')]
    public function testLeavesTheRawBodyAtItsStart(string $json): void
    {
        static::assertSame($json, $this->requestFromJson($json, maxJsonBytes: 20)->getBody()->getContents());
    }

    /** @return iterable<string, array{int, int, string}> */
    public static function impossibleLimits(): iterable
    {
        yield 'no byte' => [0, 64, 'maxJsonBytes must be at least 1, 0 given'];
        yield 'no depth' => [1, 0, 'maxJsonDepth must be between 1 and 2147483647, 0 given'];
        yield 'deeper than json_decode() goes' => [
            1,
            2_147_483_648,
            'maxJsonDepth must be between 1 and 2147483647, 2147483648 given',
        ];
    }

    #[DataProvider('impossibleLimits')]
    public function testALimitThatWouldFailEveryBodyIsRefusedAtConstruction(
        int $maxJsonBytes,
        int $maxJsonDepth,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new GlobalsFactory(maxJsonBytes: $maxJsonBytes, maxJsonDepth: $maxJsonDepth);
    }

    /** @param non-negative-int $depth */
    private static function nested(int $depth): string
    {
        return str_repeat('[', times: $depth) . str_repeat(']', times: $depth);
    }

    private function requestFromJson(
        string $json,
        int $maxJsonBytes = GlobalsFactory::DEFAULT_MAX_JSON_BYTES,
        int $maxJsonDepth = GlobalsFactory::DEFAULT_MAX_JSON_DEPTH,
    ): ServerRequestInterface {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $stream = new StreamFactory()->createStream($json);
        $stream->rewind();

        return new GlobalsFactory(
            bodyStreamFactory: static fn() => $stream,
            maxJsonBytes: $maxJsonBytes,
            maxJsonDepth: $maxJsonDepth,
        )->createFromGlobals();
    }

    public function testABodyReadFailureIsNotTakenForAnEmptyJsonBody(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('read')->willThrowException(new RuntimeException('read failed'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('read failed');

        new GlobalsFactory(bodyStreamFactory: static fn() => $stream)->createFromGlobals();
    }

    public function testAuthorizationHeaderFromGlobals(): void
    {
        $this->setGlobals(server: ['HTTP_AUTHORIZATION' => 'Bearer 12345']);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('Bearer 12345', $request->getHeaderLine('Authorization'));
    }

    public function testAuthorizationHeaderFromRedirectGlobals(): void
    {
        $this->setGlobals(server: ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer 67890']);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('Bearer 67890', $request->getHeaderLine('Authorization'));
    }

    public function testBasicAuthCredentials(): void
    {
        $this->setGlobals(server: [
            'PHP_AUTH_USER' => 'waffle',
            'PHP_AUTH_PW' => 'secret',
        ]);
        $request = new GlobalsFactory()->createFromGlobals();
        // S-A01-01: the credentials reach authentication through the Authorization header, never the URI.
        static::assertSame('', $request->getUri()->getUserInfo());
        static::assertStringNotContainsString('secret', (string) $request->getUri());
        static::assertSame('Basic ' . base64_encode('waffle:secret'), $request->getHeaderLine('Authorization'));
    }

    public function testUriWithPort(): void
    {
        $this->setGlobals(server: [
            'HTTP_HOST' => 'example.com:8080',
            'SERVER_PORT' => 8080,
        ]);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('http://example.com:8080/', (string) $request->getUri());
        static::assertSame(8080, $request->getUri()->getPort());
    }

    public function testUriWithQueryStringInRequestUri(): void
    {
        $this->setGlobals(server: [
            'REQUEST_URI' => '/path?foo=bar&baz=qux',
            'QUERY_STRING' => 'foo=bar&baz=qux',
        ]);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('http://example.com/path?foo=bar&baz=qux', (string) $request->getUri());
        static::assertSame('foo=bar&baz=qux', $request->getUri()->getQuery());
    }

    public function testParsedBodyFromPost(): void
    {
        $this->setGlobals(server: [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ], post: ['foo' => 'bar']);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame(['foo' => 'bar'], $request->getParsedBody());
    }

    public function testCookieParams(): void
    {
        $this->setGlobals(cookie: ['theme' => 'dark', 'session_id' => '123']);
        $request = new GlobalsFactory()->createFromGlobals();

        static::assertSame(['theme' => 'dark', 'session_id' => '123'], $request->getCookieParams());
    }

    public function testServerParams(): void
    {
        $this->setGlobals(server: ['CUSTOM_SERVER_VAR' => 'waffle_test']);
        $request = new GlobalsFactory()->createFromGlobals();

        $serverParams = $request->getServerParams();
        static::assertArrayHasKey('CUSTOM_SERVER_VAR', $serverParams);
        static::assertSame('waffle_test', $serverParams['CUSTOM_SERVER_VAR']);
    }

    public function testProtocolVersionParsing(): void
    {
        $this->setGlobals(server: ['SERVER_PROTOCOL' => 'HTTP/2.0']);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('2.0', $request->getProtocolVersion());

        $this->setGlobals(server: ['SERVER_PROTOCOL' => 'HTTP/1.0']);
        $request = new GlobalsFactory()->createFromGlobals();
        static::assertSame('1.0', $request->getProtocolVersion());
    }

    public function testCustomHeadersParsing(): void
    {
        $this->setGlobals(server: [
            'HTTP_X_CUSTOM_HEADER' => 'custom-value',
            'HTTP_CONTENT_TYPE' => 'application/json', // Should be ignored/handled as Content-Type
        ]);
        $request = new GlobalsFactory()->createFromGlobals();

        static::assertSame('custom-value', $request->getHeaderLine('X-Custom-Header'));
    }

    public function testUploadedFiles(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data'], files: [
            'file' => [
                'name' => 'test.txt',
                'type' => 'text/plain',
                'tmp_name' => '/tmp/phpYcfZnq',
                'error' => 0,
                'size' => 123,
            ],
        ]);
        $request = new GlobalsFactory()->createFromGlobals();
        $files = $request->getUploadedFiles();

        static::assertArrayHasKey('file', $files);
        $uploadedFile = $files['file'];
        static::assertInstanceOf(UploadedFileInterface::class, $uploadedFile);
        static::assertSame('test.txt', $uploadedFile->getClientFilename());
    }

    #[WithoutErrorHandler]
    public function testNestedUploadedFiles(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data'], files: [
            'files' => [
                'name' => ['a.txt', 'b.txt'],
                'type' => ['text/plain', 'text/plain'],
                'tmp_name' => ['/tmp/php1', '/tmp/php2'],
                'error' => [0, 0],
                'size' => [10, 20],
            ],
        ]);
        $request = new GlobalsFactory()->createFromGlobals();
        $files = $request->getUploadedFiles();

        static::assertArrayHasKey('files', $files);
        $nestedFiles = $files['files'];
        static::assertIsArray($nestedFiles);
        static::assertCount(2, $nestedFiles);
        static::assertInstanceOf(UploadedFileInterface::class, $nestedFiles[0]);
        static::assertSame('a.txt', $nestedFiles[0]->getClientFilename());
    }

    public function testUploadBaseDirIsCreatedWhenMissingAndReachesUploadedFiles(): void
    {
        // SEC-03 (Beta6 audit): the whole point of $uploadBaseDir is that a
        // real deployment doesn't have to remember a separate provisioning
        // step — the directory must exist by the time an upload lands, and
        // the resulting UploadedFile must actually enforce containment
        // against it (not just accept the option and ignore it).
        $baseDir = sys_get_temp_dir() . '/wfl_globals_base_' . uniqid();
        $outsideDir = sys_get_temp_dir() . '/wfl_globals_outside_' . uniqid();
        mkdir($outsideDir);
        self::assertDirectoryDoesNotExist($baseDir);

        try {
            $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data'], files: [
                'file' => [
                    'name' => 'test.txt',
                    'type' => 'text/plain',
                    'tmp_name' => '/tmp/phpYcfZnq',
                    'error' => 0,
                    'size' => 123,
                ],
            ]);

            $factory = new GlobalsFactory(uploadBaseDir: $baseDir);
            self::assertDirectoryExists($baseDir);

            $request = $factory->createFromGlobals();
            $uploadedFile = $request->getUploadedFiles()['file'];
            static::assertInstanceOf(UploadedFileInterface::class, $uploadedFile);

            $this->expectException(InvalidArgumentException::class);
            $uploadedFile->moveTo($outsideDir . '/escaped.txt');
        } finally {
            rmdir($baseDir);
            rmdir($outsideDir);
        }
    }

    public function testUploadBaseDirIsIgnoredWhenACustomNormalizerIsSupplied(): void
    {
        // A caller-supplied UploadedFilesNormalizer is assumed to already be
        // fully configured — $uploadBaseDir must not override it (and, since
        // it's never consumed in that branch, must not create the directory
        // either).
        $baseDir = sys_get_temp_dir() . '/wfl_globals_unused_base_' . uniqid();

        new GlobalsFactory(uploadedFilesNormalizer: new UploadedFilesNormalizer(), uploadBaseDir: $baseDir);

        self::assertDirectoryDoesNotExist($baseDir);
    }

    public function testUploadBaseDirCreationRaceLostToAnotherWorkerIsSilent(): void
    {
        // Workers booting together race to create the same upload root. The
        // loser's mkdir() fails with "File exists" — a warning that used to
        // reach the logs on every concurrent boot. Replay that interleaving:
        // is_dir() says "missing", another worker creates it, then mkdir() runs.
        // failOnWarning (phpunit.xml) turns any escaped warning into a failure.
        $baseDir = sys_get_temp_dir() . '/wfl_globals_race_' . uniqid();
        mkdir($baseDir);

        $isDir = $this->getFunctionMock(self::FACTORY_NAMESPACE, 'is_dir');
        $isDir->expects($this->exactly(2))->willReturnOnConsecutiveCalls(false, true);

        try {
            new GlobalsFactory(uploadBaseDir: $baseDir);
            self::assertDirectoryExists($baseDir);
        } finally {
            rmdir($baseDir);
        }
    }

    public function testUploadBaseDirThatCannotBeCreatedThrowsWithoutAWarning(): void
    {
        // A regular file squats the path: mkdir() fails, and the re-check still
        // finds no directory, so construction must fail loudly — through the
        // exception, not through a PHP warning.
        $squatter = sys_get_temp_dir() . '/wfl_globals_squatter_' . uniqid();
        touch($squatter);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage(sprintf(
                'Upload base directory "%s" does not exist and could not be created: mkdir(): File exists.',
                $squatter,
            ));

            new GlobalsFactory(uploadBaseDir: $squatter);
        } finally {
            unlink($squatter);
        }
    }

    public function testInvalidFilesStructureThrowsException(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data'], files: [
            'invalid_upload' => 'not_an_array', // Invalid structure
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid value in $_FILES array.');

        new GlobalsFactory()->createFromGlobals();
    }
}
