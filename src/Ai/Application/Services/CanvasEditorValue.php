<?php

declare(strict_types=1);

namespace Ai\Application\Services;

/**
 * A Canvas document (Markdown) as the document editor reads and writes it (02/10): the same
 * conversion as documents, but a paragraph or a quote written over several lines keeps its
 * line breaks, as the Canvas shows them, where the documents' conversion joins its lines.
 */
final class CanvasEditorValue
{
    /** Holds a line break through the conversion, which keeps it as any other character. */
    private const BREAK = "\u{E000}";

    public function __construct(private EditorDocumentFormatter $formatter = new EditorDocumentFormatter())
    {
    }

    public function fromMarkdown(string $markdown): array
    {
        $value = $this->formatter->markdownToEditorValue(self::keepBreaks($markdown));
        array_walk_recursive($value, function (&$text): void {
            if (is_string($text)) { $text = str_replace(self::BREAK, '<br>', $text); }
        });
        // One task list, as written: the conversion makes a block of each box.
        $blocks = [];
        foreach ($value['blocks'] ?? [] as $block) {
            // A picture alone on its line (« ![title](address) », as a media block is written): the media block again.
            if ($block['type'] === 'paragraph' && preg_match('/^!<a href="([^"]+)">(.*)<\/a>$/u', trim((string) ($block['data']['text'] ?? '')), $image)) {
                $url = html_entity_decode($image[1], ENT_QUOTES | ENT_HTML5);
                $block = ['type' => 'avataworkAsset', 'data' => ['asset_type' => 'image', 'presentation_mode' => 'media', 'layout' => 'image-feature',
                    'title' => html_entity_decode(strip_tags($image[2]), ENT_QUOTES | ENT_HTML5), 'preview_url' => $url, 'thumbnail_url' => $url]];
            }
            $last = array_key_last($blocks);
            if ($last !== null && $block['type'] === 'checklist' && $blocks[$last]['type'] === 'checklist') {
                array_push($blocks[$last]['data']['items'], ...$block['data']['items']);
                continue;
            }
            $blocks[] = $block;
        }
        $value['blocks'] = $blocks;

        return $value;
    }

    public function toMarkdown(mixed $value): string
    {
        return $this->formatter->editorValueToMarkdown($value);
    }

    /** A paragraph's or a quote's following lines, put on its first one behind BREAK. */
    private static function keepBreaks(string $markdown): string
    {
        $lines = [];
        $fenced = false;
        $previous = null;
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            $trimmed = trim($line);
            if (preg_match('/^(```|~~~)/', $trimmed)) { $fenced = !$fenced; }
            if ($fenced || $trimmed === '' || str_starts_with($trimmed, '```') || str_starts_with($trimmed, '~~~')) {
                $lines[] = $line;
                $previous = null;
                continue;
            }
            $kind = match (true) {
                (bool) preg_match('/^>\s?/u', $trimmed) => 'quote',
                // A title, an item, a table row, a rule or a picture starts a block of its own.
                (bool) preg_match('/^(#{1,6}\s|[-*+]\s|\d+[.)]\s|\||!\[|(-{3,}|\*{3,}|_{3,})$)/u', $trimmed) => null,
                default => 'text',
            };
            if ($kind !== null && $kind === $previous) {
                $lines[count($lines) - 1] .= self::BREAK . ($kind === 'quote' ? preg_replace('/^>\s?/u', '', $trimmed) : $trimmed);
                continue;
            }
            $lines[] = $line;
            $previous = $kind;
        }

        return implode("\n", $lines);
    }
}
