<?php

declare(strict_types=1);

namespace Ai\Application\Services;

use Ai\Domain\Entities\DocumentEntity;
use DomainException;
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
        UserEntity $user,
        string $commentId,
        array $changes,
        ?bool $canModerate = null,
    ): array {
        $state = $this->normalizeState($document->getEditorReviewState());

        foreach ($state['comments'] as &$comment) {
            if (($comment['id'] ?? null) !== $commentId) {
                continue;
            }

            $this->updateResolution($comment, $changes, $canModerate);
            $this->updateTarget($comment, $changes, $user);
            $this->updateText($comment, $changes, $user);

            $comment['updated_at'] = gmdate('c');

            return [$state, $comment];
        }

        return [$state, null];
    }

    public function removeComment(
        DocumentEntity $document,
        UserEntity $user,
        string $commentId,
        ?bool $canModerate = null,
    ): array {
        $state = $this->normalizeState($document->getEditorReviewState());
        foreach ($state['comments'] as $index => $comment) {
            if (($comment['id'] ?? null) !== $commentId) {
                continue;
            }
            $authorId = (string) ($comment['messages'][0]['author']['id'] ?? '');
            if ($canModerate !== true && $authorId !== (string) $user->getId()) {
                throw new DomainException(__('Only the author or a manager can delete this review comment.'));
            }
            array_splice($state['comments'], $index, 1);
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

    private function updateResolution(
        array &$comment,
        array $changes,
        ?bool $canModerate,
    ): void {
        if (!array_key_exists('resolved', $changes)) {
            return;
        }

        if ($canModerate !== true) {
            throw new DomainException(__('Only a manager can resolve review comments.'));
        }

        $comment['resolved'] = (bool) $changes['resolved'];
        $comment['resolved_at'] = $comment['resolved'] ? gmdate('c') : null;
    }

    private function updateTarget(
        array &$comment,
        array $changes,
        UserEntity $user,
    ): void {
        if (!isset($changes['target']) || !is_array($changes['target'])) {
            return;
        }

        $this->assertOwnedByUser($comment, $user);
        $target = $changes['target'];
        $comment['target'] = $target;
        $comment['block_id'] = $target['block_id'] ?? ($comment['block_id'] ?? null);
        $comment['block_index'] = $target['block_index'] ?? ($comment['block_index'] ?? null);
        $comment['excerpt'] = $target['excerpt'] ?? ($comment['excerpt'] ?? '');
        $comment['range'] = $target['range'] ?? ($comment['range'] ?? null);
    }

    private function updateText(
        array &$comment,
        array $changes,
        UserEntity $user,
    ): void {
        if (!array_key_exists('text', $changes)) {
            return;
        }

        $this->assertOwnedByUser($comment, $user);
        $text = trim((string) $changes['text']);
        if ($text === '') {
            throw new DomainException(__('A review comment cannot be empty.'));
        }

        $comment['messages'][0]['text'] = $text;
    }

    private function assertOwnedByUser(array $comment, UserEntity $user): void
    {
        $authorId = (string) ($comment['messages'][0]['author']['id'] ?? '');
        if ($authorId === '' || $authorId !== (string) $user->getId()) {
            throw new DomainException(__('Only the author can modify this review comment.'));
        }
    }

    private function author(UserEntity $user): array
    {
        $first = trim($user->getFirstName()->value);
        $last = trim($user->getLastName()->value);
        $name = trim($first . ' ' . $last) ?: 'User';

        return [
            'id' => (string) $user->getId(),
            'name' => $name,
            'avatar' => 'https://www.gravatar.com/avatar/'
                . md5((string) $user->getId()) . '?d=blank',
        ];
    }
}
