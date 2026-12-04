<?php

declare(strict_types=1);

namespace Waffle\Commons\Http\Factory;

use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Waffle\Commons\Http\UploadedFile;

/**
 * PSR-17 uploaded-file factory.
 *
 * A file PHP received as an upload is moved by `moveTo()`. Any other stream, including
 * one that names a file on disk, is copied: `moveTo()` writes its content to the
 * destination and leaves the source in place, so the caller deletes the source file
 * when it no longer needs it.
 */
final class UploadedFileFactory implements UploadedFileFactoryInterface
{
    /**
     * @param string|null $baseDir The upload root: an existing directory every `moveTo()`
     *        destination of the files this factory creates must resolve inside (enforced by
     *        `Assert::within()`). Without it only `Assert::safePath()` screens the target, so
     *        a caller with an upload root should always pass it.
     */
    public function __construct(
        private readonly ?string $baseDir = null,
    ) {}

    #[\Override]
    public function createUploadedFile(
        StreamInterface $stream,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ): UploadedFileInterface {
        if ($size === null) {
            $size = $stream->getSize();
        }

        // STATE-02: never create a temporary file in the shared system temp dir.
        // Only a file PHP itself received as an upload is handed over as a path, so
        // moveTo() can use move_uploaded_file(). Any other stream, including one that
        // names an on-disk file, stays a stream: moveTo() copies its content to the
        // destination and the source file is left untouched, never renamed.
        $meta = $stream->getMetadata('uri');
        $streamOrFile = is_string($meta) && $meta !== '' && is_uploaded_file($meta) ? $meta : $stream;

        return new UploadedFile($streamOrFile, (int) $size, $error, $clientFilename, $clientMediaType, $this->baseDir);
    }
}
