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
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Entities\VideoEntity;

final class StreamPartAssembler
{
    public function __construct(
        private ToolResultSourceExtractor $sources = new ToolResultSourceExtractor(),
    ) {
    }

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

        $persistedResult = $this->persistableToolResult($stream->name, $stream->result);
        $existing = $parts->findToolById($stream->id);
        $parts = $existing
            ? $parts->replaceToolById(
                $stream->id,
                new ToolPart(
                    $existing->id,
                    $existing->name,
                    $existing->params,
                    'result',
                    $persistedResult
                )
            )
            : $parts->append(
                new ToolPart(
                    $stream->id,
                    $stream->name,
                    $stream->params,
                    'result',
                    $persistedResult
                )
            );

        // The pages the tool actually visited, taken from its own result. This
        // is what gives the answer a clickable source list; the model is never
        // asked to reproduce a URL, so it cannot get one wrong.
        return $this->appendSources(
            $parts,
            $this->sources->extract($stream->name, $stream->result)
        );
    }

    private function persistableToolResult(string $name, string $result): string
    {
        if ($name !== WorkspaceKnowledgeCitationGuard::TOOL) {
            return $result;
        }

        $decoded = json_decode($result, true);
        if (!is_array($decoded)) {
            return '{"status":"abstain","reason":"INVALID_TOOL_RESULT","citations":[]}';
        }

        // Passages are required inside the provider loop, but never in the
        // browser response or persisted conversation. Keep only the evidence
        // needed by the deterministic final guard and the source cards.
        $safe = [
            'status' => is_string($decoded['status'] ?? null) ? $decoded['status'] : 'abstain',
            'reason' => is_string($decoded['reason'] ?? null) ? $decoded['reason'] : null,
            // Where it searched: the guard offers to widen a folder-only search.
            'scope' => in_array($decoded['scope'] ?? null, ['folder', 'workspace', 'workspace_fallback'], true) ? $decoded['scope'] : null,
            'citations' => is_array($decoded['citations'] ?? null) ? $decoded['citations'] : [],
            // Links quoted by the documents themselves, without their text: an
            // answer passing one on (a form, a template) did not invent it.
            'passage_urls' => self::passageUrls($decoded['passages'] ?? null),
        ];
        $encoded = json_encode($safe, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded)
            ? $encoded
            : '{"status":"abstain","reason":"ENCODING_FAILED","citations":[]}';
    }

    /** @return list<string> the http(s) links written in the passages, at most 50 */
    private static function passageUrls(mixed $passages): array
    {
        $urls = [];
        foreach (is_array($passages) ? $passages : [] as $passage) {
            if (is_array($passage) && is_string($passage['content'] ?? null)
                && preg_match_all('~https?://[^\s<>"\'()\[\]]+~iu', $passage['content'], $matches) > 0) {
                foreach ($matches[0] as $url) {
                    $urls[rtrim($url, '.,;:!?')] = true;
                }
            }
        }

        return array_slice(array_keys($urls), 0, 50);
    }

    /**
     * @param list<SourcePart> $sources
     */
    private function appendSources(PartCollection $parts, array $sources): PartCollection
    {
        if ($sources === []) {
            return $parts;
        }

        [$knownUrls, $takenCitationIds] = $this->sourceCitationState($parts);

        foreach ($sources as $source) {
            $parts = $this->appendSource(
                $parts,
                $source,
                $knownUrls,
                $takenCitationIds,
            );
        }

        return $parts;
    }

    /**
     * @return array{array<string,true>,array<string,true>}
     */
    private function sourceCitationState(PartCollection $parts): array
    {
        $knownUrls = [];
        $takenCitationIds = [];

        foreach ($parts->all() as $part) {
            if (!$part instanceof SourcePart) {
                continue;
            }

            $knownUrls[$part->url] = true;
            if ($part->citationId !== null) {
                $takenCitationIds[$part->citationId] = true;
            }
        }

        return [$knownUrls, $takenCitationIds];
    }

    /**
     * @param array<string,true> $knownUrls
     * @param array<string,true> $takenCitationIds
     */
    private function appendSource(
        PartCollection $parts,
        SourcePart $source,
        array &$knownUrls,
        array &$takenCitationIds,
    ): PartCollection {
        // Two searches commonly return the same page, and a provider may have
        // emitted it natively already.
        if (isset($knownUrls[$source->url])) {
            return $parts;
        }

        $knownUrls[$source->url] = true;
        // Never rename a marker after the model has seen it. If a later tool
        // call reuses an id for a different URL, the final citation guard will
        // reject the whole answer as ambiguous.
        if ($source->citationId !== null && !isset($takenCitationIds[$source->citationId])) {
            $takenCitationIds[$source->citationId] = true;
        }

        return $parts->append($source);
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
            $item instanceof SpeechEntity => 'speech',
            $item instanceof TranscriptionEntity => 'transcription',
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

        // Carried into the persisted part so reopening the conversation still
        // says which side broke, instead of degrading to a bare sentence.
        return $parts->append(new ErrorPart(
            $stream->message,
            $stream->code,
            $stream->reference,
            $stream->retryable,
        ));
    }
}
