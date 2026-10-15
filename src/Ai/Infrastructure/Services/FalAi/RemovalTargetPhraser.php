<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\FalAi;

use Ai\Domain\Completion\CompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Chunk;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Domain\ValueObjects\Token;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Ce que l'outil de suppression d'objet attend, c'est le nom de l'objet, en
 * anglais : « red error banner ». Les testeurs lui écrivent une consigne :
 * « supprime l'erreur rouge affichée ». Vérifié le 3 septembre 2026 : avec la
 * phrase, le modèle a effacé la personne et gardé le bandeau ; avec le nom,
 * il a retiré le bandeau. On traduit donc la consigne en nom d'objet avant
 * l'envoi. En cas de doute ou de panne, la consigne part telle quelle.
 */
class RemovalTargetPhraser
{
    public function __construct(
        private AiServiceFactoryInterface $factory,
        private WorkspaceModelAccessService $modelAccess,
        #[Inject('option.features.titler.model')]
        private ?string $utilityModel = null,
    ) {
    }

    public function phrase(string $instruction, ?WorkspaceEntity $workspace): string
    {
        $instruction = trim($instruction);

        if (!$workspace || !self::needsRewrite($instruction)) {
            return $instruction;
        }

        try {
            $model = $this->resolveModel($workspace);
            $service = $this->factory->create(CompletionServiceInterface::class, $model);
            $generator = $service->generateCompletion($model, [
                'prompt' => "A photo editing tool removes one object from an image. "
                    . "From the user's request below, answer with ONLY the English name of the object to remove, "
                    . "as a short noun phrase of at most six words, no punctuation, no quotes, no explanation.\n\n"
                    . "Request: {$instruction}",
                'temperature' => 0,
            ]);

            $content = '';
            foreach ($generator as $chunk) {
                if ($chunk instanceof TextDeltaPart) {
                    $content .= $chunk->delta;
                } elseif ($chunk instanceof Chunk && $chunk->data instanceof Token) {
                    $content .= (string) $chunk->data;
                }
            }

            // ponytail: le coût (quelques jetons) n'est pas décompté ; à
            // brancher sur CreditUsageEvent comme l'assistant si ça compte.
            $phrase = self::clean($content);

            return $phrase !== '' ? $phrase : $instruction;
        } catch (Throwable) {
            return $instruction;
        }
    }

    /** Un nom court en lettres ASCII passe tel quel ; une phrase ou du français est à traduire. */
    public static function needsRewrite(string $instruction): bool
    {
        $words = preg_split('/\s+/', $instruction, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count($words) > 4
            || preg_match('/[^A-Za-z0-9 \-]/', $instruction) === 1;
    }

    private static function clean(string $content): string
    {
        $line = trim((string) strtok(trim($content), "\n"));
        $line = trim($line, " \t\"'.:;!");

        return mb_strlen($line) > 60 ? '' : $line;
    }

    private function resolveModel(WorkspaceEntity $workspace): Model
    {
        $preferredKey = (string) $this->utilityModel;

        if ($preferredKey !== '' && $this->modelAccess->isAccessible($workspace, $preferredKey, 'llm')) {
            return new Model($preferredKey);
        }

        $keys = $this->modelAccess->getAccessibleKeys($workspace, 'llm');
        if ($keys === []) {
            throw new \RuntimeException('No LLM available to phrase the removal target.');
        }

        return new Model($keys[0]);
    }
}
