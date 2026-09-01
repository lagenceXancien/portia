<?php

declare(strict_types=1);

namespace Publication\Application\Services;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Helpers\ImageUploadHelper;

class PublicationCoverImageUploader
{
    private const ALLOWED_EXTENSIONS = ['jpg', 'png', 'webp', 'gif'];

    public function __construct(
        #[Inject('config.dirs.uploads')]
        private string $uploadDir,
        private ImageUploadHelper $imageUploadHelper,
    ) {
    }

    public function upload(UploadedFileInterface $file): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw new RuntimeException('invalid-cover-upload');
        }

        $size = $file->getSize();
        if ($size <= 0) {
            throw new RuntimeException('invalid-cover-upload');
        }

        if ($size > ImageUploadHelper::MAX_BYTES) {
            throw new RuntimeException('invalid-cover-size');
        }

        try {
            $type = $this->imageUploadHelper->resolveType($file);
        } catch (InvalidArgumentException $exception) {
            if (str_contains($exception->getMessage(), 'allowed size')) {
                throw new RuntimeException('invalid-cover-size', previous: $exception);
            }

            throw new RuntimeException('invalid-cover-type', previous: $exception);
        }

        if (!in_array($type['ext'], self::ALLOWED_EXTENSIONS, true)) {
            throw new RuntimeException('invalid-cover-type');
        }

        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }

        $extension = $type['ext'];
        $filename = (new Id())->getValue()->toString() . '.' . $extension;
        $path = $this->uploadDir . DIRECTORY_SEPARATOR . $filename;

        $file->moveTo($path);

        return DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $filename;
    }
}
