<?php

declare(strict_types=1);

namespace Chatbot\Domain\Events;

use Chatbot\Domain\Entities\ChatbotEntity;

abstract class AbstractChatbotEvent
{
    public function __construct(
        public readonly ChatbotEntity $bot
    ) {}
}
