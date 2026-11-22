<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use Waffle\Commons\Http\Factory\GlobalsFactory;
use Waffle\Commons\Http\Factory\UploadedFilesNormalizer;
use Waffle\Commons\Http\Response;
use Waffle\Commons\Http\ServerRequest;
use Waffle\Commons\Http\Stream;
use Waffle\Commons\Http\Uri;

/**
 * Every declaration the PHP 8.5 type system can express carries its native type
 * (AGENTS.md section 1: typed constants, no `mixed`).
 */
final class NativeTypesTest extends AbstractTestCase
{
    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function constants(): iterable
    {
        yield 'Uri::STANDARD_PORTS' => [Uri::class, 'STANDARD_PORTS', 'array'];
        yield 'Stream::READABLE_MODES' => [Stream::class, 'READABLE_MODES', 'string'];
        yield 'Stream::WRITABLE_MODES' => [Stream::class, 'WRITABLE_MODES', 'string'];
        yield 'Response::REASON_PHRASES' => [Response::class, 'REASON_PHRASES', 'array'];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('constants')]
    public function testClassConstantsAreTyped(string $class, string $name, string $type): void
    {
        static::assertSame($type, (string) new ReflectionClassConstant($class, $name)->getType());
    }

    public function testNestedFieldHasNoMixed(): void
    {
        $method = new ReflectionMethod(UploadedFilesNormalizer::class, 'nestedField');

        static::assertSame('array|string|int|null', (string) $method->getReturnType());
        static::assertSame(
            '?int',
            (string) new \ReflectionParameter([UploadedFilesNormalizer::class, 'nestedField'], 'default')->getType(),
        );
    }

    public function testParsedBodyIsNativelyTyped(): void
    {
        static::assertSame(
            'object|array|null',
            (string) new ReflectionProperty(ServerRequest::class, 'parsedBody')->getType(),
        );
        static::assertSame(
            'object|array|null',
            (string) new ReflectionMethod(ServerRequest::class, 'getParsedBody')->getReturnType(),
        );
    }

    public function testBodyStreamFactoryIsAReadonlyClosure(): void
    {
        $property = new ReflectionProperty(GlobalsFactory::class, 'bodyStreamFactory');
        $type = $property->getType();

        static::assertInstanceOf(ReflectionNamedType::class, $type);
        static::assertSame(Closure::class, $type->getName());
        static::assertTrue($property->isReadOnly());
    }
}
