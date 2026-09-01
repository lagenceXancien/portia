<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Stream\LibraryItemPart;
use Generator;

final class ToolResponseStream
{
    /**
     * @return Generator<int,Chunk|LibraryItemPart>
     */
    public function attachments(CallResponse $response): Generator
    {
        if ($response->item !== null) {
            yield new LibraryItemPart($response->item);
        }

        if ($response->file !== null) {
            yield new Chunk($response->file);
        }
    }
}
