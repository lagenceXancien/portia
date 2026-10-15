<?php

declare(strict_types=1);

namespace Preset\Domain\Placeholder;

class ParserService
{
    /**
     * A PromptKit field, in either accolade style. Templates are written by
     * hand, so both have always been typed; only one used to be filled in.
     * Anything reading fields out of a template must use this pattern and
     * {@see self::fieldName()}, or it will show the author a field the
     * generation then leaves untouched.
     */
    public const PATTERN = '/{{\s*([^{}]+?)\s*}}|{\s*([^{}]+?)\s*}/';

    public function __construct(
        private PlaceholderFactory $factory
    ) {
    }

    /**
     * The field name as written between the accolades, without them.
     */
    public static function fieldName(string $raw): string
    {
        return trim(trim($raw), "{} \t\n\r\0\x0B");
    }

    /**
     * @return PlaceholderInterface[]
     */
    public function parse(string $template): array
    {
        $placeholders = [];

        if (!$template) {
            return $placeholders;
        }

        preg_match_all(self::PATTERN, $template, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $plch = $this->getPlaceholder($this->innerText($match));

            if ($plch) {
                $placeholders[] = $plch;
            }
        }

        // Remove duplicates. array_values because array_filter keeps the
        // original keys, and a template naming the same placeholder twice would
        // otherwise leave a gap — which json_encode renders as an object rather
        // than the list this method's own signature promises.
        $found = [];
        $placeholders = array_filter(
            $placeholders,
            function ($plch) use (&$found) {
                if (in_array($plch->name, $found)) {
                    return false;
                }

                $found[] = $plch->name;
                return true;
            }
        );

        return array_values($placeholders);
    }

    public function fillTemplate(string $template, array $params = []): string
    {
        return preg_replace_callback(self::PATTERN, function ($matches) use ($params) {
            $plch = $this->getPlaceholder($this->innerText($matches));

            if (!$plch) {
                return $matches[0];
            }

            $value = $params[$plch->name] ?? null;

            return match (true) {
                $plch instanceof TablePlaceholder => $this->renderTableValue($plch, $value),
                // An optional field left empty says nothing (r19): its raw braces went to the AI.
                ($value === null || $value === '') && $plch instanceof AbstractPlaceholder && !$plch->required => '',
                $value === null => $matches[0],
                is_scalar($value) => (string) $value,
                default => (string) json_encode(
                    $value,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            };
        }, $template) ?? $template;
    }

    /**
     * Either accolade style fills one of the two capture groups.
     *
     * @param array<int,string> $match
     */
    private function innerText(array $match): string
    {
        return ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');
    }

    private function getPlaceholder(string $plch): ?PlaceholderInterface
    {
        $parts = explode('|', $plch);

        array_walk($parts, fn (&$part) => $part = trim($part));
        array_filter($parts);

        if (count($parts) < 1) {
            return null;
        }

        $name = self::fieldName((string) array_shift($parts));

        if ($name === '') {
            return null;
        }

        $filters = [];
        foreach ($parts as $part) {
            $part = explode(':', $part, 2);
            array_walk($part, fn (&$p) => $p = trim($p));

            $filters[$part[0]] = $part[1] ?? true;
        }

        return $this->factory->create($name, $filters);
    }

    private function renderTableValue(TablePlaceholder $placeholder, mixed $value): string
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);

            // Rows typed as plain text, one per line, as the V5 wizard asks
            // for them: kept as written rather than dropped from the prompt.
            if (!is_array($decoded)) {
                return trim($value);
            }

            $value = $decoded;
        }

        if (!is_array($value) || $value === []) {
            return '';
        }

        $rows = [];
        foreach ($value as $row) {
            if (!is_array($row)) {
                continue;
            }

            $normalized = [];
            foreach ($placeholder->columns as $column) {
                $normalized[$column['name']] = trim((string) ($row[$column['name']] ?? ''));
            }

            if (implode('', $normalized) !== '') {
                $rows[] = $normalized;
            }
        }

        if ($rows === []) {
            return '';
        }

        $headers = array_map(
            static fn(array $column): string => $column['label'],
            $placeholder->columns
        );

        if ($headers === []) {
            $first = $rows[0];
            $headers = array_keys($first);
            $placeholder->columns = array_map(
                static fn(string $name): array => [
                    'name' => $name,
                    'label' => ucfirst(str_replace('_', ' ', $name)),
                ],
                $headers
            );
        }

        $markdown = [];
        $markdown[] = '| ' . implode(' | ', array_map([$this, 'escapeMarkdownCell'], $headers)) . ' |';
        $markdown[] = '| ' . implode(' | ', array_fill(0, count($headers), '---')) . ' |';

        foreach ($rows as $row) {
            $cells = [];
            foreach ($placeholder->columns as $column) {
                $cells[] = $this->escapeMarkdownCell((string) ($row[$column['name']] ?? ''));
            }

            $markdown[] = '| ' . implode(' | ', $cells) . ' |';
        }

        return implode(PHP_EOL, $markdown);
    }

    private function escapeMarkdownCell(string $value): string
    {
        $value = str_replace(["\r\n", "\r", "\n"], '<br>', trim($value));

        return str_replace('|', '\|', $value);
    }
}
