<?php

declare(strict_types=1);

namespace Ai\Application\Services;

final class EditorMarkdownParseState
{
    /** @var array<int,array<string,mixed>> */
    private array $blocks = [];

    /** @var array<int,string> */
    private array $paragraph = [];

    /** @var array<int,string> */
    private array $code = [];

    private bool $insideCode = false;

    public function __construct(
        private EditorInlineMarkupConverter $inlineMarkup,
    ) {
    }

    public function consumeFence(string $line): bool
    {
        if (!str_starts_with(trim($line), '```')) {
            return false;
        }

        if ($this->insideCode) {
            $this->blocks[] = [
                'type' => 'code',
                'data' => ['code' => implode("\n", $this->code)],
            ];
            $this->code = [];
            $this->insideCode = false;
            return true;
        }

        $this->flushParagraph();
        $this->insideCode = true;
        return true;
    }

    public function isInsideCode(): bool
    {
        return $this->insideCode;
    }

    public function appendCode(string $line): void
    {
        $this->code[] = $line;
    }

    public function appendParagraph(string $line): void
    {
        $this->paragraph[] = $line;
    }

    public function pushBlock(array $block): void
    {
        $this->flushParagraph();
        $this->blocks[] = $block;
    }

    public function flushParagraph(): void
    {
        if ($this->paragraph === []) {
            return;
        }

        $this->blocks[] = [
            'type' => 'paragraph',
            'data' => [
                'text' => $this->inlineMarkup->markdownToHtml(
                    implode(' ', $this->paragraph)
                ),
            ],
        ];
        $this->paragraph = [];
    }

    public function finish(): array
    {
        if ($this->insideCode) {
            $this->blocks[] = [
                'type' => 'code',
                'data' => ['code' => implode("\n", $this->code)],
            ];
        }

        $this->flushParagraph();
        return $this->blocks;
    }
}
