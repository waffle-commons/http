<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http\Abstract;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Waffle\Commons\Http\Abstract\AbstractRequest;
use Waffle\Commons\Http\Request;
use Waffle\Commons\Http\ServerRequest;
use Waffle\Commons\Http\Uri;
use WaffleTests\Commons\Http\AbstractTestCase;

/**
 * The request line (method, target, URI and the Host header it drives) is one
 * implementation shared by the client and the server request.
 */
final class AbstractRequestTest extends AbstractTestCase
{
    public function testBothRequestsShareTheRequestLine(): void
    {
        $uri = new Uri('https://example.com/');

        static::assertInstanceOf(AbstractRequest::class, new Request('GET', $uri));
        static::assertInstanceOf(AbstractRequest::class, new ServerRequest('GET', $uri));
    }

    public function testRequestConstructorValidatesTheHostHeaderItDerives(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Request('GET', $this->uriWithHost("example.com\r\nX-Injected: 1"));
    }

    public function testRequestWithUriValidatesTheHostHeaderItDerives(): void
    {
        $request = new Request('GET', new Uri('https://example.com/'));

        $this->expectException(InvalidArgumentException::class);

        $request->withUri($this->uriWithHost("example.com\r\nX-Injected: 1"));
    }

    public function testTheHostHeaderIsReplacedWhateverItsCase(): void
    {
        $request = new ServerRequest('GET', new Uri('https://old.example/'), [
            'hOsT' => 'old.example',
        ])->withUri(new Uri('https://new.example:8443/'));

        static::assertSame(['Host' => ['new.example:8443']], $request->getHeaders());
    }

    public function testWithMethodAlwaysReturnsANewInstance(): void
    {
        $uri = new Uri('https://example.com/');
        $request = new Request('GET', $uri);
        $serverRequest = new ServerRequest('GET', $uri);

        static::assertNotSame($request, $request->withMethod('GET'));
        static::assertNotSame($serverRequest, $serverRequest->withMethod('GET'));
    }

    private function uriWithHost(string $host): UriInterface
    {
        $uri = $this->createStub(UriInterface::class);
        $uri->method('getHost')->willReturn($host);
        $uri->method('getPort')->willReturn(null);

        return $uri;
    }
}
