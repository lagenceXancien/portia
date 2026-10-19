<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use WorkFolder\Domain\Entities\WorkFolderEntity;

class WorkFolderContextPackBuilder
{
    private const DEFAULT_BUDGET_TOKENS = 5000;
    private const HARD_CAP_TOKENS = 7000;
    private const CHARS_PER_TOKEN = 4;
    private const MAX_BLOCKS_PER_SOURCE = 3;

    public function __construct(
        private WorkFolderContextBuilder $contextBuilder
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function compactContext(WorkFolderEntity $folder): array
    {
        $context = $this->contextBuilder->build($folder);
        $client = $context['client_context'] ?? null;
        $projectLinkedObjects = (int) ($context['links']['count'] ?? 0);
        $taskAttachedObjects = (int) ($context['task_attached_objects']['count'] ?? 0);

        return [
            'folder' => $context['folder'] ?? null,
            'parent' => $context['parent'] ?? null,
            'counts' => [
                'children' => (int) ($context['children']['count'] ?? 0),
                'items' => (int) ($context['items']['count'] ?? 0),
                'links' => (int) ($context['links']['count'] ?? 0),
                'project_linked_objects' => $projectLinkedObjects,
                'task_attached_objects' => $taskAttachedObjects,
                'total_linked_objects' => $projectLinkedObjects + $taskAttachedObjects,
                'tasks' => (int) ($context['tasks']['count'] ?? 0),
                'client_contacts' => (int) ($client['contacts']['count'] ?? 0),
            ],
            'object_scopes' => [
                'project_linked_objects' => [
                    'count' => $projectLinkedObjects,
                    'items_preview' => array_slice($context['links']['items'] ?? [], 0, 4),
                ],
                'task_attached_objects' => [
                    'count' => $taskAttachedObjects,
                    'items_preview' => array_slice($context['task_attached_objects']['items'] ?? [], 0, 6),
                ],
            ],
            'client_context' => $client ? [
                'company' => $client['company'] ?? null,
                'primary_contact' => $client['contacts']['primary'] ?? null,
                'contacts_preview' => array_slice($client['contacts']['items'] ?? [], 0, 4),
            ] : null,
            'signals' => $context['signals'] ?? [],
        ];
    }

    /**
     * @param array<int,WorkFolderContextRetrievedBlock> $blocks
     * @return array{blocks: array<int,array<string,mixed>>, omitted: int, budget_tokens: int}
     */
    public function pack(array $blocks, int $budgetTokens = self::DEFAULT_BUDGET_TOKENS): array
    {
        $budgetTokens = max(500, min(self::HARD_CAP_TOKENS, $budgetTokens));
        $remaining = $budgetTokens;
        $groups = [];
        $packed = [];

        foreach ($blocks as $candidate) {
            $block = $candidate->block;
            // Defence in depth: SharePoint passages must only be emitted by
            // WorkspaceKnowledgeRetrievalService after a delegated Graph
            // access check. A work-folder permission is never sufficient.
            if ($block->getSourceType() === 'sharepoint_import') {
                continue;
            }
            $group = $block->getSourceType() . ':' . ($block->getSourceId() ?? (string) $block->getId());
            $groups[$group] ??= 0;

            if ($groups[$group] >= self::MAX_BLOCKS_PER_SOURCE) {
                continue;
            }

            $content = $this->truncateToBudget($block->getContent(), $remaining);
            $metadata = $block->getMetadata();
            if (($metadata['untrusted_external_content'] ?? false) === true) {
                $content = \Microsoft\Application\Import\SharePointUntrustedContent::wrap($content);
            }
            $tokens = $this->estimateTokens($content);

            if ($tokens <= 0 || $tokens > $remaining) {
                continue;
            }

            $packed[] = [
                'id' => (string) $block->getId(),
                'type' => $block->getSourceType(),
                'title' => $block->getTitle(),
                'source_id' => $block->getSourceId(),
                'score' => round($candidate->score, 4),
                'semantic_score' => $candidate->semanticScore !== null
                    ? round($candidate->semanticScore, 4)
                    : null,
                'lexical_score' => round($candidate->lexicalScore, 4),
                'reasons' => $candidate->reasons,
                'content' => $content,
                'metadata' => $metadata,
            ];

            $remaining -= $tokens;
            $groups[$group]++;

            if ($remaining <= 80) {
                break;
            }
        }

        return [
            'blocks' => $packed,
            'omitted' => max(0, count($blocks) - count($packed)),
            'budget_tokens' => $budgetTokens,
        ];
    }

    private function truncateToBudget(string $content, int $remainingTokens): string
    {
        $maxChars = max(0, ($remainingTokens * self::CHARS_PER_TOKEN) - 80);

        if ($maxChars <= 0) {
            return '';
        }

        $content = trim((string) preg_replace('/\s+/', ' ', $content));

        return mb_strlen($content) > $maxChars
            ? mb_substr($content, 0, $maxChars) . '...'
            : $content;
    }

    private function estimateTokens(string $text): int
    {
        $text = trim($text);
        if ($text === '') {
            return 0;
        }

        return (int) ceil(mb_strlen($text) / self::CHARS_PER_TOKEN);
    }
}
