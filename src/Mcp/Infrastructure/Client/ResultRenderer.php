<?php

declare(strict_types=1);

namespace Mcp\Infrastructure\Client;

/**
 * Turns a tool's CallToolResult into the single string a model is given.
 *
 * - Text blocks are kept as they are.
 * - Structured content is shown as JSON. The protocol asks servers to repeat
 *   it as a text block for older clients, so a text block that is just that
 *   repetition is dropped rather than shown twice. For a tool whose result
 *   is drawn in its own interface it is left out altogether when there is
 *   text: MCP Apps reserve it for the interface, and it is often large.
 * - Images and audio become a one-line note. Their base64 would cost more
 *   context than the rest of the conversation and tell a text model nothing.
 * - Resource links are described, never fetched: following a URL a server
 *   chose would be a fresh way to make this server request anything.
 *
 * Not a sanitiser. What comes out is still the server's text, and is fenced
 * as untrusted before any model sees it.
 */
final class ResultRenderer
{
    /** The same budget the web scraping tool gives a page. */
    public const MAX_CHARS = 128000;

    /**
     * @param array<string,mixed> $result
     * @param bool $forInterface Whether the result is also drawn in the
     *  tool's own interface.
     */
    public function render(array $result, bool $forInterface = false): RenderedResult
    {
        $parts = [];
        $hasStructured = array_key_exists('structuredContent', $result);
        $structured = $result['structuredContent'] ?? null;

        if ($hasStructured && $forInterface && $this->hasText($result)) {
            $hasStructured = false;
            $structured = null;
        } elseif ($hasStructured) {
            $parts[] = (string) json_encode(
                $structured,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        }

        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $block) {
            if (!is_array($block)) {
                continue;
            }

            if (
                $hasStructured
                && ($block['type'] ?? null) === 'text'
                && is_string($block['text'] ?? null)
                && json_decode($block['text'], true) == $structured
            ) {
                continue;
            }

            $rendered = $this->block($block);

            if ($rendered !== null && $rendered !== '') {
                $parts[] = $rendered;
            }
        }

        $text = trim(implode("\n\n", $parts));

        if ($text === '') {
            $text = '(The tool returned no content.)';
        }

        if (mb_strlen($text) > self::MAX_CHARS) {
            $text = mb_substr($text, 0, self::MAX_CHARS)
                . sprintf("\n\n[Truncated: the result was longer than %d characters.]", self::MAX_CHARS);
        }

        return new RenderedResult($text, ($result['isError'] ?? false) === true);
    }

    /**
     * Whether the content has a text block that is not just the structured
     * content repeated.
     *
     * @param array<string,mixed> $result
     */
    private function hasText(array $result): bool
    {
        foreach (is_array($result['content'] ?? null) ? $result['content'] : [] as $block) {
            if (
                is_array($block)
                && ($block['type'] ?? null) === 'text'
                && is_string($block['text'] ?? null)
                && trim($block['text']) !== ''
                && json_decode($block['text'], true) != ($result['structuredContent'] ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $block
     */
    private function block(array $block): ?string
    {
        $type = $block['type'] ?? null;

        return match ($type) {
            'text' => is_string($block['text'] ?? null) ? $block['text'] : null,
            'image', 'audio' => sprintf(
                '[%s omitted: %s, %s]',
                $type === 'image' ? 'Image' : 'Audio',
                $this->mime($block['mimeType'] ?? null),
                $this->size($block['data'] ?? null)
            ),
            'resource_link' => $this->link($block),
            'resource' => $this->embedded(is_array($block['resource'] ?? null) ? $block['resource'] : []),
            default => sprintf('[Unsupported content omitted: %s]', $this->label($type)),
        };
    }

    /**
     * @param array<string,mixed> $block
     */
    private function link(array $block): string
    {
        $name = $block['title'] ?? $block['name'] ?? null;

        return sprintf(
            '[Linked resource%s: %s%s]',
            is_string($name) ? ' "' . $this->label($name) . '"' : '',
            is_string($block['uri'] ?? null) ? mb_substr($block['uri'], 0, 2048) : 'unknown address',
            is_string($block['mimeType'] ?? null) ? ', ' . $this->mime($block['mimeType']) : ''
        );
    }

    /**
     * @param array<string,mixed> $resource
     */
    private function embedded(array $resource): string
    {
        $uri = is_string($resource['uri'] ?? null) ? mb_substr($resource['uri'], 0, 2048) : null;

        if (is_string($resource['text'] ?? null)) {
            return $uri === null ? $resource['text'] : "[Resource {$uri}]\n" . $resource['text'];
        }

        return sprintf(
            '[Binary resource omitted: %s, %s, %s]',
            $uri ?? 'unnamed',
            $this->mime($resource['mimeType'] ?? null),
            $this->size($resource['blob'] ?? null)
        );
    }

    private function mime(mixed $mime): string
    {
        return is_string($mime) && preg_match('#^[\w.+-]+/[\w.+-]+$#', $mime)
            ? $mime
            : 'unknown type';
    }

    /**
     * Decoded size of base64 data, without decoding it.
     */
    private function size(mixed $base64): string
    {
        if (!is_string($base64)) {
            return 'unknown size';
        }

        $bytes = (int) floor(strlen($base64) * 3 / 4) - substr_count(substr($base64, -2), '=');

        return $bytes >= 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : max(1, (int) round($bytes / 1024)) . ' KB';
    }

    private function label(mixed $value): string
    {
        return is_string($value)
            ? mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', $value) ?? '', 0, 200)
            : 'unknown';
    }
}
