<?php

declare(strict_types=1);

namespace Atria\Http;

use RuntimeException;

/**
 * A file sent in a multipart/form-data request.
 *
 * PHP deletes the temporary file when the request ends: use moveTo() to keep it. The name and
 * the media type come from the client and prove nothing about the content.
 */
final class UploadedFile
{
    public function __construct(
        private readonly string $originalName,
        private readonly string $clientMediaType,
        private readonly string $temporaryPath,
        private readonly int $error,
        private readonly int $size,
    ) {}

    /** The name of the file on the client's device. Do not use it as a path without validating it. */
    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    /**
     * The media type that the client declared, such as "image/png". It is not checked against the content.
     */
    public function getClientMediaType(): string
    {
        return $this->clientMediaType;
    }

    /** The path where PHP stored the file, or an empty string when the upload failed. */
    public function getTemporaryPath(): string
    {
        return $this->temporaryPath;
    }

    /** The result of the upload: one of the UPLOAD_ERR_* constants, UPLOAD_ERR_OK on success. */
    public function getError(): int
    {
        return $this->error;
    }

    /** The size of the file in bytes, or 0 when the upload failed. */
    public function getSize(): int
    {
        return $this->size;
    }

    /** Whether the upload succeeded. Says nothing about the type or the content of the file. */
    public function isValid(): bool
    {
        return $this->error === UPLOAD_ERR_OK && $this->temporaryPath !== '';
    }

    /**
     * Moves the uploaded file to the application-selected destination, replacing a file that is there.
     *
     * The destination must include the filename. Never use the original client
     * filename as the destination without generating or validating it first.
     *
     * @throws RuntimeException When the upload is not valid, the directory does not exist or the file
     *                          cannot be moved.
     */
    public function moveTo(string $destination): void
    {
        if (!$this->isValid()) {
            throw new RuntimeException('Cannot move an invalid uploaded file.');
        }

        if ($destination === '' || !is_dir(dirname($destination))) {
            throw new RuntimeException('The upload destination directory does not exist.');
        }

        if (!is_uploaded_file($this->temporaryPath)) {
            throw new RuntimeException('The temporary file is not a valid HTTP upload.');
        }

        if (!move_uploaded_file($this->temporaryPath, $destination)) {
            throw new RuntimeException('Unable to move the uploaded file.');
        }
    }

    /**
     * Opens the temporary file for reading, without moving it. The caller closes the stream.
     *
     * @return resource
     * @throws RuntimeException When the upload is not valid or the file cannot be opened.
     */
    public function openStream()
    {
        if (!$this->isValid()) {
            throw new RuntimeException('Cannot open an invalid uploaded file.');
        }

        if (!is_uploaded_file($this->temporaryPath)) {
            throw new RuntimeException('The temporary file is not a valid HTTP upload.');
        }

        $stream = fopen($this->temporaryPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException('Unable to open the uploaded file.');
        }

        return $stream;
    }
}
