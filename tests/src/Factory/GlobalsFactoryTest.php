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
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $fromBody = static function (string $json): ServerRequestInterface {
            $stream = new StreamFactory()->createStream($json);
            $stream->rewind();
            return new GlobalsFactory(bodyStreamFactory: static fn() => $stream)->createFromGlobals();
        };

        static::assertSame([], $fromBody('')->getAttributes());
        static::assertSame(
            [GlobalsFactory::BODY_ERROR_ATTRIBUTE => GlobalsFactory::BODY_ERROR_MALFORMED_JSON],
            $fromBody('{"a":')->getAttributes(),
        );
    }

    public function testABodyReadFailureIsNotTakenForAnEmptyJsonBody(): void
    {
        $this->setGlobals(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json']);
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getContents')->willThrowException(new RuntimeException('read failed'));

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
