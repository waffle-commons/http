<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Http\Request;
use Waffle\Commons\Http\ServerRequest;
use Waffle\Commons\Http\Uri;

/**
 * The PSR-7 request method is an RFC 9110 token: anything else is refused, so a
 * method built from data can never split the request line on the wire.
 */
final class RequestMethodTokenTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidMethods(): iterable
    {
        yield 'crlf injection' => ["GET /a HTTP/1.1\r\nX-Injected: 1\r\n\r\nGET"];
        yield 'space' => ['GET /'];
        yield 'empty' => [''];
        yield 'line feed' => ["GET\n"];
        yield 'nul byte' => ["GET\0"];
        yield 'separator' => ['GE(T)'];
        yield 'non ascii' => ["G\u{e9}T"];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validMethods(): iterable
    {
        yield 'get' => ['GET'];
        yield 'lower case kept' => ['patch'];
        yield 'extension method' => ['M-SEARCH'];
        yield 'every tchar' => ["!#$%&'*+-.^_`|~09AZaz"];
    }

    #[DataProvider('invalidMethods')]
    public function testRequestConstructorRefusesANonTokenMethod(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Request($method, new Uri('https://example.com/'));
    }

    #[DataProvider('invalidMethods')]
    public function testRequestWithMethodRefusesANonTokenMethod(string $method): void
    {
        $request = new Request('GET', new Uri('https://example.com/'));

        $this->expectException(InvalidArgumentException::class);

        $request->withMethod($method);
    }

    #[DataProvider('invalidMethods')]
    public function testServerRequestConstructorRefusesANonTokenMethod(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ServerRequest($method, new Uri('https://example.com/'));
    }

    #[DataProvider('invalidMethods')]
    public function testServerRequestWithMethodRefusesANonTokenMethod(string $method): void
    {
        $request = new ServerRequest('GET', new Uri('https://example.com/'));

        $this->expectException(InvalidArgumentException::class);

        $request->withMethod($method);
    }

    #[DataProvider('validMethods')]
    public function testATokenMethodIsKeptAsGiven(string $method): void
    {
        $uri = new Uri('https://example.com/');

        static::assertSame($method, new Request($method, $uri)->getMethod());
        static::assertSame(
            $method,
            new Request('GET', $uri)
                ->withMethod($method)
                ->getMethod(),
        );
        static::assertSame($method, new ServerRequest($method, $uri)->getMethod());
        static::assertSame(
            $method,
            new ServerRequest('GET', $uri)
                ->withMethod($method)
                ->getMethod(),
        );
    }
}
