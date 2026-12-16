<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\SystemContextSplit;
use Ai\Infrastructure\Services\Tools\ToolCollection;

final class InstructionsBuilder
{
    public function __construct(
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
    ) {}

    public function build(MessageEntity $message, ?Model $model = null): ?string
    {
        $parts = $this->buildSplit($message, $model)->all();

        return $parts !== [] ? implode("\n\n", $parts) : null;
    }

    public function buildSplit(MessageEntity $message, ?Model $model = null): SystemContextSplit
    {
        $static = [];
        $dynamic = [];

        $assistant = $message->getAssistant();
        if ($assistant && $assistant->getInstructions()->value) {
            $static[] = $assistant->getInstructions()->value;
        }

        $personalization = $this->personalization->build($message);
        if ($personalization) {
            $static[] = $personalization;
        }

        $toolSplit = $this->tools->splitSystemInstructionsForMessage($message, $model);
        if ($toolSplit !== null) {
            foreach ($toolSplit->staticInstructions as $instructions) {
                if ($instructions !== '') {
                    $static[] = $instructions;
                }
            }
            foreach ($toolSplit->dynamicTurnContext as $instructions) {
                if ($instructions !== '') {
                    $dynamic[] = $instructions;
                }
            }
        } else {
            // Fallback for PHPUnit mocks that only stub getSystemInstructionsForMessage().
            foreach ($this->tools->getSystemInstructionsForMessage($message, $model) as $instructions) {
                if ($instructions) {
                    $static[] = $instructions;
                }
            }
        }

        return new SystemContextSplit($static, $dynamic);
    }
}
