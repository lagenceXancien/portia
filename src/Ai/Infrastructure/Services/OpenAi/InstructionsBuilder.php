<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\MessageEntity;
use Ai\Infrastructure\Services\Tools\ToolCollection;

final class InstructionsBuilder
{
    public function __construct(
        private ToolCollection $tools,
    ) {}

    public function build(MessageEntity $message): ?string
    {
        $parts = [];

        $assistant = $message->getAssistant();
        if ($assistant && $assistant->getInstructions()->value) {
            $parts[] = $assistant->getInstructions()->value;
        }

        foreach ($this->tools->getToolsForMessage($message) as $tool) {
            $instructions = $tool->getSystemInstructions();
            if ($instructions) {
                $parts[] = $instructions;
            }
        }

        return $parts ? implode("\n\n", $parts) : null;
    }
}
