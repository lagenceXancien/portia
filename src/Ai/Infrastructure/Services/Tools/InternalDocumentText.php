<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\ValueObjects\Model;
use Rag\Application\Security\ApprovedKnowledgeModelPolicy;

/**
 * « Models allowed to read internal documents » for what the Chat is given of a project (22/12): a model outside
 * the list keeps the project, its tasks, its notes and the titles, never the text of a document. What the person
 * joined, and the page open beside the chat, are not concerned.
 */
final class InternalDocumentText
{
    /** The index's blocks that quote neither a document nor a conversation; an unknown type is held back. */
    private const OPEN_BLOCKS = [
        'folder_profile', 'parent_folder_profile', 'child_folder', 'folder_item', 'folder_link',
        'task_attached_link', 'client_folder_link', 'project_task',
    ];

    /**
     * @param array<string,mixed> $payload what the tool is about to answer
     * @return array<string,mixed>
     */
    public function forModel(ConversationEntity $conversation, Model $model, array $payload): array
    {
        $closed = self::withoutText($payload);
        if ($closed === $payload) {
            return $payload;
        }
        if ((new ApprovedKnowledgeModelPolicy())->allows($model)) {
            // The answers now quote internal documents: another model may not take the conversation over.
            $conversation->addMeta(ApprovedKnowledgeModelPolicy::DOCUMENTS_READ_META, true);

            return $payload;
        }
        $sentence = 'The selected model can’t read internal documents. '
            . 'Choose a model your administration allows to read them.';

        return ['documents_closed' => 'The text of this project\'s documents was held back, only titles are here. '
            . 'When the request needs what they say, tell the person exactly this and do not guess their content: « '
            . (function_exists('__') ? __($sentence) : $sentence)
            . ' » They can also join the document to their message.'] + $closed;
    }

    /** @param array<mixed> $data @return array<mixed> */
    private static function withoutText(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($key === 'content_excerpt' || $key === 'document_excerpt') {
                $data[$key] = null;
            } elseif ($key === 'relevant_context' && is_array($value)) {
                $data[$key] = array_values(array_filter(
                    $value,
                    static fn (mixed $block): bool => in_array($block['type'] ?? null, self::OPEN_BLOCKS, true),
                ));
            } elseif ($key === 'documents' && is_array($value)) {
                $data[$key] = array_map(static fn (array $document): array => ['text' => ''] + $document, $value);
            } elseif (is_array($value)) {
                $data[$key] = self::withoutText($value);
            }
        }

        return $data;
    }
}
