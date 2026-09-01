<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\xAi;

use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Shared\Infrastructure\FileSystem\CdnInterface;

/** Creates the persisted output descriptor from an already-written CDN key. */
final class VideoOutputFileFactory
{
    public function __construct(private CdnInterface $cdn)
    {
    }

    public function create(string $key, string $contents): FileEntity
    {
        return new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($this->cdn->getUrl($key)),
            new Size(strlen($contents)),
        );
    }
}
