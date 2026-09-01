<?php

declare(strict_types=1);

namespace Preset\Domain\Placeholder;

class ParserService
{
    public function __construct(
        private PlaceholderFactory $factory
    ) {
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

        $pattern = '/{\s*([^}]+)\s*}/';
        preg_match_all($pattern, $template, $matches);

        foreach ($matches[1] as $match) {
            $plch = $this->getPlaceholder($match);

            if ($plch) {
                $placeholders[] = $plch;
            }
        }

        // Remove duplicates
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

        return $placeholders;
    }

    public function fillTemplate(string $template, array $params = []): string
    {
        $pattern = '/{\s*([^}]+)\s*}/';

        return preg_replace_callback($pattern, function ($matches) use ($params) {
            $plch = $this->getPlaceholder($matches[1]);

            if (!$plch) {
                return $matches[0];
            }

            $value = $params[$plch->name] ?? null;

            return match (true) {
                $plch instanceof TablePlaceholder => $this->renderTableValue($plch, $value),
                $value === null => $matches[0],
                is_scalar($value) => (string) $value,
                default => (string) json_encode(
                    $value,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
            };
        }, $template) ?? $template;
    }

    private function getPlaceholder(string $plch): ?PlaceholderInterface
    {
        $parts = explode('|', $plch);

        array_walk($parts, fn (&$part) => $part = trim($part));
        array_filter($parts);

        if (count($parts) < 1) {
            return null;
        }

        $name = array_shift($parts);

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
            if (is_array($decoded)) {
                $value = $decoded;
            }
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
