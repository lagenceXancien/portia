<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Commands\ReadArtifactCommand;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Entities\ConversationEntity;
use Billing\Domain\ValueObjects\CreditCount;
use Easy\Container\Attributes\Inject;
use Override;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class CanvasRead extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'canvas_read';

    public function __construct(
        private Dispatcher $dispatcher,

        #[Inject('option.features.tools.canvas.is_enabled')]
        private ?bool $isEnabled = null,
    ) {}

    #[Override]
    public function isEnabled(): bool
    {
        return (bool) $this->isEnabled;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Returns the current contents of a document in Canvas by its
        identifier. Use it before editing when you are unsure what the
        document currently says, so the text you replace matches it exactly.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            "type" => "object",
            "properties" => [
                "identifier" => [
                    "type" => "string",
                    "description" => "The identifier of the document to read.",
                ],
            ],
            "required" => ["identifier"]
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
        $identifier = trim((string) ($params['identifier'] ?? ''));

        if ($identifier === '') {
            throw new CallException('An identifier is required.');
        }

        try {
            /** @var ArtifactEntity */
            $artifact = $this->dispatcher->dispatch(
                new ReadArtifactCommand($conversation, $identifier)
            );
        } catch (Throwable $th) {
            throw new CallException($th->getMessage(), previous: $th);
        }

        return new CallResponse(
            json_encode([
                'identifier' => $artifact->getIdentifier(),
                'title' => $artifact->getTitle()->value,
                'format' => $artifact->getFormat()->value,
                'language' => $artifact->getLanguage(),
                'version' => $artifact->getVersion(),
                'content' => $artifact->getContent()->value,
            ], JSON_PRETTY_PRINT),
            new CreditCount(0)
        );
    }
}
