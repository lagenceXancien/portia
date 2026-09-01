<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

final class EditorReviewStateService
{
    public function addComment(
        DocumentEntity $document,
        UserEntity $user,
        array $target,
        string $text
    ): array {
        $state = $this->normalizeState($document->getEditorReviewState());
        $comment = [
            'id' => 'comment-' . (string) new Id(),
            'target' => $target,
            'block_id' => $target['block_id'] ?? null,
            'block_index' => $target['block_index'] ?? null,
            'excerpt' => $target['excerpt'] ?? '',
            'range' => $target['range'] ?? null,
            'resolved' => false,
            'resolved_at' => null,
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'messages' => [[
                'id' => 'message-' . (string) new Id(),
                'text' => trim($text),
                'author' => $this->author($user),
                'created_at' => gmdate('c'),
            ]],
        ];

        $state['comments'][] = $comment;

        return [$state, $comment];
    }

    public function addReply(
        DocumentEntity $document,
        UserEntity $user,
        string $commentId,
        string $text
    ): array {
        $state = $this->normalizeState($document->getEditorReviewState());

        foreach ($state['comments'] as &$comment) {
            if (($comment['id'] ?? null) !== $commentId) {
                continue;
            }

            $comment['messages'] = is_array($comment['messages'] ?? null)
                ? $comment['messages']
                : [];
            $comment['messages'][] = [
                'id' => 'message-' . (string) new Id(),
                'text' => trim($text),
                'author' => $this->author($user),
                'created_at' => gmdate('c'),
            ];
            $comment['updated_at'] = gmdate('c');

            return [$state, $comment];
        }

        return [$state, null];
    }

    public function updateComment(
        DocumentEntity $document,
        string $commentId,
        array $changes
    ): array {
        $state = $this->normalizeState($document->getEditorReviewState());

        foreach ($state['comments'] as &$comment) {
            if (($comment['id'] ?? null) !== $commentId) {
                continue;
            }

            if (array_key_exists('resolved', $changes)) {
                $comment['resolved'] = (bool) $changes['resolved'];
                $comment['resolved_at'] = $comment['resolved'] ? gmdate('c') : null;
            }

            if (isset($changes['target']) && is_array($changes['target'])) {
                $comment['target'] = $changes['target'];
                $comment['block_id'] = $changes['target']['block_id'] ?? ($comment['block_id'] ?? null);
                $comment['block_index'] = $changes['target']['block_index'] ?? ($comment['block_index'] ?? null);
                $comment['excerpt'] = $changes['target']['excerpt'] ?? ($comment['excerpt'] ?? '');
                $comment['range'] = $changes['target']['range'] ?? ($comment['range'] ?? null);
            }

            $comment['updated_at'] = gmdate('c');

            return [$state, $comment];
        }

        return [$state, null];
    }

    private function normalizeState(array $state): array
    {
        $comments = is_array($state['comments'] ?? null)
            ? array_values(array_filter($state['comments'], 'is_array'))
            : [];

        return [
            ...$state,
            'comments' => $comments,
        ];
    }

    private function author(UserEntity $user): array
    {
        $first = trim($user->getFirstName()->value);
        $last = trim($user->getLastName()->value);
        $name = trim($first . ' ' . $last) ?: (string) $user->getEmail();

        return [
            'id' => (string) $user->getId(),
            'name' => $name,
            'avatar' => 'https://www.gravatar.com/avatar/'
                . md5($user->getEmail()->value) . '?d=blank',
        ];
    }
}
