<?php

declare(strict_types=1);

namespace Ai\Application\Services;

/**
 * Stable facade for converting between Markdown and the Editor.js document format.
 *
 * Parsing, normalization and serialization are deliberately separate so each
 * representation can evolve without coupling every caller to those details.
 */
final class EditorDocumentFormatter
{
    private EditorMarkdownParser $parser;
    private EditorMarkdownSerializer $serializer;
    private EditorValueNormalizer $normalizer;

    public function __construct(
        ?EditorMarkdownParser $parser = null,
        ?EditorMarkdownSerializer $serializer = null,
        ?EditorValueNormalizer $normalizer = null,
    ) {
        $inlineMarkup = new EditorInlineMarkupConverter();
        $this->normalizer = $normalizer
            ?? new EditorValueNormalizer(new EditorBlockNormalizer($inlineMarkup));
        $this->parser = $parser
            ?? new EditorMarkdownParser($inlineMarkup, $this->normalizer);
        $this->serializer = $serializer
            ?? new EditorMarkdownSerializer($inlineMarkup);
    }

    public function blankEditorValue(): array
    {
        return $this->normalizer->blank();
    }

    public function markdownToEditorValue(?string $markdown): array
    {
        return $this->parser->parse($markdown);
    }

    public function editorValueToMarkdown(mixed $editorValue): string
    {
        $normalized = $this->normalizer->normalize($editorValue);
        return $this->serializer->serialize(
            $this->normalizer->extractBlocks($normalized)
        );
    }

    public function ensureEditorValue(mixed $editorValue, ?string $markdown): array
    {
        $markdown = (string) $markdown;
        if ($editorValue === null) {
            return $this->markdownToEditorValue($markdown);
        }

        $normalized = $this->normalizer->normalize($editorValue);
        if (($normalized['blocks'] ?? []) !== [] || trim($markdown) === '') {
            return $normalized;
        }

        return $this->markdownToEditorValue($markdown);
    }

    public function normalizeEditorValue(mixed $editorValue): array
    {
        return $this->normalizer->normalize($editorValue);
    }
}
