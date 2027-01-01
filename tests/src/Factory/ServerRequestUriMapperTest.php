<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http\Factory;

use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Http\Factory\ServerRequestUriMapper;
use WaffleTests\Commons\Http\AbstractTestCase;

class ServerRequestUriMapperTest extends AbstractTestCase
{
    private ServerRequestUriMapper $mapper;

    #[\Override]
    protected function setUp(): void
    {
        $this->mapper = new ServerRequestUriMapper();
    }

    public function testBuildsHttpUriWithPathAndQuery(): void
    {
        $uri = $this->mapper->map([
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/path?x=1',
            'QUERY_STRING' => 'x=1',
        ]);

        static::assertSame('http', $uri->getScheme());
        static::assertSame('example.com', $uri->getHost());
        static::assertSame('/path', $uri->getPath());
        static::assertSame('x=1', $uri->getQuery());
    }

    public function testDetectsHttpsFromOnFlag(): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => 'example.com', 'HTTPS' => 'on', 'REQUEST_URI' => '/']);

        static::assertSame('https', $uri->getScheme());
    }

    public function testDetectsHttpsFromNumericFlag(): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => 'h', 'HTTPS' => '1', 'REQUEST_URI' => '/']);

        static::assertSame('https', $uri->getScheme());
    }

    public function testSplitsExplicitPortFromHost(): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => 'example.com:8080', 'REQUEST_URI' => '/']);

        static::assertSame('example.com', $uri->getHost());
        static::assertSame(8080, $uri->getPort());
    }

    public function testFallsBackToServerPort(): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => 'h', 'SERVER_PORT' => '9000', 'REQUEST_URI' => '/']);

        static::assertSame(9000, $uri->getPort());
    }

    public function testFallsBackToServerNameWhenHostMissing(): void
    {
        $uri = $this->mapper->map(['SERVER_NAME' => 'fallback.local', 'REQUEST_URI' => '/']);

        static::assertSame('fallback.local', $uri->getHost());
    }

    /**
     * S-A01-01: Basic credentials are never part of the server request's URI: they would reach every log line
     * that records it, and a crafted user name would decide the parsed host and path.
     */
    public function testNeverPutsBasicCredentialsIntoTheUri(): void
    {
        $uri = $this->mapper->map([
            'HTTP_HOST' => 'h',
            'PHP_AUTH_USER' => 'alice',
            'PHP_AUTH_PW' => 'secret',
            'REQUEST_URI' => '/',
        ]);

        static::assertSame('', $uri->getUserInfo());
        static::assertStringNotContainsString('secret', (string) $uri);
        static::assertStringNotContainsString('alice', (string) $uri);
    }

    public function testAHostileBasicUserCannotMoveTheHostOrThePath(): void
    {
        $uri = $this->mapper->map([
            'HTTP_HOST' => 'app.example',
            'PHP_AUTH_USER' => 'x@trusted.example/admin?',
            'PHP_AUTH_PW' => 'p#',
            'REQUEST_URI' => '/public?page=1',
            'QUERY_STRING' => 'page=1',
        ]);

        static::assertSame('app.example', $uri->getHost());
        static::assertSame('/public', $uri->getPath());
        static::assertSame('page=1', $uri->getQuery());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hostsThatAreNotHosts(): iterable
    {
        yield 'a path' => ['evil.example/admin'];
        yield 'user-info' => ['user@evil.example'];
        yield 'a query' => ['evil.example?x'];
        yield 'a fragment' => ['evil.example#x'];
        yield 'a space' => ['evil example'];
        yield 'a line break' => ["evil.example\r\nX: 1"];
        yield 'a port out of range' => ['evil.example:99999'];
        yield 'a backslash' => ['evil.example\\admin'];
        yield 'brackets without an IPv6 address' => ['[.]'];
        yield 'an IPv4 shorthand' => ['127.1'];
        yield 'an IPv4 address as one integer' => ['2130706433:8080'];
    }

    /**
     * A Host value that is not a host name, an IPv4 address or a bracketed IPv6 literal leaves the URI's host
     * empty, so TrustedHostMiddleware refuses the request instead of trusting a host parsed out of it.
     */
    #[DataProvider('hostsThatAreNotHosts')]
    public function testAHostHeaderThatIsNotAHostLeavesTheHostEmpty(string $host): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => $host, 'REQUEST_URI' => '/']);

        static::assertSame('', $uri->getHost());
        static::assertSame('/', $uri->getPath());
    }

    public function testKeepsAnIpv6LiteralAndItsPort(): void
    {
        $uri = $this->mapper->map(['HTTP_HOST' => '[::1]:8080', 'REQUEST_URI' => '/']);

        static::assertSame('[::1]', $uri->getHost());
        static::assertSame(8080, $uri->getPort());
    }

    public function testDefaultsToLocalhostRootWhenServerIsEmpty(): void
    {
        $uri = $this->mapper->map([]);

        static::assertSame('http', $uri->getScheme());
        static::assertSame('localhost', $uri->getHost());
        static::assertSame('/', $uri->getPath());
    }
}
