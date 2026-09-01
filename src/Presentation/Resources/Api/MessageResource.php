<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Application\Services\ReasoningSummaryFormatter;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Entities\SpeechEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\MessageRole;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class MessageResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private MessageEntity $message,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $res = $this->message;
        $items = [];
        $files = iterator_to_array($res->getFiles());
        $fileIds = array_map(
            static fn($file): string => (string) $file->getId(),
            $files
        );

        foreach ($res->getLibraryItems() as $item) {
            match (true) {
                $item instanceof ImageEntity
                    && !$this->isAttachedImageItem($item, $fileIds) =>
                $items[] = new ImageResource($item),

                $item instanceof VideoEntity =>
                $items[] = new VideoResource($item),

                $item instanceof SpeechEntity =>
                $items[] = new SpeechResource($item),

                $item instanceof CompositionEntity =>
                $items[] = new CompositionResource($item),

                $item instanceof DocumentEntity =>
                $items[] = new DocumentResource($item),

                default => null,
            };
        }

        $parts = $res->getParts()->toArray();
        $parts = array_values(array_filter(
            $parts,
            static fn(array $part): bool => ($part['type'] ?? null) !== 'text'
                || trim((string) ($part['text'] ?? $part['content'] ?? '')) !== ''
        ));
        if ($parts === []) {
            $parts = $this->parseContentParts($res->getContent());
        }

        $parts = $this->withGeneratedFileNarrative($res, $parts);
        $textOnly = $this->extractTextContent($parts) ?? $res->getText();

        $data = [
            'object' => 'message',
            'id' => $res->getId(),
            'model' => $res->getModel(),
            'role' => $res->getRole(),
            'content' => $textOnly,
            'parts' => $parts,
            'quote' => $res->getQuote(),
            'cost' => $res->getCost(),
            'created_at' => new DateTimeResource($res->getCreatedAt()),

            'assistant' => $res->getAssistant()
                ? new AssistantResource($res->getAssistant()) : null,

            'parent_id' => $res->getParent()
                ? $res->getParent()->getId() : null,

            'user' => $res->getUser()
                ? new UserResource($res->getUser()) : null,

            'files' => array_map(
                fn($f) => match (true) {
                    $f instanceof ImageFileEntity =>
                    new ImageFileResource(
                        $f,
                        '/api/library/conversations/'
                            . $res->getConversation()->getId()
                            . '/files/' . $f->getId() . '/content'
                    ),

                    default => new FileResource(
                        $f,
                        '/api/library/conversations/'
                            . $res->getConversation()->getId()
                            . '/files/' . $f->getId() . '/content'
                    ),
                },
                $files
            ),

            'speech' => $res->getSpeechFile()
                ? new FileResource(
                    $res->getSpeechFile(),
                    '/api/library/conversations/'
                        . $res->getConversation()->getId()
                        . '/files/' . $res->getSpeechFile()->getId() . '/content'
                ) : null,

            'items' => $items,
            'conversation' => $res->getConversation()->getId(),
        ];

        if (in_array('conversation', $this->extend)) {
            $data['conversation'] = new ConversationResource(
                $res->getConversation()
            );
        }

        if (in_array('meta', $this->extend, true)) {
            $data['meta'] = $res->getMeta();
        }

        return $data;
    }

    /**
     * When generate_image produces the image synchronously, the output file is
     * attached to the message. Hide the matching Studio library item in chat so
     * the user sees the actual image, not a link that looks like generation.
     *
     * @param string[] $fileIds
     */
    private function isAttachedImageItem(ImageEntity $item, array $fileIds): bool
    {
        $output = $item->getOutputFile();

        return $output !== null && in_array((string) $output->getId(), $fileIds, true);
    }

    /**
     * Parse content with <think> and <tool> tags into a structured parts array.
     *
     * Tool params are intentionally matched greedily because legacy messages can
     * contain apostrophes inside the JSON payload (for example French text such
     * as l'action), while the attribute itself is wrapped in single quotes.
     *
     * @return array<int,array<string,mixed>>
     */
    private function parseContentParts(Content $content): array
    {
        $raw = $content->value;

        if ($raw === null || trim($raw) === '') {
            return [];
        }

        if (strpos($raw, '<think') === false && strpos($raw, '<tool') === false) {
            return [['type' => 'text', 'text' => $raw]];
        }

        $parts = [];
        $pattern = '/<(think|tool)\b([^>]*)>(.*?)<\/\1>/su';
        $offset = 0;

        if (preg_match_all($pattern, $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $matchStart = $match[0][1];
                $matchLength = strlen($match[0][0]);

                if ($matchStart > $offset) {
                    $textBefore = substr($raw, $offset, $matchStart - $offset);
                    $this->appendResidualParts($parts, $textBefore);
                }

                $tagType = $match[1][0];
                $attributes = trim($match[2][0]);
                $innerContent = $match[3][0];

                if ($tagType === 'think') {
                    $explicitSummary = $this->extractAttribute($attributes, 'summary');

                    if (trim($innerContent) !== '') {
                        $summary = ReasoningSummaryFormatter::summarize(
                            $explicitSummary ?: $innerContent
                        );

                        $parts[] = [
                            'type' => 'reasoning',
                            'text' => $innerContent,
                            'sections' => [[
                                'title' => $summary,
                                'text' => $innerContent,
                            ]],
                        ];
                    }
                } elseif ($tagType === 'tool') {
                    $name = $this->extractAttribute($attributes, 'name') ?? '';
                    $params = $this->extractToolParams($attributes);

                        $parts[] = [
                            'type' => 'tool',
                            'id' => 'legacy-tool-' . count($parts),
                            'name' => $name,
                            'params' => $params,
                            'state' => 'result',
                            'result' => $innerContent,
                        ];
                }

                $offset = $matchStart + $matchLength;
            }
        }

        if ($offset < strlen($raw)) {
            $remaining = substr($raw, $offset);
            $this->appendResidualParts($parts, $remaining);
        }

        return $parts;
    }

    /**
     * @param array<int,array<string,mixed>> $parts
     */
    private function appendResidualParts(array &$parts, string $text): void
    {
        $text = $this->cleanResidualToolMarkup($text);

        if (trim($text) === '') {
            return;
        }

        if (
            !preg_match(
                '/<(think|tool)\b([^>]*)>(.*)$/su',
                $text,
                $match,
                PREG_OFFSET_CAPTURE
            )
        ) {
            $parts[] = ['type' => 'text', 'text' => $text];
            return;
        }

        $matchStart = $match[0][1];
        if ($matchStart > 0) {
            $before = substr($text, 0, $matchStart);
            $before = $this->cleanResidualToolMarkup($before);
            if (trim($before) !== '') {
                $parts[] = ['type' => 'text', 'text' => $before];
            }
        }

        $tagType = $match[1][0];
        $attributes = trim($match[2][0]);
        $innerContent = $match[3][0] ?? '';

        if ($tagType === 'think' && trim($innerContent) !== '') {
            $summary = $this->extractAttribute($attributes, 'summary')
                ?: $innerContent;
            $summary = ReasoningSummaryFormatter::summarize($summary);

            $parts[] = [
                'type' => 'reasoning',
                'text' => $innerContent,
                'sections' => [[
                    'title' => $summary,
                    'text' => $innerContent,
                ]],
            ];
            return;
        }

        if ($tagType === 'tool') {
            $parts[] = [
                'type' => 'tool',
                'id' => 'legacy-tool-' . count($parts),
                'name' => $this->extractAttribute($attributes, 'name') ?? '',
                'params' => $this->extractToolParams($attributes),
                'state' => 'call',
                'result' => null,
            ];
        }
    }

    private function cleanResidualToolMarkup(string $text): string
    {
        return preg_replace('/<\/(?:tool|think)>/iu', '', $text) ?? $text;
    }

    private function extractAttribute(string $attributes, string $name): ?string
    {
        $pattern = sprintf('/\b%s="([^"]*)"/su', preg_quote($name, '/'));
        if (preg_match($pattern, $attributes, $matches)) {
            return $matches[1];
        }

        $pattern = sprintf("/\b%s='([^']*)'/su", preg_quote($name, '/'));
        if (preg_match($pattern, $attributes, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Legacy tool tags store params as the last attribute in the opening tag.
     * We keep the regex greedy so embedded apostrophes stay inside the JSON.
     *
     * @return array<string,mixed>
     */
    private function extractToolParams(string $attributes): array
    {
        $attributes = trim($attributes);
        $json = null;

        if (preg_match("/\bparams='(.*)'\s*$/su", $attributes, $matches)) {
            $json = $matches[1];
        } elseif (preg_match('/\bparams="(.*)"\s*$/su', $attributes, $matches)) {
            $json = $matches[1];
        }

        if ($json === null || trim($json) === '') {
            return [];
        }

        $decoded = json_decode(
            html_entity_decode($json, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            true
        );

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Concatenate only the text parts (excluding thinking) for backward compat.
     */
    private function extractTextContent(array $parts): ?string
    {
        $textParts = array_filter(
            $parts,
            fn(array $part): bool => ($part['type'] ?? null) === 'text'
        );

        if (empty($textParts)) {
            return null;
        }

        $content = implode('', array_map(
            fn(array $part): string => (string) ($part['text'] ?? $part['content'] ?? ''),
            $textParts
        ));

        return trim($content) !== '' ? $content : null;
    }

    /**
     * Provide a friendly fallback when the assistant only produced a file.
     *
     * @param array<int,array<string,mixed>> $parts
     * @return array<int,array<string,mixed>>
     */
    private function withGeneratedFileNarrative(
        MessageEntity $message,
        array $parts
    ): array {
        if ($message->getRole() !== MessageRole::ASSISTANT) {
            return $parts;
        }

        if ($this->extractTextContent($parts) !== null) {
            return $parts;
        }

        $files = array_values(array_filter(
            iterator_to_array($message->getFiles()),
            fn($file) => $file instanceof FileEntity && !$file instanceof ImageFileEntity
        ));

        if ($files === []) {
            return $parts;
        }

        $parts[] = [
            'type' => 'text',
            'text' => $this->buildGeneratedFileNarrative($files),
        ];

        return $parts;
    }

    /**
     * @param array<int,FileEntity> $files
     */
    private function buildGeneratedFileNarrative(array $files): string
    {
        if (count($files) > 1) {
            return 'Your files are ready. They are attached to this message and available to download.';
        }

        $file = $files[0];

        $intro = match (strtolower($file->getExtension())) {
            'pdf' => 'Your PDF is ready.',
            'docx' => 'Your Word document is ready.',
            'xlsx' => 'Your spreadsheet is ready.',
            'csv' => 'Your CSV export is ready.',
            'json' => 'Your JSON file is ready.',
            'xml' => 'Your XML file is ready.',
            'md', 'markdown' => 'Your Markdown document is ready.',
            'html' => 'Your HTML document is ready.',
            default => 'Your file is ready.',
        };

        return $intro . ' It is attached to this message and available to download.';
    }
}
