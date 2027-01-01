<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Waffle\Commons\Http\Uri;

/**
 * A registered name is percent-decoded, converted to ASCII (IDNA2008, UTS #46,
 * nontransitional) and lowercased, so getHost() holds the host an HTTP client
 * resolves; a name without such a form is refused.
 */
#[RequiresPhpExtension('intl')]
final class UriHostNormalisationTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalisedHosts(): iterable
    {
        yield 'percent-encoded letter' => ['%6cocalhost', 'localhost'];
        yield 'percent-encoded digits' => ['%31%32%37.0.0.1', '127.0.0.1'];
        yield 'percent-encoded dot' => ['x%2einternal.example.test', 'x.internal.example.test'];
        yield 'percent-encoded hyphen, upper hex' => ['a%2Db.test', 'a-b.test'];
        yield 'percent-encoded UTF-8' => ['b%C3%BCcher.example', 'xn--bcher-kva.example'];
        yield 'circled letter' => ["\u{24E7}.x.test", 'x.x.test'];
        yield 'circled letter, whole name' => ["\u{24DB}ocalhost", 'localhost'];
        yield 'fullwidth digits and full stops' => ["\u{FF11}\u{FF12}\u{FF17}.\u{FF10}.\u{FF10}.\u{FF11}", '127.0.0.1'];
        yield 'ideographic full stop' => ["a\u{3002}b.test", 'a.b.test'];
        yield 'fullwidth capitals' => ["\u{FF21}\u{FF22}\u{FF23}.test", 'abc.test'];
        yield 'IDN' => ['bücher.example', 'xn--bcher-kva.example'];
        yield 'IDN, nontransitional sharp s' => ['faß.de', 'xn--fa-hia.de'];
        yield 'uppercase ASCII' => ['Example.COM', 'example.com'];
        yield 'punycode kept' => ['xn--bcher-kva.example', 'xn--bcher-kva.example'];
        yield 'IPv4 kept' => ['127.0.0.1', '127.0.0.1'];
        yield 'a name that starts with a number' => ['1.example.test', '1.example.test'];
        yield 'IPv6 literal kept' => ['[::1]', '[::1]'];
        yield 'IPv6 zone kept' => ['[fe80::1%25eth0]', '[fe80::1%25eth0]'];
        yield 'sub-delims kept' => ["a!\$&'()*+,;=b.test", "a!\$&'()*+,;=b.test"];
        yield 'empty host kept' => ['', ''];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedHosts(): iterable
    {
        yield 'decodes to a slash' => ['a%2fb.test'];
        yield 'decodes to an at sign' => ['a%40b.test'];
        yield 'decodes to a colon' => ['a%3Ab.test'];
        yield 'decodes to a question mark' => ['a%3Fb.test'];
        yield 'decodes to a hash' => ['a%23b.test'];
        yield 'decodes to a backslash' => ['a%5Cb.test'];
        yield 'decodes to NUL' => ['a%00b.test'];
        yield 'decodes to a space' => ['a%20b.test'];
        yield 'decodes to a line feed' => ['a%0Ab.test'];
        yield 'decodes to a percent' => ['a%2525b.test'];
        yield 'stray percent' => ['a%.test'];
        yield 'percent without hex' => ['a%zz.test'];
        yield 'maps to a slash' => ["a\u{FF0F}b.test"];
        yield 'maps to an at sign' => ["a\u{FF20}b.test"];
        yield 'invalid UTF-8' => ["\xFF.test"];
        yield 'encoded invalid UTF-8' => ['%FF.test'];
        yield 'joiner out of context' => ["ex\u{200C}ample.test"];
        yield 'IPv4 shorthand' => ['127.1'];
        yield 'IPv4 as one integer' => ['2130706433'];
        yield 'IPv4 in hexadecimal' => ['0x7f.0.0.1'];
        yield 'IPv4 with a final dot' => ['127.0.0.1.'];
        yield 'decodes to an IPv4 shorthand' => ['%31%32%37.1'];
        yield 'maps to an IPv4 shorthand' => ["\u{FF11}\u{FF12}\u{FF17}.\u{FF11}"];
    }

    #[DataProvider('normalisedHosts')]
    public function testTheHostIsNormalisedByWithHost(string $host, string $expected): void
    {
        $uri = new Uri('http://h.example:8080/p')->withHost($host);

        static::assertSame($expected, $uri->getHost());
        if ('' !== $expected) {
            static::assertSame($expected, parse_url((string) $uri, PHP_URL_HOST));
        }
    }

    #[DataProvider('normalisedHosts')]
    public function testTheHostIsNormalisedByTheParser(string $host, string $expected): void
    {
        if ('' === $host) {
            $this->expectNotToPerformAssertions();
            return;
        }

        $uri = new Uri('http://' . $host . ':8080/p');

        static::assertSame($expected, $uri->getHost());
        static::assertSame('http://' . $expected . ':8080/p', (string) $uri);
    }

    #[DataProvider('refusedHosts')]
    public function testAHostWithoutANormalisedFormIsRefusedByWithHost(string $host): void
    {
        $uri = new Uri('http://h.example/');

        $this->expectException(InvalidArgumentException::class);
        $uri->withHost($host);
    }

    #[DataProvider('refusedHosts')]
    public function testAHostWithoutANormalisedFormIsRefusedByTheParser(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Uri('http://' . $host . '/');
    }

    public function testANormalisedHostIsStable(): void
    {
        $uri = new Uri('http://%6cocalhost/');

        static::assertSame('localhost', new Uri((string) $uri)->getHost());
        static::assertSame($uri->getHost(), $uri->withHost($uri->getHost())->getHost());
    }
}
