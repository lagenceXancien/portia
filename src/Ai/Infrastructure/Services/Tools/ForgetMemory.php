<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\Memory\MemoryRetrievalService;
use Ai\Application\Services\Memory\MemoryWriteService;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\MessageEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Psr\Log\LoggerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Oubli d'un souvenir a la demande de l'utilisateur.
 *
 * La suppression est definitive, entite et vecteur : « oublie que j'habite a
 * Lyon » doit reellement oublier. Contrairement a un document, il n'y a rien a
 * restaurer, et un souvenir qui dort trente jours en corbeille pendant que
 * l'utilisateur le croit efface est un manquement a la vie privee.
 *
 * D'ou la regle stricte : on ne supprime que sur identifiant. Une
 * correspondance floue renvoie des candidats et ne touche a rien — se tromper
 * de souvenir serait silencieux et irreversible.
 */
class ForgetMemory extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'forget_memory';

    /** Assez pour lever l'ambiguite, pas assez pour noyer le modele. */
    private const MAX_CANDIDATES = 5;

    public function __construct(
        private MemoryWriteService $memories,
        private MemoryRetrievalService $retrieval,
        private ?LoggerInterface $logger = null,
        #[Inject('option.features.tools.memory.is_enabled')]
        private ?bool $isEnabled = null,
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Permanently deletes a saved memory about the user. Use it '
            . 'when they ask you to forget something. Deletion cannot be '
            . 'undone.';
    }

    #[Override]
    public function getSystemInstructions(
        ?MessageEntity $message = null
    ): ?string
    {
        return 'When the user asks you to forget something about them, call '
            . 'the ' . self::LOOKUP_KEY . ' tool with the "id" of the matching '
            . 'memory from the memory context. If you do not have the id, call '
            . 'it with "query" instead: it returns candidates, then call it '
            . 'again with the right id. Confirm in one short sentence once it '
            . 'is done.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "id" => [
                    "type" => "string",
                    "description" => "Id of the memory to delete. Always prefer this."
                ],
                "query" => [
                    "type" => "string",
                    "description" => "Only when you do not know the id: "
                        . "describes what the user wants forgotten. Returns "
                        . "candidates without deleting anything."
                ]
            ],
            "required" => []
        ];
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        $reference = trim((string) ($params['id'] ?? ''));

        if ($reference === '') {
            return $this->candidates($user, $workspace, (string) ($params['query'] ?? ''));
        }

        try {
            $memoryId = new Id($reference);
        } catch (Throwable) {
            return $this->respond(['status' => 'not_found']);
        }

        if (!$this->memories->forget($user, $workspace, $memoryId)) {
            // On ne distingue pas « n'existe pas » de « ne vous appartient
            // pas » : la seconde reponse confirmerait l'existence d'un
            // souvenir appartenant a quelqu'un d'autre.
            return $this->respond(['status' => 'not_found']);
        }

        // Un outil destructeur pilote par un modele merite une trace.
        $this->logger?->info('Memory forgotten on user request.', [
            'user_id' => (string) $user->getId()->getValue(),
            'workspace_id' => (string) $workspace->getId()->getValue(),
            'memory_id' => $reference,
        ]);

        return $this->respond([
            'status' => 'forgotten',
            'memory_id' => $reference,
        ]);
    }

    private function candidates(
        UserEntity $user,
        WorkspaceEntity $workspace,
        string $query,
    ): CallResponse {
        if (trim($query) === '') {
            return $this->respond([
                'status' => 'confirm_required',
                'candidates' => [],
                'message' => 'Give either the id of the memory to delete, or a query describing it.',
            ]);
        }

        $result = $this->retrieval->retrieve(
            $user,
            $workspace,
            $query,
            self::MAX_CANDIDATES
        );

        $candidates = [];
        foreach ($result->memories as $memory) {
            $candidates[] = [
                'id' => (string) $memory->getId()->getValue(),
                'content' => $memory->getContent(),
            ];
        }

        return $this->respond(
            [
                'status' => 'confirm_required',
                'candidates' => $candidates,
                'message' => 'Nothing was deleted. Pick the right memory and call the tool again with its id.',
            ],
            $result->cost
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function respond(array $payload, ?CreditCount $cost = null): CallResponse
    {
        return new CallResponse(
            (string) json_encode($payload, JSON_PRETTY_PRINT),
            $cost ?? new CreditCount(0)
        );
    }
}
