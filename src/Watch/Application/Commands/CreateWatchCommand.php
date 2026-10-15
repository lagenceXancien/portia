<?php

declare(strict_types=1);

namespace Watch\Application\Commands;

use User\Domain\Entities\UserEntity;
use Watch\Domain\ValueObjects\WatchMode;
use WorkFolder\Domain\Entities\WorkFolderEntity;

final readonly class CreateWatchCommand
{
    /**
     * @param list<string> $urls
     */
    public function __construct(
        public WorkFolderEntity $folder,
        public UserEntity $owner,
        public string $name,
        public WatchMode $mode,
        public ?string $topic,
        public array $urls,
        public CreateWatchOptions $options = new CreateWatchOptions(),
    ) {
    }
}
