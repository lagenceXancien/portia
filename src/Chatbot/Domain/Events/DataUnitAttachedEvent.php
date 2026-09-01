<?php

declare(strict_types=1);

namespace Chatbot\Domain\Events;

use Chatbot\Domain\Entities\ChatbotEntity;
use Dataset\Domain\Entities\AbstractDataUnitEntity;

class DataUnitAttachedEvent extends ChatbotUpdatedEvent
{
    public function __construct(
        ChatbotEntity $bot,
        public readonly AbstractDataUnitEntity $unit
    ) {
        parent::__construct($bot);
    }
}
