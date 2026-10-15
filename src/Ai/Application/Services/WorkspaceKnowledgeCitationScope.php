<?php

declare(strict_types=1);

namespace Ai\Application\Services;

/** One instance per generated message, shared by all its provider tool rounds. */
final class WorkspaceKnowledgeCitationScope
{
    /** @var array<string,string> */
    private array $idsByUrl = [];

    public function normalize(string $tool, string $content): string
    {
        if ($tool !== WorkspaceKnowledgeCitationGuard::TOOL) { return $content; }
        $result = json_decode($content, true);
        if (!is_array($result) || !in_array($result['status'] ?? null, ['abstain', 'sources_found'], true)) {
            return $this->invalid();
        }
        if ($result['status'] === 'abstain') {
            return ($result['citations'] ?? null) === [] && ($result['passages'] ?? null) === []
                ? $content : $this->invalid();
        }
        if (!is_array($result['citations'] ?? null) || $result['citations'] === [] || !array_is_list($result['citations'])
            || !is_array($result['passages'] ?? null) || $result['passages'] === [] || !array_is_list($result['passages'])) {
            return $this->invalid();
        }
        $ids = $this->idsByUrl;
        $mapping = [];
        foreach ($result['citations'] as &$citation) {
            if (!is_array($citation)) { return $this->invalid(); }
            $old = $citation['id'] ?? null;
            $url = $citation['url'] ?? null;
            if (!is_string($old) || preg_match('/^[SD][1-9][0-9]{0,2}$/', $old) !== 1
                || !is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            ) { return $this->invalid(); }
            if (!isset($ids[$url])) {
                if (count($ids) >= 999) { return $this->invalid(); }
                // Documents are D1, D2…: web search pages keep S1, S2…
                $ids[$url] = 'D' . (count($ids) + 1);
            }
            if (isset($mapping[$old]) && $mapping[$old] !== $ids[$url]) { return $this->invalid(); }
            $mapping[$old] = $ids[$url];
            $citation['id'] = $ids[$url];
        }
        unset($citation);
        foreach ($result['passages'] as &$passage) {
            if (!is_array($passage) || !is_string($passage['citation_id'] ?? null) || !isset($mapping[$passage['citation_id']])
                || !is_string($passage['content'] ?? null) || trim($passage['content']) === '') {
                return $this->invalid();
            }
            $passage['citation_id'] = $mapping[$passage['citation_id']];
        }
        unset($passage);
        $encoded = json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) { return $this->invalid(); }
        $this->idsByUrl = $ids;
        return $encoded;
    }

    private function invalid(): string
    {
        return '{"status":"abstain","reason":"INVALID_TOOL_RESULT","passages":[],"citations":[]}';
    }
}
