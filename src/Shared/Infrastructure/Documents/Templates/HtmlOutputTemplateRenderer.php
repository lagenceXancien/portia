<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

class HtmlOutputTemplateRenderer implements OutputTemplateRendererInterface
{
    public function render(
        string $templateContents,
        string $downloadName,
        array $scalars,
        array $collections = [],
    ): TemplateRenderResult {
        $rendered = preg_replace_callback(
            '/<tr\b[^>]*>[\s\S]*?<\/tr>/i',
            function (array $matches) use ($collections, $scalars): string {
                $rowTemplate = $matches[0];
                preg_match_all('/\$\{([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\}/', $rowTemplate, $placeholders, PREG_SET_ORDER);

                if ($placeholders === []) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars);
                }

                $collectionNames = array_values(array_unique(array_map(
                    static fn(array $placeholder): string => $placeholder[1],
                    $placeholders
                )));

                if (count($collectionNames) !== 1) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars);
                }

                $collection = $collectionNames[0];
                $rows = $collections[$collection] ?? null;
                if ($rows === null) {
                    return $this->replaceScalarTokens($rowTemplate, $scalars);
                }

                if ($rows === []) {
                    return '';
                }

                $buffer = '';
                foreach ($rows as $row) {
                    $buffer .= $this->replaceCollectionTokens(
                        $this->replaceScalarTokens($rowTemplate, $scalars),
                        $collection,
                        $row
                    );
                }

                return $buffer;
            },
            $templateContents
        );

        $rendered = $this->replaceScalarTokens($rendered ?? $templateContents, $scalars);

        return new TemplateRenderResult($rendered, $downloadName . '.html');
    }

    /**
     * @param array<string,string> $scalars
     */
    private function replaceScalarTokens(string $template, array $scalars): string
    {
        return preg_replace_callback(
            '/\$\{([a-zA-Z0-9_]+)\}/',
            function (array $matches) use ($scalars): string {
                $key = $matches[1];
                $value = $scalars[$key] ?? '';

                return $key === 'document_html'
                    ? $value
                    : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $template
        ) ?? $template;
    }

    /**
     * @param array<string,string> $row
     */
    private function replaceCollectionTokens(string $template, string $collection, array $row): string
    {
        $pattern = sprintf('/\$\{%s\.([a-zA-Z0-9_]+)\}/', preg_quote($collection, '/'));

        return preg_replace_callback(
            $pattern,
            static function (array $matches) use ($row): string {
                return htmlspecialchars(
                    $row[$matches[1]] ?? '',
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );
            },
            $template
        ) ?? $template;
    }
}
