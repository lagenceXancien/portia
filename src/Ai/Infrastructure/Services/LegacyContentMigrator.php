<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Content;
use Doctrine\ORM\EntityManagerInterface;

final class LegacyContentMigrator
{
    public function __construct(
        private LegacyContentParser $parser,
        private EntityManagerInterface $em,
    ) {}

    public function migrateConversation(ConversationEntity $conversation): void
    {
        $dirty = false;

        foreach ($conversation->getMessages() as $message) {
            if ($this->migrateMessage($message)) {
                $dirty = true;
            }
        }

        if ($dirty) {
            $this->em->flush();
        }
    }

    private function migrateMessage(MessageEntity $message): bool
    {
        if (!$message->getParts()->isEmpty()) {
            return false;
        }

        $legacyContent = $message->getContent();
        $content = $legacyContent->value;
        if ($content === null || trim($content) === '') {
            return false;
        }

        $message->setParts($this->parser->parse($legacyContent));
        $message->setContent($legacyContent);

        return true;
    }
}
