<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Waffle\Commons\Http\Abstract\AbstractMessage;
use Waffle\Commons\Http\Abstract\AbstractRequest;
use Waffle\Commons\Http\Factory\GlobalsFactory;
use Waffle\Commons\Http\Response;
use Waffle\Commons\Http\ServerRequest;
use Waffle\Commons\Http\Uri;

/**
 * The PSR-7 value objects copy themselves with clone-with, so their own fields are
 * readonly and immutability is enforced by the engine, not by convention.
 */
final class ReadonlyValueObjectsTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function classes(): iterable
    {
        yield 'Uri' => [Uri::class];
        yield 'AbstractMessage' => [AbstractMessage::class];
        yield 'AbstractRequest' => [AbstractRequest::class];
        yield 'ServerRequest' => [ServerRequest::class];
        yield 'Response' => [Response::class];
        yield 'GlobalsFactory' => [GlobalsFactory::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('classes')]
    public function testEveryOwnPropertyIsReadonly(string $class): void
    {
        $reflection = new ReflectionClass($class);
        $writable = [];
        foreach ($reflection->getProperties() as $property) {
            if ($property->getDeclaringClass()->getName() !== $class || $property->isReadOnly()) {
                continue;
            }
            $writable[] = $property->getName();
        }

        static::assertSame([], $writable);
    }

    public function testWithersLeaveTheOriginalUnchanged(): void
    {
        $uri = new Uri('http://user@example.com:8080/a?b=1#c');
        $copy = $uri
            ->withScheme('https')
            ->withUserInfo('other', 'secret')
            ->withHost('example.org')
            ->withPort(9090)
            ->withPath('/z')
            ->withQuery('y=2')
            ->withFragment('x');

        static::assertSame('http://user@example.com:8080/a?b=1#c', (string) $uri);
        static::assertSame('https://other:secret@example.org:9090/z?y=2#x', (string) $copy);

        $request = new ServerRequest('GET', $uri);
        $changed = $request
            ->withAttribute('1', 'one')
            ->withAttribute('k', 'v')
            ->withoutAttribute('k')
            ->withCookieParams(['c' => '1'])
            ->withQueryParams(['q' => '1'])
            ->withParsedBody(['p' => '1'])
            ->withUploadedFiles([]);

        static::assertSame([], $request->getAttributes());
        static::assertSame(['1' => 'one'], $changed->getAttributes());
        static::assertSame(['c' => '1'], $changed->getCookieParams());
        static::assertSame(['q' => '1'], $changed->getQueryParams());
        static::assertSame(['p' => '1'], $changed->getParsedBody());
        static::assertNull($request->getParsedBody());
    }

    public function testMessageWithersChangeOnlyTheirOwnField(): void
    {
        $body = $this->createStream('new');
        $response = new Response(200, ['X-A' => 'a', 'X-B' => 'b'], 'old');
        $snapshot = static fn(Response $r): array => [
            $r->getProtocolVersion(),
            $r->getHeaders(),
            (string) $r->getBody(),
            $r->getStatusCode(),
        ];
        $before = $snapshot($response);

        $version = $response->withProtocolVersion('2.0');
        $replaced = $response->withHeader('x-a', 'z');
        $added = $response->withAddedHeader('x-b', 'c');
        $removed = $response->withoutHeader('X-A');
        $newBody = $response->withBody($body);

        static::assertSame($before, $snapshot($response));
        static::assertSame(['2.0', $before[1], 'old', 200], $snapshot($version));
        static::assertSame(['X-B' => ['b'], 'x-a' => ['z']], $replaced->getHeaders());
        static::assertSame(['X-A' => ['a'], 'X-B' => ['b', 'c']], $added->getHeaders());
        static::assertSame(['X-B' => ['b']], $removed->getHeaders());
        static::assertFalse($removed->hasHeader('x-a'));
        static::assertSame($body, $newBody->getBody());
        static::assertSame($before[1], $newBody->getHeaders());
    }

    public function testWithUriReplacesTheHostHeaderOnTheCopyOnly(): void
    {
        $request = new ServerRequest('GET', new Uri('http://a.example/'), ['host' => 'a.example', 'X-K' => 'v']);
        $moved = $request->withUri(new Uri('http://b.example:8080/'));

        static::assertSame(['host' => ['a.example'], 'X-K' => ['v']], $request->getHeaders());
        static::assertSame(['X-K' => ['v'], 'Host' => ['b.example:8080']], $moved->getHeaders());
        static::assertSame(['a.example'], $request->withUri(new Uri('http://c.example/'), true)->getHeader('Host'));
        static::assertSame($request->getHeaders(), $request->withUri(new Uri('/relative'))->getHeaders());
    }
}
