<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Infrastructure\Services\Tools\ProposeConversation;
use Ai\Domain\Entities\ConversationEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

final class ConversationSummaryResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(private ConversationEntity $conversation)
    {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $lastMessage = $this->conversation->getLastMessage();
        $assistant = $lastMessage?->getAssistant();
        $preview = trim((string) ($lastMessage?->getText() ?? ''));
        if (mb_strlen($preview) > 240) {
            $preview = rtrim(mb_substr($preview, 0, 237)) . '...';
        }

        return [
            'object' => 'conversation',
            'id' => $this->conversation->getId(),
            'title' => $this->conversation->getTitle(),
            'created_at' => new DateTimeResource(
                $this->conversation->getCreatedAt()
            ),
            'updated_at' => new DateTimeResource(
                $this->conversation->getUpdatedAt()
            ),
            'is_temporary' => $this->conversation->isTemporary(),
            'is_pinned' => $this->conversation->isPinned(),
            'pinned_at' => new DateTimeResource(
                $this->conversation->getPinnedAt()
            ),
            'message_count' => iterator_count(
                $this->conversation->getMessages()
            ),
            'preview' => $preview,
            'assistant' => $assistant ? [
                'id' => (string) $assistant->getId(),
                'name' => $assistant->getName()->value,
            ] : null,
            // Une demande d'agent vit dans sa conversation : la liste le dit,
            // pour qu'aucun autre écran n'ait à la répéter.
            'agent_request' => is_array($this->conversation->getMeta('agent'))
                && !empty($this->conversation->getMeta('agent')['mission_id']),
        ] + $this->linked();
    }

    /**
     * A linked conversation (16/12) names its mother, for the sidebar to file it under her, and its state, for the
     * dot on its row. Only on a child: the other rows keep the summary they always had.
     *
     * @return array<string,mixed>
     */
    private function linked(): array
    {
        $parent = $this->conversation->getMeta(ProposeConversation::PARENT_META);

        return is_string($parent) ? [
            'parent_conversation' => $parent,
            'state' => $this->conversation->getState(),
        ] : [];
    }
}
