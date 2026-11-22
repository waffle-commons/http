<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Http\Factory;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Waffle\Commons\Http\Factory\StreamFactory;
use Waffle\Commons\Http\Factory\UploadedFileFactory;
use Waffle\Commons\Utils\Exception\ValidationException;

class UploadedFileFactoryTest extends TestCase
{
    public function testCreateUploadedFileCalculatesSizeIfNull(): void
    {
        $factory = new UploadedFileFactory();
        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getSize')->willReturn(12_345);
        $stream->method('getMetadata')->willReturn('php://temp');
        $stream->method('__toString')->willReturn('content');

        $file = $factory->createUploadedFile($stream);

        static::assertSame(12_345, $file->getSize());
    }

    public function testCreateUploadedFileUsesStreamPathIfRealFile(): void
    {
        $factory = new UploadedFileFactory();

        $tmpFile = tempnam(directory: sys_get_temp_dir(), prefix: 'test_upload');
        static::assertIsString($tmpFile);
        file_put_contents(filename: $tmpFile, data: 'test content');

        $stream = $this->createStub(StreamInterface::class);
        $stream->method('getSize')->willReturn(12);
        $stream->method('getMetadata')->willReturn($tmpFile);

        $file = $factory->createUploadedFile($stream);

        // We can't easily check the path as it's private in UploadedFile
        // But we can verify no exception is thrown and it works.
        static::assertSame(12, $file->getSize());

        unlink($tmpFile);
    }

    public function testMoveCopiesAFileBackedStreamThatIsNotAPhpUpload(): void
    {
        $dir = $this->makeDirectory();
        $source = $dir . '/source.txt';
        file_put_contents(filename: $source, data: 'kept');

        try {
            $file = new UploadedFileFactory()->createUploadedFile(new StreamFactory()->createStreamFromFile($source));
            $file->moveTo($dir . '/target.txt');

            static::assertFileExists($source);
            static::assertSame('kept', file_get_contents($dir . '/target.txt'));
        } finally {
            $this->removeDirectory($dir);
        }
    }

    public function testTheUploadRootIsEnforcedOnMove(): void
    {
        $dir = $this->makeDirectory();
        mkdir($dir . '/uploads');

        try {
            $factory = new UploadedFileFactory($dir . '/uploads');
            $file = $factory->createUploadedFile(new StreamFactory()->createStream('payload'));

            try {
                $file->moveTo($dir . '/outside.txt');
                static::fail('A destination outside the upload root must be refused.');
            } catch (ValidationException) {
                static::assertFileDoesNotExist($dir . '/outside.txt');
            }

            $factory
                ->createUploadedFile(new StreamFactory()->createStream('payload'))
                ->moveTo($dir . '/uploads/in.txt');
            static::assertSame('payload', file_get_contents($dir . '/uploads/in.txt'));
        } finally {
            $this->removeDirectory($dir);
        }
    }

    private function makeDirectory(): string
    {
        $dir = sys_get_temp_dir() . '/wfl_upload_factory_' . bin2hex(random_bytes(6));
        mkdir($dir);

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        foreach (['/source.txt', '/target.txt', '/outside.txt', '/uploads/in.txt'] as $name) {
            if (!is_file($dir . $name)) {
                continue;
            }
            unlink($dir . $name);
        }
        if (is_dir($dir . '/uploads')) {
            rmdir($dir . '/uploads');
        }
        rmdir($dir);
    }
}
