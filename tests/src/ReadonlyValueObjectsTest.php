<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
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
}
