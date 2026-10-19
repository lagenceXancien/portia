<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\PersonalizationBuilder;
use Ai\Infrastructure\Services\Tools\ToolCollection;

final class InstructionsBuilder
{
    public function __construct(
        private ToolCollection $tools,
        private PersonalizationBuilder $personalization,
    ) {}

    public function build(MessageEntity $message, ?Model $model = null): ?string
    {
        $parts = [];

        $assistant = $message->getAssistant();
        if ($assistant && $assistant->getInstructions()->value) {
            $parts[] = $assistant->getInstructions()->value;
        }

        $personalization = $this->personalization->build($message);
        if ($personalization) {
            $parts[] = $personalization;
        }

        // getSystemInstructionsForMessage() est le seul chemin qui construit les
        // instructions dependant du message : contexte du dossier de travail,
        // document de l'editeur, souvenirs de l'utilisateur. Boucler sur les
        // outils et appeler getSystemInstructions() un par un, comme ici
        // auparavant, privait OpenAI et xAI de toute cette injection alors que
        // Anthropic, Cohere, Ollama et Custom en beneficiaient.
        foreach ($this->tools->getSystemInstructionsForMessage($message, $model) as $instructions) {
            if ($instructions) {
                $parts[] = $instructions;
            }
        }

        return $parts ? implode("\n\n", $parts) : null;
    }
}
