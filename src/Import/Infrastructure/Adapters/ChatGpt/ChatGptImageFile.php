<?php

declare(strict_types=1);

namespace Import\Infrastructure\Adapters\ChatGpt;

use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use GdImage;

/** Describes stored image bytes as an image file entity, with their size and blur hash. */
final class ChatGptImageFile
{
    /** @return ImageFileEntity|null Null when GD does not know the bytes as an image */
    public function describe(string $bytes, Storage $storage, ObjectKey $key, Url $url, Size $size): ?ImageFileEntity
    {
        $image = $this->decode($bytes);
        if ($image === null) {
            return null;
        }
        [$width, $height] = [imagesx($image), imagesy($image)];

        return new ImageFileEntity(
            $storage,
            $key,
            $url,
            $size,
            new Width($width),
            new Height($height),
            BlurhashGenerator::generateBlurHash($image, $width, $height),
        );
    }

    private function decode(string $bytes): ?GdImage
    {
        set_error_handler(static fn (): bool => true);
        try {
            $image = imagecreatefromstring($bytes);
        } finally {
            restore_error_handler();
        }

        return $image instanceof GdImage ? $image : null;
    }
}
