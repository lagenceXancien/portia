<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Parts\SourcePart;
use Ai\Domain\ValueObjects\Parts\TextPart;
use Ai\Domain\ValueObjects\Parts\ReasoningPart;
use Ai\Domain\ValueObjects\Parts\ToolPart;

/**
 * Final, deterministic barrier between AX Brain tool output and the reader.
 *
 * The model is not an authority for source ids or URLs. If the answer cannot
 * be proven consistent with the exact tool results, it is replaced with a
 * safe abstention and no source card is persisted.
 */
final class WorkspaceKnowledgeCitationGuard
{
    public const TOOL = 'search_workspace_knowledge';

    public const SAFE_ABSTENTION = 'I couldn’t find a reliable enough source in the documents you have access to.';

    /** The abstention in the reader's language: it is stored as the answer itself. */
    public static function abstention(): string
    {
        return function_exists('__') ? __(self::SAFE_ABSTENTION) : self::SAFE_ABSTENTION;
    }

    public const WIDEN_OFFER = 'This conversation’s folder holds nothing on this. Should I search the whole workspace?';

    public const UNAVAILABLE = 'The workspace’s documents can’t be searched right now. Try again in a few minutes.';

    public static function unavailable(): string
    {
        return function_exists('__') ? __(self::UNAVAILABLE) : self::UNAVAILABLE;
    }

    public static function widenOffer(): string
    {
        return function_exists('__') ? __(self::WIDEN_OFFER) : self::WIDEN_OFFER;
    }

    public function finalize(PartCollection $parts): WorkspaceKnowledgeCitationGuardResult
    {
        $knowledgeResults = $this->knowledgeResults($parts);
        if ($knowledgeResults === []) {
            return new WorkspaceKnowledgeCitationGuardResult($parts, false, true, false);
        }

        $sourceParts = array_values(array_filter(
            $parts->all(),
            static fn (mixed $part): bool => $part instanceof SourcePart,
        ));
        $text = $parts->toPlainText() ?? '';

        $allowed = [];
        $hasSources = false;
        foreach ($knowledgeResults as $result) {
            if (!in_array($result['status'] ?? null, ['sources_found', 'abstain'], true)
                || !is_array($result['citations'] ?? null)) {
                return $this->abstain($parts, 'INVALID_TOOL_RESULT');
            }
            if ($result['status'] !== 'sources_found') {
                if ($result['citations'] !== []) {
                    return $this->abstain($parts, 'INVALID_TOOL_RESULT');
                }
                continue;
            }
            if ($result['citations'] === [] || !array_is_list($result['citations'])) {
                return $this->abstain($parts, 'INVALID_TOOL_RESULT');
            }

            $hasSources = true;
            foreach ($result['citations'] as $citation) {
                if (!is_array($citation) || !is_string($citation['id'] ?? null) || !is_string($citation['url'] ?? null)) {
                    return $this->abstain($parts, 'INVALID_TOOL_CITATION');
                }

                $id = strtoupper(trim($citation['id']));
                $url = $this->safeUrl($citation['url']);
                if (!preg_match('/^D[1-9][0-9]{0,2}$/', $id) || $url === null) {
                    return $this->abstain($parts, 'INVALID_TOOL_CITATION');
                }

                if (isset($allowed[$id]) && $allowed[$id] !== $url) {
                    return $this->abstain($parts, 'AMBIGUOUS_CITATION_ID');
                }
                $allowed[$id] = $url;
            }
        }

        // Document markers only: [D1], and the grouped [D1, D2] models write
        // unprompted. Web search pages are S1, S2… and are not this guard's.
        preg_match_all('/\[(D[1-9][0-9]{0,2}(?:\s*[,;]\s*D[1-9][0-9]{0,2})*)\]/i', $text, $markerMatches);
        $markers = [];
        foreach ($markerMatches[1] as $group) {
            foreach (preg_split('/\s*[,;]\s*/', $group) ?: [] as $id) {
                $markers[strtoupper($id)] = true;
            }
        }
        $markers = array_keys($markers);

        // An Agent's sheet, or questions put to the person: the answer is that card, not a fact from the
        // documents (15/11, « no reliable source » under every sheet the chat wrote, documents found or not).
        // Citing nothing, it stands without the document cards it did not use.
        if ($markers === [] && $this->cardAnswered($parts)) {
            return new WorkspaceKnowledgeCitationGuardResult(new PartCollection(array_values(array_filter(
                $parts->all(), static fn (mixed $part): bool => !$part instanceof ReasoningPart
                    && !($part instanceof SourcePart && str_starts_with(strtoupper((string) $part->citationId), 'D')),
            ))), true, true, false);
        }

        $cardsById = [];
        $allCardUrls = [];
        foreach ($sourceParts as $source) {
            $safe = $this->safeUrl($source->url);
            if ($safe === null) {
                return $this->abstain($parts, 'UNSAFE_SOURCE_URL');
            }
            $allCardUrls[$safe] = true;
            $id = $source->citationId === null ? null : strtoupper($source->citationId);
            if ($id !== null && str_starts_with($id, 'D')) {
                if (isset($cardsById[$id]) && $cardsById[$id] !== $safe) {
                    return $this->abstain($parts, 'AMBIGUOUS_SOURCE_CARD');
                }
                $cardsById[$id] = $safe;
            }
        }

        if (!$hasSources) {
            // Nothing found: the model's prose is not grounded, so it never
            // reaches the reader. A search kept to the conversation's folder
            // offers, in the guard's own words, to look in the whole workspace.
            $folderOnly = in_array('folder', array_column($knowledgeResults, 'scope'), true);
            // The service failed (quota, outage): saying no reliable source
            // was found would be false.
            // The answer rests on another tool (a connection read, the web…)
            // and claims no document: it stands. On 04/10 eight reads of a
            // project tool were replaced by « no reliable source » because the
            // model had also looked « Dunia » up in the documents.
            if ($markers === [] && $cardsById === [] && $this->otherToolAnswered($parts)) {
                return new WorkspaceKnowledgeCitationGuardResult($parts, true, true, false);
            }
            if ($markers === [] && $cardsById === []
                && array_unique(array_column($knowledgeResults, 'reason')) === ['KNOWLEDGE_UNAVAILABLE']) {
                return $this->abstain($parts, 'KNOWLEDGE_UNAVAILABLE', text: self::unavailable());
            }

            return $this->abstain(
                $parts,
                $markers !== [] || $cardsById !== [] ? 'CITATION_AFTER_ABSTENTION' : 'NO_AUTHORIZED_SOURCE',
                $folderOnly,
            );
        }

        // Documents were found but the answer rests on another tool and cites
        // none of them (04/10, same « Dunia » request: MISSING_CITATION).
        if ($markers === [] && $cardsById === [] && $this->otherToolAnswered($parts)) {
            return new WorkspaceKnowledgeCitationGuardResult($this->withoutReasoning($parts), true, true, false);
        }
        if ($allowed === [] || $markers === []) {
            return $this->abstain($parts, 'MISSING_CITATION');
        }

        // A source card is data, not model-authored decoration. Every card
        // carrying an AX Brain citation id must be the exact card emitted from
        // the authorized tool result, even when the model never cites it.
        foreach ($cardsById as $id => $url) {
            if (!isset($allowed[$id]) || $allowed[$id] !== $url) {
                return $this->abstain($parts, 'UNKNOWN_SOURCE_CARD');
            }
        }

        foreach ($markers as $marker) {
            if (!isset($allowed[$marker]) || ($cardsById[$marker] ?? null) !== $allowed[$marker]) {
                return $this->abstain($parts, 'UNKNOWN_CITATION_MARKER');
            }
        }

        // A link is either a source card or one the documents themselves quote.
        $quoted = [];
        foreach ($knowledgeResults as $result) {
            foreach (is_array($result['passage_urls'] ?? null) ? $result['passage_urls'] : [] as $url) {
                if (is_string($url)) { $quoted[rtrim($url, '/')] = true; }
            }
        }
        foreach ($this->urlsInText($text) as $url) {
            if (!isset($allCardUrls[$url]) && !isset($quoted[rtrim($url, '/')])) {
                return $this->abstain($parts, 'INVENTED_URL');
            }
        }

        return new WorkspaceKnowledgeCitationGuardResult($this->withoutReasoning($parts), true, true, false);
    }

    private function withoutReasoning(PartCollection $parts): PartCollection
    {
        return new PartCollection(array_values(array_filter(
            $parts->all(), static fn (mixed $part): bool => !$part instanceof ReasoningPart,
        )));
    }

    /** A polling client must never observe text before final citation validation. */
    public function pendingSnapshot(PartCollection $parts): PartCollection
    {
        return new PartCollection(array_values(array_filter($parts->all(), static fn (mixed $part): bool =>
            !$part instanceof TextPart && !$part instanceof ReasoningPart && !$part instanceof SourcePart)));
    }

    public function interrupted(PartCollection $parts): WorkspaceKnowledgeCitationGuardResult
    {
        return $this->knowledgeResults($parts) === []
            ? new WorkspaceKnowledgeCitationGuardResult($parts, false, true, false)
            : $this->abstain($parts, 'KNOWLEDGE_STREAM_INTERRUPTED');
    }

    private function cardAnswered(PartCollection $parts): bool
    {
        foreach ($parts->all() as $part) {
            if ($part instanceof ToolPart && in_array($part->name, ['agent_sheet', 'savoir_faire_sheet', 'process_sheet', 'ask_questions'], true)) {
                return true;
            }
        }

        return false;
    }

    private function otherToolAnswered(PartCollection $parts): bool
    {
        // A connection or the web brings its own facts; context tools (chat
        // history, memory, folder) are read on nearly every message and would
        // let an uncited document answer through.
        foreach ($parts->all() as $part) {
            if ($part instanceof ToolPart && $part->state === 'result' && $part->result !== null
                && preg_match('/^(mcp_|composio__|web_search$|web_read$|web_scrap$|google_search$)/', $part->name)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string,mixed>> */
    private function knowledgeResults(PartCollection $parts): array
    {
        $results = [];
        foreach ($parts->all() as $part) {
            if (
                !$part instanceof ToolPart
                || $part->name !== self::TOOL
            ) {
                continue;
            }

            $decoded = $part->state === 'result' && $part->result !== null
                ? json_decode($part->result, true) : null;
            $results[] = is_array($decoded) ? $decoded : [];
        }

        return $results;
    }

    /** @return list<string> */
    private function urlsInText(string $text): array
    {
        preg_match_all('~https?://[^\s<>"\']+~iu', $text, $matches);
        $urls = [];
        foreach ($matches[0] as $url) {
            $safe = $this->safeUrl(rtrim((string) $url, '.,;:!?)\]}'));
            if ($safe !== null) {
                $urls[$safe] = true;
            }
        }

        return array_keys($urls);
    }

    private function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    private function abstain(
        PartCollection $parts,
        string $reason,
        bool $offerWorkspace = false,
        ?string $text = null,
    ): WorkspaceKnowledgeCitationGuardResult {
        $safeParts = [];
        foreach ($parts->all() as $part) {
            if ($part instanceof TextPart || $part instanceof ReasoningPart || $part instanceof SourcePart) {
                continue;
            }
            $safeParts[] = $part;
        }
        $safeParts[] = new TextPart($text ?? ($offerWorkspace ? self::abstention() . ' ' . self::widenOffer() : self::abstention()));

        return new WorkspaceKnowledgeCitationGuardResult(
            new PartCollection($safeParts),
            true,
            false,
            true,
            $reason,
        );
    }
}
