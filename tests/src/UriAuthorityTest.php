<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Waffle\Commons\Http\Uri;

/**
 * RFC 3986 authority: the user-info is percent-encoded and the host is refused
 * when it is not a valid host, so the host getHost() reports is always the host
 * a client parses back from the string form.
 */
final class UriAuthorityTest extends AbstractTestCase
{
    public function testUserInfoCannotSmuggleAnotherHost(): void
    {
        $uri = new Uri('http://public.example/x')->withUserInfo('a@127.0.0.1:18091/');

        static::assertSame('public.example', $uri->getHost());
        static::assertSame('a%40127.0.0.1%3A18091%2F', $uri->getUserInfo());
        static::assertSame('http://a%40127.0.0.1%3A18091%2F@public.example/x', (string) $uri);
        static::assertSame('public.example', parse_url((string) $uri, PHP_URL_HOST));
    }

    public function testPasswordDelimitersAreEncoded(): void
    {
        $uri = new Uri('http://public.example/')->withUserInfo('user', 'p@ss/w?rd#:[]');

        static::assertSame('user:p%40ss%2Fw%3Frd%23%3A%5B%5D', $uri->getUserInfo());
        static::assertSame('public.example', parse_url((string) $uri, PHP_URL_HOST));
    }

    public function testValidUserInfoIsKeptAsGiven(): void
    {
        $uri = new Uri('http://h.example/')->withUserInfo("us-er._~!$&'()*+,;=", 'pa%20ss');

        static::assertSame("us-er._~!$&'()*+,;=:pa%20ss", $uri->getUserInfo());
    }

    public function testAStrayPercentInUserInfoIsEncoded(): void
    {
        static::assertSame(
            '100%25',
            new Uri('http://h.example/')
                ->withUserInfo('100%')
                ->getUserInfo(),
        );
    }

    public function testAnEmptyUserRemovesTheUserInfo(): void
    {
        $uri = new Uri('http://u:p@h.example/')->withUserInfo('', 'pw');

        static::assertSame('', $uri->getUserInfo());
        static::assertSame('h.example', $uri->getAuthority());
        static::assertSame('http://h.example/', (string) $uri);
    }

    public function testParsedUserInfoIsEncoded(): void
    {
        $uri = new Uri('http://us%20er:pa"ss@h.example/');

        static::assertSame('us%20er:pa%22ss', $uri->getUserInfo());
        static::assertSame('h.example', $uri->getHost());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidHosts(): iterable
    {
        yield 'slash' => ['127.0.0.1/'];
        yield 'question mark' => ['127.0.0.1?'];
        yield 'hash' => ['127.0.0.1#'];
        yield 'at sign' => ['user@127.0.0.1'];
        yield 'backslash' => ['127.0.0.1\\public.example'];
        yield 'space' => ['public .example'];
        yield 'tab' => ["public\t.example"];
        yield 'crlf' => ["public.example\r\nX: 1"];
        yield 'port inside the host' => ['127.0.0.1:8080'];
        yield 'unbalanced bracket' => ['[::1'];
        yield 'bracket inside a name' => ['a[::1]'];
    }

    #[DataProvider('invalidHosts')]
    public function testWithHostRefusesAnInvalidHost(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Uri('http://public.example/')->withHost($host);
    }

    public function testParsingRefusesAnInvalidHost(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Uri('http://public .example/');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validHosts(): iterable
    {
        yield 'name, lower-cased' => ['Public.Example', 'public.example'];
        yield 'ipv4' => ['127.0.0.1', '127.0.0.1'];
        yield 'ipv6 literal' => ['[::1]', '[::1]'];
        yield 'ipv6 with zone' => ['[fe80::1%25eth0]', '[fe80::1%25eth0]'];
        yield 'sub-delims' => ["a-b_c~d!e\$f&g'h(i)j*k+l,m;n=o", "a-b_c~d!e\$f&g'h(i)j*k+l,m;n=o"];
        yield 'empty removes the host' => ['', ''];
    }

    #[DataProvider('validHosts')]
    public function testWithHostKeepsAValidHost(string $host, string $expected): void
    {
        static::assertSame(
            $expected,
            new Uri('http://public.example/')
                ->withHost($host)
                ->getHost(),
        );
    }
}
