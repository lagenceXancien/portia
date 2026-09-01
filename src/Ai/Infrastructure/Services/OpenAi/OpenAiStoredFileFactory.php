<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use Shared\Infrastructure\FileSystem\CdnInterface;

final class OpenAiStoredFileFactory
{
    public function __construct(
        private CdnInterface $cdn,
    ) {
    }

    public function video(string $key, int $size): FileEntity
    {
        return new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($this->cdn->getUrl($key)),
            new Size($size),
        );
    }

    public function image(
        string $key,
        int $size,
        int $width,
        int $height,
        BlurHash $blurHash,
    ): ImageFileEntity {
        return new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($this->cdn->getUrl($key)),
            new Size($size),
            new Width($width),
            new Height($height),
            $blurHash,
        );
    }
}
