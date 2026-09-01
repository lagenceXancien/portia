<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Parts\ErrorPart;
use Ai\Domain\ValueObjects\Parts\FilePart;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;
use Ai\Domain\ValueObjects\Stream\LibraryItemPart;
use Ai\Domain\ValueObjects\Stream\ReasoningDeltaPart;
use Ai\Domain\ValueObjects\Stream\ReasoningSectionStartPart;
use Ai\Domain\ValueObjects\Stream\SourcePart as StreamSourcePart;
use Ai\Domain\ValueObjects\Stream\StreamPartInterface;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Stream\ToolCallPart;
use Ai\Domain\ValueObjects\Stream\ToolResultPart;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;

final class StreamPartAssembler
{
    public function fold(PartCollection $parts, StreamPartInterface $stream): PartCollection
    {
        return match ($stream->getType()) {
            'text-delta' => $this->foldTextDelta($parts, $stream),
            'reasoning-section-start' => $this->foldReasoningSectionStart($parts, $stream),
            'reasoning-delta' => $this->foldReasoningDelta($parts, $stream),
            'tool-call' => $this->foldToolCall($parts, $stream),
            'tool-result' => $this->foldToolResult($parts, $stream),
            'library-item' => $this->foldLibraryItem($parts, $stream),
            'source' => $this->foldSource($parts, $stream),
            'error' => $this->foldError($parts, $stream),
            default => $parts,
        };
    }

    private function foldTextDelta(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof TextDeltaPart || $stream->delta === '') {
            return $parts;
        }

        $last = $parts->last();
        if ($last instanceof TextPart) {
            return $parts->replaceLast(
                new TextPart($last->text . $stream->delta)
            );
        }

        return $parts->append(new TextPart($stream->delta));
    }

    private function foldReasoningSectionStart(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof ReasoningSectionStartPart) {
            return $parts;
        }

        $last = $parts->last();
        if ($last instanceof ReasoningPart) {
            $sections = $last->sections;
            $index = max(0, $stream->index);
            while (count($sections) <= $index) {
                $sections[] = ['title' => null, 'text' => ''];
            }
            $sections[$index] = [
                'title' => $stream->title,
                'text' => '',
            ];

            return $parts->replaceLast(new ReasoningPart($sections, $last->text));
        }

        $sections = [];
        $index = max(0, $stream->index);
        while (count($sections) <= $index) {
            $sections[] = ['title' => null, 'text' => ''];
        }
        $sections[$index]['title'] = $stream->title;

        return $parts->append(new ReasoningPart($sections, ''));
    }

    private function foldReasoningDelta(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof ReasoningDeltaPart || $stream->delta === '') {
            return $parts;
        }

        $last = $parts->last();
        if (!$last instanceof ReasoningPart) {
            $last = new ReasoningPart(
                [['title' => $stream->title, 'text' => '']],
                ''
            );
            $parts = $parts->append($last);
        }

        $sections = $last->sections;
        if (empty($sections)) {
            $sections[] = ['title' => $stream->title, 'text' => ''];
        }

        $index = max(0, $stream->sectionIndex);

        while (count($sections) <= $index) {
            $sections[] = ['title' => null, 'text' => ''];
        }

        if ($stream->title !== null && ($sections[$index]['title'] ?? null) === null) {
            $sections[$index]['title'] = $stream->title;
        }

        $sections[$index]['text'] .= $stream->delta;
        $fullText = $last->text . $stream->delta;

        return $parts->replaceLast(new ReasoningPart($sections, $fullText));
    }

    private function foldToolCall(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof ToolCallPart) {
            return $parts;
        }

        return $parts->append(
            new ToolPart(
                $stream->id,
                $stream->name,
                $stream->params,
                'call',
                null
            )
        );
    }

    private function foldToolResult(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof ToolResultPart) {
            return $parts;
        }

        $existing = $parts->findToolById($stream->id);
        if ($existing) {
            return $parts->replaceToolById(
                $stream->id,
                new ToolPart(
                    $existing->id,
                    $existing->name,
                    $existing->params,
                    'result',
                    $stream->result
                )
            );
        }

        return $parts->append(
            new ToolPart(
                $stream->id,
                $stream->name,
                $stream->params,
                'result',
                $stream->result
            )
        );
    }

    private function foldLibraryItem(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof LibraryItemPart) {
            return $parts;
        }

        $item = $stream->item;
        $object = match (true) {
            $item instanceof ImageEntity => 'image',
            $item instanceof VideoEntity => 'video',
            $item instanceof DocumentEntity => 'document',
            default => 'library_item',
        };

        return $parts->append(
            new FilePart((string) $item->getId()->getValue(), $object)
        );
    }

    private function foldSource(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof StreamSourcePart) {
            return $parts;
        }

        return $parts->append(
            new SourcePart($stream->url, $stream->title, $stream->snippet)
        );
    }

    private function foldError(
        PartCollection $parts,
        StreamPartInterface $stream
    ): PartCollection {
        if (!$stream instanceof \Ai\Domain\ValueObjects\Stream\ErrorPart) {
            return $parts;
        }

        return $parts->append(new ErrorPart($stream->message));
    }
}
