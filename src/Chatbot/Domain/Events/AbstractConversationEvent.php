<?php

declare(strict_types=1);

namespace Chatbot\Domain\Events;

use Chatbot\Domain\Entities\ConversationEntity;

abstract class AbstractConversationEvent
{
    public function __construct(
        public readonly ConversationEntity $conversation
    ) {}
}
