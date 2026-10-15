<?php

declare(strict_types=1);

namespace Preset\Application\Services;

use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Parts\PresetPart;
use Shared\Infrastructure\Markdown\SafeMarkdownRenderer;
use RuntimeException;

class OutputTemplateDataBuilder
{
    /**
     * The fields every export carries, whatever the PromptKit template asks
     * its user for. Kept in step with build() by
     * PromptKitTemplateServicesTest.
     */
    public const SYSTEM_FIELDS = [
        'document_title',
        'document_content',
        'document_html',
        'generated_at',
        'user_name',
        'workspace_name',
    ];

    public function __construct(
        private SafeMarkdownRenderer $markdown,
    ) {
    }

    /**
     * @param bool $withAnswers whether a Canvas document may carry the answers
     *                          of the chat it was written in
     * @return array{scalars: array<string,string>, collections: array<string,array<int,array<string,string>>>}
     */
    public function build(
        DocumentEntity|ArtifactEntity $document,
        bool $withAnswers = true,
    ): array {
        $params = $document instanceof ArtifactEntity
            ? ($withAnswers ? $this->presetAnswers($document) : [])
            : json_decode(
                json_encode($document->getRequestParams(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                true
            );

        if (!is_array($params)) {
            throw new RuntimeException('Unable to normalize document request parameters.');
        }

        $scalars = [];
        $collections = [];

        foreach ($params as $key => $value) {
            if (!is_string($key) || trim($key) === '') {
                continue;
            }

            if ($this->isCollection($value)) {
                $collections[$key] = $this->normalizeCollection($value);
                continue;
            }

            $scalars[$key] = $this->stringify($value);
        }

        $user = $document->getUser();
        $workspace = $document->getWorkspace();
        $userName = trim(
            implode(' ', array_filter([
                $user->getFirstName()->value ?? null,
                $user->getLastName()->value ?? null,
            ]))
        );

        if ($userName === '') {
            $userName = $user->getEmail()?->value ?? 'User';
        }

        $html = $this->markdown->toHtml($document->getContent()->value);

        $scalars['document_title'] = (string) $document->getTitle()->value;
        $scalars['document_content'] = (string) $document->getContent()->value;
        $scalars['document_html'] = $html;
        $scalars['generated_at'] = $document->getCreatedAt()->format('Y-m-d H:i:s');
        $scalars['user_name'] = $userName;
        $scalars['workspace_name'] = (string) $workspace->getName()->value;

        return [
            'scalars' => $scalars,
            'collections' => $collections,
        ];
    }

    /**
     * A Canvas document has no request params of its own. When it was written
     * in a chat started from a PromptKit, the answers given in the wizard are
     * on the conversation's seed turn, and they fill the same fields.
     *
     * @return array<string,string>
     */
    private function presetAnswers(ArtifactEntity $artifact): array
    {
        foreach ($artifact->getConversation()?->getMessages() ?? [] as $message) {
            foreach ($message->getParts()->all() as $part) {
                if ($part instanceof PresetPart) {
                    return array_column($part->answers, 'value', 'name');
                }
            }
        }

        return [];
    }

    private function isCollection(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        foreach ($value as $row) {
            if (!is_array($row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int,mixed> $rows
     * @return array<int,array<string,string>>
     */
    private function normalizeCollection(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $normalizedRow = [];
            foreach ($row as $key => $value) {
                if (!is_string($key) || trim($key) === '') {
                    continue;
                }

                $normalizedRow[$key] = $this->stringify($value);
            }

            $normalized[] = $normalizedRow;
        }

        return $normalized;
    }

    private function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => trim((string) $value),
            default => trim((string) json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            )),
        };
    }
}
