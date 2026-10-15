<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects\Stream;

use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;
use Override;

final class LibraryItemPart extends AbstractStreamPart
{
    public function __construct(
        public readonly AbstractLibraryItemEntity $item,
    ) {
    }

    #[Override]
    public function getType(): string
    {
        return 'library-item';
    }

    #[Override]
    protected function serializePayload(): array
    {
        return [
            'id' => (string) $this->item->getId()->getValue(),
            'object' => self::resolveObjectType($this->item),
        ];
    }

    private static function resolveObjectType(
        AbstractLibraryItemEntity $item
    ): string {
        return match (true) {
            $item instanceof ImageEntity => 'image',
            $item instanceof VideoEntity => 'video',
            $item instanceof DocumentEntity => 'document',
            $item instanceof SpeechEntity => 'speech',
            $item instanceof TranscriptionEntity => 'transcription',
            default => 'library_item',
        };
    }
}
