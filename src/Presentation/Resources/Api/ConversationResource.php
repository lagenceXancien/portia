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
    use Traits\SerializesResourceAccess;

    public function __construct(
        private ConversationEntity $conversation,
        private array $extend = [],
        private string $searched = '',
    ) {
    }

    /** Where the searched words were said, when the title doesn't hold them: the reader sees why it was found. */
    private function excerpt(): ?string
    {
        $title = (string) $this->conversation->getTitle()->value;
        foreach (mb_stripos($title, $this->searched) === false ? $this->conversation->getMessages() : [] as $message) {
            $text = (string) preg_replace('/\s+/u', ' ', (string) $message->getText());
            $found = mb_stripos($text, $this->searched);
            if ($found !== false) {
                return $found <= 30 ? mb_substr($text, 0, 120)
                    : '…' . preg_replace('/^\S{0,29}\s/u', '', mb_substr($text, $found - 30, 120));
            }
        }

        return null;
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
            'is_temporary' => $conv->isTemporary(),
            'expires_at' => new DateTimeResource($conv->getExpiresAt()),
            'cost' => $conv->getCost(),
            'created_at' => new DateTimeResource($conv->getCreatedAt()),
            'updated_at' => new DateTimeResource($conv->getUpdatedAt()),
            'title' => $conv->getTitle(),
            'state' => $conv->getState(),
            'user' => new UserResource($conv->getUser()),
            'meta' => $conv->getMeta(),
            'is_pinned' => $conv->isPinned(),
            'pinned_at' => new DateTimeResource($conv->getPinnedAt()),
            'message_count' => $messageCount,
            'preview' => $preview,

            // Chat V2 (23/11): the project the conversation is filed in, for the side bar's groups and the welcome.
            // ponytail: one lazy load per listed conversation (25 a page); a join in the list query if it ever shows.
            'work_folder' => $this->workFolder($conv),

            // Present when the conversation was started from a Writer preset,
            // which the chat page renders as a heading above the first message.
            // PresetResource deliberately omits `template` — that omission is
            // load-bearing here, since the preset's prompt is the one thing the
            // user must never see.
            'preset' => $conv->getPreset()
                ? new PresetResource($conv->getPreset()) : null,
        ];

        if ($this->searched !== '') {
            $data['excerpt'] = $this->excerpt();
        }

        if (in_array('messages', $this->extend)) {
            $messages = [];
            foreach ($conv->getMessages() as $msg) {
                $messages[] = new MessageResource($msg);
            }

            $data['messages'] = $messages;
            $data['compactions'] = array_map(
                static fn($compaction): ConversationCompactionResource => new ConversationCompactionResource($compaction),
                $conv->getCompactions(),
            );
        }

        $data += $this->resourceAccessEnvelope($conv);

        return $data;
    }

    /** @return array{id:string,name:string}|null A folder deleted under the conversation reads as none, never as an error. */
    private function workFolder(ConversationEntity $conv): ?array
    {
        try {
            $folder = $conv->getWorkFolder();

            return $folder ? ['id' => (string) $folder->getId(), 'name' => $folder->getName()] : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
