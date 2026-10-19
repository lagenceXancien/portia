<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Parts\SourcePart;

/**
 * Pulls the pages a web tool actually visited out of its result.
 *
 * The chat had no links. Not broken ones — none. The answer's sources were
 * whatever the model had typed as prose: sometimes a bare title, sometimes an
 * invented `[S1]` marker, once a grouped `[^1, ^3, ^4]` that is not valid
 * footnote syntax and rendered as literal text. Three formats, no anchors.
 *
 * Asking the model to write the URL correctly is the wrong contract: it is a
 * long opaque string it has no reason to reproduce faithfully, and every extra
 * instruction is one more thing it can ignore. The exact URLs are already in
 * the tool result — `web_search` even labels each one `S1`, `S2`, … The source
 * list is therefore built from that data, and the model is never in the path.
 *
 * Deliberately tolerant: an unknown shape yields nothing rather than throwing.
 * A malformed result must not cost the user their answer.
 */
final class ToolResultSourceExtractor
{
    /** Beyond this a "source list" is noise, not attribution. */
    private const MAX_SOURCES = 20;

    /**
     * @return list<SourcePart>
     */
    public function extract(string $toolName, ?string $result): array
    {
        if ($result === null || trim($result) === '') {
            return [];
        }

        $decoded = json_decode($result, true);

        if (!is_array($decoded)) {
            return [];
        }

        $found = match ($toolName) {
            'web_search', 'google_search' => $this->fromSearch($decoded),
            'web_read', 'web_extract', 'web_scrap' => $this->fromPage($decoded),
            'site_map', 'site_crawl' => $this->fromCrawl($decoded),
            'search_workspace_knowledge' => $this->fromWorkspaceKnowledge($decoded),
            default => [],
        };

        return $this->dedupe($found);
    }

    /**
     * @param array<string,mixed> $decoded
     *
     * @return list<array{url: string, title: ?string, id: ?string}>
     */
    private function fromSearch(array $decoded): array
    {
        $payload = $decoded['web_search'] ?? $decoded['google_search'] ?? [];

        if (!is_array($payload)) {
            return [];
        }

        $citations = $payload['citations'] ?? [];

        if (!is_array($citations)) {
            return [];
        }

        $sources = [];

        foreach ($citations as $citation) {
            if (!is_array($citation)) {
                continue;
            }

            $sources[] = [
                'url' => (string) ($citation['url'] ?? ''),
                'title' => $this->text($citation['title'] ?? null),
                // The label the model sees in the same result, so an inline
                // [S1] in its answer can be resolved back to this page.
                'id' => $this->text($citation['id'] ?? null),
            ];
        }

        return $sources;
    }

    /**
     * @param array<string,mixed> $decoded
     *
     * @return list<array{url: string, title: ?string, id: ?string}>
     */
    private function fromPage(array $decoded): array
    {
        foreach (['web_read', 'web_extract', 'web_scrap'] as $key) {
            $payload = $decoded[$key] ?? null;

            if (!is_array($payload)) {
                continue;
            }

            // `source_url` is where the page finally resolved; prefer it over
            // the requested one so a redirect is credited to its destination.
            $url = (string) ($payload['source_url'] ?? $payload['url'] ?? '');

            return [[
                'url' => $url,
                'title' => $this->text($payload['title'] ?? null),
                'id' => null,
            ]];
        }

        return [];
    }

    /**
     * @param array<string,mixed> $decoded
     *
     * @return list<array{url: string, title: ?string, id: ?string}>
     */
    private function fromCrawl(array $decoded): array
    {
        foreach (['site_map', 'site_crawl'] as $key) {
            $payload = $decoded[$key] ?? null;

            if (!is_array($payload)) {
                continue;
            }

            $pages = $payload['pages'] ?? $payload['links'] ?? $payload['results'] ?? [];

            if (!is_array($pages)) {
                return [];
            }

            $sources = [];

            foreach ($pages as $page) {
                if (is_string($page)) {
                    $sources[] = ['url' => $page, 'title' => null, 'id' => null];
                    continue;
                }

                if (!is_array($page)) {
                    continue;
                }

                $sources[] = [
                    'url' => (string) ($page['url'] ?? ''),
                    'title' => $this->text($page['title'] ?? null),
                    'id' => null,
                ];
            }

            return $sources;
        }

        return [];
    }

    /**
     * AX Brain returns citations at the root of its typed result. Passages are
     * intentionally ignored: they are untrusted retrieval data, not UI data.
     *
     * @param array<string,mixed> $decoded
     * @return list<array{url: string, title: ?string, id: ?string}>
     */
    private function fromWorkspaceKnowledge(array $decoded): array
    {
        $citations = $decoded['citations'] ?? [];
        if (!is_array($citations)) {
            return [];
        }

        $sources = [];
        foreach ($citations as $citation) {
            if (!is_array($citation)) {
                continue;
            }
            $pages = is_array($citation['pages'] ?? null) ? array_filter($citation['pages'], 'is_int') : [];
            // "p." reads the same in French and English.
            $pageLabel = $pages !== [] ? 'p. ' . implode(', ', $pages) : null;
            $title = $this->text($citation['title'] ?? null);
            $sources[] = [
                'url' => (string) ($citation['url'] ?? ''),
                'title' => $title,
                'id' => $this->text($citation['id'] ?? null),
                'snippet' => $pageLabel,
            ];
        }

        return $sources;
    }

    /**
     * @param list<array{url: string, title: ?string, id?: ?string, snippet?: ?string}> $found
     *
     * @return list<SourcePart>
     */
    private function dedupe(array $found): array
    {
        $seen = [];
        $sources = [];

        foreach ($found as $candidate) {
            $url = trim($candidate['url']);

            if (!$this->isPublicHttpUrl($url) || $this->isProviderUrl($url) || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $sources[] = new SourcePart(
                $url,
                $candidate['title'],
                $candidate['snippet'] ?? null,
                $candidate['id'] ?? null
            );

            if (count($sources) >= self::MAX_SOURCES) {
                break;
            }
        }

        return $sources;
    }

    /** A source the reader cannot open is not worth listing. */
    private function isPublicHttpUrl(string $url): bool
    {
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        return in_array(
            strtolower((string) parse_url($url, PHP_URL_SCHEME)),
            ['http', 'https'],
            true
        );
    }

    private function isProviderUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host === 'pinecone.io' || str_ends_with($host, '.pinecone.io')) {
            return true;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        foreach (array_keys($query) as $key) {
            if (preg_match('/^(?:x-amz-|sig$|signature$|token$|se$|sp$|sv$)/i', (string) $key) === 1) {
                return true;
            }
        }

        return false;
    }

    private function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
