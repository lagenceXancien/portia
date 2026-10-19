<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use RuntimeException;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\Intelligence\WatchAnalysisRequest;

final class WatchPromptCatalog
{
    public const EXTRACT_VERSION = 'watch-extract-v2';
    public const SCHEMA_VERSION = 'watch-signal-v2';
    public const SUMMARIZE_VERSION = 'watch-summarize-v1';
    public const SUMMARY_SCHEMA_VERSION = 'watch-run-summary-v1';
    public const EDITORIALIZE_VERSION = 'watch-editorialize-v1';
    public const ARTICLE_SCHEMA_VERSION = 'watch-signal-article-v1';

    public function extraction(WatchAnalysisRequest $request): string
    {
        $template = $this->read('resources/prompts/watch/v1/extract.md');
        $schema = $this->read('resources/schemas/watch-signal-v2.json');
        $text = mb_substr($request->document->text, 0, 60_000);

        return strtr($template, [
            '{{SCHEMA}}' => $schema,
            '{{TOPIC}}' => trim($request->topic) ?: 'Changements importants pour cette source',
            '{{URL}}' => $request->url,
            '{{LANGUAGE}}' => $request->language,
            '{{DOCUMENT}}' => $text,
        ]);
    }

    /**
     * Lead paragraph of the briefing. Only already verified signals are handed
     * to the model, and the prompt forbids adding anything beyond them.
     *
     * @param non-empty-list<CorroboratedWatchSignal> $signals
     */
    public function summary(array $signals, string $topic, string $language = 'fr'): string
    {
        $template = $this->read('resources/prompts/watch/v1/summarize.md');
        $schema = $this->read('resources/schemas/watch-run-summary-v1.json');

        $lines = [];
        foreach (array_slice($signals, 0, 20) as $signal) {
            $lines[] = sprintf(
                '- [%s] %s (%d source%s%s)',
                mb_strtoupper($signal->severity->value),
                mb_substr($signal->claim, 0, 500),
                $signal->corroborationCount,
                $signal->corroborationCount > 1 ? 's' : '',
                $signal->primaryOfficial ? ', source officielle' : '',
            );
        }

        return strtr($template, [
            '{{SCHEMA}}' => $schema,
            '{{TOPIC}}' => trim($topic) ?: 'Changements importants pour cette veille',
            '{{LANGUAGE}}' => $language,
            '{{SIGNALS}}' => implode("\n", $lines),
        ]);
    }

    /**
     * The article written about a single verified signal. The claim and its
     * verbatim quote are the only factual material handed over, so the piece
     * can interpret but never invent.
     */
    public function article(
        CorroboratedWatchSignal $signal,
        string $topic,
        ?string $objective,
        string $language = 'fr',
    ): string {
        $template = $this->read('resources/prompts/watch/v1/editorialize.md');
        $schema = $this->read('resources/schemas/watch-signal-article-v1.json');
        $sources = $signal->sourceUrls !== [] ? $signal->sourceUrls : $signal->sourceDomains;

        return strtr($template, [
            '{{SCHEMA}}' => $schema,
            '{{TOPIC}}' => trim($topic) ?: 'Changements importants pour cette veille',
            '{{OBJECTIVE}}' => trim((string) $objective) ?: 'Non précisé.',
            '{{LANGUAGE}}' => $language,
            '{{CLAIM}}' => mb_substr($signal->claim, 0, 4000),
            '{{QUOTE}}' => mb_substr($signal->sourceQuote, 0, 1000),
            '{{SOURCES}}' => implode(', ', array_slice($sources, 0, 8)) ?: 'Non communiquées.',
            '{{TYPE}}' => $signal->type->value,
            '{{EVENT_DATE}}' => $signal->eventDate?->format('Y-m-d') ?? 'Non datée par la source.',
        ]);
    }

    private function read(string $relativePath): string
    {
        $path = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if (!is_string($contents) || trim($contents) === '') {
            throw new RuntimeException('Missing versioned watch intelligence resource: ' . $relativePath);
        }
        return $contents;
    }
}
