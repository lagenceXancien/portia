<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Entities\ConversationEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class ConversationResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private ConversationEntity $conversation,
        private array $extend = []
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $conv = $this->conversation;
        $lastMessage = $conv->getLastMessage();
        $preview = trim((string) ($lastMessage?->getText() ?? ''));
        if (mb_strlen($preview) > 240) {
            $preview = rtrim(mb_substr($preview, 0, 237)) . '...';
        }

        $messageCount = iterator_count($conv->getMessages());

        $data = [
            'object' => 'conversation',
            'id' => $conv->getId(),
            'visibility' => $conv->getVisibility(),
            'cost' => $conv->getCost(),
            'created_at' => new DateTimeResource($conv->getCreatedAt()),
            'updated_at' => new DateTimeResource($conv->getUpdatedAt()),
            'title' => $conv->getTitle(),
            'user' => new UserResource($conv->getUser()),
            'meta' => $conv->getMeta(),
            'is_temporary' => $conv->isTemporary(),
            'is_pinned' => $conv->isPinned(),
            'pinned_at' => new DateTimeResource($conv->getPinnedAt()),
            'message_count' => $messageCount,
            'preview' => $preview,
        ];

        if (in_array('messages', $this->extend)) {
            $messages = [];
            foreach ($conv->getMessages() as $msg) {
                $messages[] = new MessageResource($msg);
            }

            $data['messages'] = $messages;
        }

        return $data;
    }
}
